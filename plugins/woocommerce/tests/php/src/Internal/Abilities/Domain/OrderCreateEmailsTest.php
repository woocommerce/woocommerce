<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Abilities\Domain\OrderCreate;
use Automattic\WooCommerce\Internal\Email\DeferredEmailQueue;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Tests\Internal\Abilities\ExtensibleAbilitiesTestTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the emails of the order-create ability, which must go out only when the order is saved.
 */
class OrderCreateEmailsTest extends WC_Unit_Test_Case {

	use ExtensibleAbilitiesTestTrait;
	use HPOSToggleTrait;

	private const CUSTOMER_EMAIL = 'ana@example.com';

	/**
	 * The order storage that was active before the test.
	 *
	 * @var bool|null
	 */
	private ?bool $original_hpos = null;

	/**
	 * Recipients of the emails sent, one entry per email.
	 *
	 * @var string[]
	 */
	private array $mails = array();

	/**
	 * Create the HPOS tables outside the test transaction, since DDL commits implicitly.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		unset( $factory );
		$previous_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		try {
			self::setup_cot_tables();
			if ( OrderUtil::custom_orders_table_usage_is_enabled() !== $previous_hpos ) {
				OrderHelper::toggle_cot_feature_and_usage( $previous_hpos );
			}
		} finally {
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Log in as an administrator, catch outgoing mail and use the test action queue.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->isolate_extensible_abilities();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short_circuit, $atts ) {
				unset( $short_circuit );
				$this->mails[] = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];
				return true;
			},
			10,
			2
		);
		add_filter( 'woocommerce_queue_class', fn() => \WC_Admin_Test_Action_Queue::class );
		$this->reset_queue_singleton();
	}

	/**
	 * Restore the order storage, the deferred queue of WC_Emails and the action queue, which outlive the test.
	 */
	public function tearDown(): void {
		try {
			wc_get_container()->get( DeferredEmailQueue::class )->dispatch();
			$deferred_queue = new \ReflectionProperty( \WC_Emails::class, 'deferred_queue' );
			$deferred_queue->setAccessible( true );
			$deferred_queue->setValue( null, null );
			$this->reset_queue_singleton();
			if ( null !== $this->original_hpos ) {
				$this->toggle_cot_feature_and_usage( $this->original_hpos );
				$this->original_hpos = null;
			}
		} finally {
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			parent::tearDown();
		}
	}

	/**
	 * Delivery modes and order storages.
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public function delivery_and_storage(): array {
		return array(
			'immediate, HPOS'  => array( false, true ),
			'immediate, posts' => array( false, false ),
			'deferred, HPOS'   => array( true, true ),
			'deferred, posts'  => array( true, false ),
		);
	}

	/**
	 * Delivery modes, order storages and feature states.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: bool}>
	 */
	public function delivery_storage_and_feature(): array {
		$cases = array();
		foreach ( $this->delivery_and_storage() as $name => $case ) {
			$cases[ "$name, feature on" ]  = array( $case[0], $case[1], true );
			$cases[ "$name, feature off" ] = array( $case[0], $case[1], false );
		}
		return $cases;
	}

	/**
	 * @testdox Should send no email and queue no email job when a lock wait timeout, or with the feature on a refusing after-save callback, rolls back a processing order.
	 *
	 * @dataProvider delivery_storage_and_feature
	 * @param bool $deferred Whether transactional emails are deferred.
	 * @param bool $hpos     Whether orders are stored in the custom orders table.
	 * @param bool $enabled  Whether the extensible abilities feature is on.
	 */
	public function test_sends_nothing_when_the_order_rolls_back( bool $deferred, bool $hpos, bool $enabled ): void {
		$this->arrange( $deferred, $hpos, $enabled );
		$before = $this->get_order_ids();
		if ( $enabled ) {
			// With the feature on, the status hooks wait until the change is final, so an after-save callback refuses it.
			$this->enable_extensible_abilities(
				static function (): void {
					ExtensibleAbilities::register_after_save(
						array(
							'resource'  => 'order',
							'namespace' => 'test-ext',
							'callback'  => static fn() => new \WP_Error( 'test_refused', 'Refused.' ),
						)
					);
				}
			);
		} else {
			add_action(
				'woocommerce_order_status_changed',
				static function (): void {
					global $wpdb;
					$wpdb->last_error = 'Lock wait timeout exceeded; try restarting transaction';
				}
			);
		}
		$notified = did_action( 'woocommerce_order_status_pending_to_processing_notification' );
		$changed  = did_action( 'woocommerce_order_status_changed' );

		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $this->get_input() );

		$this->assertWPError( $result );
		$this->assertEqualsCanonicalizing( $before, $this->get_order_ids(), 'The order should be rolled back.' );
		$this->assertSame( array(), $this->mails, 'No email should be sent.' );
		$this->assertSame( array(), $this->get_queued_emails(), 'No email job should be queued.' );
		$this->assertSame( $notified, did_action( 'woocommerce_order_status_pending_to_processing_notification' ) );
		if ( $enabled ) {
			$this->assertSame( $changed, did_action( 'woocommerce_order_status_changed' ), 'A refused change should fire no status hook.' );
		}
	}

	/**
	 * @testdox Should deliver the customer email exactly once when the processing order is saved.
	 *
	 * @dataProvider delivery_storage_and_feature
	 * @param bool $deferred Whether transactional emails are deferred.
	 * @param bool $hpos     Whether orders are stored in the custom orders table.
	 * @param bool $enabled  Whether the extensible abilities feature is on.
	 */
	public function test_delivers_the_email_once_when_the_order_is_saved( bool $deferred, bool $hpos, bool $enabled ): void {
		$this->arrange( $deferred, $hpos, $enabled );

		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $this->get_input() );

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		if ( $deferred ) {
			$this->assertSame( array(), $this->mails, 'A deferred email should not be sent in the request.' );
			$this->assertSame( array( 'woocommerce_order_status_pending_to_processing' ), $this->get_queued_emails() );
		} else {
			$this->assertSame( 1, count( array_keys( $this->mails, self::CUSTOMER_EMAIL, true ) ), 'The customer should get one email.' );
			$this->assertSame( array(), $this->get_queued_emails() );
		}
	}

	/**
	 * @testdox Should deliver the customer email once when an after-complete callback throws after the order is saved.
	 *
	 * @dataProvider delivery_and_storage
	 * @param bool $deferred Whether transactional emails are deferred.
	 * @param bool $hpos     Whether orders are stored in the custom orders table.
	 */
	public function test_delivers_the_email_when_an_after_complete_callback_throws( bool $deferred, bool $hpos ): void {
		$this->arrange( $deferred, $hpos, true );
		$this->enable_extensible_abilities(
			static function (): void {
				ExtensibleAbilities::register_after_complete(
					array(
						'resource'  => 'order',
						'namespace' => 'test-ext',
						'callback'  => static function () {
							throw new \RuntimeException( 'Callback failed.' );
						},
					)
				);
			}
		);

		$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $this->get_input() );

		$this->assertWPError( $result );
		$this->assertTrue( $result->get_error_data()['saved'] ?? false, 'The order should be saved.' );
		if ( $deferred ) {
			$this->assertSame( array( 'woocommerce_order_status_pending_to_processing' ), $this->get_queued_emails() );
		} else {
			$this->assertSame( 1, count( array_keys( $this->mails, self::CUSTOMER_EMAIL, true ) ), 'The customer should get one email.' );
		}
	}

	/**
	 * @testdox Should send the customer email when the response fails after the order is saved.
	 */
	public function test_sends_the_email_when_the_response_fails_after_the_save(): void {
		$this->arrange( false, OrderUtil::custom_orders_table_usage_is_enabled(), false );
		add_filter(
			'woocommerce_get_order_address',
			static function ( $address ) {
				$status_changed = did_action( 'woocommerce_order_status_pending_to_processing' );
				if ( $status_changed && ! doing_action( 'woocommerce_order_status_pending_to_processing_notification' ) ) {
					throw new \RuntimeException( 'Forced failure while formatting the response' );
				}
				return $address;
			}
		);
		$before = $this->get_order_ids();

		try {
			$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $this->get_input() );
		} catch ( \RuntimeException $e ) {
			$result = new \WP_Error( 'thrown', $e->getMessage() );
		}

		$this->assertWPError( $result, 'The response should fail.' );
		$this->assertCount( count( $before ) + 1, $this->get_order_ids(), 'The order should stay saved.' );
		$this->assertSame( 1, count( array_keys( $this->mails, self::CUSTOMER_EMAIL, true ) ), 'The customer should get the email of the saved order.' );
	}

	/**
	 * @testdox Should send the email of an order that stays saved when transactions are off and the call then fails.
	 */
	public function test_sends_at_once_when_transactions_are_off(): void {
		Constants::set_constant( 'WC_USE_TRANSACTIONS', false );
		$this->arrange( false, OrderUtil::custom_orders_table_usage_is_enabled(), false );
		add_action(
			'woocommerce_order_status_changed',
			static function (): void {
				throw new \Error( 'Forced failure after the status hooks' );
			}
		);
		$before = $this->get_order_ids();

		try {
			$result = wp_get_ability( OrderCreate::ABILITY_NAME )->execute( $this->get_input() );
		} catch ( \Error $e ) {
			$result = new \WP_Error( 'thrown', $e->getMessage() );
		}

		$this->assertWPError( $result, 'The call should fail.' );

		$this->assertCount( count( $before ) + 1, $this->get_order_ids(), 'Without a transaction the order stays saved.' );
		$this->assertSame( 1, count( array_keys( $this->mails, self::CUSTOMER_EMAIL, true ) ), 'The customer should get the email of the saved order.' );
	}

	/**
	 * Set the delivery mode, order storage and feature state, and turn the transactional emails on.
	 *
	 * @param bool $deferred Whether transactional emails are deferred.
	 * @param bool $hpos     Whether orders are stored in the custom orders table.
	 * @param bool $enabled  Whether the extensible abilities feature is on.
	 */
	private function arrange( bool $deferred, bool $hpos, bool $enabled ): void {
		$this->original_hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->toggle_cot_feature_and_usage( $hpos );

		if ( $enabled ) {
			$this->enable_extensible_abilities();
		} else {
			update_option( 'woocommerce_feature_' . ExtensibleAbilitiesRuntime::FEATURE_ID . '_enabled', 'no' );
		}

		add_filter( 'woocommerce_defer_transactional_emails', $deferred ? '__return_true' : '__return_false' );
		$this->enable_transactional_emails();
	}

	/**
	 * Input of a paid order for a customer with a billing email.
	 *
	 * @return array
	 */
	private function get_input(): array {
		return array(
			'status'     => OrderStatus::PROCESSING,
			'billing'    => array( 'email' => self::CUSTOMER_EMAIL ),
			'line_items' => array( array( 'product_id' => WC_Helper_Product::create_simple_product()->get_id() ) ),
		);
	}

	/**
	 * Hooks of the emails that the deferred queue holds or scheduled.
	 *
	 * @return string[]
	 */
	private function get_queued_emails(): array {
		wc_get_container()->get( DeferredEmailQueue::class )->dispatch();
		$queue = \WC_Queue::instance();
		$this->assertInstanceOf( \WC_Admin_Test_Action_Queue::class, $queue );

		$hooks = array();
		foreach ( $queue->actions as $action ) {
			if ( 'woocommerce_send_queued_transactional_email' === $action['hook'] ) {
				$hooks[] = $action['args'][0];
			}
		}
		return $hooks;
	}

	/**
	 * IDs of every order, of any status.
	 *
	 * @return int[]
	 */
	private function get_order_ids(): array {
		return wc_get_orders(
			array(
				'limit'  => -1,
				'return' => 'ids',
				'status' => array_keys( wc_get_order_statuses() ),
			)
		);
	}

	/**
	 * Make the next use of WC()->queue() build the queue the woocommerce_queue_class filter names.
	 */
	private function reset_queue_singleton(): void {
		$instance = new \ReflectionProperty( \WC_Queue::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
	}
}
