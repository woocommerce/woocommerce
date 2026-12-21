<?php
/**
 * SetupTaskAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\Task;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskList;
use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;
use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\SetupTaskDismiss;
use Automattic\WooCommerce\Internal\Abilities\Domain\SetupTasksQuery;

/**
 * Tests for the setup-tasks-query and setup-task-dismiss abilities.
 */
class SetupTaskAbilitiesTest extends \WC_Unit_Test_Case {

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Lists the tasks.
	 *
	 * @var Ability
	 */
	private $query;

	/**
	 * Dismisses a task.
	 *
	 * @var Ability
	 */
	private $dismiss;

	/**
	 * Create the administrator once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Build both abilities without the registry over the default task lists, acting as the administrator.
	 */
	public function setUp(): void {
		parent::setUp();
		TaskLists::clear_lists();
		TaskLists::init_default_lists();
		// The payments task looks up WooPayments incentives on WordPress.com.
		add_filter( 'pre_http_request', static fn() => new \WP_Error( 'http_request_blocked', 'Blocked in tests.' ) );
		$this->query   = new Ability( SetupTasksQuery::get_name(), SetupTasksQuery::get_registration_args() );
		$this->dismiss = new Ability( SetupTaskDismiss::get_name(), SetupTaskDismiss::get_registration_args() );
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * Put back the default task lists, which are static and outlive the test.
	 */
	public function tearDown(): void {
		try {
			TaskLists::clear_lists();
			TaskLists::init_default_lists();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should list only the tasks still to do by default, with their total.
	 */
	public function test_query_lists_incomplete_tasks_by_default(): void {
		$result = $this->query->execute();

		$this->assertNotWPError( $result );
		$this->assertNotEmpty( $result['tasks'], 'A new store should have setup tasks to do.' );
		$this->assertSame( count( $result['tasks'] ), $result['total'] );
		$this->assertSame( array( 'incomplete' ), array_values( array_unique( array_column( $result['tasks'], 'status' ) ) ) );
		$this->assertContains( 'tax', array_column( $result['tasks'], 'id' ) );
	}

	/**
	 * @testdox Should leave a completed task out by default and return it as complete when asked for all tasks.
	 */
	public function test_query_reports_completed_task(): void {
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate'         => '10.0000',
				'tax_rate_name'    => 'Tax',
			)
		);

		$default = $this->query->execute();
		$all     = $this->query->execute( array( 'status' => 'all' ) );

		$this->assertNotContains( 'tax', array_column( $default['tasks'], 'id' ) );
		$this->assertSame( 'complete', array_column( $all['tasks'], 'status', 'id' )['tax'] );
	}

	/**
	 * @testdox Should return only the included tasks of the requested list.
	 */
	public function test_query_filters_by_include_and_list(): void {
		$included = $this->query->execute(
			array(
				'include' => array( 'tax', 'marketing' ),
				'status'  => 'all',
			)
		);
		$setup    = $this->query->execute(
			array(
				'list'   => 'setup',
				'status' => 'all',
			)
		);

		$this->assertEqualsCanonicalizing( array( 'tax', 'marketing' ), array_column( $included['tasks'], 'id' ) );
		$this->assertSame( 2, $included['total'] );
		$unfiltered = $this->query->execute(
			array(
				'include' => array(),
				'status'  => 'all',
			)
		);
		$this->assertSame( $this->query->execute( array( 'status' => 'all' ) ), $unfiltered, 'An empty include applies no filter.' );
		$this->assertSame( array( 'setup' ), array_values( array_unique( array_column( $setup['tasks'], 'list' ) ) ) );
	}

	/**
	 * @testdox Should name the ability that completes a task only when that ability is registered.
	 */
	public function test_query_returns_completed_by_only_for_registered_abilities(): void {
		$tasks = array_column( $this->query->execute( array( 'status' => 'all' ) )['tasks'], null, 'id' );

		$this->assertSame( wp_has_ability( 'woocommerce/tax-rate-create' ), isset( $tasks['tax']['completed_by'] ) );
		$this->assertArrayNotHasKey( 'completed_by', $tasks['marketing'], 'No ability does the work of the marketing task.' );
		$this->assertNotSame( '', $tasks['marketing']['admin_url'] );
		$this->assertTrue( $tasks['marketing']['dismissable'] );
		$this->assertFalse( $tasks['tax']['dismissable'] );
	}

	/**
	 * @testdox Should let an extension name the ability for a task, and drop a name that is not a registered ability.
	 */
	public function test_query_completed_by_is_filterable(): void {
		$this->assertTrue( wp_has_ability( 'woocommerce/tax-rate-create' ), 'The test needs a registered ability to point to.' );
		add_filter(
			'woocommerce_ability_setup_task_completed_by',
			static function ( $ability, $task ) {
				switch ( $task->get_id() ) {
					case 'marketing':
						return 'woocommerce/tax-rate-create';
					case 'tax':
						return 'woocommerce/not-registered';
					case 'shipping':
						return array( 'woocommerce/shipping-zone-create' );
				}
				return $ability;
			},
			10,
			2
		);

		$tasks = array_column( $this->query->execute( array( 'status' => 'all' ) )['tasks'], null, 'id' );

		$this->assertSame( 'woocommerce/tax-rate-create', $tasks['marketing']['completed_by'] ?? null );
		$this->assertArrayNotHasKey( 'completed_by', $tasks['tax'], 'An ability that is not registered is dropped.' );
		$this->assertArrayNotHasKey( 'completed_by', $tasks['shipping'], 'A value that is not a string is dropped.' );
	}

	/**
	 * @testdox Should dismiss the additional payments task, which shares its ID with the payments task, and name no ability for it.
	 */
	public function test_dismiss_payments_dismisses_additional_payments(): void {
		$gateway          = WC()->payment_gateways()->payment_gateways()['bacs'];
		$enabled          = $gateway->enabled;
		$gateway->enabled = 'yes';

		try {
			$result = $this->dismiss->execute( array( 'id' => 'payments' ) );
		} finally {
			$gateway->enabled = $enabled;
		}

		$this->assertNotWPError( $result );
		$this->assertSame( 'extended', $result['task']['list'] );
		$this->assertSame( 'dismissed', $result['task']['status'] );
		$this->assertArrayNotHasKey( 'completed_by', $result['task'] );
	}

	/**
	 * @testdox Should leave out the tasks of a list the merchant hid.
	 */
	public function test_query_skips_hidden_list(): void {
		TaskLists::get_list( 'extended' )->hide();

		$result = $this->query->execute( array( 'status' => 'all' ) );

		$this->assertNotContains( 'extended', array_column( $result['tasks'], 'list' ) );
	}

	/**
	 * @testdox Should not record a task or list as completed, which the Home screen does when it lists tasks.
	 */
	public function test_query_records_no_completion(): void {
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country' => 'US',
				'tax_rate'         => '10.0000',
			)
		);

		$this->query->execute( array( 'status' => 'all' ) );

		$this->assertNotContains( 'tax', get_option( Task::COMPLETED_OPTION, array() ) );
		$this->assertSame( array(), get_option( TaskList::COMPLETED_OPTION, array() ) );
	}

	/**
	 * @testdox Should report an unavailable task list rather than no tasks when the lists did not load.
	 */
	public function test_query_without_task_lists_returns_error(): void {
		TaskLists::clear_lists();

		$result = $this->query->execute();

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_setup_task_list_unavailable', $result->get_error_code() );
	}

	/**
	 * @testdox Should dismiss a dismissable task and return it as dismissed.
	 */
	public function test_dismiss_dismisses_task(): void {
		$result = $this->dismiss->execute( array( 'id' => 'marketing' ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'marketing', $result['task']['id'] );
		$this->assertSame( 'dismissed', $result['task']['status'] );
		$this->assertContains( 'marketing', get_option( Task::DISMISSED_OPTION, array() ) );
		$this->assertNotContains( 'marketing', array_column( $this->query->execute()['tasks'], 'id' ) );
	}

	/**
	 * @testdox Should return the same result when a task is dismissed twice.
	 */
	public function test_dismiss_twice_is_idempotent(): void {
		$first  = $this->dismiss->execute( array( 'id' => 'marketing' ) );
		$second = $this->dismiss->execute( array( 'id' => 'marketing' ) );

		$this->assertNotWPError( $second );
		$this->assertSame( $first, $second );
		$this->assertSame( array( 'marketing' ), get_option( Task::DISMISSED_OPTION ) );
	}

	/**
	 * @testdox Should refuse to dismiss a task that completes when its setting is done.
	 */
	public function test_dismiss_refuses_task_that_is_not_dismissable(): void {
		$result = $this->dismiss->execute( array( 'id' => 'tax' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_setup_task_not_dismissable', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertNotContains( 'tax', get_option( Task::DISMISSED_OPTION, array() ) );
	}

	/**
	 * @testdox Should refuse a task ID that no task list has, which the REST route would dismiss.
	 */
	public function test_dismiss_refuses_unknown_task(): void {
		$result = $this->dismiss->execute( array( 'id' => 'not-a-task' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_ability_setup_task_not_found', $result->get_error_code() );
		$this->assertSame( array(), get_option( Task::DISMISSED_OPTION, array() ) );
	}

	/**
	 * @testdox Should let a shop manager list and dismiss tasks.
	 */
	public function test_shop_manager_can_use_both_abilities(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );

		$this->assertNotWPError( $this->query->execute() );
		$this->assertNotWPError( $this->dismiss->execute( array( 'id' => 'marketing' ) ) );
	}

	/**
	 * @testdox Should refuse a customer.
	 */
	public function test_customer_is_refused(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assertSame( 'ability_invalid_permissions', $this->query->execute()->get_error_code() );
		$this->assertSame( 'ability_invalid_permissions', $this->dismiss->execute( array( 'id' => 'marketing' ) )->get_error_code() );
	}
}
