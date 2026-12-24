<?php
/**
 * ScheduledActionAbilitiesTest class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\Ability;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionCancel;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionRun;
use Automattic\WooCommerce\Internal\Abilities\Domain\ScheduledActionsQuery;

/**
 * Tests for the scheduled-actions-query, scheduled-action-run and scheduled-action-cancel abilities.
 */
class ScheduledActionAbilitiesTest extends \WC_Unit_Test_Case {

	private const RUNNABLE_HOOK   = 'wc_update_product_lookup_tables_column';
	private const CANCELABLE_HOOK = 'woocommerce_admin_report_export';
	private const BATCH_HOOK      = 'wc-admin_process_pending_orders_batch';
	private const OTHER_HOOK      = 'test_extension_renewal';
	private const GROUP           = 'scheduled-action-abilities';

	/**
	 * Administrator used as the current user.
	 *
	 * @var int
	 */
	private static $administrator_id;

	/**
	 * Lists the actions.
	 *
	 * @var Ability
	 */
	private $query;

	/**
	 * Runs or retries an action.
	 *
	 * @var Ability
	 */
	private $run;

	/**
	 * Cancels an action.
	 *
	 * @var Ability
	 */
	private $cancel;

	/**
	 * Create the administrator once for the class.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$administrator_id = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Build the abilities without the registry, acting as the administrator. The real jobs are unhooked, so a
	 * test sees only its own callback.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->query  = new Ability( ScheduledActionsQuery::get_name(), ScheduledActionsQuery::get_registration_args() );
		$this->run    = new Ability( ScheduledActionRun::get_name(), ScheduledActionRun::get_registration_args() );
		$this->cancel = new Ability( ScheduledActionCancel::get_name(), ScheduledActionCancel::get_registration_args() );
		foreach ( array( self::RUNNABLE_HOOK, self::CANCELABLE_HOOK, self::BATCH_HOOK ) as $hook ) {
			remove_all_actions( $hook );
		}
		wp_set_current_user( self::$administrator_id );
	}

	/**
	 * @testdox Should list actions with their status and dates, newest first, without their arguments.
	 */
	public function test_query_lists_actions_without_arguments(): void {
		$older = $this->schedule( self::OTHER_HOOK, array( 'email' => 'jane@example.com' ), 1000 );
		$newer = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'sku' ), 2000 );

		$result = $this->query->execute( array( 'group' => self::GROUP ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 2, $result['total'] );
		$this->assertSame( array( $newer, $older ), array_column( $result['actions'], 'id' ) );
		$this->assertStringNotContainsString( 'jane@example.com', (string) wp_json_encode( $result ) );
		$this->assertSame(
			array(
				'id'             => $older,
				'status'         => 'pending',
				'hook'           => self::OTHER_HOOK,
				'group'          => self::GROUP,
				'scheduled_date' => '1970-01-01T00:16:40+00:00',
				'recurring'      => false,
				'can_run'        => false,
				'can_cancel'     => false,
			),
			$result['actions'][1]
		);
		$this->assertTrue( $result['actions'][0]['can_run'] );
	}

	/**
	 * @testdox Should filter by hook, status and the time of the last attempt.
	 */
	public function test_query_filters_failed_actions_by_last_attempt(): void {
		$failed = $this->schedule_failed( self::RUNNABLE_HOOK, array( 'column' => 'sku' ) );
		$this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'mpn' ) );
		$filters = array(
			'hook'   => self::RUNNABLE_HOOK,
			'group'  => self::GROUP,
			'status' => 'failed',
		);

		$recent = $this->query->execute( $filters + array( 'attempted_after' => gmdate( DATE_ATOM, time() - HOUR_IN_SECONDS ) ) );
		$future = $this->query->execute( $filters + array( 'attempted_after' => gmdate( DATE_ATOM, time() + HOUR_IN_SECONDS ) ) );

		$this->assertSame( array( $failed ), array_column( $recent['actions'], 'id' ) );
		$this->assertArrayHasKey( 'last_attempt_date', $recent['actions'][0] );
		$this->assertSame( 0, $future['total'] );
	}

	/**
	 * @testdox Should return only overdue actions with scheduled_before, reading a time without a timezone in the store timezone.
	 */
	public function test_query_filters_by_scheduled_date_in_store_timezone(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$due = $this->schedule( self::OTHER_HOOK, array(), (int) strtotime( '2026-01-10T16:30:00Z' ) );
		$this->schedule( self::OTHER_HOOK, array( 1 ), (int) strtotime( '2026-01-10T17:30:00Z' ) );

		$result = $this->query->execute(
			array(
				'group'            => self::GROUP,
				'scheduled_before' => '2026-01-10T12:00:00',
			)
		);

		$this->assertSame( array( $due ), array_column( $result['actions'], 'id' ) );
	}

	/**
	 * @testdox Should page through the actions in the requested order.
	 */
	public function test_query_pages(): void {
		$this->schedule( self::OTHER_HOOK, array( 1 ), 1000 );
		$this->schedule( self::OTHER_HOOK, array( 2 ), 2000 );
		$last = $this->schedule( self::OTHER_HOOK, array( 3 ), 3000 );

		$result = $this->query->execute(
			array(
				'group'    => self::GROUP,
				'order'    => 'asc',
				'page'     => 2,
				'per_page' => 2,
			)
		);

		$this->assertSame( array( $last ), array_column( $result['actions'], 'id' ) );
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( 2, $result['total_pages'] );
	}

	/**
	 * @testdox Should return every action once across the pages when all have the same scheduled date.
	 */
	public function test_query_pages_actions_with_same_date(): void {
		$ids = array();
		for ( $i = 0; $i < 45; $i++ ) {
			$ids[] = as_enqueue_async_action( self::OTHER_HOOK, array( $i ), self::GROUP );
		}

		$returned = array();
		for ( $page = 1; $page <= 3; $page++ ) {
			$result   = $this->query->execute(
				array(
					'hook' => self::OTHER_HOOK,
					'page' => $page,
				)
			);
			$returned = array_merge( $returned, array_column( $result['actions'], 'id' ) );
		}

		$this->assertSame( array_reverse( $ids ), $returned );
	}

	/**
	 * @testdox Should order the included actions before paging them.
	 */
	public function test_query_orders_included_actions(): void {
		$older = $this->schedule( self::OTHER_HOOK );
		$newer = $this->schedule( self::OTHER_HOOK, array( 1 ) );
		$input = array(
			'include'  => array( $older, $newer ),
			'per_page' => 1,
		);

		$default   = $this->query->execute( $input );
		$ascending = $this->query->execute( $input + array( 'order' => 'asc' ) );

		$this->assertSame( array( $newer ), array_column( $default['actions'], 'id' ) );
		$this->assertSame( array( $older ), array_column( $ascending['actions'], 'id' ) );
		$this->assertSame( 2, $default['total'] );
	}

	/**
	 * @testdox Should return the included actions, skip missing ones and refuse other filters next to include.
	 */
	public function test_query_include(): void {
		$id = $this->schedule( self::OTHER_HOOK );
		$this->schedule( self::OTHER_HOOK, array( 1 ) );

		$result = $this->query->execute( array( 'include' => array( $id, PHP_INT_MAX ) ) );
		$mixed  = $this->query->execute(
			array(
				'include' => array( $id ),
				'status'  => 'failed',
			)
		);
		$empty  = $this->query->execute(
			array(
				'include' => array(),
				'group'   => self::GROUP,
			)
		);

		$this->assertSame( array( $id ), array_column( $result['actions'], 'id' ) );
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( 'woocommerce_ability_filters_with_include', $mixed->get_error_code() );
		$this->assertSame( 2, $empty['total'], 'An empty include should not filter.' );
	}

	/**
	 * @testdox Should list a corrupt action without writing to its log, and keep that logging on afterwards.
	 */
	public function test_query_of_corrupt_action_writes_nothing(): void {
		global $wpdb;
		$id = $this->schedule( self::RUNNABLE_HOOK );
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'args' => 'not json' ), array( 'action_id' => $id ) );
		$logs_before = count( \ActionScheduler::logger()->get_logs( $id ) );

		$result = $this->query->execute( array( 'include' => array( $id ) ) );

		$this->assertCount( $logs_before, \ActionScheduler::logger()->get_logs( $id ) );
		$this->assertArrayNotHasKey( 'hook', $result['actions'][0] );
		$this->assertFalse( $result['actions'][0]['can_run'] );
		$this->assertNotFalse( has_action( 'action_scheduler_failed_fetch_action', array( \ActionScheduler::logger(), 'log_failed_fetch_action' ) ) );
	}

	/**
	 * @testdox Should run a pending action once, with its arguments, after confirmation.
	 */
	public function test_run_executes_pending_action(): void {
		$calls = array();
		add_action(
			self::RUNNABLE_HOOK,
			static function ( $column ) use ( &$calls ): void {
				$calls[] = $column;
			}
		);
		$id = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'sku' ), time() + DAY_IN_SECONDS );

		$unconfirmed = $this->run->execute( array( 'id' => $id ) );
		$this->assertSame( array(), $calls, 'Nothing should run without confirmation.' );
		$result = $this->run->execute( $this->confirmed( $id ) );

		$this->assertSame( 'woocommerce_ability_unconfirmed', $unconfirmed->get_error_code() );
		$this->assertStringContainsString( self::RUNNABLE_HOOK, $unconfirmed->get_error_message() );
		$this->assertStringContainsString( self::GROUP, $unconfirmed->get_error_message() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'ran', $result['result'] );
		$this->assertSame( 'complete', $result['action']['status'] );
		$this->assertSame( array( 'sku' ), $calls );
	}

	/**
	 * @testdox Should report a job that fails, without its error message.
	 */
	public function test_run_reports_failed_job(): void {
		add_action(
			self::RUNNABLE_HOOK,
			static function (): void {
				throw new \Exception( 'Secret detail' );
			}
		);
		$id = $this->schedule( self::RUNNABLE_HOOK );

		$result = $this->run->execute( $this->confirmed( $id ) );

		$this->assertSame( 'woocommerce_scheduled_action_failed', $result->get_error_code() );
		$this->assertStringNotContainsString( 'Secret detail', $result->get_error_message() );
		$this->assertSame( 'failed', \ActionScheduler::store()->get_status( $id ) );
	}

	/**
	 * @testdox Should queue one copy of a failed action, and return that copy when the call repeats.
	 */
	public function test_run_retries_failed_action_once(): void {
		$failed = $this->schedule_failed( self::RUNNABLE_HOOK, array( 'column' => 'sku' ) );

		$first  = $this->run->execute( $this->confirmed( $failed ) );
		$second = $this->run->execute( $this->confirmed( $failed ) );

		$this->assertNotWPError( $first );
		$this->assertSame( 'queued', $first['result'] );
		$this->assertSame( 'pending', $first['action']['status'] );
		$this->assertNotSame( $failed, $first['action']['id'] );
		$copy = \ActionScheduler::store()->fetch_action( $first['action']['id'] );
		$this->assertSame( array( 'column' => 'sku' ), $copy->get_args() );
		$this->assertSame( self::GROUP, $copy->get_group() );
		$this->assertSame( 'already_queued', $second['result'] );
		$this->assertSame( $first['action']['id'], $second['action']['id'] );
	}

	/**
	 * @testdox Should not run a waiting copy of a failed action while another copy is running.
	 */
	public function test_run_retry_finds_running_copy_first(): void {
		$calls   = $this->record_column_runs();
		$args    = array( 'column' => 'sku' );
		$failed  = $this->schedule_failed( self::RUNNABLE_HOOK, $args );
		$waiting = $this->schedule( self::RUNNABLE_HOOK, $args, time() + HOUR_IN_SECONDS );
		$running = $this->schedule( self::RUNNABLE_HOOK, $args, time() + DAY_IN_SECONDS );
		\ActionScheduler::store()->log_execution( $running );

		$result = $this->run->execute( $this->confirmed( $failed ) );

		$this->assertNotWPError( $result );
		$this->assertSame( 'already_queued', $result['result'] );
		$this->assertSame( $running, $result['action']['id'] );
		$this->assertCount( 0, $calls );
		$this->assertSame( 'pending', \ActionScheduler::store()->get_status( $waiting ) );
	}

	/**
	 * @testdox Should run the next scheduled run of a failed recurring import now, and leave one run scheduled.
	 */
	public function test_run_retries_failed_recurring_action_now(): void {
		as_unschedule_all_actions( '', array(), 'wc-admin-data' );
		$calls = 0;
		add_action(
			self::BATCH_HOOK,
			static function () use ( &$calls ): void {
				if ( 1 === ++$calls ) {
					throw new \Exception( 'First run fails' );
				}
			}
		);
		$failed = as_schedule_recurring_action( time() - 10, 12 * HOUR_IN_SECONDS, self::BATCH_HOOK, array(), self::GROUP );
		\ActionScheduler::runner()->process_action( $failed );
		$pending = array(
			'group'  => self::GROUP,
			'status' => 'pending',
		);
		$next    = $this->query->execute( $pending )['actions'][0];

		$unconfirmed = $this->run->execute( array( 'id' => $failed ) );
		$this->assertSame( 1, $calls, 'Nothing should run without confirmation.' );
		$result = $this->run->execute( $this->confirmed( $failed ) );

		$this->assertStringContainsString( $next['scheduled_date'], $unconfirmed->get_error_message() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'ran', $result['result'] );
		$this->assertSame( $next['id'], $result['action']['id'] );
		$this->assertSame( 2, $calls );
		$this->assertSame( 1, $this->query->execute( $pending )['total'] );
	}

	/**
	 * @testdox Should refuse the order import while $_dataName, because the job would skip its work.
	 * @dataProvider provider_active_imports
	 *
	 * @param string $hook Hook of the active import.
	 * @param array  $args Arguments of the active import.
	 */
	public function test_run_refuses_import_that_would_skip( string $hook, array $args ): void {
		as_unschedule_all_actions( '', array(), 'wc-admin-data' );
		add_action( self::BATCH_HOOK, '__return_null' );
		$id     = $this->schedule( self::BATCH_HOOK );
		$active = as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, $args, 'wc-admin-data' );

		$refused = $this->run->execute( $this->confirmed( $id ) );
		\ActionScheduler::store()->mark_complete( $active );
		$result = $this->run->execute( $this->confirmed( $id ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_analytics_import_in_progress', $refused->get_error_code() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'ran', $result['result'] );
	}

	/**
	 * Imports that make the order batch skip itself.
	 *
	 * @return array<string, array{0: string, 1: array}>
	 */
	public function provider_active_imports(): array {
		return array(
			'a single order import waits' => array( 'wc-admin_import_orders', array( 1 ) ),
			'a batch with a cursor waits' => array( self::BATCH_HOOK, array( '2026-01-01 00:00:00', 5 ) ),
		);
	}

	/**
	 * @testdox Should refuse the tax status column while another column is $status, because it marks the lookup table as complete.
	 * @dataProvider provider_open_statuses
	 *
	 * @param string $status Status of the other column's job.
	 */
	public function test_run_refuses_tax_status_column_before_others( string $status ): void {
		$calls = $this->record_column_runs();
		$tax   = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'tax_status' ) );
		$stock = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'stock_status' ) );
		$store = \ActionScheduler::store();
		if ( 'in-progress' === $status ) {
			$store->log_execution( $stock );
		}

		$refused = $this->run->execute( $this->confirmed( $tax ) );
		$this->assertSame( $status, $store->get_status( $stock ) );
		$this->assertCount( 0, $calls );
		$store->mark_complete( $stock );
		$result = $this->run->execute( $this->confirmed( $tax ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'woocommerce_product_lookup_table_update_in_progress', $refused->get_error_code() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'ran', $result['result'] );
	}

	/**
	 * Statuses of a job that still has work to do.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_open_statuses(): array {
		return array(
			'pending' => array( 'pending' ),
			'running' => array( 'in-progress' ),
		);
	}

	/**
	 * @testdox Should not run the later tax status job of a new update when retrying a failed one.
	 */
	public function test_run_refuses_tax_status_retry_before_other_columns(): void {
		$calls  = $this->record_column_runs();
		$failed = $this->schedule_failed( self::RUNNABLE_HOOK, array( 'column' => 'tax_status' ) );
		$this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'tax_status' ) );
		$this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'stock_status' ) );

		$result = $this->run->execute( $this->confirmed( $failed ) );

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_product_lookup_table_update_in_progress', $result->get_error_code() );
		$this->assertCount( 0, $calls );
	}

	/**
	 * @testdox Should run the tax status column next to a second one, a failed column and a rating count job, and other columns in any order.
	 */
	public function test_run_allows_columns_that_are_not_blocked(): void {
		$calls = $this->record_column_runs();
		$tax   = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'tax_status' ) );
		$sku   = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'sku' ) );
		$this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'tax_status' ), time() + DAY_IN_SECONDS );
		$this->schedule_failed( self::RUNNABLE_HOOK, array( 'column' => 'stock_status' ) );
		$this->schedule( 'wc_update_product_lookup_tables_rating_count_batch', array( 0, 50 ) );

		$sku_result = $this->run->execute( $this->confirmed( $sku ) );
		$tax_result = $this->run->execute( $this->confirmed( $tax ) );

		$this->assertNotWPError( $sku_result );
		$this->assertNotWPError( $tax_result );
		$this->assertSame( array( 'sku', 'tax_status' ), $calls->getArrayCopy() );
	}

	/**
	 * @testdox Should not name a scheduled time that has passed in the confirmation.
	 */
	public function test_run_confirmation_of_overdue_action(): void {
		$id = $this->schedule( self::RUNNABLE_HOOK, array( 'column' => 'sku' ), time() - HOUR_IN_SECONDS );

		$message = $this->run->execute( array( 'id' => $id ) )->get_error_message();

		$this->assertStringContainsString( 'instead of waiting for the queue', $message );
		$this->assertStringNotContainsString( 'scheduled time', $message );
	}

	/**
	 * @testdox Should refuse to run or cancel an extension job that no filter adds, even when the call confirms it.
	 */
	public function test_extension_job_is_refused(): void {
		$called = false;
		add_action(
			self::OTHER_HOOK,
			static function () use ( &$called ): void {
				$called = true;
			}
		);
		$id = $this->schedule( self::OTHER_HOOK );

		$run    = $this->run->execute( $this->confirmed( $id ) );
		$cancel = $this->cancel->execute( $this->confirmed( $id ) );

		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $run->get_error_code() );
		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $cancel->get_error_code() );
		$this->assertFalse( $called );
		$this->assertSame( 'pending', \ActionScheduler::store()->get_status( $id ) );
	}

	/**
	 * @testdox Should run an extension job that the run filter adds, and still refuse to cancel it.
	 */
	public function test_run_filter_adds_extension_job(): void {
		$calls = 0;
		add_action(
			self::OTHER_HOOK,
			static function () use ( &$calls ): void {
				++$calls;
			}
		);
		add_filter( 'woocommerce_ability_scheduled_action_run_hooks', static fn( $hooks ) => array_merge( $hooks, array( self::OTHER_HOOK ) ) );
		$id = $this->schedule( self::OTHER_HOOK );

		$listed      = $this->query->execute( array( 'include' => array( $id ) ) )['actions'][0];
		$unconfirmed = $this->run->execute( array( 'id' => $id ) );
		$cancel      = $this->cancel->execute( $this->confirmed( $id ) );
		$this->assertSame( 0, $calls, 'Nothing should run without confirmation.' );
		$result = $this->run->execute( $this->confirmed( $id ) );

		$this->assertTrue( $listed['can_run'] );
		$this->assertFalse( $listed['can_cancel'] );
		$this->assertStringContainsString( 'WooCommerce does not know what it does', $unconfirmed->get_error_message() );
		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $cancel->get_error_code() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'ran', $result['result'] );
		$this->assertSame( 1, $calls );
	}

	/**
	 * @testdox Should cancel a recurring extension job that the cancel filter adds, after saying that its later runs end.
	 */
	public function test_cancel_filter_adds_extension_job(): void {
		add_filter( 'woocommerce_ability_scheduled_action_cancel_hooks', static fn( $hooks ) => array_merge( $hooks, array( self::OTHER_HOOK ) ) );
		$id = as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::OTHER_HOOK, array(), self::GROUP );

		$listed      = $this->query->execute( array( 'include' => array( $id ) ) )['actions'][0];
		$unconfirmed = $this->cancel->execute( array( 'id' => $id ) );
		$run         = $this->run->execute( $this->confirmed( $id ) );
		$result      = $this->cancel->execute( $this->confirmed( $id ) );

		$this->assertTrue( $listed['can_cancel'] );
		$this->assertFalse( $listed['can_run'] );
		$this->assertStringContainsString( 'its later runs end too', $unconfirmed->get_error_message() );
		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $run->get_error_code() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'canceled', $result['action']['status'] );
		$this->assertFalse( as_next_scheduled_action( self::OTHER_HOOK, array(), self::GROUP ) );
	}

	/**
	 * @testdox Should let a filter remove a Core job.
	 */
	public function test_run_filter_removes_core_job(): void {
		add_filter( 'woocommerce_ability_scheduled_action_run_hooks', '__return_empty_array' );
		$id = $this->schedule( self::RUNNABLE_HOOK );

		$result = $this->run->execute( $this->confirmed( $id ) );

		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $result->get_error_code() );
		$this->assertSame( 'pending', \ActionScheduler::store()->get_status( $id ) );
	}

	/**
	 * @testdox Should keep the Core jobs and report the mistake when $filter does not return a list.
	 * @dataProvider provider_hook_filters
	 *
	 * @param string $filter Filter name.
	 * @param string $hook   Core hook the filter should not remove.
	 * @param string $field  Field that says whether the action is accepted.
	 */
	public function test_filter_must_return_a_list( string $filter, string $hook, string $field ): void {
		$this->setExpectedIncorrectUsage( $filter );
		add_filter( $filter, '__return_null' );
		$core  = $this->schedule( $hook );
		$other = $this->schedule( self::OTHER_HOOK );

		$result = $this->query->execute(
			array(
				'include' => array( $core, $other ),
				'order'   => 'asc',
			)
		);

		$this->assertSame( array( true, false ), array_column( $result['actions'], $field ) );
	}

	/**
	 * The filters with a Core hook each one accepts.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provider_hook_filters(): array {
		return array(
			'run'    => array( 'woocommerce_ability_scheduled_action_run_hooks', self::RUNNABLE_HOOK, 'can_run' ),
			'cancel' => array( 'woocommerce_ability_scheduled_action_cancel_hooks', self::CANCELABLE_HOOK, 'can_cancel' ),
		);
	}

	/**
	 * @testdox Should run the order import batch only without a cursor.
	 */
	public function test_order_batch_with_cursor_is_not_runnable(): void {
		$recurring   = $this->schedule( self::BATCH_HOOK );
		$with_cursor = $this->schedule( self::BATCH_HOOK, array( '2026-01-01 00:00:00', 5 ) );

		$result = $this->query->execute(
			array(
				'include' => array( $recurring, $with_cursor ),
				'order'   => 'asc',
			)
		);
		$run    = $this->run->execute( $this->confirmed( $with_cursor ) );

		$this->assertSame( array( true, false ), array_column( $result['actions'], 'can_run' ) );
		$this->assertSame( 'woocommerce_scheduled_action_not_allowed', $run->get_error_code() );
	}

	/**
	 * @testdox Should cancel a pending export after confirmation and leave other exports alone.
	 */
	public function test_cancel_ends_pending_export(): void {
		$id    = $this->schedule( self::CANCELABLE_HOOK, array( 1 ) );
		$other = $this->schedule( self::CANCELABLE_HOOK, array( 2 ) );
		$store = \ActionScheduler::store();

		$unconfirmed = $this->cancel->execute( array( 'id' => $id ) );
		$this->assertSame( 'pending', $store->get_status( $id ), 'Nothing should change without confirmation.' );
		$result = $this->cancel->execute( $this->confirmed( $id ) );

		$this->assertSame( 'woocommerce_ability_unconfirmed', $unconfirmed->get_error_code() );
		$this->assertNotWPError( $result );
		$this->assertSame( 'canceled', $result['action']['status'] );
		$this->assertSame( 'pending', $store->get_status( $other ) );
	}

	/**
	 * @testdox Should refuse an action that already completed and keep its status.
	 */
	public function test_completed_action_is_refused(): void {
		$export = $this->schedule( self::CANCELABLE_HOOK );
		$update = $this->schedule( self::RUNNABLE_HOOK );
		$store  = \ActionScheduler::store();
		$store->mark_complete( $export );
		$store->mark_complete( $update );

		$cancel = $this->cancel->execute( $this->confirmed( $export ) );
		$run    = $this->run->execute( $this->confirmed( $update ) );

		$this->assertSame( 'woocommerce_scheduled_action_invalid_status', $cancel->get_error_code() );
		$this->assertSame( 'woocommerce_scheduled_action_invalid_status', $run->get_error_code() );
		$this->assertSame( 'complete', $store->get_status( $export ) );
	}

	/**
	 * @testdox Should refuse an action that a queue run already claimed.
	 */
	public function test_claimed_action_is_refused(): void {
		$export = $this->schedule( self::CANCELABLE_HOOK, array(), time() - 10 );
		$update = $this->schedule( self::RUNNABLE_HOOK, array(), time() - 10 );
		// The store keeps a hook or group filter for later claims, which would break other tests.
		\ActionScheduler::store()->stake_claim( 100 );

		$cancel = $this->cancel->execute( $this->confirmed( $export ) );
		$run    = $this->run->execute( $this->confirmed( $update ) );

		$this->assertSame( 'woocommerce_scheduled_action_invalid_status', $cancel->get_error_code() );
		$this->assertSame( 'woocommerce_scheduled_action_invalid_status', $run->get_error_code() );
		$this->assertSame( 'pending', \ActionScheduler::store()->get_status( $export ) );
	}

	/**
	 * @testdox Should report an action that does not exist.
	 */
	public function test_missing_action_is_not_found(): void {
		$run    = $this->run->execute( $this->confirmed( PHP_INT_MAX ) );
		$cancel = $this->cancel->execute( $this->confirmed( PHP_INT_MAX ) );

		$this->assertSame( 'woocommerce_scheduled_action_not_found', $run->get_error_code() );
		$this->assertSame( 'woocommerce_scheduled_action_not_found', $cancel->get_error_code() );
	}

	/**
	 * @testdox Should let a shop manager use the abilities and refuse an editor.
	 */
	public function test_permissions(): void {
		$id = $this->schedule( self::CANCELABLE_HOOK );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 'ability_invalid_permissions', $this->query->execute()->get_error_code() );
		$this->assertSame( 'ability_invalid_permissions', $this->run->execute( $this->confirmed( $id ) )->get_error_code() );
		$this->assertSame( 'ability_invalid_permissions', $this->cancel->execute( $this->confirmed( $id ) )->get_error_code() );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertNotWPError( $this->query->execute() );
		$this->assertNotWPError( $this->cancel->execute( $this->confirmed( $id ) ) );
	}

	/**
	 * Record the columns that the lookup table job is called with.
	 *
	 * @return \ArrayObject
	 */
	private function record_column_runs(): \ArrayObject {
		as_unschedule_all_actions( self::RUNNABLE_HOOK );
		$columns = new \ArrayObject();
		add_action(
			self::RUNNABLE_HOOK,
			static function ( $column ) use ( $columns ): void {
				$columns->append( $column );
			}
		);

		return $columns;
	}

	/**
	 * Schedule a single action in the test group.
	 *
	 * @param string   $hook      Hook of the action.
	 * @param array    $args      Arguments of the action.
	 * @param int|null $timestamp When it is due. Defaults to in an hour.
	 * @return int
	 */
	private function schedule( string $hook, array $args = array(), ?int $timestamp = null ): int {
		return as_schedule_single_action( $timestamp ?? time() + HOUR_IN_SECONDS, $hook, $args, self::GROUP );
	}

	/**
	 * Schedule an action and record a failed attempt.
	 *
	 * @param string $hook Hook of the action.
	 * @param array  $args Arguments of the action.
	 * @return int
	 */
	private function schedule_failed( string $hook, array $args ): int {
		$id = $this->schedule( $hook, $args );
		\ActionScheduler::store()->log_execution( $id );
		\ActionScheduler::store()->mark_failure( $id );

		return $id;
	}

	/**
	 * Input of a call the merchant agreed to.
	 *
	 * @param int $id Action ID.
	 * @return array
	 */
	private function confirmed( int $id ): array {
		return array(
			'id'      => $id,
			'confirm' => true,
		);
	}
}
