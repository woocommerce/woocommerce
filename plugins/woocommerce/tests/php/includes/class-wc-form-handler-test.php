<?php
/**
 * Tests for WC_Form_Handler.
 *
 * @package WooCommerce\Tests\FormHandler
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;

/**
 * WC_Form_Handler tests.
 */
class WC_Form_Handler_Test extends WC_Unit_Test_Case {

	/**
	 * Original GET data.
	 *
	 * @var array<string,mixed>
	 */
	private array $original_get = array();

	/**
	 * Original POST data.
	 *
	 * @var array<string,mixed>
	 */
	private array $original_post = array();

	/**
	 * Original REQUEST data.
	 *
	 * @var array<string,mixed>
	 */
	private array $original_request = array();

	/**
	 * Original SERVER data.
	 *
	 * @var array<string,mixed>
	 */
	private array $original_server = array();

	/**
	 * Original WooCommerce session.
	 *
	 * @var WC_Session|null
	 */
	private $original_session;

	/**
	 * IDs of additional checkout fields registered by the current test.
	 *
	 * @var string[]
	 */
	private array $registered_checkout_fields = array();

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_get     = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->original_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->original_server  = $_SERVER;
		$this->original_session = WC()->session;

		if ( ! WC()->session ) {
			WC()->initialize_session();
		}

		add_filter( 'wp_redirect', array( $this, 'intercept_redirect' ) );
		wc_clear_notices();
	}

	/**
	 * Clean up test fixtures.
	 */
	public function tearDown(): void {
		$this->reset_cancel_order_handled_flag();
		$this->release_order_locks();

		$_GET     = $this->original_get;
		$_POST    = $this->original_post;
		$_REQUEST = $this->original_request;
		$_SERVER  = $this->original_server;

		wp_set_current_user( 0 );
		WC()->session = $this->original_session;

		foreach ( $this->registered_checkout_fields as $field_id ) {
			__internal_woocommerce_blocks_deregister_checkout_field( $field_id );
		}

		parent::tearDown();
	}

	/**
	 * Intercepts redirects so the tested handler's trailing exit does not run.
	 *
	 * @param string $location Redirect target.
	 * @return never
	 * @throws RuntimeException Always.
	 */
	public function intercept_redirect( string $location ): void {
		throw new RuntimeException( esc_url_raw( $location ) );
	}

	/**
	 * @testdox My Account registration honors its own merchant setting even when checkout registration is enabled.
	 *
	 * @testWith ["no", false]
	 *           ["yes", true]
	 *
	 * @param string $registration_enabled Whether My Account registration is enabled.
	 * @param bool   $expected_customer Whether a customer should be created.
	 */
	public function test_process_registration_respects_myaccount_setting( string $registration_enabled, bool $expected_customer ): void {
		wp_set_current_user( 0 );
		update_option( 'woocommerce_enable_myaccount_registration', $registration_enabled );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );
		add_filter( 'woocommerce_registration_auth_new_customer', '__return_false' );
		add_filter( 'pre_wp_mail', '__return_true' );

		$_POST             = array(
			'register'                   => 'Register',
			'email'                      => 'registration-policy@example.com',
			'woocommerce-register-nonce' => wp_create_nonce( 'woocommerce-register' ),
		);
		$created_customers = did_action( 'woocommerce_created_customer' );

		WC_Form_Handler::process_registration();

		$this->assertSame( $expected_customer, get_user_by( 'email', 'registration-policy@example.com' ) instanceof WP_User, 'The stored customer must reflect the My Account registration setting.' );
		$this->assertSame( $created_customers + ( $expected_customer ? 1 : 0 ), did_action( 'woocommerce_created_customer' ), 'Disabled registration must not notify customer-creation consumers.' );
		$this->assertSame( $expected_customer ? 0 : 1, wc_notice_count( 'error' ), 'Only disabled registration should produce an error.' );
		if ( ! $expected_customer ) {
			$this->assertTrue( wc_has_notice( 'Registration is disabled.', 'error' ), 'The registration policy error should be shown.' );
		}
	}

	/**
	 * Order statuses when the pay form is posted, and whether pay_action() should take each one on.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_pay_action_order_statuses(): array {
		return array(
			'pending order is processed'      => array( OrderStatus::PENDING, true ),
			'checkout-draft order is refused' => array( OrderStatus::CHECKOUT_DRAFT, false ),
		);
	}

	/**
	 * @testdox pay_action() takes on a pending order but not a checkout-draft, which has not passed checkout validation.
	 *
	 * @dataProvider provider_pay_action_order_statuses
	 * @covers WC_Form_Handler::pay_action()
	 *
	 * @param string $status           Order status when the form is posted.
	 * @param bool   $expect_processed Whether pay_action() should start processing the order.
	 */
	public function test_pay_action_processes_payable_orders_but_not_checkout_drafts( string $status, bool $expect_processed ): void {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $customer_id );
		$order = WC_Helper_Order::create_order( $customer_id );
		$order->set_status( $status );
		$order->save();

		$this->assertTrue( $order->needs_payment(), 'Baseline: needs_payment() is true for both, so only the draft check can tell them apart.' );

		$processed = false;
		add_action(
			'woocommerce_before_pay_action',
			function () use ( &$processed ) {
				$processed = true;
			}
		);

		// No payment method is posted, so a processed order stops at "Invalid payment method" instead of redirecting.
		$this->post_pay_form( $order );

		$this->assertSame( $expect_processed, $processed, 'pay_action() must take on a pending order and leave a draft alone.' );
	}

	/**
	 * Posts the pay form for an order and runs pay_action(), leaving the request globals, the shared
	 * customer and the output buffer as they were.
	 *
	 * @param WC_Order             $order      Order whose pay form is posted.
	 * @param array<string,string> $extra_post Extra fields to post, such as the chosen payment_method.
	 */
	private function post_pay_form( WC_Order $order, array $extra_post = array() ): void {
		global $wp;

		$_GET['key']                       = $order->get_order_key();
		$_POST['woocommerce_pay']          = '1';
		$_REQUEST['woocommerce-pay-nonce'] = wp_create_nonce( 'woocommerce-pay' );
		$wp->query_vars['order-pay']       = $order->get_id();

		foreach ( $extra_post as $field => $value ) {
			$_POST[ $field ] = $value;
		}

		$customer_billing = array(
			'billing_country'  => WC()->customer->get_billing_country(),
			'billing_state'    => WC()->customer->get_billing_state(),
			'billing_postcode' => WC()->customer->get_billing_postcode(),
			'billing_city'     => WC()->customer->get_billing_city(),
		);
		$ob_level         = ob_get_level();

		try {
			WC_Form_Handler::pay_action();
		} finally {
			// pay_action() copies the order's billing location (country, state, postcode, city) onto the shared customer and leaves its output buffer open.
			WC()->customer->set_props( $customer_billing );
			WC()->customer->save();
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			unset( $wp->query_vars['order-pay'], $_GET['key'], $_POST['woocommerce_pay'], $_REQUEST['woocommerce-pay-nonce'] );
			foreach ( array_keys( $extra_post ) as $field ) {
				unset( $_POST[ $field ] );
			}
		}
	}

	/**
	 * @testdox pay_action() does not hand an order to the gateway when the payment method could not be saved.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_does_not_start_payment_when_the_save_failed(): void {
		$order   = $this->create_payable_order();
		$gateway = $this->register_stub_gateway();

		$fail_save = function () {
			throw new Exception( 'Simulated save failure' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail_save );

		try {
			$this->post_pay_form( $order, array( 'payment_method' => $gateway->id ) );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $fail_save );
		}

		$this->assertFalse( $gateway->was_called, 'Payment must not be started when the order could not be saved.' );
		$this->assertTrue( wc_has_notice( 'Your order could not be saved. Please try again.', 'error' ), 'The shopper should be told the order could not be saved.' );

		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( WC_Gateway_BACS::ID, $stored->get_payment_method(), 'The stored payment method should be left as it was.' );
		$this->assertTrue( $stored->has_status( OrderStatus::PENDING ), 'The order should still be pending payment.' );
		$this->assertNull( $stored->get_date_paid(), 'The order should not be marked paid.' );
	}

	/**
	 * @testdox pay_action() still hands the order to the gateway when the payment method saved.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_starts_payment_when_the_save_succeeded(): void {
		$order   = $this->create_payable_order();
		$gateway = $this->register_stub_gateway();

		$this->post_pay_form( $order, array( 'payment_method' => $gateway->id ) );

		$this->assertTrue( $gateway->was_called, 'Payment must still be started when the order saved.' );
		$this->assertFalse( wc_has_notice( 'Your order could not be saved. Please try again.', 'error' ), 'No save error should be shown when the order saved.' );
		$this->assertSame( $gateway->id, wc_get_order( $order->get_id() )->get_payment_method(), 'The chosen payment method should be stored.' );
	}

	/**
	 * Creates a pending order, owned by the current user, that the pay form can be posted for.
	 *
	 * @return WC_Order
	 */
	private function create_payable_order(): WC_Order {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $customer_id );

		$order = WC_Helper_Order::create_order( $customer_id );
		$order->set_payment_method( WC_Gateway_BACS::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		return $order;
	}

	/**
	 * Makes a gateway available to the pay form that records whether payment was started.
	 *
	 * @return WC_Payment_Gateway Gateway with a public $was_called flag.
	 */
	private function register_stub_gateway(): WC_Payment_Gateway {
		$gateway = new class() extends WC_Payment_Gateway {
			/**
			 * Whether process_payment() was reached.
			 *
			 * @var bool
			 */
			public bool $was_called = false;

			/**
			 * Constructor.
			 */
			public function __construct() {
				$this->id          = 'save_guard_stub';
				$this->title       = 'Save guard stub';
				$this->description = '';
				$this->enabled     = 'yes';
			}

			/**
			 * Records that payment was started, and refuses so pay_action() does not redirect.
			 *
			 * @param int $order_id Order ID.
			 * @return array<string,string>
			 */
			public function process_payment( $order_id ) {
				$this->was_called = true;

				return array( 'result' => 'failure' );
			}
		};

		add_filter(
			'woocommerce_available_payment_gateways',
			function ( $gateways ) use ( $gateway ) {
				$gateways[ $gateway->id ] = $gateway;

				return $gateways;
			}
		);

		return $gateway;
	}

	/**
	 * @testdox pay_action() sends the shopper to the order received page when another request paid the order while this one waited.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_redirects_to_order_received_when_order_was_paid_while_waiting(): void {
		$order = $this->create_customer_order_for_pay_action();
		wc_get_order( $order->get_id() );
		WC_Helper_Order::set_status_behind_cache( $order->get_id(), OrderStatus::PROCESSING );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertSame( $order->get_checkout_order_received_url(), $result['redirect'], 'The second submission should land on the first payment\'s order received page.' );
		$this->assertFalse( $result['processed'], 'The order must not reach the payment step again.' );
	}

	/**
	 * Statuses another request may leave on the order while pay_action() waits, and whether the waiting request should go on to pay.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_statuses_left_while_waiting(): array {
		return array(
			'first payment failed, so this one pays' => array( OrderStatus::FAILED, true ),
			'order cancelled, so nothing is paid'    => array( OrderStatus::CANCELLED, false ),
		);
	}

	/**
	 * @testdox pay_action() pays a failed order but not a cancelled one when the status changed while it waited.
	 *
	 * @dataProvider provider_statuses_left_while_waiting
	 * @covers WC_Form_Handler::pay_action()
	 *
	 * @param string $status       Status another request saved while this one waited.
	 * @param bool   $expect_paid  Whether pay_action() should reach the payment step.
	 */
	public function test_pay_action_acts_on_status_saved_while_waiting( string $status, bool $expect_paid ): void {
		$order = $this->create_customer_order_for_pay_action();
		wc_get_order( $order->get_id() );
		WC_Helper_Order::set_status_behind_cache( $order->get_id(), $status );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertNull( $result['redirect'], 'Only an order that moved past payment goes to the order received page.' );
		$this->assertSame( $expect_paid, $result['processed'] );
		if ( $expect_paid ) {
			$this->assertSame( $status, $result['paid_status'], 'The payment step should get the order as read after the wait, not the stale copy.' );
		}
	}

	/**
	 * @testdox pay_action() takes no payment when the order was deleted while it waited.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_stops_when_order_was_deleted_while_waiting(): void {
		global $wpdb;

		$order = $this->create_customer_order_for_pay_action();
		wc_get_order( $order->get_id() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders(), array( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'id' : 'ID' => $order->get_id() ) );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertNull( $result['redirect'] );
		$this->assertFalse( $result['processed'], 'A deleted order must not reach the payment step.' );
	}

	/**
	 * @testdox pay_action() takes no payment when the order was given to another customer while it waited.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_stops_when_order_changed_owner_while_waiting(): void {
		$order = $this->create_customer_order_for_pay_action();
		wc_get_order( $order->get_id() );
		WC_Helper_Order::set_customer_behind_cache( $order->get_id(), self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertNull( $result['redirect'] );
		$this->assertFalse( $result['processed'], 'A shopper who no longer owns the order must not pay it.' );
	}

	/**
	 * @testdox pay_action() takes no order lock when the order belongs to another customer.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_takes_no_lock_for_another_customers_order(): void {
		$order = $this->create_customer_order_for_pay_action();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertFalse( $result['processed'] );
		$this->assertFalse( get_option( OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id() ), 'Another customer must not lock the order.' );
	}

	/**
	 * @testdox pay_action() pays an order that an extension makes payable through woocommerce_order_needs_payment.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_pays_order_made_payable_by_needs_payment_filter(): void {
		$order = $this->create_customer_order_for_pay_action();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		$order_id = $order->get_id();
		add_filter(
			'woocommerce_order_needs_payment',
			function ( $needs_payment, $filtered_order ) use ( $order_id ) {
				return $filtered_order->get_id() === $order_id ? true : $needs_payment;
			},
			10,
			2
		);

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertNull( $result['redirect'], 'An order the filter makes payable has not moved past payment.' );
		$this->assertTrue( $result['processed'], 'The order should reach the payment step.' );
	}

	/**
	 * @testdox pay_action() shows the lock notice and takes no payment while another request holds the order.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_refuses_order_locked_by_another_request(): void {
		global $wpdb;

		$order = $this->create_customer_order_for_pay_action();
		// Take the lock, then hand it to another request: pay-for-order is refused at once, without the ten-second wait for a lock it never held.
		$this->assertTrue( OrderController::lock_order( $order->get_id(), 0 ), 'The test request should hold the lock first.' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => number_format( microtime( true ) + 120, 6, '.', '' ) ),
			array( 'option_name' => OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id() )
		);

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertNull( $result['redirect'], 'A locked order should keep the shopper on the order-pay page.' );
		$this->assertFalse( $result['processed'], 'A locked order must not reach the payment step.' );
		$this->assertSame( array( OrderController::get_order_lock_error_message() ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ), 'The shopper should be told another request is processing the order.' );
	}

	/**
	 * @testdox pay_action() holds the order lock for the payment lifetime, so a slow gateway call does not outlast it.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_locks_order_for_the_payment_lifetime(): void {
		global $wpdb;

		$order  = $this->create_customer_order_for_pay_action();
		$before = microtime( true );

		$result = $this->run_pay_action( $order, $order->get_order_key() );

		$this->assertTrue( $result['processed'], 'The order should reach the payment step.' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$expiry = (float) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id() ) );
		$this->assertEqualsWithDelta( $before + OrderController::ORDER_LOCK_PAYMENT_TTL, $expiry, 5, 'The lock should last the payment lifetime, not the standard one.' );
	}

	/**
	 * @testdox pay_action() takes no order lock when the order key is wrong.
	 *
	 * @covers WC_Form_Handler::pay_action()
	 */
	public function test_pay_action_takes_no_lock_for_wrong_order_key(): void {
		$order = $this->create_customer_order_for_pay_action();

		$result = $this->run_pay_action( $order, 'wc_order_wrong' );

		$this->assertFalse( $result['processed'], 'A wrong key must not reach the payment step.' );
		$this->assertFalse( get_option( OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id() ), 'A wrong key must not lock the order.' );
	}

	/**
	 * @testdox cancel_order() redirects to a clean endpoint when no custom redirect is provided.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_redirects_to_clean_endpoint_without_custom_redirect(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		$this->prepare_cancel_order_request( $order );
		$this->dispatch_cancel_order_expecting_redirect( wp_make_link_relative( $order->get_cancel_endpoint() ) );

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The order should be cancelled before the clean redirect.' );
	}

	/**
	 * @testdox cancel_order() preserves a filtered cancel URL base when it removes request arguments.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_preserves_filtered_cancel_url_base(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order             = WC_Helper_Order::create_order( $user_id );
		$filtered_endpoint = home_url( '/filtered-cancel-page/' );
		$filter            = static function ( string $url ) use ( $filtered_endpoint ): string {
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			return $filtered_endpoint . '?' . $query;
		};

		add_filter( 'woocommerce_get_cancel_order_url_raw', $filter );
		$this->prepare_cancel_order_request( $order );
		remove_filter( 'woocommerce_get_cancel_order_url_raw', $filter );

		$this->dispatch_cancel_order_expecting_redirect( wp_make_link_relative( $filtered_endpoint ) );

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The order should be cancelled before the filtered redirect.' );
	}

	/**
	 * @testdox cancel_order() preserves a custom redirect.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_preserves_custom_redirect(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order       = WC_Helper_Order::create_order( $user_id );
		$redirect_to = wc_get_page_permalink( 'myaccount' );

		$this->prepare_cancel_order_request( $order, $redirect_to );
		$this->dispatch_cancel_order_expecting_redirect( $redirect_to );

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The order should be cancelled before the custom redirect.' );
	}

	/**
	 * @testdox cancel_order() returns to direct callers outside wp_loaded and does not arm the deferred redirect.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 * @covers WC_Form_Handler::redirect_after_cancel_order()
	 */
	public function test_cancel_order_returns_to_direct_callers_without_custom_redirect(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		$this->prepare_cancel_order_request( $order );
		WC_Form_Handler::cancel_order();

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The direct call should cancel the order and return control to the caller.' );

		WC_Form_Handler::redirect_after_cancel_order();

		$this->assertSame( 1, wc_notice_count( 'notice' ), 'The cancellation notice should remain after an unarmed redirect callback.' );
	}

	/**
	 * @testdox cancel_order() returns to direct callers inside a wp_loaded callback, and the redirect completes afterwards.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 * @covers WC_Form_Handler::redirect_after_cancel_order()
	 */
	public function test_cancel_order_returns_to_direct_callers_inside_wp_loaded(): void {
		global $wp_current_filter;

		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		$this->prepare_cancel_order_request( $order );

		$current_filter_backup = $wp_current_filter;
		$wp_current_filter[]   = 'wp_loaded'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate an extension calling the handler from its own wp_loaded callback.

		try {
			WC_Form_Handler::cancel_order();
			$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The nested direct call should cancel the order and return control to the caller.' );

			$this->dispatch_redirect_after_cancel_order_expecting_redirect( wp_make_link_relative( $order->get_cancel_endpoint() ) );
		} finally {
			$wp_current_filter = $current_filter_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action stack after the simulated dispatch.
		}
	}

	/**
	 * @testdox cancel_order() does not handle the same request twice when an earlier wp_loaded callback already called it.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 * @covers WC_Form_Handler::redirect_after_cancel_order()
	 */
	public function test_cancel_order_ignores_repeated_call_for_the_same_request(): void {
		global $wp_current_filter;

		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		$this->prepare_cancel_order_request( $order );

		$current_filter_backup = $wp_current_filter;
		$wp_current_filter[]   = 'wp_loaded'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate an extension calling the handler before the registered priority 20 dispatch.

		try {
			WC_Form_Handler::cancel_order();
			$this->dispatch_cancel_order_expecting_redirect( wp_make_link_relative( $order->get_cancel_endpoint() ) );
		} finally {
			$wp_current_filter = $current_filter_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action stack after the simulated dispatch.
		}

		$this->assertSame( 1, wc_notice_count( 'notice' ), 'The cancellation notice should be added once.' );
		$this->assertSame( 0, wc_notice_count( 'error' ), 'The repeated dispatch must not add a "can no longer be cancelled" error.' );
	}

	/**
	 * @testdox cancel_order() handles each order once per request, in any call order.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_handles_each_order_once_per_request(): void {
		global $wp_current_filter;

		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$first_order  = WC_Helper_Order::create_order( $user_id );
		$second_order = WC_Helper_Order::create_order( $user_id );

		$current_filter_backup = $wp_current_filter;
		$wp_current_filter[]   = 'wp_loaded'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate the handler running inside wp_loaded.

		try {
			$this->prepare_cancel_order_request( $first_order );
			WC_Form_Handler::cancel_order();
			WC_Form_Handler::cancel_order();

			$this->prepare_cancel_order_request( $second_order );
			WC_Form_Handler::cancel_order();

			$this->prepare_cancel_order_request( $first_order );
			WC_Form_Handler::cancel_order();
		} finally {
			$wp_current_filter = $current_filter_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action stack after the simulated dispatch.
		}

		$this->assertTrue( wc_get_order( $first_order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The first order should be cancelled.' );
		$this->assertTrue( wc_get_order( $second_order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The second order should be cancelled even though the previous request was deduplicated.' );
		$this->assertSame( 2, wc_notice_count( 'notice' ), 'Each order should add exactly one cancellation notice.' );
		$this->assertSame( 0, wc_notice_count( 'error' ), 'Neither the immediate repeat nor the later repeat for the first order should add an error notice.' );
	}

	/**
	 * @testdox redirect_after_cancel_order() still redirects when an extension re-adds cancel_order() at priority 20 during a real wp_loaded dispatch.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 * @covers WC_Form_Handler::redirect_after_cancel_order()
	 */
	public function test_redirect_after_cancel_order_runs_after_a_re_added_handler(): void {
		global $wp_current_filter;

		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		remove_action( 'wp_loaded', 'WC_Form_Handler::cancel_order', 20 );
		add_action( 'wp_loaded', 'WC_Form_Handler::cancel_order', 20 );

		$this->prepare_cancel_order_request( $order );

		$current_filter_backup = $wp_current_filter;

		try {
			do_action( 'wp_loaded' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( wp_make_link_relative( $order->get_cancel_endpoint() ), $e->getMessage(), 'The deferred redirect should still run after the re-added handler.' );
			$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ), 'The re-added handler should cancel the order before the redirect.' );
			return;
		} finally {
			$wp_current_filter = $current_filter_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The intercepted redirect unwinds do_action() before it pops the action stack.
		}

		$this->fail( 'Expected the wp_loaded dispatch to redirect after handling the cancellation request.' );
	}

	/**
	 * @testdox redirect_after_cancel_order() does nothing when cancel_order() did not handle the request.
	 *
	 * @covers WC_Form_Handler::redirect_after_cancel_order()
	 */
	public function test_redirect_after_cancel_order_does_nothing_when_handler_did_not_run(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		// An extension can remove cancel_order() from wp_loaded, so only the redirect callback runs.
		$this->prepare_cancel_order_request( $order );
		WC_Form_Handler::redirect_after_cancel_order();

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ), 'The order should stay untouched when only the redirect callback runs.' );
	}

	/**
	 * @testdox cancel_order() redirects to the cart when the request URI is unavailable.
	 * @dataProvider unavailable_request_uri_provider
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 *
	 * @param string|null $request_uri Request URI to use, or null to remove it.
	 */
	public function test_cancel_order_redirects_to_cart_when_request_uri_is_unavailable( ?string $request_uri ): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order = WC_Helper_Order::create_order( $user_id );

		$this->prepare_cancel_order_request( $order );
		if ( null === $request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $request_uri;
		}

		$this->dispatch_cancel_order_expecting_redirect( wc_get_cart_url() );
	}

	/**
	 * Provides unavailable request URI values.
	 *
	 * @return array<string,array{string|null}>
	 */
	public function unavailable_request_uri_provider(): array {
		return array(
			'missing request URI' => array( null ),
			'empty request URI'   => array( '' ),
		);
	}

	/**
	 * @testdox cancel_order() persists the cancellation notice for a fresh guest session.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_persists_notice_for_fresh_guest_session(): void {
		wp_set_current_user( 0 );
		WC()->session = new WC_Session_Handler();
		WC()->session->init_session_cookie();

		$this->assertFalse( WC()->session->has_session(), 'The guest should start without a cookie-backed session.' );

		$order = WC_Helper_Order::create_order( 0 );
		$this->prepare_cancel_order_request( $order );
		$this->dispatch_cancel_order_expecting_redirect( wp_make_link_relative( $order->get_cancel_endpoint() ) );

		$this->assertTrue( WC()->session->has_session(), 'Cancelling the guest order should establish a session.' );

		WC()->session->save_data();
		$saved_session_data = WC()->session->get_session( WC()->session->get_customer_id(), array() );
		WC()->session->destroy_session();
		$saved_notices = maybe_unserialize( $saved_session_data['wc_notices'] ?? array() );

		$this->assertNotEmpty( $saved_notices['notice'] ?? array(), 'The cancellation notice should be saved for the redirect.' );
	}

	/**
	 * @testdox cancel_order() redirects safely when the order ID belongs to a refund.
	 *
	 * @covers WC_Form_Handler::cancel_order()
	 */
	public function test_cancel_order_redirects_safely_for_refund_id(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );
		$order  = WC_Helper_Order::create_order( $user_id );
		$refund = wc_create_refund(
			array(
				'amount'   => 1,
				'order_id' => $order->get_id(),
				'reason'   => 'Test refund',
			)
		);

		$this->assertInstanceOf( WC_Order_Refund::class, $refund, 'The test requires a refund order.' );
		$this->prepare_cancel_order_request( $order );
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

		$_GET['order_id']       = (string) $refund->get_id();
		$_SERVER['REQUEST_URI'] = add_query_arg( 'order_id', $refund->get_id(), $request_uri );

		$this->dispatch_cancel_order_expecting_redirect( wp_make_link_relative( $order->get_cancel_endpoint() ) );
	}

	/**
	 * @testdox save_address() persists a valid $address_type address through the selected endpoint.
	 *
	 * @dataProvider provide_address_types
	 * @covers WC_Form_Handler::save_address()
	 *
	 * @param string               $address_type Address type.
	 * @param array<string,string> $fields       Unprefixed address fields.
	 */
	public function test_save_address_persists_valid_address( string $address_type, array $fields ): void {
		global $wp;

		$user_id = self::factory()->user->create(
			array(
				'user_login' => $address_type . '-address-customer',
				'user_email' => $address_type . '-address-customer@example.test',
				'role'       => 'customer',
			)
		);

		wp_set_current_user( $user_id );
		$wp->query_vars['edit-address'] = $address_type;
		$this->prepare_address_request( $address_type, $fields );

		$this->dispatch_address_save_expecting_redirect();

		$customer        = new WC_Customer( $user_id );
		$error_notices   = wc_get_notices( 'error' );
		$success_notices = wc_get_notices( 'success' );

		$this->assertEmpty( $error_notices, 'A valid address should not add error notices.' );
		$this->assertCount( 1, $success_notices, 'A valid address should add one success notice.' );
		$this->assertSame( 'Address changed successfully.', $success_notices[0]['notice'] );

		foreach ( $fields as $field => $expected ) {
			$getter = "get_{$address_type}_{$field}";
			$this->assertSame( $expected, $customer->{$getter}(), "The persisted {$address_type}_{$field} value should match the submitted address." );
		}
	}

	/**
	 * Provides complete billing and shipping address requests.
	 *
	 * @return array<string,array{string,array<string,string>}>
	 */
	public static function provide_address_types(): array {
		return array(
			'billing'  => array(
				'billing',
				array(
					'first_name' => 'Ada',
					'last_name'  => 'Billing',
					'company'    => 'Analytical Engines',
					'address_1'  => '123 Market Street',
					'address_2'  => 'Suite 4',
					'city'       => 'San Francisco',
					'state'      => 'CA',
					'postcode'   => '94105',
					'country'    => 'US',
					'phone'      => '4155550100',
					'email'      => 'ada.billing@example.test',
				),
			),
			'shipping' => array(
				'shipping',
				array(
					'first_name' => 'Grace',
					'last_name'  => 'Shipping',
					'company'    => 'Compiler Works',
					'address_1'  => '456 Madison Avenue',
					'address_2'  => 'Floor 5',
					'city'       => 'New York',
					'state'      => 'NY',
					'postcode'   => '10010',
					'country'    => 'US',
					'phone'      => '2125550100',
				),
			),
		);
	}

	/**
	 * @testdox copy_address() copies the saved $source_type address into the empty $target_type address.
	 *
	 * @testWith ["billing", "shipping"]
	 *           ["shipping", "billing"]
	 * @covers WC_Form_Handler::copy_address()
	 *
	 * @param string $source_type Address type copied from.
	 * @param string $target_type Address type copied into.
	 */
	public function test_copy_address_copies_saved_address_into_empty_address( string $source_type, string $target_type ): void {
		$customer  = $this->create_customer_with_address( $source_type );
		$hook_args = null;
		add_action(
			'woocommerce_customer_copy_address',
			function ( ...$args ) use ( &$hook_args ) {
				$hook_args = $args;
			},
			10,
			4
		);

		$this->prepare_copy_address_request( $target_type );
		$this->dispatch_copy_address_expecting_redirect();

		$customer = new WC_Customer( $customer->get_id() );

		$this->assertEmpty( wc_get_notices( 'error' ), 'Copying a saved address should not add error notices.' );
		$this->assertSame( 'Address copied successfully.', wc_get_notices( 'success' )[0]['notice'] ?? null );
		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'phone' ) as $field ) {
			$this->assertSame(
				$customer->{"get_{$source_type}_{$field}"}(),
				$customer->{"get_{$target_type}_{$field}"}(),
				"The {$target_type}_{$field} value should match the copied {$source_type} address."
			);
		}
		$this->assertSame( array( $customer->get_id(), $target_type, $source_type ), array_slice( $hook_args ?? array(), 0, 3 ), 'The copy hook should fire with the user ID and address types.' );
	}

	/**
	 * @testdox copy_address() fires woocommerce_before_copy_address_save with the copied address set on the customer.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_fires_before_save_action_with_copied_address(): void {
		$customer  = $this->create_customer_with_address( 'billing' );
		$hook_args = null;
		add_action(
			'woocommerce_before_copy_address_save',
			function ( $user_id, $target_type, $source_type, $hook_customer ) use ( &$hook_args ) {
				$hook_args = array( $user_id, $target_type, $source_type, $hook_customer->get_shipping_address_1( 'edit' ) );
			},
			10,
			4
		);

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( array( $customer->get_id(), 'shipping', 'billing', $customer->get_billing_address_1() ), $hook_args );
	}

	/**
	 * @testdox copy_address() doesn't save the copied address when woocommerce_before_copy_address_save adds an error notice.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_is_rejected_by_error_in_before_save_action(): void {
		$customer = $this->create_customer_with_address( 'billing' );
		add_action(
			'woocommerce_before_copy_address_save',
			function () {
				wc_add_notice( 'Extension rejected the address.', 'error' );
			}
		);

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect( $this->get_copy_address_form_url( 'shipping', 'billing' ) );

		$this->assertSame( 'Extension rejected the address.', wc_get_notices( 'error' )[0]['notice'] ?? null );
		$this->assertEmpty( wc_get_notices( 'success' ), 'A rejected copy should not show a success notice.' );
		$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1(), 'A rejected copy should not be saved.' );
	}

	/**
	 * @testdox copy_address() uses the account email when copying a shipping address into billing.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_uses_account_email_for_billing(): void {
		$customer = $this->create_customer_with_address( 'shipping' );

		$this->prepare_copy_address_request( 'billing' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( 'copy-address-customer@example.test', ( new WC_Customer( $customer->get_id() ) )->get_billing_email() );
	}

	/**
	 * @testdox copy_address() keeps the billing email and phone already saved on an empty billing address when the shipping address has none.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_keeps_target_email_and_phone(): void {
		$customer = $this->create_customer_with_address( 'shipping' );
		$customer->set_shipping_phone( '' );
		$customer->set_billing_email( 'invoices@example.test' );
		$customer->set_billing_phone( '4155550199' );
		$customer->save();

		$this->prepare_copy_address_request( 'billing' );
		$this->dispatch_copy_address_expecting_redirect();

		$saved = new WC_Customer( $customer->get_id() );
		$this->assertSame( '456 Madison Avenue', $saved->get_billing_address_1(), 'The shipping address should be copied.' );
		$this->assertSame( 'invoices@example.test', $saved->get_billing_email(), 'The saved billing email should not be replaced by the account email.' );
		$this->assertSame( '4155550199', $saved->get_billing_phone(), 'The saved billing phone should not be cleared.' );
	}

	/**
	 * @testdox copy_address() leaves an address that is already set up untouched.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_does_not_overwrite_existing_address(): void {
		$customer = $this->create_customer_with_address( 'billing' );
		$customer->set_shipping_address_1( '1 Existing Road' );
		$customer->set_shipping_country( 'US' );
		$customer->save();

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( '1 Existing Road', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1(), 'An existing shipping address should not be overwritten.' );
		$this->assertEmpty( wc_get_notices( 'success' ), 'No success notice should be shown when nothing was copied.' );
	}

	/**
	 * @testdox copy_address() rejects a request with an invalid nonce.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_invalid_nonce(): void {
		$customer = $this->create_customer_with_address( 'billing' );

		$this->prepare_copy_address_request( 'shipping' );
		$_REQUEST['_wpnonce'] = 'invalid';
		$this->dispatch_copy_address_expecting_redirect();

		$notices = wc_get_notices( 'error' );
		$this->assertCount( 1, $notices, 'An invalid nonce should add an error notice.' );
		$this->assertSame( 'The address could not be copied because the link you followed may have expired. Please try again.', $notices[0]['notice'], 'An invalid nonce should say the link may have expired.' );
		$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1(), 'An invalid nonce should not copy the address.' );
	}

	/**
	 * @testdox copy_address() refuses to copy a billing address whose country the store does not ship to.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_country_not_available_for_shipping(): void {
		$customer = $this->create_customer_with_address( 'billing' );
		add_filter(
			'woocommerce_countries_shipping_countries',
			function () {
				return array( 'CA' => 'Canada' );
			}
		);

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertCount( 1, wc_get_notices( 'error' ), 'A country the store does not ship to should add an error notice.' );
		$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1(), 'The address should not be copied to an unavailable country.' );
	}

	/**
	 * @testdox copy_address() copies the stored address values, not the values returned by getter filters.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_ignores_getter_filters(): void {
		$customer = $this->create_customer_with_address( 'billing' );
		add_filter(
			'woocommerce_customer_get_billing_address_1',
			function () {
				return 'Filtered street';
			}
		);

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( '123 Market Street', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1( 'edit' ), 'The stored billing street should be copied, not the filtered one.' );
	}

	/**
	 * @testdox copy_address() refuses a $header prefetch request so a hovered link does not copy the address.
	 *
	 * @testWith ["HTTP_SEC_PURPOSE", "prefetch"]
	 *           ["HTTP_SEC_PURPOSE", "prefetch;prerender"]
	 *           ["HTTP_PURPOSE", "prefetch"]
	 *           ["HTTP_X_MOZ", "prefetch"]
	 * @covers WC_Form_Handler::copy_address()
	 *
	 * @param string $header Server variable of the request header.
	 * @param string $value  Header value.
	 */
	public function test_copy_address_rejects_prefetch_request( string $header, string $value ): void {
		$customer = $this->create_customer_with_address( 'billing' );
		$this->prepare_copy_address_request( 'shipping' );
		$_SERVER[ $header ] = $value;

		try {
			WC_Form_Handler::copy_address();
			$this->fail( 'Expected copy_address() to stop a prefetch request.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->get_shipping_address_1(), 'A prefetch request should not copy the address.' );
		}
	}

	/**
	 * @testdox copy_address() does nothing for a logged-out visitor.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_ignores_logged_out_request(): void {
		$this->prepare_copy_address_request( 'shipping' );

		WC_Form_Handler::copy_address();

		$this->assertEmpty( wc_get_notices(), 'A logged-out request should not add notices.' );
	}

	/**
	 * @testdox copy_address() rejects an address type other than billing or shipping.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_unknown_address_type(): void {
		$this->create_customer_with_address( 'billing' );

		$this->prepare_copy_address_request( 'other' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( 'The address could not be copied. Please try again.', wc_get_notices( 'error' )[0]['notice'] ?? null );
		$this->assertEmpty( wc_get_notices( 'success' ), 'An unknown address type should not show a success notice.' );
	}

	/**
	 * @testdox copy_address() does nothing when there is no saved address to copy from.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_does_nothing_without_source_address(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $user_id );

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertEmpty( wc_get_notices(), 'Nothing to copy should not add notices.' );
		$this->assertSame( '', ( new WC_Customer( $user_id ) )->get_shipping_country(), 'No shipping address should be saved.' );
	}

	/**
	 * @testdox copy_address() refuses to copy when the target address requires a field the source address lacks.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_missing_required_target_field(): void {
		$customer = $this->create_customer_with_address( 'shipping' );
		$customer->set_shipping_phone( '' );
		$customer->save();
		add_filter(
			'woocommerce_billing_fields',
			function ( $fields ) {
				$fields['billing_phone']['required'] = true;
				return $fields;
			}
		);

		$this->prepare_copy_address_request( 'billing' );
		$this->dispatch_copy_address_expecting_redirect( $this->get_copy_address_form_url( 'billing', 'shipping' ) );

		$this->assertSame( 'Phone is a required field.', wc_get_notices( 'error' )[0]['notice'] ?? null );
		$this->assert_copy_address_rejected( $customer->get_id(), 'billing' );
	}

	/**
	 * @testdox copy_address() refuses to copy a postcode that is not valid for the address country.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_invalid_postcode(): void {
		$customer = $this->create_customer_with_address( 'billing' );
		$customer->set_billing_postcode( 'NOT-A-ZIP' );
		$customer->save();

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect( $this->get_copy_address_form_url( 'shipping', 'billing' ) );

		$this->assertSame( 'Please enter a valid postcode / ZIP.', wc_get_notices( 'error' )[0]['notice'] ?? null );
		$this->assert_copy_address_rejected( $customer->get_id(), 'shipping' );
	}

	/**
	 * @testdox copy_address() copies additional address fields registered through the Checkout block.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_copies_additional_checkout_fields(): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
			)
		);
		$customer        = $this->create_customer_with_address( 'billing' );
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$checkout_fields->persist_field_for_customer( 'test-namespace/gate-code', '1234', $customer, 'billing' );
		$customer->save();

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertEmpty( wc_get_notices( 'error' ), 'Copying additional fields should not add error notices.' );
		$this->assertSame( '1234', $checkout_fields->get_field_from_object( 'test-namespace/gate-code', new WC_Customer( $customer->get_id() ), 'shipping' ) );
	}

	/**
	 * @testdox copy_address() keeps a Checkout block address field already saved on the empty target address when the copied address has no value.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_keeps_target_additional_checkout_field(): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
			)
		);
		$customer        = $this->create_customer_with_address( 'billing' );
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$checkout_fields->persist_field_for_customer( 'test-namespace/gate-code', '5678', $customer, 'shipping' );
		$customer->save();

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect();

		$this->assertSame( '5678', $checkout_fields->get_field_from_object( 'test-namespace/gate-code', new WC_Customer( $customer->get_id() ), 'shipping' ), 'The saved shipping gate code should not be cleared.' );
	}

	/**
	 * @testdox copy_address() refuses to copy when a required Checkout block address field is empty.
	 *
	 * @covers WC_Form_Handler::copy_address()
	 */
	public function test_copy_address_rejects_missing_required_additional_checkout_field(): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
				'required' => true,
			)
		);
		$customer = $this->create_customer_with_address( 'billing' );

		$this->prepare_copy_address_request( 'shipping' );
		$this->dispatch_copy_address_expecting_redirect( $this->get_copy_address_form_url( 'shipping', 'billing' ) );

		$this->assertSame( '<strong>Gate code</strong> is required', wc_get_notices( 'error' )[0]['notice'] ?? null );
		$this->assert_copy_address_rejected( $customer->get_id(), 'shipping' );
	}

	/**
	 * @testdox The edit address form for an empty billing address is filled from the shipping address after a refused copy.
	 *
	 * @covers WC_Shortcode_My_Account::edit_address()
	 * @covers WC_Form_Handler::get_copy_address_form_source()
	 */
	public function test_edit_address_form_is_filled_from_copy_source(): void {
		$customer = $this->create_customer_with_address( 'shipping' );
		$customer->set_shipping_phone( '' );
		$customer->save();

		$fields = $this->get_edit_address_form_fields( 'billing', 'shipping' );

		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
			$this->assertSame( $customer->{"get_shipping_{$field}"}(), $fields[ "billing_{$field}" ]['value'] ?? null, "billing_{$field} should be filled from the shipping address." );
		}
		$this->assertSame( '', $fields['billing_phone']['value'] ?? null, 'The missing phone should stay empty for the customer to fill in.' );
		$this->assertSame( 'copy-address-customer@example.test', $fields['billing_email']['value'] ?? null, 'The email should fall back to the account email.' );
		$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->get_billing_address_1(), 'Filling the form should not save the billing address.' );
	}

	/**
	 * @testdox The edit address form keeps the billing email and phone already saved on an empty billing address when the shipping address has none.
	 *
	 * @covers WC_Shortcode_My_Account::edit_address()
	 */
	public function test_edit_address_form_keeps_edited_address_email_and_phone(): void {
		$customer = $this->create_customer_with_address( 'shipping' );
		$customer->set_shipping_phone( '' );
		$customer->set_billing_email( 'invoices@example.test' );
		$customer->set_billing_phone( '4155550199' );
		$customer->save();

		$fields = $this->get_edit_address_form_fields( 'billing', 'shipping' );

		$this->assertSame( '456 Madison Avenue', $fields['billing_address_1']['value'] ?? null, 'The form should be filled from the shipping address.' );
		$this->assertSame( 'invoices@example.test', $fields['billing_email']['value'] ?? null, 'The saved billing email should be shown, not the account email.' );
		$this->assertSame( '4155550199', $fields['billing_phone']['value'] ?? null, 'The saved billing phone should be shown.' );
	}

	/**
	 * @testdox The edit address form keeps its saved values when $scenario.
	 *
	 * @testWith ["the copy-address-from arg is missing", ""]
	 *           ["the copy-address-from arg names the edited address type", "billing"]
	 *           ["the copy-address-from arg is unknown", "contact"]
	 * @covers WC_Form_Handler::get_copy_address_form_source()
	 *
	 * @param string $scenario    Scenario description.
	 * @param string $source_type Value of the copy-address-from query arg.
	 */
	public function test_edit_address_form_ignores_invalid_copy_source( string $scenario, string $source_type ): void {
		$this->create_customer_with_address( 'shipping' );

		$fields = $this->get_edit_address_form_fields( 'billing', $source_type );

		$this->assertSame( '', $fields['billing_address_1']['value'] ?? null, "The billing form should not be filled when {$scenario}." );
	}

	/**
	 * @testdox The edit address form isn't filled from the other address when the edited address is already saved.
	 *
	 * @covers WC_Form_Handler::get_copy_address_form_source()
	 */
	public function test_edit_address_form_is_not_filled_over_a_saved_address(): void {
		$customer = $this->create_customer_with_address( 'shipping' );
		foreach ( self::provide_address_types()['billing'][1] as $field => $value ) {
			$customer->{"set_billing_{$field}"}( $value );
		}
		$customer->save();

		$fields = $this->get_edit_address_form_fields( 'billing', 'shipping' );

		$this->assertSame( '123 Market Street', $fields['billing_address_1']['value'] ?? null, 'A saved billing address should be shown as is.' );
	}

	/**
	 * @testdox The edit address form isn't filled from the other address when its country isn't available for the edited address type.
	 *
	 * @covers WC_Form_Handler::get_copy_address_form_source()
	 */
	public function test_edit_address_form_is_not_filled_from_country_not_available(): void {
		$this->create_customer_with_address( 'billing' );
		add_filter(
			'woocommerce_countries_shipping_countries',
			function () {
				return array( 'CA' => 'Canada' );
			}
		);

		$fields = $this->get_edit_address_form_fields( 'shipping', 'billing' );

		$this->assertSame( '', $fields['shipping_address_1']['value'] ?? null, 'A billing address in a country the store does not ship to should not fill the shipping form.' );
	}

	/**
	 * @testdox The edit address form fills Checkout block address fields from the other address after a refused copy.
	 *
	 * @covers \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsFrontend::edit_address_fields()
	 */
	public function test_edit_address_form_fills_additional_checkout_fields_from_copy_source(): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
			)
		);
		$customer        = $this->create_customer_with_address( 'billing' );
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$checkout_fields->persist_field_for_customer( 'test-namespace/gate-code', '1234', $customer, 'billing' );
		$customer->save();

		$fields = $this->get_edit_address_form_fields( 'shipping', 'billing' );

		$this->assertSame( '1234', $fields['_wc_shipping/test-namespace/gate-code']['value'] ?? null, 'The additional field should be filled from the billing address.' );
	}

	/**
	 * @testdox The copied edit form evaluates conditional fields against its displayed values in the destination context.
	 *
	 * @testWith ["shipping", "billing", "country", "US"]
	 *           ["billing", "shipping", "country", "US"]
	 *           ["shipping", "billing", "test-namespace/gate-code", "1234"]
	 *           ["billing", "shipping", "test-namespace/gate-code", "1234"]
	 * @covers \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsFrontend::edit_address_fields()
	 *
	 * @param string $source_type Address type copied from.
	 * @param string $target_type Address type being edited.
	 * @param string $condition_field Field controlling visibility and whether the field is required.
	 * @param string $condition_value Value that makes the field visible and required.
	 */
	public function test_edit_address_form_evaluates_conditions_against_copied_values( string $source_type, string $target_type, string $condition_field, string $condition_value ): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
			)
		);
		$condition = array( 'properties' => array( $condition_field => array( 'const' => $condition_value ) ) );
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/tax-id',
				'label'    => 'Tax ID',
				'location' => 'address',
				'hidden'   => array( 'customer' => array( 'properties' => array( 'address' => array( 'not' => $condition ) ) ) ),
				'required' => array( 'customer' => array( 'properties' => array( $target_type . '_address' => $condition ) ) ),
			)
		);
		$customer        = $this->create_customer_with_address( $source_type );
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$checkout_fields->persist_field_for_customer( 'test-namespace/gate-code', '1234', $customer, $source_type );
		$customer->save();

		$fields    = $this->get_edit_address_form_fields( $target_type, $source_type );
		$field_key = CheckoutFields::get_group_key( $target_type ) . 'test-namespace/tax-id';

		$this->assertArrayHasKey( $field_key, $fields, 'A conditional field matching the copied values should be visible.' );
		$this->assertTrue( $fields[ $field_key ]['required'], 'Required rules should use the copied values in the destination address context.' );
		$this->assertSame( '', $fields[ $field_key ]['value'], 'The missing value should be left for the customer to fill in.' );
		$this->assertSame( '', ( new WC_Customer( $customer->get_id() ) )->{"get_{$target_type}_country"}(), 'Rendering the copied form should not save the destination address.' );
	}

	/**
	 * @testdox The edit address form gives a Checkout block address field the edited address's default when the copied address has no value.
	 *
	 * @covers \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFieldsFrontend::edit_address_fields()
	 */
	public function test_edit_address_form_uses_edited_address_default_for_empty_copied_field(): void {
		$this->register_checkout_field(
			array(
				'id'       => 'test-namespace/gate-code',
				'label'    => 'Gate code',
				'location' => 'address',
			)
		);
		add_filter(
			'woocommerce_get_default_value_for_test-namespace/gate-code',
			function ( $value, $group ) {
				return "{$group} default";
			},
			10,
			2
		);
		$this->create_customer_with_address( 'billing' );

		$fields = $this->get_edit_address_form_fields( 'shipping', 'billing' );

		$this->assertSame( 'shipping default', $fields['_wc_shipping/test-namespace/gate-code']['value'] ?? null, 'The default should be computed for the shipping address being edited.' );
	}

	/**
	 * @testdox save_account_details() saves other account fields when an email-like display name is unchanged.
	 *
	 * @covers WC_Form_Handler::save_account_details()
	 */
	public function test_save_account_details_allows_unchanged_email_like_display_name(): void {
		$user_email = 'display-name-customer@example.test';
		$user_id    = self::factory()->user->create(
			array(
				'user_login'   => $user_email,
				'user_email'   => $user_email,
				'display_name' => $user_email,
				'role'         => 'customer',
			)
		);

		wp_set_current_user( $user_id );
		$this->prepare_account_details_request(
			array(
				'account_first_name'   => 'Jane',
				'account_last_name'    => 'Doe',
				'account_display_name' => $user_email,
				'account_email'        => $user_email,
			)
		);

		$this->dispatch_account_details_save_expecting_redirect();

		$updated_user = get_userdata( $user_id );

		$this->assertEmpty( wc_get_notices( 'error' ), 'An unchanged email-like display name should not add error notices.' );
		$this->assertSame( 'Jane', $updated_user->first_name, 'First name should be saved when the email-like display name is unchanged.' );
		$this->assertSame( 'Doe', $updated_user->last_name, 'Last name should be saved when the email-like display name is unchanged.' );
		$this->assertSame( 'Jane Doe', $updated_user->display_name, 'Existing customer sync should continue normalizing email-like display names after the save succeeds.' );
	}

	/**
	 * @testdox save_account_details() compares cleaned display names for records that bypassed WordPress sanitization.
	 *
	 * @covers WC_Form_Handler::save_account_details()
	 */
	public function test_save_account_details_allows_unchanged_email_like_display_name_after_cleaning(): void {
		global $wpdb;

		$user_email = 'legacy-display-name@example.test';
		$user_id    = self::factory()->user->create(
			array(
				'user_login'   => 'legacy-display-name-customer',
				'user_email'   => $user_email,
				'display_name' => 'Display Customer',
				'role'         => 'customer',
			)
		);

		// Simulate a legacy or imported record that bypassed WordPress user-field sanitization.
		$stored_display_name = "  {$user_email}  ";
		$wpdb->update(
			$wpdb->users,
			array( 'display_name' => $stored_display_name ),
			array( 'ID' => $user_id )
		);
		clean_user_cache( $user_id );

		wp_set_current_user( $user_id );
		$this->prepare_account_details_request(
			array(
				'account_first_name'   => 'Jane',
				'account_last_name'    => 'Doe',
				'account_display_name' => $stored_display_name,
				'account_email'        => $user_email,
			)
		);

		$this->dispatch_account_details_save_expecting_redirect();

		$updated_user = get_userdata( $user_id );

		$this->assertSame( 'Jane', $updated_user->first_name, 'First name should be saved when cleaned display names match.' );
		$this->assertSame( 'Doe', $updated_user->last_name, 'Last name should be saved when cleaned display names match.' );
	}

	/**
	 * @testdox save_account_details() still blocks changing the display name to an email address.
	 *
	 * @covers WC_Form_Handler::save_account_details()
	 */
	public function test_save_account_details_blocks_new_email_like_display_name(): void {
		$user_id = self::factory()->user->create(
			array(
				'user_login'   => 'display-name-customer',
				'user_email'   => 'display-name-customer@example.test',
				'first_name'   => 'Original',
				'last_name'    => 'Customer',
				'display_name' => 'Display Customer',
				'role'         => 'customer',
			)
		);

		wp_set_current_user( $user_id );
		$this->prepare_account_details_request(
			array(
				'account_first_name'   => 'Jane',
				'account_last_name'    => 'Doe',
				'account_display_name' => 'changed-display@example.test',
				'account_email'        => 'display-name-customer@example.test',
			)
		);

		WC_Form_Handler::save_account_details();

		$error_notices = wc_get_notices( 'error' );
		$updated_user  = get_userdata( $user_id );

		$this->assertCount( 1, $error_notices, 'Changing the display name to an email address should add one validation error.' );
		$this->assertSame( 'account_display_name', $error_notices[0]['data']['id'] ?? null, 'The validation error should identify the display-name field.' );
		$this->assertSame( 'Original', $updated_user->first_name, 'First name should not change when account validation fails.' );
		$this->assertSame( 'Customer', $updated_user->last_name, 'Last name should not change when account validation fails.' );
		$this->assertSame( 'Display Customer', $updated_user->display_name, 'Display name should not change to a new email-like value.' );
	}

	/**
	 * @testdox save_account_details() still allows changing the display name to a non-email value.
	 *
	 * @covers WC_Form_Handler::save_account_details()
	 */
	public function test_save_account_details_allows_non_email_display_name_change(): void {
		$user_id = self::factory()->user->create(
			array(
				'user_login'   => 'display-name-customer',
				'user_email'   => 'display-name-customer@example.test',
				'display_name' => 'Display Customer',
				'role'         => 'customer',
			)
		);

		wp_set_current_user( $user_id );
		$this->prepare_account_details_request(
			array(
				'account_first_name'   => 'Jane',
				'account_last_name'    => 'Doe',
				'account_display_name' => 'Updated Customer',
				'account_email'        => 'display-name-customer@example.test',
			)
		);

		$this->dispatch_account_details_save_expecting_redirect();

		$updated_user = get_userdata( $user_id );

		$this->assertEmpty( wc_get_notices( 'error' ), 'A non-email display name should not add error notices.' );
		$this->assertSame( 'Updated Customer', $updated_user->display_name, 'Display name should save when changed to a non-email value.' );
	}

	/**
	 * @testdox An add-to-cart link that WordPress redirects to its canonical URL adds the product once.
	 *
	 * @covers WC_Form_Handler::remove_add_to_cart_from_canonical_redirect()
	 */
	public function test_add_to_cart_link_with_canonical_redirect_adds_product_once(): void {
		global $wp_rewrite;

		$original_permalink_structure = (string) $wp_rewrite->permalink_structure;
		$this->set_permalink_structure( '/%postname%/' );

		try {
			$product = WC_Helper_Product::create_simple_product();
			self::factory()->post->create(
				array(
					'post_type'   => 'page',
					'post_name'   => 'add-to-cart-landing',
					'post_status' => 'publish',
				)
			);
			$requested_url = home_url( '/add-to-cart-landing?add-to-cart=' . $product->get_id() );

			$this->go_to( $requested_url );
			$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Mirrors PHP building the request from the query string.
			WC_Form_Handler::add_to_cart_action();

			$redirect_url = redirect_canonical( $requested_url, false );
			$this->assertIsString( $redirect_url, 'WordPress should redirect to the trailing-slash URL.' );

			$this->go_to( $redirect_url );
			$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Mirrors PHP building the request from the query string.
			WC_Form_Handler::add_to_cart_action();
		} finally {
			$this->set_permalink_structure( $original_permalink_structure );
		}

		$this->assertSame( 1, WC()->cart->get_cart_contents_count(), 'The redirected request should not add the product again.' );
		$this->assertSame( home_url( '/add-to-cart-landing/' ), $redirect_url, 'The canonical redirect should drop add-to-cart.' );
	}

	/**
	 * @testdox remove_add_to_cart_from_canonical_redirect() only drops add-to-cart from same-host redirects of add-to-cart requests that do not downgrade to HTTP.
	 *
	 * @testWith ["12", "http://example.org/shop/?add-to-cart=12&quantity=2", "http://example.org/shop?add-to-cart=12&quantity=2", "http://example.org/shop/?quantity=2"]
	 *           [null, "http://example.org/shop/?add-to-cart=12", "http://example.org/shop?add-to-cart=12", "http://example.org/shop/?add-to-cart=12"]
	 *           ["abc", "http://example.org/shop/?add-to-cart=abc", "http://example.org/shop?add-to-cart=abc", "http://example.org/shop/?add-to-cart=abc"]
	 *           ["12", "http://www.example.org/shop/?add-to-cart=12", "http://example.org/shop?add-to-cart=12", "http://www.example.org/shop/?add-to-cart=12"]
	 *           ["12", "http://example.org/shop/?add-to-cart=12", "https://example.org/shop?add-to-cart=12", "http://example.org/shop/?add-to-cart=12"]
	 *           ["12", "https://example.org/shop/?add-to-cart=12", "http://example.org/shop?add-to-cart=12", "https://example.org/shop/"]
	 *           ["12", false, "http://example.org/shop?add-to-cart=12", false]
	 *
	 * @covers WC_Form_Handler::remove_add_to_cart_from_canonical_redirect()
	 *
	 * @param string|null  $add_to_cart   The request's add-to-cart value, or null when absent.
	 * @param string|false $redirect_url  Canonical redirect URL.
	 * @param string       $requested_url Requested URL.
	 * @param string|false $expected      Expected redirect URL.
	 */
	public function test_remove_add_to_cart_from_canonical_redirect( ?string $add_to_cart, $redirect_url, string $requested_url, $expected ): void {
		unset( $_REQUEST['add-to-cart'] );
		if ( null !== $add_to_cart ) {
			$_REQUEST['add-to-cart'] = $add_to_cart;
		}

		$this->assertSame( $expected, WC_Form_Handler::remove_add_to_cart_from_canonical_redirect( $redirect_url, $requested_url ) );
	}

	/**
	 * The request is for a cart shortcode page other than the configured cart page, as remove links point at the page they are shown on.
	 *
	 * @testdox update_cart_action() removes the item and redirects to a clean URL, with or without a referer ("$referer_path", "$request_path").
	 *
	 * @testWith ["", "/other-cart/", "/other-cart/?removed_item=1"]
	 *           ["/shop/?remove_item=stale&add-to-cart=12", "/other-cart/", "/shop/?removed_item=1"]
	 *           ["", "//example.net/other-cart/", "/example.net/other-cart/?removed_item=1"]
	 *
	 * @covers WC_Form_Handler::update_cart_action()
	 *
	 * @param string $referer_path  Referer path, or an empty string for no referer.
	 * @param string $request_path  Path of the remove link that was followed.
	 * @param string $expected_path Expected redirect path.
	 */
	public function test_update_cart_action_redirects_after_removing_item( string $referer_path, string $request_path, string $expected_path ): void {
		$this->create_cart_page();
		$product       = WC_Helper_Product::create_simple_product();
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id() );
		$nonce         = wp_create_nonce( 'woocommerce-cart' );

		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'] );
		if ( '' !== $referer_path ) {
			$_SERVER['HTTP_REFERER'] = home_url( $referer_path );
		}
		$_SERVER['REQUEST_URI'] = "{$request_path}?remove_item={$cart_item_key}&_wpnonce={$nonce}";
		$_GET                   = array( 'remove_item' => $cart_item_key );
		$_REQUEST               = array(
			'remove_item' => $cart_item_key,
			'_wpnonce'    => $nonce,
		);

		$redirect = $this->dispatch_update_cart_action_expecting_redirect();

		// A referer is absolute, while the requested URI is relative to the host.
		$expected = '' === $referer_path ? $expected_path : home_url( $expected_path );
		$this->assertSame( $expected, $redirect, 'Removing an item should redirect to a URL without the remove link arguments.' );
		$this->assertEmpty( WC()->cart->get_cart_item( $cart_item_key ), 'The item should be removed from the cart.' );
		$this->assertStringContainsString( 'class="restore-item" rel="nofollow"', wc_get_notices( 'success' )[0]['notice'] ?? '', 'The undo link should tell crawlers not to follow it.' );
	}

	/**
	 * @testdox update_cart_action() redirects a remove link for an item that is no longer in the cart without flagging a removal.
	 *
	 * @covers WC_Form_Handler::update_cart_action()
	 */
	public function test_update_cart_action_redirects_stale_remove_link_without_removed_flag(): void {
		$this->create_cart_page();
		$nonce = wp_create_nonce( 'woocommerce-cart' );

		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'] );
		$_SERVER['REQUEST_URI'] = "/other-cart/?remove_item=unknown&_wpnonce={$nonce}";
		$_GET                   = array( 'remove_item' => 'unknown' );
		$_REQUEST               = array(
			'remove_item' => 'unknown',
			'_wpnonce'    => $nonce,
		);

		$redirect = $this->dispatch_update_cart_action_expecting_redirect();

		$this->assertSame( '/other-cart/', $redirect, 'A remove link for an unknown item should redirect to the page without the removed_item flag.' );
		$this->assertSame( 0, wc_notice_count(), 'No notice should be queued when nothing was removed.' );
	}

	/**
	 * @testdox update_cart_action() restores the item and redirects to a clean URL, with or without a referer ("$referer_path", "$expected_path").
	 *
	 * @testWith ["", "/other-cart/"]
	 *           ["/cart/?removed_item=1", "/cart/"]
	 *
	 * @covers WC_Form_Handler::update_cart_action()
	 *
	 * @param string $referer_path  Referer path, or an empty string for no referer.
	 * @param string $expected_path Expected redirect path.
	 */
	public function test_update_cart_action_redirects_after_undo( string $referer_path, string $expected_path ): void {
		$this->create_cart_page();
		$product       = WC_Helper_Product::create_simple_product();
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->remove_cart_item( $cart_item_key );

		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'] );
		if ( '' !== $referer_path ) {
			$_SERVER['HTTP_REFERER'] = home_url( $referer_path );
		}
		$query                  = array(
			'undo_item' => $cart_item_key,
			'_wpnonce'  => wp_create_nonce( 'woocommerce-cart' ),
		);
		$_GET                   = $query;
		$_REQUEST               = $query;
		$_SERVER['REQUEST_URI'] = '/other-cart/?' . http_build_query( $query );

		$redirect = $this->dispatch_update_cart_action_expecting_redirect();

		// A referer is absolute, while the requested URI is relative to the host.
		$expected = '' === $referer_path ? $expected_path : home_url( $expected_path );
		$this->assertSame( $expected, $redirect, 'Undoing a removal should redirect to a URL without the undo link arguments or the removed_item flag.' );
		$this->assertNotEmpty( WC()->cart->get_cart_item( $cart_item_key ), 'The item should be back in the cart.' );
	}

	/**
	 * @testdox A $link_arg link with an invalid nonce is redirected to a clean URL on the cart page ($on_cart_page) and left alone elsewhere.
	 *
	 * @testWith ["remove_item", true]
	 *           ["remove_item", false]
	 *           ["undo_item", true]
	 *
	 * @covers WC_Form_Handler::update_cart_action()
	 * @covers WC_Form_Handler::redirect_invalid_cart_item_link()
	 *
	 * @param string $link_arg     Query argument of the cart item link: remove_item or undo_item.
	 * @param bool   $on_cart_page Whether the request is for the cart page.
	 */
	public function test_invalid_cart_item_link_is_redirected_only_on_cart_page( string $link_arg, bool $on_cart_page ): void {
		$cart_page_url = $this->create_cart_page();
		$page_url      = $on_cart_page ? $cart_page_url : get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) );

		$this->go_to(
			add_query_arg(
				array(
					$link_arg     => 'stale',
					'_wpnonce'    => 'invalid',
					'add-to-cart' => '12',
				),
				$page_url
			)
		);
		$_REQUEST = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Mirrors PHP building the request from the query string.

		// Only the handler under test should react to template_redirect; the hook snapshot is restored on teardown.
		remove_all_actions( 'template_redirect' );
		WC_Form_Handler::update_cart_action();

		$redirect = null;
		try {
			do_action( 'template_redirect' );
		} catch ( RuntimeException $e ) {
			$redirect = $e->getMessage();
		}

		$this->assertSame( $on_cart_page ? wp_make_link_relative( $cart_page_url ) : null, $redirect, 'Only cart page requests should be redirected to a URL without the link arguments.' );
	}

	/**
	 * Creates a page and sets it as the cart page.
	 *
	 * @return string Cart page URL.
	 */
	private function create_cart_page(): string {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'woocommerce_cart_page_id', $page_id );

		return (string) get_permalink( $page_id );
	}

	/**
	 * Runs update_cart_action() and returns the URL it redirects to.
	 *
	 * @return string Redirect URL.
	 */
	private function dispatch_update_cart_action_expecting_redirect(): string {
		try {
			WC_Form_Handler::update_cart_action();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}

		$this->fail( 'Expected update_cart_action() to redirect.' );
	}

	/**
	 * @testdox Payment authorization rejects other customers before any payment side effects.
	 * @testWith ["owner", true]
	 *           ["other", false]
	 *           ["guest", false]
	 * @param string $visitor Visitor identity.
	 * @param bool   $allowed Whether payment should reach the gateway.
	 */
	public function test_pay_action_checks_order_owner( string $visitor, bool $allowed ): void {
		$owner = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order = $this->create_payment_order( $owner );
		wp_set_current_user( 'owner' === $visitor ? $owner : ( 'other' === $visitor ? self::factory()->user->create( array( 'role' => 'customer' ) ) : 0 ) );

		$this->assert_payment_authorization( $order, $allowed );
	}

	/**
	 * @testdox A denied payment shows only the order-pay page's own reason.
	 * @testWith ["other", "This order cannot be paid for", 1]
	 *           ["logged_out", "Please log in to your account below", 0]
	 *           ["unverified_guest", "verify the email address associated with the order", 0]
	 * @param string $visitor Visitor identity.
	 * @param string $reason Text the page shows for this refusal.
	 * @param int    $refusals Times "This order cannot be paid for" should appear.
	 */
	public function test_denied_payment_page_shows_one_reason( string $visitor, string $reason, int $refusals ): void {
		$owner = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order = $this->create_payment_order( 'unverified_guest' === $visitor ? 0 : $owner );
		wp_set_current_user( 'other' === $visitor ? self::factory()->user->create( array( 'role' => 'customer' ) ) : 0 );
		if ( 'unverified_guest' === $visitor ) {
			WC()->session = new WC_Mock_Session_Handler();
		}

		$this->assert_payment_authorization( $order, false );

		$original_query_vars                    = $GLOBALS['wp']->query_vars;
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		$_GET                                   = array(
			'pay_for_order' => 'true',
			'key'           => $order->get_order_key(),
		);
		try {
			ob_start();
			WC_Shortcode_Checkout::output( array() );
			$page = ob_get_clean();
		} finally {
			$GLOBALS['wp']->query_vars = $original_query_vars;
		}

		$this->assertStringContainsString( $reason, $page );
		$this->assertSame( $refusals, substr_count( $page, 'This order cannot be paid for' ) );
	}

	/**
	 * @testdox Verified payment proof survives storage and restoration through the production session handler.
	 */
	public function test_pay_action_restores_verified_guest_session(): void {
		wp_set_current_user( 0 );
		$original_cookies = $_COOKIE;
		$order            = $this->create_payment_order();
		$cookie_name      = '';
		$cookie_value     = '';
		$capture_cookie   = static function ( $enabled, $name, $value ) use ( &$cookie_name, &$cookie_value ) {
			if ( false !== strpos( $name, 'woocommerce_session' ) ) {
				$cookie_name  = $name;
				$cookie_value = $value;
			}
			return false;
		};
		add_filter( 'woocommerce_set_cookie_enabled', $capture_cookie, 10, 3 );

		try {
			$_COOKIE      = array();
			WC()->session = new WC_Session_Handler();
			WC()->session->init_session_cookie();
			WC()->session->set_customer_session_cookie( true );
			$this->assertNotSame( '', $cookie_value, 'The production handler should issue a signed session cookie.' );
			$this->assertFalse( \Automattic\WooCommerce\Internal\Utilities\Users::should_user_verify_order_email( $order->get_id(), $order->get_billing_email(), 'order-pay' ) );
			$customer_id = WC()->session->get_customer_id();
			WC()->session->save_data();
			wp_cache_delete( WC_Cache_Helper::get_cache_prefix( WC_SESSION_CACHE_GROUP ) . $customer_id, WC_SESSION_CACHE_GROUP );

			// Emulate the next request with the signed cookie and a fresh handler loading the database.
			$_COOKIE[ $cookie_name ] = $cookie_value;
			WC()->session            = new WC_Session_Handler();
			WC()->session->init_session_cookie();
			$this->assertSame( $customer_id, WC()->session->get_customer_id() );
			$this->assertIsArray( WC()->session->get( 'order_pay_email_verification' ) );
			$this->assert_payment_authorization( $order, true );
		} finally {
			WC()->session->destroy_session();
			$_COOKIE = $original_cookies;
			remove_filter( 'woocommerce_set_cookie_enabled', $capture_cookie );
		}
	}

	/**
	 * @testdox Guest payment requires a valid challenge carried forward to the separate payment form.
	 * @testWith ["verified", true]
	 *           ["unverified", false]
	 *           ["wrong_email", false]
	 *           ["wrong_nonce", false]
	 *           ["changed_key", false]
	 *           ["changed_email", false]
	 *           ["other_order", false]
	 *           ["expired", false]
	 *           ["invalid_proof", false]
	 *           ["other_session", false]
	 *           ["required_filter", false]
	 *           ["grace_period", true]
	 *           ["grace_disabled", false]
	 *           ["no_email", true]
	 *           ["verification_disabled", true]
	 *           ["session_email", true]
	 * @param string $scenario Verification scenario.
	 * @param bool   $allowed Whether payment should reach the gateway.
	 */
	public function test_pay_action_checks_guest_verification( string $scenario, bool $allowed ): void {
		wp_set_current_user( 0 );
		WC()->session = new WC_Mock_Session_Handler();
		$order        = $this->create_payment_order();

		if ( ! in_array( $scenario, array( 'unverified', 'grace_period', 'grace_disabled', 'no_email', 'verification_disabled', 'session_email' ), true ) ) {
			$_POST                     = array(
				'check_submission' => 'wrong_nonce' === $scenario ? 'invalid' : wp_create_nonce( 'wc_verify_email' ),
				'email'            => 'wrong_email' === $scenario ? 'other@example.org' : strtoupper( $order->get_billing_email() ),
			);
			$original_query_vars       = $GLOBALS['wp']->query_vars;
			$original_customer         = WC()->customer;
			WC()->customer             = new WC_Customer( 0, true );
			$GLOBALS['wp']->query_vars = array( 'order-pay' => $order->get_id() );
			$_GET                      = array(
				'pay_for_order' => 'true',
				'key'           => $order->get_order_key(),
			);
			ob_start();
			try {
				WC_Shortcode_Checkout::output( array() );
				$output = (string) ob_get_contents();
			} finally {
				ob_end_clean();
				$GLOBALS['wp']->query_vars = $original_query_vars;
				WC()->customer             = $original_customer;
			}
			if ( in_array( $scenario, array( 'wrong_email', 'wrong_nonce' ), true ) ) {
				$this->assertStringContainsString( 'woocommerce-verify-email', $output );
				$this->assertNull( WC()->session->get( 'order_pay_email_verification' ) );
			} else {
				$this->assertStringContainsString( 'id="order_review"', $output );
				$this->assertIsArray( WC()->session->get( 'order_pay_email_verification' ) );
			}
		}

		switch ( $scenario ) {
			case 'no_email':
				$order->set_billing_email( '' );
				break;
			case 'invalid_proof':
				WC()->session->set(
					'order_pay_email_verification',
					array(
						'hash'    => 'invalid',
						'expires' => time() + HOUR_IN_SECONDS,
					)
				);
				break;
			case 'changed_key':
				$order->set_order_key( 'wc_order_replaced_key' );
				break;
			case 'changed_email':
				$order->set_billing_email( 'changed@example.org' );
				break;
			case 'other_order':
				$order = $this->create_payment_order();
				break;
			case 'expired':
				$proof            = WC()->session->get( 'order_pay_email_verification' );
				$proof['expires'] = time() - 1;
				WC()->session->set( 'order_pay_email_verification', $proof );
				break;
			case 'other_session':
				$proof        = WC()->session->get( 'order_pay_email_verification' );
				WC()->session = $this->getMockBuilder( WC_Mock_Session_Handler::class )->onlyMethods( array( 'get_customer_id' ) )->getMock();
				WC()->session->method( 'get_customer_id' )->willReturn( 'different-session' );
				WC()->session->set( 'order_pay_email_verification', $proof );
				break;
			case 'required_filter':
				add_filter( 'woocommerce_order_email_verification_required', '__return_true' );
				break;
			case 'grace_disabled':
				add_filter(
					'woocommerce_order_email_verification_grace_period',
					static function () {
						return -1;
					}
				);
				// Fall through to create a new order with verification still required.
			case 'grace_period':
				$order->set_date_created( time() );
				break;
			case 'verification_disabled':
				add_filter( 'woocommerce_order_email_verification_required', '__return_false' );
				break;
			case 'session_email':
				WC()->session->set(
					'customer',
					array(
						'id'            => '0',
						'date_modified' => '',
						'email'         => $order->get_billing_email(),
					)
				);
				break;
		}
		$order->save();

		if ( 'verified' === $scenario ) {
			$this->assertTrue( \Automattic\WooCommerce\Internal\Utilities\Users::should_user_verify_order_email( $order->get_id(), null, 'order-received' ), 'Payment proof must not authorize another context.' );
		}
		$this->assert_payment_authorization( $order, $allowed );
	}

	/**
	 * @testdox Invalid order identifiers, keys and payment states never reach payment hooks or gateways.
	 * @testWith ["missing_id"]
	 *           ["zero_id"]
	 *           ["invalid_id"]
	 *           ["invalid_key"]
	 *           ["paid"]
	 * @param string $scenario Invalid payment request.
	 */
	public function test_pay_action_rejects_invalid_orders( string $scenario ): void {
		$order = $this->create_payment_order();
		if ( 'paid' === $scenario ) {
			$order->set_status( OrderStatus::COMPLETED );
			$order->save();
		}
		$this->assert_payment_authorization( $order, false, $scenario );
	}

	/**
	 * Create a payable order outside the email verification grace period.
	 *
	 * @param int $customer_id Order owner, or zero for a guest.
	 * @return WC_Order
	 */
	private function create_payment_order( int $customer_id = 0 ): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( $customer_id );
		$order->set_billing_email( 'payer@example.org' );
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'NY' );
		$order->set_billing_city( 'New York' );
		$order->set_billing_postcode( '10001' );
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->set_payment_method( 'bacs' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order->add_product( $product, 1 );
		$order->set_total( 10 );
		$order->save();
		return $order;
	}

	/**
	 * Dispatch a payment POST and assert the gateway boundary and denied-request state.
	 *
	 * @param WC_Order $order Order to pay.
	 * @param bool     $allowed Whether payment is authorized.
	 * @param string   $scenario Optional invalid request scenario.
	 */
	private function assert_payment_authorization( WC_Order $order, bool $allowed, string $scenario = '' ): void {
		$gateway     = $this->getMockBuilder( WC_Payment_Gateway::class )
			->onlyMethods( array( 'validate_fields', 'process_payment' ) )
			->getMockForAbstractClass();
		$gateway->id = 'authorization_test';
		$gateway->expects( $allowed ? $this->once() : $this->never() )->method( 'validate_fields' );
		$gateway->expects( $allowed ? $this->once() : $this->never() )->method( 'process_payment' )
			->with( $order->get_id() )->willReturn( array( 'result' => 'failure' ) );
		$gateway_selections = 0;
		add_filter(
			'woocommerce_available_payment_gateways',
			static function () use ( $gateway, &$gateway_selections ) {
				++$gateway_selections;
				return array( $gateway->id => $gateway );
			}
		);

		$original_customer   = WC()->customer;
		$original_query_vars = $GLOBALS['wp']->query_vars;
		WC()->customer       = new WC_Customer( 0, true );
		WC()->customer->set_billing_country( 'CA' );
		WC()->customer->set_billing_state( 'ON' );
		WC()->customer->set_billing_city( 'Toronto' );
		WC()->customer->set_billing_postcode( 'M5V 1A1' );
		WC()->customer->save();
		$customer_before  = WC()->session->get( 'customer' );
		$before_actions   = did_action( 'woocommerce_before_pay_action' );
		$after_actions    = did_action( 'woocommerce_after_pay_action' );
		$status           = $order->get_status();
		$stock_reduced    = $order->get_data_store()->get_stock_reduced( $order->get_id() );
		$stock_quantities = array();
		foreach ( $order->get_items() as $item ) {
			$stock_quantities[ $item->get_product_id() ] = $item->get_product()->get_stock_quantity();
		}

		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		if ( 'missing_id' === $scenario ) {
			unset( $GLOBALS['wp']->query_vars['order-pay'] );
		} elseif ( 'zero_id' === $scenario ) {
			$GLOBALS['wp']->query_vars['order-pay'] = 0;
		} elseif ( 'invalid_id' === $scenario ) {
			$GLOBALS['wp']->query_vars['order-pay'] = PHP_INT_MAX;
		}
		$_GET         = array( 'key' => 'invalid_key' === $scenario ? 'invalid' : $order->get_order_key() );
		$_POST        = array(
			'woocommerce_pay' => '1',
			'payment_method'  => $gateway->id,
		);
		$_REQUEST     = array( 'woocommerce-pay-nonce' => wp_create_nonce( 'woocommerce-pay' ) );
		$buffer_level = ob_get_level();
		try {
			WC_Form_Handler::pay_action();
			$this->assertSame( $allowed ? 1 : 0, $gateway_selections );
			$this->assertSame( $before_actions + ( $allowed ? 1 : 0 ), did_action( 'woocommerce_before_pay_action' ) );
			$this->assertSame( $after_actions + ( $allowed ? 1 : 0 ), did_action( 'woocommerce_after_pay_action' ) );
			if ( ! $allowed ) {
				$this->assertSame( 0, wc_notice_count( 'error' ), 'The order-pay page explains a denied payment; the handler must not queue a second notice.' );
				$this->assertSame( $customer_before, WC()->session->get( 'customer' ), 'Denied payment must not copy the order billing location into the session.' );
				$saved_order = wc_get_order( $order->get_id() );
				$this->assertSame( 'bacs', $saved_order->get_payment_method() );
				$this->assertSame( $status, $saved_order->get_status() );
				$this->assertSame( $stock_reduced, $saved_order->get_data_store()->get_stock_reduced( $order->get_id() ) );
				foreach ( $saved_order->get_items() as $item ) {
					$this->assertSame( $stock_quantities[ $item->get_product_id() ], $item->get_product()->get_stock_quantity() );
				}
			}
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			WC()->customer             = $original_customer;
			$GLOBALS['wp']->query_vars = $original_query_vars;
		}
	}

	/**
	 * @testdox add_to_cart_action() validates the same product ID it adds for each item of a grouped product form.
	 *
	 * @covers WC_Form_Handler::add_to_cart_action()
	 * @testWith ["%d"]
	 *           ["-%d"]
	 *           ["%dabc"]
	 *
	 * @param string $key_format Format of the quantity[] key naming the product.
	 */
	public function test_add_to_cart_action_rejects_protected_product_in_grouped_form( string $key_format ): void {
		$grouped   = WC_Helper_Product::create_grouped_product();
		$protected = WC_Helper_Product::create_simple_product();
		wp_update_post(
			array(
				'ID'            => $protected->get_id(),
				'post_password' => 'secret',
			)
		);
		WC()->cart->empty_cart();

		$validated_ids = array();
		$validation    = function ( $passed, $product_id ) use ( &$validated_ids ) {
			$validated_ids[] = $product_id;
			return $passed;
		};
		add_filter( 'woocommerce_add_to_cart_validation', $validation, 10, 2 );

		$_REQUEST = array(
			'add-to-cart' => (string) $grouped->get_id(),
			'quantity'    => array( sprintf( $key_format, $protected->get_id() ) => '1' ),
		);
		WC_Form_Handler::add_to_cart_action();

		remove_filter( 'woocommerce_add_to_cart_validation', $validation, 10 );

		$this->assertSame( array( $protected->get_id() ), $validated_ids, 'Validation should see the ID WC_Cart::add_to_cart() would add.' );
		$this->assertCount( 0, WC()->cart->get_cart(), 'The protected product should not be added to the cart.' );
		$this->assertSame( 1, wc_notice_count( 'error' ), 'The form should display the protected-product notice.' );
	}

	/**
	 * @testdox Adding a variable product without a variation links to the product unless the request is for its own page.
	 *
	 * @dataProvider provide_variable_product_notice_requests
	 * @covers WC_Form_Handler::add_to_cart_action()
	 * @covers WC_Form_Handler::add_to_cart_handler_variable()
	 * @covers WC_Form_Handler::is_request_for_product_page()
	 *
	 * @param string $permalink_structure Permalink structure for the store.
	 * @param string $requested_page      Page the request is for: 'own', 'own-with-args', 'own-unslashed', 'own-draft', 'own-non-ascii', 'other', 'home', or 'none' for no request URI.
	 * @param bool   $expect_link         Whether the notice should link to the product.
	 */
	public function test_variable_product_notice_links_to_the_product_unless_on_its_page( string $permalink_structure, string $requested_page, bool $expect_link ): void {
		$original_permalink_structure = (string) get_option( 'permalink_structure' );
		$this->use_permalink_structure( $permalink_structure );

		try {
			$product = WC_Helper_Product::create_variation_product();

			if ( 'own-draft' === $requested_page ) {
				// A draft's permalink is ?post_type=product&p=<id>, and only users who can edit it may view it.
				wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
				$product->set_status( ProductStatus::DRAFT );
				$product->save();
			} elseif ( 'own-non-ascii' === $requested_page ) {
				// WordPress stores the slug percent-encoded, and the product page's form posts to that permalink.
				$product->set_slug( 'пальто' );
				$product->save();
			}

			$product_url = get_permalink( $product->get_id() );

			if ( 'own' === $requested_page || 'own-draft' === $requested_page || 'own-non-ascii' === $requested_page ) {
				$_SERVER['REQUEST_URI'] = wp_make_link_relative( $product_url );
			} elseif ( 'own-with-args' === $requested_page ) {
				// The form request carries add-to-cart, and shared links often carry tracking args.
				$_SERVER['REQUEST_URI'] = wp_make_link_relative(
					add_query_arg(
						array(
							'add-to-cart' => $product->get_id(),
							'utm_source'  => 'newsletter',
						),
						$product_url
					)
				);
			} elseif ( 'own-unslashed' === $requested_page ) {
				// The handler runs before the canonical redirect adds the slash back.
				$_SERVER['REQUEST_URI'] = wp_make_link_relative( untrailingslashit( $product_url ) );
			} elseif ( 'other' === $requested_page ) {
				$_SERVER['REQUEST_URI'] = wp_make_link_relative( get_permalink( WC_Helper_Product::create_variation_product()->get_id() ) );
			} elseif ( 'home' === $requested_page ) {
				$_SERVER['REQUEST_URI'] = wp_make_link_relative( home_url( '/' ) );
			} else {
				unset( $_SERVER['REQUEST_URI'] );
			}
			$_REQUEST['add-to-cart'] = $product->get_id();

			WC_Form_Handler::add_to_cart_action();
		} finally {
			$this->use_permalink_structure( $original_permalink_structure );
		}

		$notices = wc_get_notices( 'error' );
		$this->assertCount( 1, $notices, 'Adding the parent product should add one error notice.' );

		if ( $expect_link ) {
			$this->assertStringContainsString( 'href="' . esc_url( $product_url ) . '"', $notices[0]['notice'], 'The notice should link to the product.' );
		} else {
			$this->assertStringContainsString( 'Please choose product options for', $notices[0]['notice'], 'The notice should name the product without linking to it.' );
			$this->assertStringNotContainsString( '<a ', $notices[0]['notice'], 'The notice should not link to the page the shopper is on.' );
		}
	}

	/**
	 * Requests for the variable product notice test.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public static function provide_variable_product_notice_requests(): array {
		return array(
			'plain permalinks, own product page'      => array( '', 'own', false ),
			'plain permalinks, own page, extra args'  => array( '', 'own-with-args', false ),
			'plain permalinks, own draft page'        => array( '', 'own-draft', false ),
			'plain permalinks, own non-ASCII page'    => array( '', 'own-non-ascii', false ),
			'plain permalinks, another product page'  => array( '', 'other', true ),
			'plain permalinks, home page'             => array( '', 'home', true ),
			'pretty permalinks, own product page'     => array( '/%postname%/', 'own', false ),
			'pretty permalinks, own non-ASCII page'   => array( '/%postname%/', 'own-non-ascii', false ),
			'pretty permalinks, another product page' => array( '/%postname%/', 'other', true ),
			'pretty permalinks, own page, no slash'   => array( '/%postname%/', 'own-unslashed', false ),
			'no request URI'                          => array( '/%postname%/', 'none', true ),
		);
	}

	/**
	 * Switch the permalink structure, re-registering products so their permalinks follow it.
	 *
	 * @param string $structure Permalink structure.
	 */
	private function use_permalink_structure( string $structure ): void {
		$product_taxonomies = get_object_taxonomies( 'product' );

		$this->set_permalink_structure( $structure );
		unregister_post_type( 'product' );
		WC_Post_Types::register_post_types();

		foreach ( $product_taxonomies as $taxonomy ) {
			register_taxonomy_for_object_type( $taxonomy, 'product' );
		}
	}

	/**
	 * Prepares request globals for the account details handler.
	 *
	 * @param array<string,string> $fields Account detail fields.
	 */
	private function prepare_account_details_request( array $fields ): void {
		$nonce = wp_create_nonce( 'save_account_details' );

		$_POST    = array_merge(
			array(
				'action' => 'save_account_details',
			),
			$fields
		);
		$_REQUEST = array(
			'save-account-details-nonce' => $nonce,
		);
	}

	/**
	 * Prepares a cancel-order request from the public order URL.
	 *
	 * @param WC_Order $order    Order to cancel.
	 * @param string   $redirect Optional redirect URL.
	 */
	private function prepare_cancel_order_request( WC_Order $order, string $redirect = '' ): void {
		$url   = $order->get_cancel_order_url_raw( $redirect );
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		parse_str( (string) $query, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The test builds a signed cancellation request.
		$_SERVER['REQUEST_URI'] = wp_make_link_relative( $url );
	}

	/**
	 * Dispatches the cancel-order handler and its redirect callback in registration order and expects a redirect.
	 *
	 * @param string $expected_redirect Expected redirect URL.
	 */
	private function dispatch_cancel_order_expecting_redirect( string $expected_redirect ): void {
		global $wp_current_filter;

		$current_filter_backup = $wp_current_filter;
		$wp_current_filter[]   = 'wp_loaded'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test dispatches the handler in its registered action context.

		try {
			WC_Form_Handler::cancel_order();
			WC_Form_Handler::redirect_after_cancel_order();
		} catch ( RuntimeException $e ) {
			$this->assertSame( $expected_redirect, $e->getMessage(), 'The cancellation request should redirect to a clean URL.' );
			return;
		} finally {
			$wp_current_filter = $current_filter_backup; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action stack after the simulated dispatch.
		}

		$this->fail( 'Expected the cancellation request to redirect after handling.' );
	}

	/**
	 * Dispatches only the redirect callback and expects a redirect.
	 *
	 * @param string $expected_redirect Expected redirect URL.
	 */
	private function dispatch_redirect_after_cancel_order_expecting_redirect( string $expected_redirect ): void {
		try {
			WC_Form_Handler::redirect_after_cancel_order();
		} catch ( RuntimeException $e ) {
			$this->assertSame( $expected_redirect, $e->getMessage(), 'The redirect callback should redirect to a clean URL.' );
			return;
		}

		$this->fail( 'Expected redirect_after_cancel_order() to redirect after cancel_order() handled the request.' );
	}

	/**
	 * Creates a pending order for a logged-in customer, who may pay it without email verification.
	 *
	 * @return WC_Order
	 */
	private function create_customer_order_for_pay_action(): WC_Order {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $customer_id );

		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		// A pending order needs payment only when its total is above zero.
		$order->set_total( 10 );
		$order->save();

		return $order;
	}

	/**
	 * Posts the pay form for an order and runs pay_action().
	 *
	 * No payment method is posted, so an order that reaches the payment step stops at "Invalid payment method".
	 *
	 * @param WC_Order $order     Order to pay.
	 * @param string   $order_key Order key to post.
	 * @return array{redirect: string|null, processed: bool, paid_status: string|null} Where pay_action() redirected, whether it reached the payment step, and the status of the order it went on with.
	 */
	private function run_pay_action( WC_Order $order, string $order_key ): array {
		global $wp;

		$_GET['key']                       = $order_key;
		$_POST['woocommerce_pay']          = '1';
		$_REQUEST['woocommerce-pay-nonce'] = wp_create_nonce( 'woocommerce-pay' );
		$wp->query_vars['order-pay']       = $order->get_id();

		$processed   = false;
		$paid_status = null;
		$on_pay      = function ( $paid_order ) use ( &$processed, &$paid_status ) {
			$processed   = true;
			$paid_status = $paid_order->get_status();
		};
		add_action( 'woocommerce_before_pay_action', $on_pay );

		$customer_billing = array(
			'billing_country'  => WC()->customer->get_billing_country(),
			'billing_state'    => WC()->customer->get_billing_state(),
			'billing_postcode' => WC()->customer->get_billing_postcode(),
			'billing_city'     => WC()->customer->get_billing_city(),
		);
		$ob_level         = ob_get_level();
		$redirect         = null;

		try {
			WC_Form_Handler::pay_action();
		} catch ( RuntimeException $e ) {
			$redirect = $e->getMessage();
		} finally {
			remove_action( 'woocommerce_before_pay_action', $on_pay );
			// pay_action() copies the order's billing location onto the shared customer and leaves its output buffer open.
			WC()->customer->set_props( $customer_billing );
			WC()->customer->save();
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			unset( $wp->query_vars['order-pay'], $_GET['key'], $_POST['woocommerce_pay'], $_REQUEST['woocommerce-pay-nonce'] );
		}

		return array(
			'redirect'    => $redirect,
			'processed'   => $processed,
			'paid_status' => $paid_status,
		);
	}

	/**
	 * Releases order locks this test took, which OrderController otherwise keeps in static state until shutdown.
	 */
	private function release_order_locks(): void {
		$callback = new ReflectionProperty( OrderController::class, 'unlock_orders_on_shutdown' );
		$callback->setAccessible( true );
		$release = $callback->getValue();
		if ( $release ) {
			$release();
		}
	}

	/**
	 * Resets the handled order ID cancel_order() leaves behind so it cannot leak into the next test.
	 */
	private function reset_cancel_order_handled_flag(): void {
		$handled_ids = new ReflectionProperty( WC_Form_Handler::class, 'handled_cancel_order_ids' );
		$handled_ids->setAccessible( true );
		$handled_ids->setValue( null, array() );

		$pending = new ReflectionProperty( WC_Form_Handler::class, 'cancel_order_redirect_pending' );
		$pending->setAccessible( true );
		$pending->setValue( null, false );
	}

	/**
	 * Prepares request globals for the address handler.
	 *
	 * @param string               $address_type Address type.
	 * @param array<string,string> $fields       Unprefixed address fields.
	 */
	private function prepare_address_request( string $address_type, array $fields ): void {
		$prefixed_fields = array();

		foreach ( $fields as $field => $value ) {
			$prefixed_fields[ $address_type . '_' . $field ] = $value;
		}

		$_POST    = array_merge(
			array(
				'action' => 'edit_address',
			),
			$prefixed_fields
		);
		$_REQUEST = array(
			'woocommerce-edit-address-nonce' => wp_create_nonce( 'woocommerce-edit_address' ),
		);
	}

	/**
	 * Dispatches the account-details save handler and expects its success redirect.
	 */
	private function dispatch_account_details_save_expecting_redirect(): void {
		try {
			WC_Form_Handler::save_account_details();
		} catch ( RuntimeException $e ) {
			$this->assertSame(
				wc_get_endpoint_url( 'edit-account', '', wc_get_page_permalink( 'myaccount' ) ),
				$e->getMessage(),
				'Successful account saves should redirect to Account details.'
			);
			return;
		}

		$this->fail( 'Expected save_account_details() to redirect after a successful save.' );
	}

	/**
	 * Dispatches the address handler and expects its success redirect.
	 */
	private function dispatch_address_save_expecting_redirect(): void {
		try {
			WC_Form_Handler::save_address();
		} catch ( RuntimeException $e ) {
			$this->assertSame(
				wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ),
				$e->getMessage(),
				'Successful address saves should redirect to Addresses.'
			);
			return;
		}

		$this->fail( 'Expected save_address() to redirect after a successful save. Notices: ' . wp_json_encode( wc_get_notices() ) );
	}

	/**
	 * Creates the current customer with only one saved address type.
	 *
	 * @param string $address_type Address type to save.
	 * @return WC_Customer
	 */
	private function create_customer_with_address( string $address_type ): WC_Customer {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'copy-address-customer',
				'user_email' => 'copy-address-customer@example.test',
				'role'       => 'customer',
			)
		);
		wp_set_current_user( $user_id );

		$customer = new WC_Customer( $user_id );
		foreach ( self::provide_address_types()[ $address_type ][1] as $field => $value ) {
			$customer->{"set_{$address_type}_{$field}"}( $value );
		}
		$customer->save();

		return $customer;
	}

	/**
	 * Prepares a copy address request for the given target address type.
	 *
	 * @param string $target_type Address type to copy into.
	 */
	private function prepare_copy_address_request( string $target_type ): void {
		$_GET     = array( 'copy-address' => $target_type );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'woocommerce-copy-address-' . $target_type ) );
	}

	/**
	 * Dispatches the copy address handler and expects a redirect, by default back to Addresses.
	 *
	 * @param string $expected_url Expected redirect URL; Addresses when empty.
	 */
	private function dispatch_copy_address_expecting_redirect( string $expected_url = '' ): void {
		try {
			WC_Form_Handler::copy_address();
		} catch ( RuntimeException $e ) {
			$this->assertSame(
				esc_url_raw( $expected_url ? $expected_url : wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ) ),
				$e->getMessage(),
				'Copying an address should redirect to the expected page.'
			);
			return;
		}

		$this->fail( 'Expected copy_address() to redirect. Notices: ' . wp_json_encode( wc_get_notices() ) );
	}

	/**
	 * Gets the edit address form URL that a refused copy redirects to.
	 *
	 * @param string $target_type Address type the copy targeted.
	 * @param string $source_type Address type the copy read from.
	 * @return string
	 */
	private function get_copy_address_form_url( string $target_type, string $source_type ): string {
		return add_query_arg( 'copy-address-from', $source_type, wc_get_endpoint_url( 'edit-address', $target_type, wc_get_page_permalink( 'myaccount' ) ) );
	}

	/**
	 * Renders the edit address form and returns the fields it was given.
	 *
	 * @param string $address_type Address type to edit.
	 * @param string $source_type  Value of the copy-address-from query arg, or an empty string to leave it out.
	 * @return array<string,array<string,mixed>>
	 */
	private function get_edit_address_form_fields( string $address_type, string $source_type ): array {
		$_GET   = $source_type ? array( 'copy-address-from' => $source_type ) : array();
		$fields = array();
		add_filter(
			'woocommerce_address_to_edit',
			function ( $address ) use ( &$fields ) {
				$fields = $address;
				return $address;
			},
			PHP_INT_MAX
		);

		ob_start();
		WC_Shortcode_My_Account::edit_address( $address_type );
		ob_end_clean();

		return $fields;
	}

	/**
	 * @testdox pay_action() names the payment problem: no method on offer, none selected, or one that isn't available.
	 * @testWith [[], "", "Invalid payment method."]
	 *           [["cod"], "", "Please select a payment method."]
	 *           [["cod"], "bacs", "Invalid payment method."]
	 *
	 * @param string[] $available Gateway ids available for the order.
	 * @param string   $posted    The payment method the shopper submitted.
	 * @param string   $expected  Expected error notice.
	 */
	public function test_pay_action_names_the_payment_problem( array $available, string $posted, string $expected ): void {
		global $wp;

		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $customer_id );
		$order = WC_Helper_Order::create_order( $customer_id );
		add_filter(
			'woocommerce_available_payment_gateways',
			function () use ( $available ) {
				return array_intersect_key( WC()->payment_gateways()->payment_gateways(), array_flip( $available ) );
			}
		);

		$_POST['woocommerce_pay']          = '1';
		$_POST['payment_method']           = $posted;
		$_REQUEST['woocommerce-pay-nonce'] = wp_create_nonce( 'woocommerce-pay' );
		$_GET['key']                       = $order->get_order_key();
		$wp->query_vars['order-pay']       = $order->get_id();
		$buffer_level                      = ob_get_level();

		try {
			WC_Form_Handler::pay_action();
		} finally {
			// pay_action() opens an output buffer and leaves it to the page render to close.
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			unset( $wp->query_vars['order-pay'] );
		}

		$this->assertSame( array( $expected ), wp_list_pluck( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * Asserts that a copy was refused: no success notice and the target address is still empty.
	 *
	 * @param int    $customer_id Customer ID.
	 * @param string $target_type Address type the copy targeted.
	 */
	private function assert_copy_address_rejected( int $customer_id, string $target_type ): void {
		$this->assertSame( 'Review the copied address below, then save it.', wc_get_notices( 'notice' )[0]['notice'] ?? null, 'A refused copy should ask the customer to review the edit form.' );
		$this->assertEmpty( wc_get_notices( 'success' ), 'A refused copy should not show a success notice.' );
		$this->assertSame( '', ( new WC_Customer( $customer_id ) )->{"get_{$target_type}_address_1"}(), "The {$target_type} address should not be saved." );
	}

	/**
	 * Registers an additional checkout field for the current test.
	 *
	 * @param array $args Field arguments.
	 */
	private function register_checkout_field( array $args ): void {
		woocommerce_register_additional_checkout_field( $args );
		$this->registered_checkout_fields[] = $args['id'];
	}
}
