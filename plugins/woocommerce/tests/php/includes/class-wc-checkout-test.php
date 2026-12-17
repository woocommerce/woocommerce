<?php
/**
 * Unit tests for the WC_Cart_Test class.
 *
 * @package WooCommerce\Tests\Checkout.
 */

declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\Internal\Customers\NewAccountSession;
use Automattic\WooCommerce\Internal\Customers\NewAccounts;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\Hacks\FunctionsMockerHack;

/**
 * Class WC_Checkout
 */
class WC_Checkout_Test extends \WC_Unit_Test_Case {
	use LoggerSpyTrait;

	/**
	 * The least create_order() needs from a posted classic checkout form, paying by cash on delivery.
	 */
	private const COD_POSTED_DATA = array(
		'payment_method' => WC_Gateway_COD::ID,
		'billing_email'  => 'customer@example.com',
	);

	/**
	 * Shipping fields the get_value tests copy from billing and read back, without the 'shipping_' prefix.
	 */
	private const PREFILLED_SHIPPING_FIELDS = array( 'first_name', 'country', 'state', 'postcode', 'city', 'address_1', 'address_2' );

	/**
	 * A shipping address in New York for Jane, saved to the account.
	 */
	private const SAVED_SHIPPING_ADDRESS = array(
		'shipping_first_name' => 'Jane',
		'shipping_country'    => 'US',
		'shipping_state'      => 'NY',
		'shipping_postcode'   => '11201',
		'shipping_city'       => 'Brooklyn',
		'shipping_address_1'  => '2 Shipping Avenue',
		'shipping_address_2'  => 'Apt 2',
	);

	/**
	 * @var object The system under test.
	 */
	private $sut;

	/**
	 * @var WC_Session|null The session the test base installed, put back after a test swapped in a real handler.
	 */
	private $original_session;

	/**
	 * Runs before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		// phpcs:disable Generic.CodeAnalysis, Squiz.Commenting
		$this->sut = new class() extends WC_Checkout {
			public function validate_posted_data( &$data, &$errors ) {
				return parent::validate_posted_data( $data, $errors );
			}

			public function validate_checkout( &$data, &$errors ) {
				return parent::validate_checkout( $data, $errors );
			}

			public function process_order_without_payment( $order_id ) {
				return parent::process_order_without_payment( $order_id );
			}

			public function process_customer( $data ) {
				parent::process_customer( $data );
			}

			public function update_session( $data ) {
				return parent::update_session( $data );
			}

			public function process_order_for_test( $order_id, $with_payment ) {
				if ( $with_payment ) {
					return parent::process_order_payment( $order_id, WC_Gateway_BACS::ID );
				}

				return parent::process_order_without_payment( $order_id );
			}
		};
		// phpcs:enable Generic.CodeAnalysis, Squiz.Commenting

		// WC()->checkout() is a process-global singleton whose get_checkout_fields() caches the
		// filtered field list on first call and keeps it across tests, so reset it or a test's
		// woocommerce_checkout_fields filter is ignored once an earlier test has populated the cache.
		( function () {
			$this->fields = null;
		} )->call( WC()->checkout() );

		WC()->cart->empty_cart();

		add_filter( 'woocommerce_checkout_registration_enabled', '__return_true' );
	}

	/**
	 * Runs after each test.
	 */
	public function tearDown(): void {
		global $wpdb;

		try {
			$shutdown_callback_property = new ReflectionProperty( OrderController::class, 'unlock_orders_on_shutdown' );
			$shutdown_callback_property->setAccessible( true );
			$shutdown_callback = $shutdown_callback_property->getValue();
			if ( $shutdown_callback ) {
				$shutdown_callback();
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( OrderController::ORDER_LOCK_OPTION_PREFIX ) . '%' ) );

			delete_option( 'woocommerce_calc_taxes' );
			delete_option( 'woocommerce_allowed_countries' );
			delete_option( 'woocommerce_specific_allowed_countries' );

			if ( $this->original_session ) {
				WC()->session           = $this->original_session;
				$this->original_session = null;
			}

			wp_set_current_user( 0 );
			WC()->session->set( 'customer', null );
			WC_Helper_Shipping::delete_simple_flat_rate();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Legacy checkout refuses an order currently locked by another request.
	 */
	public function test_create_order_refuses_locked_awaiting_payment_order(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		$inserted = $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id(),
				'option_value' => number_format( microtime( true ) + 60, 6, '.', '' ),
				'autoload'     => 'no',
			),
			array( '%s', '%s', '%s' )
		);
		$this->assertSame( 1, $inserted, 'The competing request lock should be inserted.' );

		$result = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );

		$this->assertWPError( $result );
		$this->assertSame( 'Your order is still being processed by another request. Please try again.', $result->get_error_message() );
	}

	/**
	 * @testdox Legacy checkout does not resume the order of a new account someone has logged in to, so a logged out retry leaves it with the account.
	 */
	public function test_create_order_does_not_resume_order_of_account_someone_logged_in_to(): void {
		wp_set_current_user( 0 );
		$new_accounts = wc_get_container()->get( NewAccounts::class );
		$customer_id  = $new_accounts->create_account( 'classic-logged-in-elsewhere@example.com' );
		$order        = WC_Helper_Order::create_order( $customer_id );
		$order->set_status( OrderStatus::PENDING );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$new_accounts->link_order_to_account( $order, $customer_id );
		$order->save();
		WC()->session->set( 'order_awaiting_payment', $order->get_id() );
		do_action( 'set_auth_cookie', '', 0, 0, $customer_id, 'auth', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$result = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );

		$this->assertIsInt( $result );
		$this->assertNotSame( $order->get_id(), $result, 'The retry should place a new order.' );
		$this->assertSame( $customer_id, wc_get_order( $order->get_id() )->get_customer_id(), 'The account should keep its order.' );
	}

	/**
	 * @testdox Legacy checkout locks an order after creating it.
	 */
	public function test_create_order_locks_new_order(): void {
		global $wpdb;

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );

		$order_id = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );

		$this->assertIsInt( $order_id, 'Checkout should create an order.' );
		$this->assertNotNull(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
					OrderController::ORDER_LOCK_OPTION_PREFIX . $order_id
				)
			),
			'The newly created order should remain locked for the request.'
		);
	}

	/**
	 * @testdox Legacy checkout verifies lock ownership immediately before payment processing.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $with_payment Whether to exercise the payment-gateway path.
	 */
	public function test_payment_processing_refuses_lost_order_lock( bool $with_payment ): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$this->assertTrue( OrderController::lock_order( $order->get_id(), 0 ), 'The test request should initially own the lock.' );

		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => number_format( microtime( true ) + 120, 6, '.', '' ) ),
			array( 'option_name' => OrderController::ORDER_LOCK_OPTION_PREFIX . $order->get_id() ),
			array( '%s' ),
			array( '%s' )
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Your order is still being processed by another request. Please try again.' );

		$this->sut->process_order_for_test( $order->get_id(), $with_payment );
	}

	/**
	 * Re-type the billing country field, the way a checkout field editor plugin can.
	 *
	 * The filter is tracked with the extra field filters, so tear down removes it.
	 */
	private function retype_billing_country_field(): void {
		$filter = function ( $fields ) {
			$fields['billing']['billing_country']['type'] = 'select';
			return $fields;
		};

		$this->extra_field_filters[] = $filter;

		add_filter( 'woocommerce_checkout_fields', $filter );
	}

	/**
	 * @testdox Classic checkout enforces the merchant's account policy before creating a customer, order or payment.
	 *
	 * @testWith ["no", "no", false, false]
	 *           ["no", "yes", false, true]
	 *           ["yes", "no", false, true]
	 *           ["yes", "yes", false, true]
	 *           ["no", "no", true, true]
	 *           ["no", "no", false, true, true, null]
	 *           ["no", "no", false, true, null, false]
	 *           ["yes", "no", false, false, false, null]
	 *           ["no", "yes", false, false, null, true]
	 *
	 * @param string    $registration_enabled Whether checkout registration is enabled.
	 * @param string    $guest_checkout_enabled Whether guest checkout is enabled.
	 * @param bool      $logged_in Whether the customer is signed in.
	 * @param bool      $allowed Whether checkout can reach customer, order and payment processing.
	 * @param bool|null $filtered_registration_enabled Optional extension override for registration.
	 * @param bool|null $filtered_registration_required Optional extension override for requiring registration.
	 */
	public function test_process_checkout_registration_policy( string $registration_enabled, string $guest_checkout_enabled, bool $logged_in, bool $allowed, ?bool $filtered_registration_enabled = null, ?bool $filtered_registration_required = null ): void {
		remove_filter( 'woocommerce_checkout_registration_enabled', '__return_true' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', $registration_enabled );
		update_option( 'woocommerce_enable_guest_checkout', $guest_checkout_enabled );
		if ( null !== $filtered_registration_enabled ) {
			add_filter( 'woocommerce_checkout_registration_enabled', $filtered_registration_enabled ? '__return_true' : '__return_false' );
		}
		if ( null !== $filtered_registration_required ) {
			add_filter( 'woocommerce_checkout_registration_required', $filtered_registration_required ? '__return_true' : '__return_false' );
		}
		wp_set_current_user( $logged_in ? self::factory()->user->create( array( 'role' => 'customer' ) ) : 0 );
		wc_clear_notices();

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );
		$order = WC_Helper_Order::create_order();
		$order->set_total( 10 );
		$order->save();
		$posted_data = array( 'payment_method' => 'test_gateway' );

		// Isolate this checkout policy from address validation and payment-provider side effects.
		$sut = $this->getMockBuilder( WC_Checkout::class )->onlyMethods(
			array( 'get_posted_data', 'update_session', 'validate_checkout', 'process_customer', 'create_order', 'process_order_payment', 'process_order_without_payment', 'send_ajax_failure_response' )
		)->getMock();
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'get_posted_data' )->willReturn( $posted_data );
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'update_session' );
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'validate_checkout' );
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'process_customer' )->with( $posted_data );
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'create_order' )->with( $posted_data )->willReturn( $order->get_id() );
		$sut->expects( $this->exactly( $allowed ? 1 : 0 ) )->method( 'process_order_payment' )->with( $order->get_id(), 'test_gateway' );
		$sut->expects( $this->never() )->method( 'process_order_without_payment' );

		$before_process   = did_action( 'woocommerce_before_checkout_process' );
		$process          = did_action( 'woocommerce_checkout_process' );
		$original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test request.
		$_REQUEST         = array( 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
		try {
			$sut->process_checkout();
		} finally {
			$_REQUEST = $original_request;
		}

		$this->assertSame( $before_process + 1, did_action( 'woocommerce_before_checkout_process' ), 'Extensions must still see the checkout attempt.' );
		$this->assertSame( $process + ( $allowed ? 1 : 0 ), did_action( 'woocommerce_checkout_process' ), 'Denied checkout must not dispatch processing hooks.' );
		$this->assertSame( $allowed ? 0 : 1, wc_notice_count( 'error' ), 'Only a guest who cannot register or use guest checkout should be denied.' );
		if ( ! $allowed ) {
			$this->assertTrue( wc_has_notice( 'You must be logged in to checkout.', 'error' ), 'The customer should receive the account-policy error.' );
		}
	}

	/**
	 * @testdox Empty-cart requests fire the attempt hook, and forbidden ones get the account-policy error.
	 * @testWith ["yes", true]
	 *           ["no", false]
	 * @param string $guest_checkout Whether guest checkout is enabled.
	 * @param bool   $allowed Whether the account policy allows this request.
	 */
	public function test_empty_cart_preparation_hook_policy( string $guest_checkout, bool $allowed ): void {
		remove_filter( 'woocommerce_checkout_registration_enabled', '__return_true' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		update_option( 'woocommerce_enable_guest_checkout', $guest_checkout );
		wp_set_current_user( 0 );
		wc_clear_notices();
		WC()->cart->empty_cart();
		$sut = $this->getMockBuilder( WC_Checkout::class )->onlyMethods( array( 'get_posted_data', 'send_ajax_failure_response' ) )->getMock();
		$sut->expects( $this->never() )->method( 'get_posted_data' );
		$before_process   = did_action( 'woocommerce_before_checkout_process' );
		$original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test request.
		$_REQUEST         = array( 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
		try {
			$sut->process_checkout();
		} finally {
			$_REQUEST = $original_request;
		}
		$this->assertSame( $before_process + 1, did_action( 'woocommerce_before_checkout_process' ) );
		$this->assertSame( ! $allowed, wc_has_notice( 'You must be logged in to checkout.', 'error' ) );
	}

	/**
	 * @testdox Posted createaccount cannot enable registration when the merchant has disabled it.
	 *
	 * @testWith ["no", 0]
	 *           ["yes", 1]
	 *
	 * @param string $registration_enabled Whether checkout registration is enabled.
	 * @param int    $expected_createaccount Expected sanitized account-creation choice.
	 */
	public function test_get_posted_data_honors_registration_setting( string $registration_enabled, int $expected_createaccount ): void {
		remove_filter( 'woocommerce_checkout_registration_enabled', '__return_true' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', $registration_enabled );
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		wp_set_current_user( 0 );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request.
		$_POST         = array( 'createaccount' => '1' );
		try {
			$posted_data = $this->sut->get_posted_data();
		} finally {
			$_POST = $original_post;
		}

		$this->assertSame( $expected_createaccount, $posted_data['createaccount'], 'Submitted form data must respect the effective registration setting.' );
	}

	/**
	 * Register an extra checkout field in an arbitrary fieldset, the way checkout field editor plugins do.
	 *
	 * Can be called more than once per test.
	 *
	 * @param string $fieldset_key Fieldset the field belongs to.
	 * @param string $key          Field key.
	 * @param array  $field        Field definition.
	 */
	private function register_extra_checkout_field( $fieldset_key, $key, $field ) {
		$extra_field_filter = function ( $fields ) use ( $fieldset_key, $key, $field ) {
			$fields[ $fieldset_key ][ $key ] = $field;

			return $fields;
		};

		add_filter( 'woocommerce_checkout_fields', $extra_field_filter );
	}

	/**
	 * @testdox 'validate_posted_data' adds errors for non-existing billing/shipping countries.
	 *
	 * @testWith [true, true]
	 *           [false, false]
	 *
	 * @param bool $ship_to_different_address True to simulate shipping to a different address than the billing address.
	 * @param bool $expect_error_message_for_shipping_country True to expect an error to be generated for the shipping country.
	 */
	public function test_validate_posted_data_adds_error_for_non_existing_country( $ship_to_different_address, $expect_error_message_for_shipping_country ) {
		$data = array(
			'billing_country'           => 'XX',
			'shipping_country'          => 'YY',
			'ship_to_different_address' => $ship_to_different_address,
		);

		add_filter(
			'woocommerce_cart_needs_shipping_address',
			function () {
				return true;
			}
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEquals( "'XX' is not a valid country code.", $errors->get_error_message( 'billing_country_validation' ) );
		$this->assertEquals(
			$expect_error_message_for_shipping_country ? "'YY' is not a valid country code." : '',
			$errors->get_error_message( 'shipping_country_validation' )
		);
	}

	/**
	 * @testdox the customer notes are correctly sanitized.
	 */
	public function test_order_notes() {
		$data = array(
			'ship_to_different_address' => false,
			'order_comments'            => '<a href="http://attackerpage.com/csrf.html">This text should not save inside an anchor.</a><script>alert("alert")</script>',
			'payment_method'            => WC_Gateway_BACS::ID,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );
		$result = $this->sut->create_order( $data );

		$content = wc_get_template_html(
			'order/order-details.php',
			array(
				'order_id'       => $result,
				'show_downloads' => false,
			)
		);
		$this->assertStringNotContainsString( '<a href="http://attackerpage.com/csrf.html">', $content );
		$this->assertStringNotContainsString( '<script>', $content );
		$this->assertStringContainsString( 'This text should not save inside an anchor.', $content );
	}

	/**
	 * @testdox Checkout refuses to complete a cancelled unpaid non-zero order without payment.
	 */
	public function test_process_order_without_payment_rejects_cancelled_unpaid_non_zero_order(): void {
		$order = wc_create_order();
		$order->set_total( 10 );
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		try {
			$this->sut->process_order_without_payment( $order->get_id() );
			$this->fail( 'Checkout should not complete a cancelled unpaid non-zero order without payment.' );
		} catch ( Exception $exception ) {
			$this->assertSame( 'This order cannot be completed without payment. Please try again.', $exception->getMessage() );
		}

		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::CANCELLED, $reloaded_order->get_status(), 'The order status should not change.' );
		$this->assertNull( $reloaded_order->get_date_paid(), 'The order should not be marked paid.' );
	}

	/**
	 * @testdox Checkout allows extensions to complete a pending non-zero order without payment.
	 */
	public function test_process_order_without_payment_allows_pending_non_zero_order(): void {
		$order = wc_create_order();
		$order->set_total( 10 );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		add_filter(
			'woocommerce_checkout_no_payment_needed_redirect',
			function () {
				throw new RuntimeException( 'Stop the test before checkout sends its redirect.' );
			}
		);

		try {
			$this->sut->process_order_without_payment( $order->get_id() );
			$this->fail( 'Checkout should reach its no-payment redirect.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Stop the test before checkout sends its redirect.', $exception->getMessage() );
		}

		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertTrue( $reloaded_order->is_paid(), 'The intentionally payment-free order should be completed.' );
		$this->assertNotNull( $reloaded_order->get_date_paid(), 'The intentionally payment-free order should have a paid date.' );
	}

	/**
	 * @testdox A logged in customer's cart stays empty after a zero-total order instead of coming back from the saved cart.
	 */
	public function test_process_order_without_payment_clears_logged_in_customers_saved_cart(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		$order = wc_create_order();
		$order->save();

		add_filter(
			'woocommerce_checkout_no_payment_needed_redirect',
			function () {
				throw new RuntimeException( 'Stop the test before checkout sends its redirect.' );
			}
		);

		try {
			$this->sut->process_order_without_payment( $order->get_id() );
			$this->fail( 'Checkout should reach its no-payment redirect.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'Stop the test before checkout sends its redirect.', $exception->getMessage() );
		}

		// Load the cart the way the order received page does on the next request.
		WC()->cart->get_cart_from_session();

		$this->assertTrue( WC()->cart->is_empty(), 'The purchased items should not be restored from the saved cart.' );
	}

	/**
	 * @testdox A logged in customer's VAT exemption should survive checkout saving their account.
	 */
	public function test_process_customer_keeps_logged_in_customer_vat_exemption(): void {
		$customer_id = WC_Helper_Customer::create_customer( 'classic_vat_exempt', 'password', 'classic-vat-exempt@example.com' )->get_id();
		// Backdate the account so checkout's save gives it a newer timestamp than the session.
		update_user_meta( $customer_id, 'last_update', time() - MINUTE_IN_SECONDS );
		wp_set_current_user( $customer_id );
		WC()->session->init();

		WC()->customer = new WC_Customer( $customer_id, true );
		WC()->customer->set_is_vat_exempt( true );
		WC()->customer->save();

		$this->sut->process_customer(
			array(
				'billing_first_name' => 'Classic',
				'billing_address_1'  => '456 Classic Road',
				'billing_email'      => 'classic-vat-exempt@example.com',
			)
		);

		// The session customer is saved on shutdown in a real request.
		WC()->customer->save();

		$reloaded_customer = new WC_Customer( $customer_id, true );
		$this->assertTrue( $reloaded_customer->get_is_vat_exempt(), 'VAT exemption should survive the account save so a retry is not charged tax.' );
		$this->assertSame( '456 Classic Road', $reloaded_customer->get_billing_address_1(), 'The address should come from the saved account.' );
	}


	/**
	 * @testdox An email that already has an account offers a login and a link to set a password, because a new account may not have one yet.
	 */
	public function test_process_customer_existing_email_offers_password_link(): void {
		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		self::factory()->user->create(
			array(
				'user_email' => 'classic-existing@example.com',
				'role'       => 'customer',
			)
		);

		try {
			$this->sut->process_customer(
				array(
					'createaccount' => 1,
					'billing_email' => 'classic-existing@example.com',
				)
			);
			$this->fail( 'Checkout should refuse an email that already has an account.' );
		} catch ( Exception $e ) {
			$this->assertStringContainsString( 'class="showlogin"', $e->getMessage(), 'The message should offer a login.' );
			$this->assertStringContainsString( esc_url( wp_lostpassword_url() ), $e->getMessage(), 'The message should link to the lost password page.' );
		}
	}

	/**
	 * @testdox The order placed with a new account records that it created the account, so the order received page works in any session.
	 */
	public function test_create_order_marks_order_that_created_the_account(): void {
		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$data = array(
			'createaccount'  => 1,
			'billing_email'  => 'classic-marked@example.com',
			'payment_method' => WC_Gateway_BACS::ID,
		);

		try {
			$this->sut->process_customer( $data );
			$order_id = $this->sut->create_order( $data );
		} finally {
			// Checkout makes the visitor logged out again before payment, which is when the order is next checked.
			wc_get_container()->get( NewAccountSession::class )->reset_current_user_before_payment();
			WC()->cart->empty_cart();
			// The session object is shared across tests and the base class does not reset its data.
			WC()->session->set( 'new_account', null );
		}

		$customer = get_user_by( 'email', 'classic-marked@example.com' );
		$this->assertIsInt( $order_id, 'Checkout should create an order.' );
		$this->assertInstanceOf( WP_User::class, $customer, 'The account should be created.' );
		$order = wc_get_order( $order_id );
		$this->assertSame( $customer->ID, $order->get_customer_id(), 'The order should belong to the new account.' );
		$this->assertTrue( wc_get_container()->get( NewAccounts::class )->is_new_account_order( $order ), 'The order should record that it created the account.' );
	}

	/**
	 * @testdox After an account is created with a chosen username, the form reloads on failure and stops asking for the username.
	 */
	public function test_chosen_username_reloads_form_and_is_not_asked_for_again(): void {
		wp_set_current_user( 0 );
		update_option( 'woocommerce_registration_generate_username', 'no' );
		WC()->session->set( 'new_account', null );

		$this->sut->process_customer(
			array(
				'createaccount'    => 1,
				'billing_email'    => 'classic-username@example.com',
				'account_username' => 'classic-username',
			)
		);
		// The reloaded form is for a logged out visitor.
		wc_get_container()->get( NewAccountSession::class )->reset_current_user_before_payment();
		$this->sut->__set( 'checkout_fields', null );

		try {
			$this->assertTrue( WC()->session->get( 'reload_checkout' ), 'The form should reload if the payment fails.' );
			$this->assertArrayNotHasKey( 'account_username', (array) $this->sut->get_checkout_fields( 'account' ), 'The username cannot change, so it should not be asked for again.' );
		} finally {
			// The session object is shared across tests and the base class does not reset its data.
			WC()->session->set( 'new_account', null );
			WC()->session->set( 'reload_checkout', null );
		}
	}


	/**
	 * @testdox the customer notes can have linebreaks.
	 */
	public function test_order_notes_linebreaks() {
		$data = array(
			'ship_to_different_address' => false,
			'order_comments'            => 'A string' . PHP_EOL . 'with linebreaks' . PHP_EOL . 'in it.',
			'payment_method'            => WC_Gateway_BACS::ID,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );
		$result = $this->sut->create_order( $data );

		$content = wc_get_template_html(
			'order/order-details.php',
			array(
				'order_id'       => $result,
				'show_downloads' => false,
			)
		);
		// The preg_replace is necessary because the template outputs a lot of whitespace, we can just make sure the <br /> tags are there as the other whitespace doesn't matter.
		$this->assertMatchesRegularExpression( '~A string<br\s*/?>with linebreaks<br\s*/?>in it\.~', preg_replace( '/[\t\n\r]+/', '', $content ) );
	}

	/**
	 * @testdox 'validate_posted_data' doesn't add errors for existing billing/shipping countries.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $ship_to_different_address True to simulate shipping to a different address than the billing address.
	 */
	public function test_validate_posted_data_does_not_add_error_for_existing_country( $ship_to_different_address ) {
		$data = array(
			'billing_country'           => 'ES',
			'shipping_country'          => 'ES',
			'ship_to_different_address' => $ship_to_different_address,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty( $errors->get_error_message( 'billing_country_validation' ) );
		$this->assertEmpty( $errors->get_error_message( 'shipping_country_validation' ) );
	}

	/**
	 * @testdox 'validate_posted_data' doesn't add errors for empty billing/shipping countries.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $ship_to_different_address True to simulate shipping to a different address than the billing address.
	 */
	public function test_validate_posted_data_does_not_add_error_for_empty_country( $ship_to_different_address ) {
		$data = array(
			'billing_country'           => '',
			'shipping_country'          => '',
			'ship_to_different_address' => $ship_to_different_address,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty( $errors->get_error_message( 'billing_country_validation' ) );
		$this->assertEmpty( $errors->get_error_message( 'shipping_country_validation' ) );
	}

	/**
	 * @testdox 'validate_posted_data' skips the required check only for fields whose locale hidden flag is exactly true.
	 *
	 * @testWith [true, false]
	 *           [false, true]
	 *           ["yes", true]
	 *           [1, true]
	 *
	 * @param mixed $hidden                Value of the locale's hidden flag for the postcode field.
	 * @param bool  $expect_required_error Whether a required-field error is expected.
	 */
	public function test_validate_posted_data_skips_required_check_for_hidden_fields( $hidden, $expect_required_error ) {
		$locale_filter = function ( $locale ) use ( $hidden ) {
			$locale['ES']['postcode']['hidden'] = $hidden;
			return $locale;
		};
		add_filter( 'woocommerce_get_country_locale', $locale_filter );
		WC()->countries->locale   = array();
		$_POST['billing_country'] = 'ES';

		$data   = array(
			'billing_country'           => 'ES',
			'billing_postcode'          => '',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$required_error = $errors->get_error_message( 'billing_postcode_required' );
		if ( $expect_required_error ) {
			$this->assertNotEmpty( $required_error, 'Fields not hidden with exactly true should still trigger a required-field error.' );
		} else {
			$this->assertEmpty( $required_error, 'Hidden fields should not trigger a required-field error.' );
		}
	}

	/**
	 * @testdox 'validate_posted_data' reports a required field error, and doesn't throw, for an empty phone field in a fieldset without a country.
	 *
	 * @testWith ["order"]
	 *           ["custom"]
	 *
	 * @param string $fieldset_key The fieldset the phone field belongs to.
	 */
	public function test_validate_posted_data_does_not_throw_for_empty_phone_field_without_a_country( $fieldset_key ) {
		$this->register_extra_checkout_field(
			$fieldset_key,
			'extra_phone',
			array(
				'label'    => 'Phone number',
				'validate' => array( 'phone' ),
				'required' => true,
			)
		);

		$data = array(
			'ship_to_different_address' => false,
			'extra_phone'               => '',
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEquals(
			'<strong>Phone number</strong> is a required field.',
			$errors->get_error_message( 'extra_phone_required' ),
			'An empty required phone field should be reported as missing, not blow up while resolving the country.'
		);
		$this->assertEmpty( $errors->get_error_message( 'extra_phone_validation' ) );
	}

	/**
	 * @testdox 'validate_posted_data' validates a phone field in a fieldset without a country, without country specific rules.
	 *
	 * @testWith ["not a phone number", true]
	 *           ["+34 600 000 000", false]
	 *
	 * @param string $phone        The posted phone number.
	 * @param bool   $expect_error True to expect a validation error for the phone field.
	 */
	public function test_validate_posted_data_validates_phone_field_in_order_fieldset( $phone, $expect_error ) {
		$this->register_extra_checkout_field(
			'order',
			'order_phone',
			array(
				'label'    => 'Phone number',
				'validate' => array( 'phone' ),
			)
		);

		$data = array(
			'ship_to_different_address' => false,
			'order_phone'               => $phone,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEquals(
			$expect_error ? '<strong>Phone number</strong> is not a valid phone number.' : '',
			$errors->get_error_message( 'order_phone_validation' )
		);
	}

	/**
	 * @testdox 'validate_posted_data' validates a postcode field in a fieldset without a country, without country specific rules.
	 *
	 * 'ABCDE' is deliberately valid only without a country: it passes the country agnostic check but fails the
	 * store's own base country rules, so this fails if the fieldset ever resolves to a real country.
	 *
	 * @testWith ["INVALID!", true]
	 *           ["ABCDE", false]
	 *
	 * @param string $postcode     The posted postcode.
	 * @param bool   $expect_error True to expect a validation error for the postcode field.
	 */
	public function test_validate_posted_data_validates_postcode_field_in_order_fieldset( $postcode, $expect_error ) {
		$this->register_extra_checkout_field(
			'order',
			'order_postcode',
			array(
				'label'    => 'Delivery postcode',
				'validate' => array( 'postcode' ),
			)
		);

		$data = array(
			'ship_to_different_address' => false,
			'order_postcode'            => $postcode,
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEquals(
			$expect_error ? '<strong>Delivery postcode</strong> is not a valid postcode / ZIP.' : '',
			$errors->get_error_message( 'order_postcode_validation' )
		);
	}

	/**
	 * @testdox 'validate_posted_data' skips state validation, and doesn't throw, for a state field in a fieldset without a country.
	 */
	public function test_validate_posted_data_does_not_throw_for_state_field_in_order_fieldset() {
		$this->register_extra_checkout_field(
			'order',
			'order_state',
			array(
				'label'    => 'Delivery state',
				'validate' => array( 'state' ),
			)
		);

		$data = array(
			'ship_to_different_address' => false,
			'order_state'               => 'Not a real state',
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty( $errors->get_error_message( 'order_state_validation' ) );
	}

	/**
	 * @testdox 'validate_posted_data' ignores customer getters that only match a fieldset key by accident.
	 *
	 * 'WC_Customer::get_default_country()' is public, so looking the getter up from the fieldset key made a
	 * fieldset named 'default' validate against the store's base country and emit a deprecation notice.
	 * 'ABCDE' passes the country agnostic postcode check but fails the store's base country rules.
	 */
	public function test_validate_posted_data_ignores_incidentally_matching_customer_getters() {
		$this->register_extra_checkout_field(
			'default',
			'default_postcode',
			array(
				'label'    => 'Default postcode',
				'validate' => array( 'postcode' ),
			)
		);

		$data = array(
			'ship_to_different_address' => false,
			'default_postcode'          => 'ABCDE',
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty(
			$errors->get_error_message( 'default_postcode_validation' ),
			"Only billing and shipping have a country, so the 'default' fieldset must not resolve to one."
		);
	}

	/**
	 * @testdox 'validate_posted_data' doesn't throw when the customer object isn't set up yet.
	 *
	 * 'WC()->customer' is null until 'WC_Woocommerce::initialize_cart()' runs, and 'validate_posted_data'
	 * has to survive that. 'ABCDE' passes the country agnostic postcode check but fails the store's base
	 * country rules, so this also pins that no country is assumed when the customer can't supply one.
	 */
	public function test_validate_posted_data_does_not_throw_without_a_customer_object() {
		WC()->customer = null;

		$data = array(
			'ship_to_different_address' => false,
			'billing_postcode'          => 'ABCDE',
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty(
			$errors->get_error_message( 'billing_postcode_validation' ),
			'Without a customer object there is no country to validate against.'
		);
	}

	/**
	 * @testdox 'validate_posted_data' prefers the posted country over the one stored on the customer.
	 */
	public function test_validate_posted_data_prefers_the_posted_country() {
		WC()->customer->set_billing_country( 'GB' );

		$data = array(
			'ship_to_different_address' => false,
			'billing_country'           => 'US',
			'billing_postcode'          => '12345',
		);

		$errors = new WP_Error();

		$this->sut->validate_posted_data( $data, $errors );

		$this->assertEmpty(
			$errors->get_error_message( 'billing_postcode_validation' ),
			"'12345' is a valid US postcode, so the posted country must win over the customer's GB country."
		);
	}

	/**
	 * @testdox 'validate_posted_data' still falls back to the customer country for billing and shipping fields.
	 *
	 * @testWith ["billing", "GB", true]
	 *           ["billing", "US", false]
	 *           ["shipping", "GB", true]
	 *           ["shipping", "US", false]
	 *
	 * @param string $fieldset_key     The fieldset holding the postcode field.
	 * @param string $customer_country The country stored on the customer object.
	 * @param bool   $expect_error     True to expect a validation error for the postcode field.
	 */
	public function test_validate_posted_data_falls_back_to_the_customer_country( $fieldset_key, $customer_country, $expect_error ) {
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );

		WC()->customer->set_billing_country( $customer_country );
		WC()->customer->set_shipping_country( $customer_country );

		// The country is deliberately not posted, so it has to be resolved from the customer object.
		$data = array(
			'ship_to_different_address' => true,
			$fieldset_key . '_postcode' => '12345',
		);

		$errors = new WP_Error();

		try {
			$this->sut->validate_posted_data( $data, $errors );
		} finally {
			remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		}

		$this->assertEquals(
			$expect_error,
			! empty( $errors->get_error_message( $fieldset_key . '_postcode_validation' ) ),
			"'12345' should " . ( $expect_error ? 'not ' : '' ) . "be accepted as a {$customer_country} postcode."
		);
	}

	/**
	 * @testdox 'get_posted_data' respects the selected shipping address.
	 *
	 * @testWith [null, false]
	 *           ["0", false]
	 *           ["1", true]
	 *
	 * @param string|null $posted_value              Raw posted 'ship_to_different_address' value, or null to omit the field.
	 * @param bool        $ship_to_different_address Whether a separate shipping address is expected to be selected.
	 */
	public function test_get_posted_data_respects_shipping_address_selection( $posted_value, $ship_to_different_address ) {
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );

		$posted_data = array(
			'woocommerce-process-checkout-nonce' => 'test-nonce',
			'billing_first_name'                 => 'Billing',
			'billing_last_name'                  => 'Customer',
			'billing_company'                    => 'Billing Company',
			'billing_address_1'                  => '123 Billing Street',
			'billing_address_2'                  => 'Suite 4',
			'billing_city'                       => 'Billington',
			'billing_postcode'                   => '12345',
			'billing_country'                    => 'US',
			'billing_state'                      => 'CA',
			'shipping_first_name'                => 'Hidden',
			'shipping_last_name'                 => 'Autofill',
			'shipping_company'                   => 'Hidden Company',
			'shipping_address_1'                 => '999 Hidden Street',
			'shipping_address_2'                 => 'Hidden Suite',
			'shipping_city'                      => 'Hidden City',
			'shipping_postcode'                  => '99999',
			'shipping_country'                   => 'CA',
			'shipping_state'                     => 'BC',
		);
		if ( null !== $posted_value ) {
			$posted_data['ship_to_different_address'] = $posted_value;
		}

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Test cleanup restores the raw original request data.
		$_POST         = $posted_data;

		try {
			$data = $this->sut->get_posted_data();
		} finally {
			$_POST = $original_post;
			remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		}

		$this->assertSame( $ship_to_different_address, $data['ship_to_different_address'] );
		$expected_address_type = $ship_to_different_address ? 'shipping' : 'billing';

		foreach ( array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state' ) as $field ) {
			$this->assertArrayHasKey( 'shipping_' . $field, $data, "Shipping {$field} should be present after checkout normalization." );
			$this->assertSame(
				$posted_data[ $expected_address_type . '_' . $field ],
				$data[ 'shipping_' . $field ],
				"Shipping {$field} should use the {$expected_address_type} {$field} value."
			);
		}
	}

	/**
	 * @testdox 'get_posted_data' converts posted state names to state codes.
	 *
	 * @testWith ["Hawaii", "HI"]
	 *           ["hawaii", "HI"]
	 *           ["California", "CA"]
	 *           ["ıL", "IL"]
	 *           ["HI", "HI"]
	 *
	 * @param string $posted_state   Posted state value.
	 * @param string $expected_state Expected state code.
	 */
	public function test_get_posted_data_converts_state_names_to_codes( string $posted_state, string $expected_state ): void {
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'woocommerce-process-checkout-nonce' => 'test-nonce',
			'billing_country'                    => 'US',
			'billing_state'                      => $posted_state,
			'ship_to_different_address'          => '1',
			'shipping_country'                   => 'US',
			'shipping_state'                     => $posted_state,
		);

		try {
			$data = $this->sut->get_posted_data();
		} finally {
			$_POST = $original_post;
			remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		}

		$this->assertSame( $expected_state, $data['billing_state'], 'The billing state should be a state code before totals are calculated.' );
		$this->assertSame( $expected_state, $data['shipping_state'], 'The shipping state should be a state code before totals are calculated.' );
	}

	/**
	 * @testdox 'get_posted_data' leaves an unknown state to be refused by 'validate_posted_data'.
	 */
	public function test_get_posted_data_keeps_unknown_state_invalid(): void {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'woocommerce-process-checkout-nonce' => 'test-nonce',
			'billing_country'                    => 'US',
			'billing_state'                      => 'Nowhere',
		);

		try {
			$data = $this->sut->get_posted_data();
		} finally {
			$_POST = $original_post;
		}

		$errors = new WP_Error();
		$this->sut->validate_posted_data( $data, $errors );

		$this->assertNotEmpty( $errors->get_error_message( 'billing_state_validation' ), 'A value that is neither a state code nor a state name should still be refused.' );
	}

	/**
	 * @testdox Checkout charges the state shipping zone rate when the state name is posted instead of its code.
	 *
	 * @testWith ["HI"]
	 *           ["Hawaii"]
	 *           ["hawaii"]
	 *
	 * @param string $posted_state Posted billing state.
	 */
	public function test_update_session_uses_state_shipping_zone_for_posted_state_name( string $posted_state ): void {
		$shipping_was_enabled     = WC()->shipping()->enabled;
		WC()->shipping()->enabled = true;
		$zones                    = array();

		try {
			$zones[] = $this->create_flat_rate_zone( 1, 'US:HI', 'state', '60' );
			$zones[] = $this->create_flat_rate_zone( 2, 'US', 'country', '5' );

			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$data = $this->post_checkout_and_update_session( $posted_state );
		} finally {
			foreach ( $zones as $zone ) {
				foreach ( $zone->get_shipping_methods() as $method ) {
					delete_option( 'woocommerce_flat_rate_' . $method->get_instance_id() . '_settings' );
				}
				$zone->delete();
			}
			WC_Cache_Helper::get_transient_version( 'shipping', true );
			WC()->shipping()->enabled = $shipping_was_enabled;
		}

		$this->assertSame( 'HI', $data['billing_state'], 'The order should be saved with the state code.' );
		$this->assertSame( 60.0, (float) WC()->cart->get_shipping_total(), 'The Hawaii zone rate should be charged.' );
	}

	/**
	 * @testdox Checkout charges the state tax rate when the state name is posted instead of its code.
	 *
	 * @testWith ["CA", "CA"]
	 *           ["CA", "California"]
	 *           ["IL", "IL"]
	 *           ["IL", "Illinois"]
	 *           ["IL", "ıL"]
	 *
	 * @param string $rate_state   State the tax rate is limited to.
	 * @param string $posted_state Posted billing state.
	 */
	public function test_update_session_uses_state_tax_rate_for_posted_state_name( string $rate_state, string $posted_state ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		WC()->customer->set_is_vat_exempt( false );

		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => $rate_state,
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'State tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '0',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		try {
			$product = WC_Helper_Product::create_simple_product();
			WC()->cart->add_to_cart( $product->get_id(), 1 );

			$data = $this->post_checkout_and_update_session( $posted_state );
		} finally {
			WC_Tax::_delete_tax_rate( $tax_rate_id );
		}

		$this->assertSame( $rate_state, $data['billing_state'], 'The order should be saved with the state code.' );
		$this->assertEqualsWithDelta( 1.0, (float) WC()->cart->get_cart_contents_tax(), 0.001, 'The state tax rate should be charged.' );
	}

	/**
	 * Create a shipping zone with a single flat rate.
	 *
	 * @param int    $order    Zone order.
	 * @param string $location Zone location code.
	 * @param string $type     Zone location type.
	 * @param string $cost     Flat rate cost.
	 * @return WC_Shipping_Zone
	 */
	private function create_flat_rate_zone( int $order, string $location, string $type, string $cost ): WC_Shipping_Zone {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( $location );
		$zone->set_zone_order( $order );
		$zone->add_location( $location, $type );
		$zone->save();

		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		update_option(
			'woocommerce_flat_rate_' . $instance_id . '_settings',
			array(
				'enabled'    => 'yes',
				'title'      => 'Flat rate',
				'tax_status' => 'none',
				'cost'       => $cost,
			)
		);

		WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->load_shipping_methods();

		return $zone;
	}

	/**
	 * Post a guest checkout with a US billing address and update the session from it, like 'process_checkout' does.
	 *
	 * @param string $posted_state Posted billing state.
	 * @return array Posted data.
	 */
	private function post_checkout_and_update_session( string $posted_state ): array {
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'woocommerce-process-checkout-nonce' => 'test-nonce',
			'billing_first_name'                 => 'Test',
			'billing_last_name'                  => 'Shopper',
			'billing_address_1'                  => '1 Main Street',
			'billing_city'                       => 'Springfield',
			'billing_postcode'                   => '12345',
			'billing_country'                    => 'US',
			'billing_state'                      => $posted_state,
			'billing_phone'                      => '5555555555',
			'billing_email'                      => 'shopper@example.com',
			'payment_method'                     => 'cod',
		);

		try {
			$data = $this->sut->get_posted_data();
			$this->sut->update_session( $data );
		} finally {
			$_POST = $original_post;
		}

		return $data;
	}

	/**
	 * @testdox 'validate_checkout' adds a "We don't ship to country X" error but only if the country exists.
	 *
	 * @testWith [ "XX", false ]
	 *           [ "JP", true ]
	 *
	 * @param string $country The billing/shipping country.
	 * @param bool   $expect_we_dont_ship_error True to expect a "We don't ship to X" error.
	 */
	public function test_validate_checkout_adds_we_dont_ship_error_only_if_country_exists( $country, $expect_we_dont_ship_error ) {
		add_filter(
			'woocommerce_countries_allowed_countries',
			function () {
				return array( 'ES' );
			}
		);

		add_filter(
			'woocommerce_cart_needs_shipping',
			function () {
				return true;
			}
		);

		add_filter(
			'wc_shipping_enabled',
			function () {
				return true;
			}
		);

		FunctionsMockerHack::add_function_mocks(
			array(
				'wc_get_shipping_method_count' => function ( $include_legacy = false, $enabled_only = false ) {
					return 1;
				},
			)
		);

		$data = array(
			'billing_country'           => $country,
			'shipping_country'          => $country,
			'ship_to_different_address' => false,
		);

		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertEquals(
			$expect_we_dont_ship_error ? 'Unfortunately, <strong>we do not ship to Japan</strong>. Please enter an alternative shipping address.' : '',
			$errors->get_error_message( 'shipping' )
		);
	}

	/**
	 * @testdox 'validate_checkout' refuses a shippable order when hidden shipping costs leave the cart without a shipping package.
	 */
	public function test_validate_checkout_refuses_order_without_shipping_package_when_costs_need_an_address(): void {
		$remove_billing_address = static function ( $fields ) {
			unset( $fields['billing']['billing_city'], $fields['billing']['billing_address_1'], $fields['billing']['billing_postcode'] );
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $remove_billing_address );
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		WC_Helper_Shipping::create_simple_flat_rate( 8 );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		WC()->customer->set_shipping_location( 'US', 'NY', '10001', "O'Fallon" );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'The order review should show a shipping rate once the cart calculator address is set.' );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Shopper',
			'billing_phone'      => '5555555555',
			'billing_email'      => 'shopper@example.com',
			'billing_country'    => 'US',
			'billing_state'      => 'NY',
			'payment_method'     => 'cod',
		);

		try {
			$data = $this->sut->get_posted_data();
			$this->sut->update_session( $data );

			$errors = new WP_Error();
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			$_POST = $original_post;
			remove_filter( 'woocommerce_checkout_fields', $remove_billing_address );
			delete_option( 'woocommerce_shipping_cost_requires_address' );
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertFalse( WC()->cart->has_calculated_shipping(), 'Placing the order blanks the shipping address, so shipping is no longer calculated.' );
		$this->assertSame(
			'Please enter an address to continue.',
			$errors->get_error_message( 'shipping' ),
			'Checkout must not accept a shippable order that has no shipping package.'
		);
	}

	/**
	 * @testdox 'validate_checkout' charges shipping when shipping is forced to billing and the removed billing fields are the only missing address parts.
	 *
	 * @testWith [ "10001", "O'Fallon" ]
	 *           [ "", "" ]
	 *
	 * @param string $calculator_postcode Postcode entered in the cart shipping calculator, or empty when the shopper went straight to checkout.
	 * @param string $calculator_city     City entered in the cart shipping calculator.
	 */
	public function test_validate_checkout_accepts_forced_billing_order_when_removed_billing_fields_are_missing( string $calculator_postcode, string $calculator_city ): void {
		$remove_billing_address = static function ( $fields ) {
			unset( $fields['billing']['billing_city'], $fields['billing']['billing_address_1'], $fields['billing']['billing_postcode'] );
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $remove_billing_address );
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		update_option( 'woocommerce_ship_to_destination', 'billing_only' );
		WC_Helper_Shipping::create_simple_flat_rate( 8 );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_shipping_location( 'US', 'NY', $calculator_postcode, $calculator_city );
		WC()->cart->calculate_totals();

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Shopper',
			'billing_phone'      => '5555555555',
			'billing_email'      => 'shopper@example.com',
			'billing_country'    => 'US',
			'billing_state'      => 'NY',
			'shipping_method'    => array( 'flat_rate' ),
			'payment_method'     => 'cod',
		);

		try {
			$data = $this->sut->get_posted_data();
			$this->sut->update_session( $data );

			$errors = new WP_Error();
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			$_POST = $original_post;
			remove_filter( 'woocommerce_checkout_fields', $remove_billing_address );
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'Shipping should be calculated from the country and state the shopper was asked for.' );
		$this->assertSame( '', $errors->get_error_message( 'shipping' ), 'The order must not be blocked for an address field the store does not show.' );
		$this->assertSame( 8.0, (float) WC()->cart->get_shipping_total(), 'The order must be charged the shipping rate.' );
	}

	/**
	 * @testdox 'update_session' keeps only posted shipping rates that are listed for their package key.
	 */
	public function test_update_session_ignores_posted_shipping_rates_that_are_not_listed(): void {
		WC_Helper_Shipping::create_simple_flat_rate( 8 );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Shopper',
			'billing_phone'      => '5555555555',
			'billing_email'      => 'shopper@example.com',
			'billing_country'    => 'US',
			'billing_state'      => 'NY',
			'billing_postcode'   => '10001',
			'billing_city'       => 'New York',
			'billing_address_1'  => '1 Main St',
			'shipping_method'    => array(
				0       => 'local_pickup',
				'extra' => 'local_pickup',
			),
			'payment_method'     => 'cod',
		);

		try {
			$this->sut->update_session( $this->sut->get_posted_data() );
		} finally {
			$_POST = $original_post;
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$chosen_methods = WC()->session->get( 'chosen_shipping_methods' );

		$this->assertArrayNotHasKey( 'extra', $chosen_methods, 'A posted choice for a key with no listed rates must not be saved.' );
		$this->assertSame( 'legacy_flat_rate', $chosen_methods[0], 'A posted rate that is not listed must not replace the listed rate.' );
	}

	/**
	 * @testdox 'update_session' taxes the posted shipping rate at the posted address when a pickup rate was chosen before and the item taxes do not change with the address.
	 */
	public function test_update_session_taxes_posted_shipping_rate_at_posted_address(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_shipping_tax_class', '' );

		foreach ( array( array( 'US', 'CA', '10.0000', 'CA tax' ), array( 'GB', '', '20.0000', 'GB tax' ) ) as list( $country, $state, $rate, $name ) ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate_state'    => $state,
					'tax_rate'          => $rate,
					'tax_rate_name'     => $name,
					'tax_rate_priority' => '1',
					'tax_rate_compound' => '0',
					'tax_rate_shipping' => '1',
					'tax_rate_order'    => '1',
					'tax_rate_class'    => '',
				)
			);
		}

		$base_zone = new WC_Shipping_Zone();
		$base_zone->set_zone_name( 'Store base' );
		$base_zone->save();
		$base_zone->add_location( 'US:CA', 'state' );
		$base_zone->save();
		$pickup_id = $base_zone->add_shipping_method( 'local_pickup' );

		$delivery_zone = new WC_Shipping_Zone();
		$delivery_zone->set_zone_name( 'Delivery' );
		$delivery_zone->save();
		$delivery_zone->add_location( 'GB', 'country' );
		$delivery_zone->save();
		$flat_rate_id = $delivery_zone->add_shipping_method( 'flat_rate' );
		update_option(
			"woocommerce_flat_rate_{$flat_rate_id}_settings",
			array(
				'title'      => 'Flat rate',
				'tax_status' => 'taxable',
				'cost'       => '5',
			)
		);
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		$product = WC_Helper_Product::create_simple_product( true, array( 'tax_status' => 'none' ) );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_is_vat_exempt( false );
		WC()->customer->set_billing_location( 'US', 'CA', '90001', 'Los Angeles' );
		WC()->customer->set_shipping_location( 'US', 'CA', '90001', 'Los Angeles' );
		WC()->cart->calculate_totals();
		WC()->session->set( 'chosen_shipping_methods', array( "local_pickup:{$pickup_id}" ) );
		WC()->cart->calculate_totals();

		$this->assertSame( array( "local_pickup:{$pickup_id}" ), WC()->session->get( 'chosen_shipping_methods' ), 'The pickup rate must be the chosen rate at the store address.' );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Shopper',
			'billing_phone'      => '5555555555',
			'billing_email'      => 'shopper@example.com',
			'billing_country'    => 'GB',
			'billing_postcode'   => 'SW1A 1AA',
			'billing_city'       => 'London',
			'billing_address_1'  => '1 Main St',
			'shipping_method'    => array( "flat_rate:{$flat_rate_id}" ),
			'payment_method'     => 'cod',
		);

		try {
			$this->sut->update_session( $this->sut->get_posted_data() );
		} finally {
			$_POST = $original_post;
		}

		$this->assertSame( array( "flat_rate:{$flat_rate_id}" ), WC()->session->get( 'chosen_shipping_methods' ), 'The posted rate must be the chosen rate.' );
		$this->assertSame( 5.0, (float) WC()->cart->get_shipping_total(), 'The cart must be charged the posted rate.' );
		$this->assertSame( 1.0, (float) WC()->cart->get_shipping_tax(), 'The shipping tax must be the tax of the posted address.' );
	}

	/**
	 * @testdox 'process_customer' keeps the posted shipping rate, taxed at the posted address, when the checkout creates an account.
	 *
	 * @testWith ["GB", "", "SW1A 1AA", "London", 5.0, 1.0]
	 *           ["US", "CA", "90001", "Los Angeles", 7.0, 0.7]
	 *
	 * @param string $country               Posted billing country.
	 * @param string $state                 Posted billing state.
	 * @param string $postcode              Posted billing postcode.
	 * @param string $city                  Posted billing city.
	 * @param float  $expected_shipping     Cost of the posted flat rate.
	 * @param float  $expected_shipping_tax Tax of the posted flat rate at the posted address.
	 */
	public function test_process_customer_keeps_posted_shipping_rate_when_creating_an_account( string $country, string $state, string $postcode, string $city, float $expected_shipping, float $expected_shipping_tax ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_shipping_tax_class', '' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );

		foreach ( array( array( 'US', 'CA', '10.0000', 'CA tax' ), array( 'GB', '', '20.0000', 'GB tax' ) ) as list( $rate_country, $rate_state, $rate, $name ) ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $rate_country,
					'tax_rate_state'    => $rate_state,
					'tax_rate'          => $rate,
					'tax_rate_name'     => $name,
					'tax_rate_priority' => '1',
					'tax_rate_compound' => '0',
					'tax_rate_shipping' => '1',
					'tax_rate_order'    => '1',
					'tax_rate_class'    => '',
				)
			);
		}

		$base_zone = new WC_Shipping_Zone();
		$base_zone->set_zone_name( 'Store base' );
		$base_zone->save();
		$base_zone->add_location( 'US:CA', 'state' );
		$base_zone->save();
		$pickup_id = $base_zone->add_shipping_method( 'local_pickup' );

		$delivery_zone = new WC_Shipping_Zone();
		$delivery_zone->set_zone_name( 'Delivery' );
		$delivery_zone->save();
		$delivery_zone->add_location( 'GB', 'country' );
		$delivery_zone->save();

		$flat_rate_ids   = array(
			'US' => $base_zone->add_shipping_method( 'flat_rate' ),
			'GB' => $delivery_zone->add_shipping_method( 'flat_rate' ),
		);
		$flat_rate_costs = array(
			'US' => '7',
			'GB' => '5',
		);
		foreach ( $flat_rate_costs as $zone_country => $cost ) {
			update_option(
				"woocommerce_flat_rate_{$flat_rate_ids[ $zone_country ]}_settings",
				array(
					'title'      => 'Flat rate',
					'tax_status' => 'taxable',
					'cost'       => $cost,
				)
			);
		}
		WC_Cache_Helper::get_transient_version( 'shipping', true );

		// Keep the session cookie in $_COOKIE instead of sending a header.
		$cookie_name  = '';
		$store_cookie = function ( $enabled, $name, $value ) use ( &$cookie_name ) {
			$cookie_name             = $name;
			$_COOKIE[ $cookie_name ] = $value;
			return false;
		};

		$posted_rate      = "flat_rate:{$flat_rate_ids[ $country ]}";
		$original_session = WC()->session;
		$original_post    = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.

		try {
			wp_set_current_user( 0 );
			add_filter( 'woocommerce_set_cookie_enabled', $store_cookie, 10, 3 );
			WC()->session = new WC_Session_Handler();
			WC()->session->init_session_cookie();
			WC()->session->set_customer_session_cookie( true );

			$product = WC_Helper_Product::create_simple_product( true, array( 'tax_status' => 'none' ) );
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->customer->set_is_vat_exempt( false );
			WC()->customer->set_billing_location( 'US', 'CA', '90001', 'Los Angeles' );
			WC()->customer->set_shipping_location( 'US', 'CA', '90001', 'Los Angeles' );
			WC()->cart->calculate_totals();
			WC()->session->set( 'chosen_shipping_methods', array( "local_pickup:{$pickup_id}" ) );
			WC()->cart->calculate_totals();
			WC()->session->save_data();

			$this->assertSame( array( "local_pickup:{$pickup_id}" ), WC()->session->get( 'chosen_shipping_methods' ), 'The pickup rate must be the chosen rate at the store address.' );

			$_POST = array(
				'billing_first_name' => 'Test',
				'billing_last_name'  => 'Shopper',
				'billing_phone'      => '5555555555',
				'billing_email'      => 'new-shopper@example.com',
				'billing_country'    => $country,
				'billing_state'      => $state,
				'billing_postcode'   => $postcode,
				'billing_city'       => $city,
				'billing_address_1'  => '1 Main St',
				'shipping_method'    => array( $posted_rate ),
				'payment_method'     => 'cod',
				'createaccount'      => '1',
			);

			$data = $this->sut->get_posted_data();
			$this->sut->update_session( $data );
			$this->sut->process_customer( $data );

			$this->assertInstanceOf( WP_User::class, get_user_by( 'email', 'new-shopper@example.com' ), 'The checkout must create the account.' );
			$this->assertSame( get_user_by( 'email', 'new-shopper@example.com' )->ID, get_current_user_id(), 'The new account should be the current user while checkout creates the order.' );
			$this->assertSame( array( $posted_rate ), WC()->session->get( 'chosen_shipping_methods' ), 'The posted rate must still be the chosen rate after the account is created.' );
			$this->assertSame( $expected_shipping, (float) WC()->cart->get_shipping_total(), 'The cart must be charged the posted rate.' );
			$this->assertSame( $expected_shipping_tax, (float) WC()->cart->get_shipping_tax(), 'The shipping tax must be the tax of the posted address.' );
		} finally {
			remove_filter( 'woocommerce_set_cookie_enabled', $store_cookie, 10 );
			if ( '' !== $cookie_name ) {
				unset( $_COOKIE[ $cookie_name ] );
			}
			wp_set_current_user( 0 );
			WC()->session = $original_session;
			$_POST        = $original_post;
		}
	}

	/**
	 * @testdox 'validate_checkout' still accepts an order when a plugin deliberately turns off shipping calculation.
	 */
	public function test_validate_checkout_accepts_order_when_shipping_calculation_is_turned_off_by_filter(): void {
		update_option( 'woocommerce_shipping_cost_requires_address', 'yes' );
		add_filter( 'woocommerce_cart_ready_to_calc_shipping', '__return_false' );
		WC_Helper_Shipping::create_simple_flat_rate( 8 );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->customer->set_shipping_location( 'US', 'NY', '10001', 'New York' );

		try {
			WC()->cart->calculate_totals();

			$data   = array(
				'ship_to_different_address' => false,
				'billing_country'           => 'US',
				'shipping_country'          => 'US',
				'payment_method'            => 'cod',
			);
			$errors = new WP_Error();
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			remove_filter( 'woocommerce_cart_ready_to_calc_shipping', '__return_false' );
			delete_option( 'woocommerce_shipping_cost_requires_address' );
			WC_Helper_Shipping::delete_simple_flat_rate();
		}

		$this->assertFalse( WC()->cart->has_calculated_shipping(), 'The filter should stop shipping from being calculated.' );
		$this->assertSame( '', $errors->get_error_message( 'shipping' ), 'Stores that turn off shipping calculation on purpose must still be able to take orders.' );
	}

	/**
	 * @testdox 'validate_checkout' names the payment problem: no method on offer, none selected, or one that isn't available.
	 * @testWith [[], "", "Invalid payment method."]
	 *           [["cod"], "", "Please select a payment method."]
	 *           [["cod"], "bacs", "Invalid payment method."]
	 *
	 * @param string[] $available Gateway ids available for the cart.
	 * @param string   $posted    The payment method the shopper submitted.
	 * @param string   $expected  Expected payment error.
	 */
	public function test_validate_checkout_names_the_payment_problem( array $available, string $posted, string $expected ): void {
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();
		add_filter( 'woocommerce_cart_needs_payment', '__return_true' );
		add_filter(
			'woocommerce_available_payment_gateways',
			function () use ( $available ) {
				return array_intersect_key( WC()->payment_gateways()->payment_gateways(), array_flip( $available ) );
			}
		);

		$data   = array(
			'ship_to_different_address' => false,
			'billing_country'           => 'US',
			'shipping_country'          => 'US',
			'payment_method'            => $posted,
		);
		$errors = new WP_Error();
		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( $expected, $errors->get_error_message( 'payment' ) );
	}

	/**
	 * @testdox If the WooCommerce class's customer object is null (like if WC has not been fully initialized yet),
	 *          calling WC_Checkout::get_value should not throw an error.
	 */
	public function test_get_value_no_error_on_null_customer() {
		$sut = WC_Checkout::instance();

		WC()->customer = null;

		$this->assertNull( $sut->get_value( 'billing_country' ) );
	}

	/**
	 * Log in a customer named John with a billing address in California, and make them the session customer.
	 *
	 * @param array $saved_shipping Shipping props to save to the account.
	 */
	private function log_in_customer( array $saved_shipping ): void {
		$customer = new WC_Customer( $this->factory->user->create( array( 'role' => 'customer' ) ) );
		$customer->set_props(
			array(
				'billing_first_name' => 'John',
				'billing_country'    => 'US',
				'billing_state'      => 'CA',
				'billing_postcode'   => '94103',
				'billing_city'       => 'San Francisco',
				'billing_address_1'  => '1 Billing Street',
				'billing_address_2'  => 'Apt 1',
			) + $saved_shipping
		);
		$customer->save();

		wp_set_current_user( $customer->get_id() );
		WC()->customer = new WC_Customer( $customer->get_id(), true );
	}

	/**
	 * Copy the billing details over the session's shipping ones, as checkout does while "Ship to a different address?"
	 * is unticked: checkout.js posts the billing address as the shipping one on every update, and submitting the form
	 * copies the name too, even when validation then fails.
	 */
	private function copy_billing_to_shipping_in_session(): void {
		foreach ( self::PREFILLED_SHIPPING_FIELDS as $field ) {
			WC()->customer->{"set_shipping_$field"}( WC()->customer->{"get_billing_$field"}( 'edit' ) );
		}

		WC()->customer->save();
	}

	/**
	 * Get the values checkout prefills the shipping fields with.
	 *
	 * @return array Values keyed by field name without the 'shipping_' prefix.
	 */
	private function get_shipping_prefill(): array {
		$prefill = array();

		foreach ( self::PREFILLED_SHIPPING_FIELDS as $field ) {
			$prefill[ $field ] = $this->sut->get_value( "shipping_$field" );
		}

		return $prefill;
	}

	/**
	 * @testdox 'get_value' prefills the saved shipping address when the session only holds the billing copy.
	 */
	public function test_get_value_prefills_saved_shipping_address_over_billing_copy(): void {
		$this->log_in_customer( self::SAVED_SHIPPING_ADDRESS );
		WC()->customer->set_billing_company( 'Session Company' );
		$this->copy_billing_to_shipping_in_session();

		$this->assertSame(
			array(
				'first_name' => 'Jane',
				'country'    => 'US',
				'state'      => 'NY',
				'postcode'   => '11201',
				'city'       => 'Brooklyn',
				'address_1'  => '2 Shipping Avenue',
				'address_2'  => 'Apt 2',
			),
			$this->get_shipping_prefill()
		);
		$this->assertSame( 'Session Company', $this->sut->get_value( 'billing_company' ), 'Billing fields should still come from the session.' );
	}

	/**
	 * @testdox 'get_value' keeps a shipping address the customer entered during the session.
	 */
	public function test_get_value_keeps_shipping_address_entered_in_session(): void {
		$this->log_in_customer( self::SAVED_SHIPPING_ADDRESS );
		// What the cart shipping calculator stores for a customer with a billing name. It clears the street lines.
		WC()->customer->set_shipping_location( 'US', 'WA', '98101', 'Seattle' );
		WC()->customer->save();

		$this->assertSame(
			array(
				'first_name' => 'Jane',
				'country'    => 'US',
				'state'      => 'WA',
				'postcode'   => '98101',
				'city'       => 'Seattle',
				'address_1'  => null,
				'address_2'  => null,
			),
			$this->get_shipping_prefill()
		);
	}

	/**
	 * @testdox 'get_value' keeps the billing copy when the customer has no saved shipping address.
	 */
	public function test_get_value_keeps_billing_copy_without_saved_shipping_address(): void {
		$this->log_in_customer( array( 'shipping_first_name' => 'Jane' ) );
		$this->copy_billing_to_shipping_in_session();

		$this->assertSame(
			array(
				'first_name' => 'John',
				'country'    => 'US',
				'state'      => 'CA',
				'postcode'   => '94103',
				'city'       => 'San Francisco',
				'address_1'  => '1 Billing Street',
				'address_2'  => 'Apt 1',
			),
			$this->get_shipping_prefill()
		);
	}

	/**
	 * @testdox create_order_tax_lines sets rate_code, label, compound and rate_percent on order tax items.
	 */
	public function test_create_order_tax_lines_sets_correct_tax_item_props(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// German standard 19% non-compound VAT rate.
		$tax_rate = array(
			'tax_rate_country'  => 'DE',
			'tax_rate_state'    => '',
			'tax_rate'          => '19.0000',
			'tax_rate_name'     => 'VAT',
			'tax_rate_priority' => '1',
			'tax_rate_compound' => '0',
			'tax_rate_shipping' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_class'    => '',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		$product = WC_Helper_Product::create_simple_product();
		WC()->customer->set_billing_country( 'DE' );
		WC()->customer->set_shipping_country( 'DE' );
		WC()->customer->set_is_vat_exempt( false );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$order     = wc_get_order( $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) ) );
		$tax_items = $order->get_taxes();

		$this->assertCount( 1, $tax_items );

		/** @var WC_Order_Item_Tax $tax_item */
		$tax_item = array_values( $tax_items )[0];
		$this->assertSame( 'DE-VAT-1', $tax_item->get_rate_code() );
		$this->assertSame( 'VAT', $tax_item->get_label() );
		$this->assertFalse( $tax_item->get_compound() );
		$this->assertSame( 19.0, $tax_item->get_rate_percent() );
	}

	/**
	 * @testdox Resuming a pending order with an unchanged cart keeps its item IDs.
	 */
	public function test_create_order_resume_keeps_item_ids_when_cart_is_unchanged(): void {
		$this->assertNotFalse(
			has_action( 'woocommerce_new_order_item', array( WC()->deprecated_hook_handlers['actions'], 'maybe_handle_deprecated_hook' ) ),
			'The core legacy hook forwarder must not prevent item reuse.'
		);
		$order_id        = $this->create_order_with_line_item_and_fee();
		$before          = $this->get_order_item_ids_by_type( $order_id );
		$line_item_calls = did_action( 'woocommerce_checkout_create_order_line_item' );
		$fee_item_calls  = did_action( 'woocommerce_checkout_create_order_fee_item' );

		$resumed_id = $this->resume_order( $order_id );

		$this->assertSame( $order_id, $resumed_id );
		$this->assertSame( $before, $this->get_order_item_ids_by_type( $order_id ) );
		$this->assertSame( $line_item_calls, did_action( 'woocommerce_checkout_create_order_line_item' ), 'Kept line items should not be created again.' );
		$this->assertSame( $fee_item_calls, did_action( 'woocommerce_checkout_create_order_fee_item' ), 'Kept fees should not be created again.' );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) wc_get_order( $order_id )->get_total(), 'The order total should match the cart.' );
	}

	/**
	 * @testdox Resuming a pending order whose $item_type cart section changed replaces only those items.
	 * @testWith ["fee"]
	 *           ["shipping"]
	 *           ["tax"]
	 *           ["coupon"]
	 *
	 * @param string $item_type The item type whose cart section changed.
	 */
	public function test_create_order_resume_replaces_items_whose_cart_section_changed( string $item_type ): void {
		$order_id = $this->create_order_with_shipping_taxes_and_coupon();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$this->change_cart_section( $order_id, $item_type );
		$line_item_calls = did_action( 'woocommerce_checkout_create_order_line_item' );
		$removal_calls   = did_action( 'woocommerce_remove_order_items' );

		$this->resume_order( $order_id );

		$this->assertSame( $removal_calls + 1, did_action( 'woocommerce_remove_order_items' ), 'Only the changed type should be removed, once.' );
		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array( $item_type ) );
		$this->assertSame( $line_item_calls, did_action( 'woocommerce_checkout_create_order_line_item' ), 'Kept line items should not be created again.' );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) wc_get_order( $order_id )->get_total(), 'The order total should match the cart.' );
		$fresh_id = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );
		$this->assertIsInt( $fresh_id );
		$this->assertSame( $this->get_order_item_amounts_by_type( $fresh_id ), $this->get_order_item_amounts_by_type( $order_id ), 'The resumed order should have the same items as a fresh order from the changed cart.' );
	}

	/**
	 * @testdox Resuming a pending order in a later request keeps every original item when checkout fails before the order is saved, with $keep_items keeping unchanged items.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_items The woocommerce_checkout_keep_order_items_on_resume value.
	 */
	public function test_create_order_resume_keeps_original_items_when_checkout_fails( bool $keep_items ): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$this->change_cart_section( $order_id, 'fee' );
		wc_add_order_item(
			$order_id,
			array(
				'order_item_name' => 'Extension gift',
				'order_item_type' => 'line_item',
			)
		);
		$this->set_order_modified_an_hour_ago( $order_id );
		$before = $this->get_order_item_ids_by_type( $order_id );
		add_filter( 'woocommerce_checkout_keep_order_items_on_resume', $keep_items ? '__return_true' : '__return_false' );
		$fail = function () {
			throw new Exception( 'Simulated checkout failure' );
		};
		add_action( 'woocommerce_checkout_create_order', $fail );

		$result = $this->resume_order( $order_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'Simulated checkout failure', $result->get_error_message() );
		$this->assertCount( 2, $before['line_item'], 'The extension line item should be on the order before resuming.' );
		$this->assertSame( $before, $this->get_order_item_ids_by_type( $order_id ), 'The order should keep its items and their IDs.' );

		remove_action( 'woocommerce_checkout_create_order', $fail );
		$this->assertSame( $order_id, $this->resume_order( $order_id ), 'A later retry should resume the same order.' );
		$this->assert_line_items_match_cart( $order_id );
	}

	/**
	 * @testdox Resuming a pending order keeps every original item when its coupon can no longer be held, with $keep_items keeping unchanged items.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $keep_items The woocommerce_checkout_keep_order_items_on_resume value.
	 */
	public function test_create_order_resume_keeps_original_items_when_coupon_cannot_be_held( bool $keep_items ): void {
		$coupon   = $this->create_coupon_with_usage_limit( 1 );
		$data     = array( 'billing_email' => 'shopper@example.com' );
		$order_id = $this->create_order_with_line_item_and_coupon( $coupon, $data );
		wc_add_order_item(
			$order_id,
			array(
				'order_item_name' => 'Extension gift',
				'order_item_type' => 'line_item',
			)
		);
		// Another order uses the coupon's last use before the shopper retries.
		$coupon->set_usage_count( 1 );
		$coupon->save();
		$this->set_order_modified_an_hour_ago( $order_id );
		$before = $this->get_order_item_ids_by_type( $order_id );
		add_filter( 'woocommerce_checkout_keep_order_items_on_resume', $keep_items ? '__return_true' : '__return_false' );

		$result = $this->resume_order( $order_id, $data );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( 'coupon usage limit is reached', $result->get_error_message() );
		$this->assertSame( array( 'coupon', 'line_item' ), array_keys( $before ), 'The order should have a coupon and line items before resuming.' );
		$this->assertSame( $before, $this->get_order_item_ids_by_type( $order_id ), 'The order should keep its items and their IDs.' );
	}

	/**
	 * @testdox A failed retry of a pending order releases the coupon hold it took.
	 */
	public function test_create_order_resume_failure_releases_coupon_hold(): void {
		$coupon   = $this->create_coupon_with_usage_limit( 5 );
		$data     = array( 'billing_email' => 'shopper@example.com' );
		$order_id = $this->create_order_with_line_item_and_coupon( $coupon, $data );
		$this->set_order_modified_an_hour_ago( $order_id );
		$holds = $this->get_coupon_hold_keys( $coupon->get_id() );
		$this->assertCount( 1, $holds, 'The first checkout should hold the coupon.' );
		add_action(
			'woocommerce_checkout_create_order',
			function () {
				throw new Exception( 'Simulated checkout failure' );
			}
		);

		$this->assertInstanceOf( WP_Error::class, $this->resume_order( $order_id, $data ) );

		$this->assertSame( $holds, $this->get_coupon_hold_keys( $coupon->get_id() ), 'The retry should release the hold it took.' );
	}

	/**
	 * @testdox Checkout that fails after saving a new order removes the released coupon holds from the order.
	 */
	public function test_create_order_failure_after_save_removes_coupon_holds_from_order(): void {
		$coupon   = $this->create_coupon_with_usage_limit( 5 );
		$order_id = 0;
		add_action(
			'woocommerce_checkout_order_created',
			function ( WC_Order $order ) use ( &$order_id ) {
				$order_id = $order->get_id();
				throw new Exception( 'Simulated failure after save' );
			}
		);

		$result = $this->create_order_with_line_item_and_coupon( $coupon, array( 'billing_email' => 'shopper@example.com' ), false );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertGreaterThan( 0, $order_id, 'The order should have been saved before the failure.' );
		$this->assertSame( array(), $this->get_coupon_hold_keys( $coupon->get_id() ), 'The coupon hold should be released.' );
		$this->assertSame( '', wc_get_order( $order_id )->get_meta( '_coupon_held_keys' ), 'The stored order should no longer list the released hold.' );
	}

	/**
	 * @testdox Resuming a pending order removes item types the cart doesn't track, so extensions that add them at checkout don't duplicate them.
	 */
	public function test_create_order_resume_removes_untracked_item_types(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		wc_add_order_item(
			$order_id,
			array(
				'order_item_name' => 'Extension item',
				'order_item_type' => 'test_extension_item',
			)
		);

		$this->resume_order( $order_id );
		$after = $this->get_order_item_ids_by_type( $order_id );

		$this->assertArrayNotHasKey( 'test_extension_item', $after );
		$this->assertSame( $before['line_item'], $after['line_item'] );
	}

	/**
	 * @testdox Resuming a pending order doesn't duplicate items that an extension adds in woocommerce_checkout_create_order.
	 */
	public function test_create_order_resume_does_not_duplicate_items_added_in_create_order_action(): void {
		add_action(
			'woocommerce_checkout_create_order',
			function ( WC_Order $order ) {
				$fee = new WC_Order_Item_Fee();
				$fee->set_name( 'Extension surcharge' );
				$fee->set_total( '2' );
				$order->add_item( $fee );

				$line_item = new WC_Order_Item_Product();
				$line_item->set_name( 'Extension gift' );
				$line_item->set_quantity( 1 );
				$order->add_item( $line_item );
			}
		);
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_names_by_id( $order_id );

		$this->resume_order( $order_id );
		$this->resume_order( $order_id );
		$after = $this->get_order_item_names_by_id( $order_id );

		$this->assertSame( array( 'Dummy Product', 'Extension gift' ), array_values( $after['line_item'] ), 'Each line item should exist once.' );
		$this->assertSame( array( 'Handling', 'Extension surcharge' ), array_values( $after['fee'] ), 'Each fee should exist once.' );
		$this->assertSame( array_search( 'Dummy Product', $before['line_item'], true ), array_search( 'Dummy Product', $after['line_item'], true ), 'The cart line item should keep its ID.' );
		$this->assertSame( array_search( 'Handling', $before['fee'], true ), array_search( 'Handling', $after['fee'], true ), 'The cart fee should keep its ID.' );
	}

	/**
	 * @testdox Resuming a pending order without a snapshot of its cart items, such as one created before it was stored, replaces every item.
	 */
	public function test_create_order_resume_without_snapshot_replaces_all_items(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$order    = wc_get_order( $order_id );
		$order->delete_meta_data( '_cart_order_items_snapshot' );
		$order->save();

		$this->resume_order( $order_id );

		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_keys( $before ) );
	}

	/**
	 * Tax setups for the resume test: an ordinary one, and one with a compound rate, prices including tax, rounding at
	 * subtotal and a coupon, where cart and order rounding are most likely to differ.
	 *
	 * @return array<string, array{bool, bool, string[], string, int, array{string, string}|null}>
	 */
	public function provider_resume_tax_setups(): array {
		return array(
			'one rate, prices excluding tax, rounded per line'                       => array( false, false, array( '7.2500' ), '12.34', 1, null ),
			'compound rates, prices including tax, rounded at subtotal, with coupon' => array( true, true, array( '10.0000', '5.0000c' ), '19.99', 3, array( 'percent', '15' ) ),
		);
	}

	/**
	 * @testdox Resuming an unchanged order keeps every item ID and the same totals as a fresh order, with prices including tax: $prices_include_tax, rounding at subtotal: $round_at_subtotal, price $price, quantity $quantity.
	 * @dataProvider provider_resume_tax_setups
	 *
	 * @param bool                       $prices_include_tax Whether prices include tax.
	 * @param bool                       $round_at_subtotal  Whether tax is rounded at subtotal.
	 * @param string[]                   $rates              Tax rate percentages, applied in order. A "c" suffix makes the rate compound.
	 * @param string                     $price              The product price.
	 * @param int                        $quantity           How many of the product the cart has.
	 * @param array{string, string}|null $coupon             The coupon's discount type and amount, added with a second cart line and a negative fee, or null for none of them.
	 */
	public function test_resume_keeps_items_and_matches_fresh_order_across_tax_setups( bool $prices_include_tax, bool $round_at_subtotal, array $rates, string $price, int $quantity, ?array $coupon ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax ? 'yes' : 'no' );
		update_option( 'woocommerce_tax_round_at_subtotal', $round_at_subtotal ? 'yes' : 'no' );
		foreach ( $rates as $index => $rate ) {
			$is_compound = 'c' === substr( $rate, -1 );
			$this->insert_tax_rate( '', rtrim( $rate, 'c' ), "Tax {$index}", $index + 1, $is_compound );
		}
		WC()->customer->set_shipping_location( 'US', 'CA' );
		WC()->customer->set_billing_location( 'US', 'CA' );
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		add_action(
			'woocommerce_cart_calculate_fees',
			function ( WC_Cart $cart ) use ( $coupon ) {
				$cart->add_fee( 'Handling', 5, true );
				if ( $coupon ) {
					// A negative taxable fee splits its tax by each item's share of the cart, so with a zero-rate item each rate's tax has more decimals to round.
					$cart->add_fee( 'Discount', -1.37, true );
				}
			}
		);

		$product = WC_Helper_Product::create_simple_product( true, array( 'regular_price' => $price ) );
		WC()->cart->add_to_cart( $product->get_id(), $quantity );
		if ( $coupon ) {
			$second_product = WC_Helper_Product::create_simple_product(
				true,
				array(
					'regular_price' => '3.33',
					'tax_class'     => 'zero-rate',
				)
			);
			WC()->cart->add_to_cart( $second_product->get_id(), 2 );
			$sweep_coupon = WC_Helper_Coupon::create_coupon(
				'resume-sweep',
				array(
					'discount_type' => $coupon[0],
					'coupon_amount' => $coupon[1],
				)
			);
			WC()->cart->apply_coupon( $sweep_coupon->get_code() );
		}
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'The cart should have calculated shipping.' );

		$order_id = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );
		$this->assertIsInt( $order_id );
		$before = $this->get_order_item_ids_by_type( $order_id );
		$this->resume_order( $order_id );
		$fresh_id = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );
		$this->assertIsInt( $fresh_id );
		$after = $this->get_order_item_ids_by_type( $order_id );

		$expected_types = $coupon ? array( 'coupon', 'fee', 'line_item', 'shipping', 'tax' ) : array( 'fee', 'line_item', 'shipping', 'tax' );
		$this->assertSame( $expected_types, array_keys( $before ), 'The order should have every cart item type.' );
		$this->assertSame( $before, $after, 'Every item should keep its ID.' );
		$this->assertNotSame( $order_id, $fresh_id, 'The fresh order should be a new order.' );

		$resumed = wc_get_order( $order_id );
		$fresh   = wc_get_order( $fresh_id );
		foreach ( array( 'total', 'total_tax', 'cart_tax', 'shipping_total', 'shipping_tax', 'discount_total', 'discount_tax' ) as $prop ) {
			$this->assertSame( $fresh->{"get_{$prop}"}(), $resumed->{"get_{$prop}"}(), "The resumed order's {$prop} should match a fresh order's." );
		}
		$this->assertSame( $this->get_order_item_amounts_by_type( $fresh_id ), $this->get_order_item_amounts_by_type( $order_id ), "The resumed order's items should have the same amounts as a fresh order's." );
	}

	/**
	 * @testdox Resuming a pending order replaces the items whose amounts a merchant edited, and keeps items edited without changing amounts.
	 * @testWith ["none", ""]
	 *           ["line_item_name", ""]
	 *           ["line_item_tax", "line_item"]
	 *           ["line_item_tax_split", "line_item"]
	 *           ["shipping_total", "shipping"]
	 *           ["shipping_tax", "shipping"]
	 *           ["shipping_tax_split", "shipping"]
	 *           ["tax_line", "tax"]
	 *           ["fee_total", "fee"]
	 *           ["fee_tax", "fee"]
	 *           ["fee_tax_split", "fee"]
	 *           ["coupon_discount", "coupon"]
	 *
	 * @param string $edit          The merchant edit to make to the order.
	 * @param string $replaced_type The item type that should be replaced, or an empty string when none should be.
	 */
	public function test_create_order_resume_replaces_items_with_edited_amounts( string $edit, string $replaced_type ): void {
		$order_id         = $this->create_order_with_shipping_taxes_and_coupon();
		$before           = $this->get_order_item_ids_by_type( $order_id );
		$expected_amounts = $this->get_order_item_amounts_by_type( $order_id );
		$this->edit_order_item_amounts( wc_get_order( $order_id ), $edit );

		$this->resume_order( $order_id );
		$order = wc_get_order( $order_id );

		$this->assertSame( array( 'coupon', 'fee', 'line_item', 'shipping', 'tax' ), array_keys( $before ), 'The order should have every cart item type.' );
		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_filter( array( $replaced_type ) ) );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) $order->get_total(), 'The order total should match the cart.' );
		$this->assertEqualsWithDelta( (float) WC()->cart->get_total_tax(), (float) $order->get_total_tax(), 0.001, 'The order tax total should match the cart.' );
		$this->assertEqualsWithDelta( (float) WC()->cart->get_shipping_total(), (float) $order->get_shipping_total(), 0.001, 'The order shipping total should match the cart.' );
		$this->assertSame( $expected_amounts, $this->get_order_item_amounts_by_type( $order_id ), 'The resumed items should have their original amounts and tax allocations.' );
	}

	/**
	 * @testdox Resuming a pending order replaces shipping lines when a shipping rate filter changes their values without changing the cart total.
	 */
	public function test_create_order_resume_replaces_shipping_changed_by_rate_filter(): void {
		$order_id = $this->create_order_with_shipping_taxes_and_coupon();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		// Moves shipping tax from one rate to the other, so the cart total stays the same.
		add_filter(
			'woocommerce_shipping_rate_taxes',
			function ( $taxes ) {
				$rate_ids               = array_keys( $taxes );
				$taxes[ $rate_ids[0] ] += 0.1;
				$taxes[ $rate_ids[1] ] -= 0.1;
				return $taxes;
			}
		);
		WC()->cart->calculate_totals();
		$expected_taxes = array_map( 'wc_format_decimal', current( WC()->cart->get_shipping_methods() )->get_taxes() );

		$this->resume_order( $order_id );
		$shipping = array_values( wc_get_order( $order_id )->get_shipping_methods() )[0];

		$this->assertNotSame( $before['shipping'], $this->get_order_item_ids_by_type( $order_id )['shipping'], 'The shipping line should be replaced.' );
		$this->assertSame( $expected_taxes, $shipping->get_taxes()['total'], 'The shipping line should have the filtered taxes.' );
	}

	/**
	 * @testdox Resuming a pending order adds back a cart item that failed to save on the previous attempt.
	 */
	public function test_create_order_resume_rebuilds_type_with_item_that_failed_to_save(): void {
		add_action(
			'woocommerce_cart_calculate_fees',
			function ( WC_Cart $cart ) {
				$cart->add_fee( 'Gift wrap', 3 );
			}
		);
		$fail_gift_wrap = function ( $item ) {
			if ( $item instanceof WC_Order_Item_Fee && 'Gift wrap' === $item->get_name() ) {
				throw new Exception( 'Simulated item save failure' );
			}
		};
		add_action( 'woocommerce_before_order_item_object_save', $fail_gift_wrap );
		$order_id = $this->create_order_with_line_item_and_fee();
		remove_action( 'woocommerce_before_order_item_object_save', $fail_gift_wrap );
		$this->assertCount( 1, wc_get_order( $order_id )->get_fees(), 'The gift wrap fee should fail to save on the first attempt.' );

		$this->resume_order( $order_id );
		$order = wc_get_order( $order_id );

		$this->assertCount( 2, $order->get_fees(), 'Both cart fees should be on the resumed order.' );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) $order->get_total(), 'The order total should match the cart.' );
	}

	/**
	 * @testdox Resuming a pending order keeps items that a gateway added meta to after checkout.
	 */
	public function test_create_order_resume_keeps_items_with_meta_added_after_checkout(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		foreach ( wc_get_order( $order_id )->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			$item->update_meta_data( '_gateway_line_reference', 'ref-' . $item->get_id() );
			$item->save();
		}

		$this->resume_order( $order_id );

		$this->assertSame( $before, $this->get_order_item_ids_by_type( $order_id ) );
	}

	/**
	 * @testdox Resuming a pending order rebuilds items an extension changed in woocommerce_checkout_create_order, so the change isn't applied twice.
	 */
	public function test_create_order_resume_does_not_reapply_changes_made_in_create_order_action(): void {
		add_action(
			'woocommerce_checkout_create_order',
			function ( WC_Order $order ) {
				foreach ( $order->get_fees() as $fee ) {
					$fee->set_total( (float) $fee->get_total() * 0.9 );
				}
				$order->calculate_totals( false );
			}
		);
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );

		$this->resume_order( $order_id );
		$this->resume_order( $order_id );
		$after = $this->get_order_item_ids_by_type( $order_id );
		$order = wc_get_order( $order_id );

		$this->assertSame( $before['line_item'], $after['line_item'], 'Line items should keep their IDs.' );
		$this->assertNotSame( $before['fee'], $after['fee'], 'The changed fee should be rebuilt.' );
		$this->assertSame( 4.5, (float) array_values( $order->get_fees() )[0]->get_total(), 'The extension should take 10% off the cart fee once.' );
	}

	/**
	 * @testdox Resuming a pending order adds a cart item back when a merchant deleted it after checkout.
	 */
	public function test_create_order_resume_replaces_type_with_deleted_cart_item(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$order    = wc_get_order( $order_id );
		$order->remove_item( $before['fee'][0] );
		$order->save();

		$this->resume_order( $order_id );
		$after = $this->get_order_item_ids_by_type( $order_id );

		$this->assertSame( $before['line_item'], $after['line_item'], 'Line items should keep their IDs.' );
		$this->assertCount( 1, $after['fee'], 'The fee should be added again.' );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) wc_get_order( $order_id )->get_total(), 'The order total should match the cart.' );
	}

	/**
	 * @testdox Resuming a pending order replaces every item when woocommerce_checkout_keep_order_items_on_resume returns false.
	 */
	public function test_create_order_resume_replaces_all_items_when_keeping_is_filtered_off(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		add_filter( 'woocommerce_checkout_keep_order_items_on_resume', '__return_false' );
		$line_item_hook_calls = did_action( 'woocommerce_checkout_create_order_line_item' );

		$this->resume_order( $order_id );
		$after = $this->get_order_item_ids_by_type( $order_id );

		$this->assertSame( $line_item_hook_calls + 1, did_action( 'woocommerce_checkout_create_order_line_item' ), 'The line item hook should fire again.' );
		$this->assert_items_replaced( $before, $after, array_keys( $before ) );
	}

	/**
	 * @testdox Resuming an order rebuilds every item when $hook has a callback, even if the callback does not change items.
	 * @testWith ["woocommerce_checkout_create_order_line_item"]
	 *           ["woocommerce_checkout_create_order_fee_item"]
	 *           ["woocommerce_checkout_create_order_shipping_item"]
	 *           ["woocommerce_checkout_create_order_tax_item"]
	 *           ["woocommerce_checkout_create_order_coupon_item"]
	 *           ["woocommerce_checkout_create_order_line_item_object"]
	 *           ["woocommerce_new_order_item"]
	 *
	 * @param string $hook The creation hook to register after the first checkout.
	 */
	public function test_create_order_resume_rebuilds_items_with_creation_callbacks( string $hook ): void {
		$order_id = $this->create_order_with_shipping_taxes_and_coupon();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$calls    = 0;
		add_filter(
			$hook,
			function ( $value ) use ( &$calls ) {
				++$calls;
				return $value;
			},
			0
		);
		add_filter( 'woocommerce_checkout_keep_order_items_on_resume', '__return_true' );

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );
		$after = $this->get_order_item_ids_by_type( $order_id );
		$this->assert_items_replaced( $before, $after, array_keys( $before ) );
		$this->assertGreaterThan( 0, $calls, 'The newly registered callback must run on retry.' );

		$calls = 0;
		$this->assertSame( $order_id, $this->resume_order( $order_id ) );
		$this->assert_items_replaced( $after, $this->get_order_item_ids_by_type( $order_id ), array_keys( $after ) );
		$this->assertGreaterThan( 0, $calls, 'The callback must also run on subsequent retries.' );
		$this->assertSame( (float) WC()->cart->get_total( 'edit' ), (float) wc_get_order( $order_id )->get_total() );
	}

	/**
	 * @testdox Resuming an order calls $hook once for all items when it has a callback.
	 * @testWith ["woocommerce_remove_order_items"]
	 *           ["woocommerce_removed_order_items"]
	 *
	 * @param string $hook The removal hook.
	 */
	public function test_create_order_resume_rebuilds_items_with_removal_callbacks( string $hook ): void {
		$order_id = $this->create_order_with_shipping_taxes_and_coupon();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$types    = array();
		add_action(
			$hook,
			function ( $order, $type ) use ( &$types ) {
				$types[] = $type;
			},
			10,
			2
		);

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );

		$this->assertSame( array( null ), $types, 'The removal callback must receive the original whole-order call.' );
		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_keys( $before ) );
	}

	/**
	 * @testdox Resuming an order rebuilds items when the core forwarder has a listener on $hook.
	 * @testWith ["woocommerce_order_add_shipping"]
	 *           ["woocommerce_order_add_coupon"]
	 *           ["woocommerce_order_add_tax"]
	 *           ["woocommerce_order_add_fee"]
	 *           ["woocommerce_add_shipping_order_item"]
	 *           ["woocommerce_add_order_item_meta"]
	 *           ["woocommerce_add_order_fee_meta"]
	 *
	 * @param string $hook The deprecated creation hook.
	 */
	public function test_create_order_resume_rebuilds_items_with_legacy_callbacks( string $hook ): void {
		$this->setExpectedDeprecated( $hook );
		$order_id = $this->create_order_with_shipping_taxes_and_coupon();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$calls    = 0;
		add_action(
			$hook,
			function () use ( &$calls ) {
				++$calls;
			}
		);

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );

		$this->assertGreaterThan( 0, $calls, 'The core forwarder must call the legacy listener on retry.' );
		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_keys( $before ) );
	}

	/**
	 * @testdox Resuming an order refreshes derived item data through $hook, including a callback that initially writes nothing.
	 * @testWith ["woocommerce_checkout_create_order_line_item", "old@example.com"]
	 *           ["woocommerce_checkout_create_order_line_item", ""]
	 *           ["woocommerce_checkout_create_order_line_item_object", "old@example.com"]
	 *
	 * @param string $hook The item creation hook.
	 * @param string $email The billing email on the first checkout.
	 */
	public function test_create_order_resume_refreshes_item_data_from_order( string $hook, string $email ): void {
		add_filter(
			$hook,
			function ( $item, $cart_item_key, $values, $order ) {
				if ( '' !== $order->get_billing_email() ) {
					$item->add_meta_data( '_recipient', $order->get_billing_email(), true );
				}
				return $item;
			},
			10,
			4
		);
		$order_id = $this->create_order_with_line_item_and_fee( array( 'billing_email' => $email ) );
		$items    = wc_get_order( $order_id )->get_items();
		$this->assertSame( $email, current( $items )->get_meta( '_recipient' ) );

		$this->assertSame( $order_id, $this->resume_order( $order_id, array( 'billing_email' => 'new@example.com' ) ) );
		$items = wc_get_order( $order_id )->get_items();

		$this->assertSame( 'new@example.com', current( $items )->get_meta( '_recipient' ) );
	}

	/**
	 * @testdox Resuming an order refreshes item metadata written directly to the database during item creation.
	 */
	public function test_create_order_resume_refreshes_item_data_written_during_save(): void {
		add_action(
			'woocommerce_new_order_item',
			function ( $item_id, $item, $order_id ) {
				wc_update_order_item_meta( $item_id, '_recipient', wc_get_order( $order_id )->get_billing_email() );
			},
			10,
			3
		);
		$order_id = $this->create_order_with_line_item_and_fee( array( 'billing_email' => 'old@example.com' ) );
		$items    = wc_get_order( $order_id )->get_items();
		$this->assertSame( 'old@example.com', current( $items )->get_meta( '_recipient' ) );

		$this->assertSame( $order_id, $this->resume_order( $order_id, array( 'billing_email' => 'new@example.com' ) ) );
		$items = wc_get_order( $order_id )->get_items();

		$this->assertSame( 'new@example.com', current( $items )->get_meta( '_recipient' ) );
	}

	/**
	 * @testdox Resuming an order keeps item IDs after its item creation callback is removed.
	 */
	public function test_create_order_resume_keeps_items_after_callback_is_removed(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', '__return_null' );
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		remove_action( 'woocommerce_checkout_create_order_line_item', '__return_null' );

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );

		$this->assertSame( $before, $this->get_order_item_ids_by_type( $order_id ) );
	}

	/**
	 * @testdox Resuming a failed order detects item callbacks registered by $hook during the retry.
	 * @testWith ["woocommerce_resume_order"]
	 *           ["woocommerce_checkout_keep_order_items_on_resume"]
	 *
	 * @param string $hook The hook that registers the item callback.
	 */
	public function test_create_order_resume_detects_callbacks_registered_during_retry( string $hook ): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$order    = wc_get_order( $order_id );
		$order->set_status( OrderStatus::FAILED );
		$order->save();
		$before = $this->get_order_item_ids_by_type( $order_id );
		add_filter(
			$hook,
			function ( $value ) {
				add_action( 'woocommerce_checkout_create_order_line_item', '__return_null' );
				return $value;
			}
		);

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );

		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_keys( $before ) );
	}

	/**
	 * @testdox Resuming an order treats an overridden legacy forwarder as an extension callback.
	 */
	public function test_create_order_resume_rebuilds_items_with_custom_legacy_forwarder(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$handler  = new class() extends WC_Deprecated_Action_Hooks {
			/**
			 * Number of callback invocations.
			 *
			 * @var int
			 */
			public $calls = 0;

			/**
			 * Record invocations instead of forwarding legacy hooks.
			 */
			public function maybe_handle_deprecated_hook() {
				++$this->calls;
			}
		};

		$this->assertSame( $order_id, $this->resume_order( $order_id ) );

		$this->assertGreaterThan( 0, $handler->calls );
		$this->assert_items_replaced( $before, $this->get_order_item_ids_by_type( $order_id ), array_keys( $before ) );
	}

	/**
	 * @testdox Resuming a pending order replaces line items that no longer match the cart, even when the cart hash still matches.
	 */
	public function test_create_order_resume_replaces_line_items_when_cart_hash_misses_a_quantity_change(): void {
		// A cart hash that only covers product IDs, so a quantity change doesn't change it.
		add_filter(
			'woocommerce_cart_hash',
			function ( $hash, $cart_session ) {
				unset( $hash );
				return md5( wp_json_encode( wp_list_pluck( (array) $cart_session, 'product_id' ) ) );
			},
			10,
			2
		);
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		WC()->cart->set_quantity( array_key_first( WC()->cart->get_cart() ), 3 );
		WC()->cart->calculate_totals();

		$resumed_id = $this->resume_order( $order_id );

		$this->assertSame( $order_id, $resumed_id, 'The order should still be resumed.' );
		$this->assert_line_items_match_cart( $order_id );
		$this->assertNotSame( $before['line_item'], $this->get_order_item_ids_by_type( $order_id )['line_item'], 'The line item should be replaced.' );
	}

	/**
	 * @testdox Resuming a pending order replaces line items a merchant edited, so they match the cart again.
	 */
	public function test_create_order_resume_replaces_line_items_edited_after_checkout(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		$before   = $this->get_order_item_ids_by_type( $order_id );
		$order    = wc_get_order( $order_id );
		$item     = array_values( $order->get_items() )[0];
		$item->set_quantity( 2 );
		$item->set_subtotal( (float) $item->get_subtotal() * 2 );
		$item->set_total( (float) $item->get_total() * 2 );
		$item->save();
		$order->calculate_totals();

		$this->resume_order( $order_id );

		$this->assert_line_items_match_cart( $order_id );
		$this->assertNotSame( $before['line_item'], $this->get_order_item_ids_by_type( $order_id )['line_item'], 'The edited line item should be replaced.' );
	}

	/**
	 * @testdox An Error thrown while resuming an order doesn't make a later set_data_from_cart() call skip item types.
	 */
	public function test_create_order_resume_error_does_not_leave_item_types_skipped(): void {
		$order_id = $this->create_order_with_line_item_and_fee();
		// This filter runs after the resumed order's kept item types are set and before set_data_from_cart().
		add_filter(
			'woocommerce_checkout_customer_id',
			function () {
				throw new Error( 'Extension error' );
			}
		);

		try {
			$this->resume_order( $order_id );
			$this->fail( 'The Error should reach the caller.' );
		} catch ( Error $e ) {
			$this->assertSame( 'Extension error', $e->getMessage() );
		}

		$order = new WC_Order();
		$this->sut->set_data_from_cart( $order );

		$this->assertCount( 1, $order->get_items(), 'set_data_from_cart() should add the line item.' );
	}

	/**
	 * Creates an order from a cart with one product and one fee.
	 *
	 * @param array $data Posted checkout data to add.
	 * @return int The order ID.
	 */
	private function create_order_with_line_item_and_fee( array $data = array() ): int {
		$product = WC_Helper_Product::create_simple_product();
		add_action(
			'woocommerce_cart_calculate_fees',
			function ( WC_Cart $cart ) {
				$cart->add_fee( 'Handling', 5 );
			}
		);
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$order_id = $this->sut->create_order( array_merge( array( 'payment_method' => WC_Gateway_BACS::ID ), $data ) );
		$this->assertIsInt( $order_id );

		return $order_id;
	}

	/**
	 * Creates a coupon with a usage limit, so checkout holds a use of it for each order.
	 *
	 * @param int $usage_limit The coupon's usage limit.
	 * @return WC_Coupon
	 */
	private function create_coupon_with_usage_limit( int $usage_limit ): WC_Coupon {
		$coupon = WC_Helper_Coupon::create_coupon( 'limited-coupon' );
		$coupon->set_usage_limit( $usage_limit );
		$coupon->save();

		return $coupon;
	}

	/**
	 * Creates an order from a cart with one product and the given coupon.
	 *
	 * @param WC_Coupon $coupon      The coupon to apply.
	 * @param array     $data        Posted checkout data to add.
	 * @param bool      $must_create Whether to assert that the order was created.
	 * @return int|WP_Error The order ID, or the checkout error.
	 */
	private function create_order_with_line_item_and_coupon( WC_Coupon $coupon, array $data, bool $must_create = true ) {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();

		$order_id = $this->sut->create_order( array_merge( array( 'payment_method' => WC_Gateway_BACS::ID ), $data ) );
		if ( $must_create ) {
			$this->assertIsInt( $order_id );
		}

		return $order_id;
	}

	/**
	 * Moves an order's modified date an hour back, as when the shopper retries checkout in a later request.
	 *
	 * @param int $order_id The order ID.
	 */
	private function set_order_modified_an_hour_ago( int $order_id ): void {
		$order = wc_get_order( $order_id );
		$order->set_date_modified( time() - HOUR_IN_SECONDS );
		$order->save();
	}

	/**
	 * Reads the meta keys of a coupon's held uses.
	 *
	 * @param int $coupon_id The coupon ID.
	 * @return string[]
	 */
	private function get_coupon_hold_keys( int $coupon_id ): array {
		global $wpdb;

		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key",
				$coupon_id,
				$wpdb->esc_like( '_coupon_held_' ) . '%'
			)
		);
	}

	/**
	 * Creates an order from a cart taxed at two rates, with one product, one fee, a coupon and flat rate shipping, shipped to Germany.
	 *
	 * @return int The order ID.
	 */
	private function create_order_with_shipping_taxes_and_coupon(): int {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$this->insert_tax_rate( 'DE', '19.0000', 'VAT', 1 );
		$this->insert_tax_rate( 'DE', '5.0000', 'Local tax', 2 );
		WC_Helper_Shipping::create_simple_flat_rate( 10 );
		WC()->customer->set_billing_country( 'DE' );
		WC()->customer->set_shipping_country( 'DE' );
		WC()->customer->set_is_vat_exempt( false );
		$coupon = WC_Helper_Coupon::create_coupon( 'resume-coupon' );

		$product = WC_Helper_Product::create_simple_product();
		add_action(
			'woocommerce_cart_calculate_fees',
			function ( WC_Cart $cart ) {
				$cart->add_fee( 'Handling', 5, true );
			}
		);
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->apply_coupon( $coupon->get_code() );
		WC()->cart->calculate_totals();
		$this->assertTrue( WC()->cart->has_calculated_shipping(), 'The cart should have calculated shipping.' );

		$order_id = $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) );
		$this->assertIsInt( $order_id );

		return $order_id;
	}

	/**
	 * Edits an order's items the way a merchant can in the order editor, without recalculating the order.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $edit  The edit to make.
	 */
	private function edit_order_item_amounts( WC_Order $order, string $edit ): void {
		$line_item = array_values( $order->get_items() )[0];
		$shipping  = array_values( $order->get_shipping_methods() )[0];
		$tax       = array_values( $order->get_taxes() )[0];
		$fee       = array_values( $order->get_fees() )[0];
		$coupon    = array_values( $order->get_coupons() )[0];
		$rate_id   = $tax->get_rate_id();

		switch ( $edit ) {
			case 'line_item_name':
				$line_item->set_name( 'Renamed product' );
				$line_item->save();
				break;
			case 'line_item_tax':
				$line_item->set_taxes(
					array(
						'total'    => array( $rate_id => (float) $line_item->get_total_tax() + 1 ),
						'subtotal' => array( $rate_id => (float) $line_item->get_subtotal_tax() + 1 ),
					)
				);
				$line_item->save();
				break;
			case 'line_item_tax_split':
			case 'shipping_tax_split':
			case 'fee_tax_split':
				// Moves tax from one rate to the other, so the item's tax sums don't change.
				$item        = array(
					'line_item_tax_split' => $line_item,
					'shipping_tax_split'  => $shipping,
					'fee_tax_split'       => $fee,
				)[ $edit ];
				$taxes       = $item->get_taxes();
				$first_rate  = array_key_first( $taxes['total'] );
				$second_rate = array_key_last( $taxes['total'] );
				foreach ( array_keys( $taxes ) as $tax_type ) {
					$taxes[ $tax_type ][ $first_rate ]  = (float) $taxes[ $tax_type ][ $first_rate ] + 0.1;
					$taxes[ $tax_type ][ $second_rate ] = (float) $taxes[ $tax_type ][ $second_rate ] - 0.1;
				}
				$item->set_taxes( $taxes );
				$item->save();
				break;
			case 'shipping_total':
				$shipping->set_total( (float) $shipping->get_total() + 5 );
				$shipping->save();
				break;
			case 'shipping_tax':
				$shipping->set_taxes( array( 'total' => array( $rate_id => (float) $shipping->get_total_tax() + 1 ) ) );
				$shipping->save();
				break;
			case 'tax_line':
				$tax->set_tax_total( (float) $tax->get_tax_total() + 1 );
				$tax->save();
				break;
			case 'fee_total':
				$fee->set_total( (float) $fee->get_total() + 1 );
				$fee->save();
				break;
			case 'fee_tax':
				$fee->set_taxes( array( 'total' => array( $rate_id => (float) $fee->get_total_tax() + 1 ) ) );
				$fee->save();
				break;
			case 'coupon_discount':
				$coupon->set_discount( (float) $coupon->get_discount() + 1 );
				$coupon->save();
				break;
		}
	}

	/**
	 * Asserts that an order's line items have the cart's quantities and totals.
	 *
	 * @param int $order_id The order ID.
	 */
	private function assert_line_items_match_cart( int $order_id ): void {
		$order      = wc_get_order( $order_id );
		$line_items = array_values( $order->get_items() );
		$cart_items = array_values( WC()->cart->get_cart() );

		$this->assertCount( count( $cart_items ), $line_items, 'The order should have one line item per cart item.' );
		$this->assertSame( (int) $cart_items[0]['quantity'], (int) $line_items[0]->get_quantity(), 'The line item quantity should match the cart.' );
		$this->assertSame( (float) $cart_items[0]['line_total'], (float) $line_items[0]->get_total(), 'The line item total should match the cart.' );
	}

	/**
	 * Asserts that each item type in $replaced_types was replaced once, and every other type kept its item IDs.
	 *
	 * @param array<string, int[]> $before         Item IDs by type before resuming.
	 * @param array<string, int[]> $after          Item IDs by type after resuming.
	 * @param string[]             $replaced_types The item types that should be replaced.
	 */
	private function assert_items_replaced( array $before, array $after, array $replaced_types ): void {
		$this->assertSame( array_keys( $before ), array_keys( $after ), 'The same item types should exist.' );
		foreach ( $before as $type => $ids ) {
			if ( in_array( $type, $replaced_types, true ) ) {
				$this->assertCount( count( $ids ), $after[ $type ], "The {$type} items should be added again once." );
				$this->assertEmpty( array_intersect( $ids, $after[ $type ] ), "The {$type} items should be replaced." );
			} else {
				$this->assertSame( $ids, $after[ $type ], "The {$type} items should keep their IDs." );
			}
		}
	}

	/**
	 * Changes one section of the cart without changing the cart total, so the order is still resumed. Taxes can't change
	 * on their own, since their rate IDs are also in the other items' taxes, so for taxes this changes the stored hash instead.
	 *
	 * @param int    $order_id  The order ID.
	 * @param string $item_type The order item type whose cart section changes.
	 */
	private function change_cart_section( int $order_id, string $item_type ): void {
		switch ( $item_type ) {
			case 'fee':
				add_action(
					'woocommerce_cart_calculate_fees',
					function ( WC_Cart $cart ) {
						foreach ( $cart->get_fees() as $fee ) {
							$fee->name = 'Packaging';
						}
					},
					20
				);
				break;
			case 'shipping':
				add_filter(
					'woocommerce_package_rates',
					function ( array $rates ) {
						$express = clone current( $rates );
						$express->set_id( 'express' );
						$express->set_method_id( 'express' );
						$rates['express'] = $express;
						return $rates;
					}
				);
				WC_Cache_Helper::get_transient_version( 'shipping', true );
				// The chosen method resets to the default when the number of rates changes, so choose it once the new rate exists.
				WC()->cart->calculate_totals();
				WC()->session->set( 'chosen_shipping_methods', array( 'express' ) );
				break;
			case 'coupon':
				WC()->cart->remove_coupon( 'resume-coupon' );
				WC()->cart->apply_coupon( WC_Helper_Coupon::create_coupon( 'other-coupon' )->get_code() );
				break;
			case 'tax':
				$order    = wc_get_order( $order_id );
				$snapshot = $order->get_meta( '_cart_order_items_snapshot' );

				$snapshot['hashes'][ $item_type ] = 'stale';
				$order->update_meta_data( '_cart_order_items_snapshot', $snapshot );
				$order->save();
				return;
		}

		WC()->cart->calculate_totals();
	}

	/**
	 * Adds a tax rate that also applies to shipping.
	 *
	 * @param string $country  The country code, or an empty string for every country.
	 * @param string $rate     The rate percentage.
	 * @param string $name     The rate name.
	 * @param int    $priority The rate priority, also used as its order.
	 * @param bool   $compound Whether the rate is compound.
	 */
	private function insert_tax_rate( string $country, string $rate, string $name, int $priority, bool $compound = false ): void {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => $country,
				'tax_rate'          => $rate,
				'tax_rate_name'     => $name,
				'tax_rate_priority' => (string) $priority,
				'tax_rate_compound' => $compound ? '1' : '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => (string) $priority,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Runs checkout again with the order set as awaiting payment, as when a shopper retries a failed payment.
	 *
	 * @param int   $order_id The order awaiting payment.
	 * @param array $data     Posted checkout data to add.
	 * @return int|WP_Error The order ID returned by create_order().
	 */
	private function resume_order( int $order_id, array $data = array() ) {
		$original = WC()->session->get( 'order_awaiting_payment' );
		WC()->session->set( 'order_awaiting_payment', $order_id );
		try {
			return $this->sut->create_order( array_merge( array( 'payment_method' => WC_Gateway_BACS::ID ), $data ) );
		} finally {
			WC()->session->set( 'order_awaiting_payment', $original );
		}
	}

	/**
	 * Reads an order's persisted item IDs, grouped by item type.
	 *
	 * @param int $order_id The order ID.
	 * @return array<string, int[]>
	 */
	private function get_order_item_ids_by_type( int $order_id ): array {
		$ids_by_type = array_map( 'array_keys', $this->get_order_item_names_by_id( $order_id ) );
		ksort( $ids_by_type );

		return $ids_by_type;
	}

	/**
	 * Reads the amounts of an order's items, grouped by item type and sorted, so two orders built from the same cart compare equal.
	 *
	 * @param int $order_id The order ID.
	 * @return array<string, string[]>
	 */
	private function get_order_item_amounts_by_type( int $order_id ): array {
		$order           = wc_get_order( $order_id );
		$amounts_by_type = array();
		foreach ( $order instanceof WC_Order ? $order->get_items( array( 'line_item', 'shipping', 'fee', 'coupon', 'tax' ) ) : array() as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$values = array( $item->get_product_id(), $item->get_quantity(), $item->get_subtotal(), $item->get_total(), $item->get_subtotal_tax(), $item->get_total_tax(), $item->get_taxes() );
			} elseif ( $item instanceof WC_Order_Item_Shipping ) {
				$values = array( $item->get_method_id(), $item->get_total(), $item->get_total_tax(), $item->get_taxes() );
			} elseif ( $item instanceof WC_Order_Item_Fee ) {
				$values = array( $item->get_name(), $item->get_total(), $item->get_total_tax(), $item->get_taxes() );
			} elseif ( $item instanceof WC_Order_Item_Coupon ) {
				$values = array( $item->get_code(), $item->get_discount(), $item->get_discount_tax() );
			} elseif ( $item instanceof WC_Order_Item_Tax ) {
				$values = array( $item->get_rate_id(), $item->get_tax_total(), $item->get_shipping_tax_total() );
			} else {
				continue;
			}
			array_walk_recursive(
				$values,
				function ( &$value ) {
					$value = is_numeric( $value ) ? (string) wc_format_decimal( $value ) : (string) $value;
				}
			);
			$amounts_by_type[ $item->get_type() ][] = (string) wp_json_encode( $values );
		}
		ksort( $amounts_by_type );

		return array_map(
			function ( array $amounts ): array {
				sort( $amounts );
				return $amounts;
			},
			$amounts_by_type
		);
	}

	/**
	 * Reads an order's persisted item names, keyed by item ID and grouped by item type.
	 *
	 * @param int $order_id The order ID.
	 * @return array<string, array<int, string>>
	 */
	private function get_order_item_names_by_id( int $order_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT order_item_id, order_item_name, order_item_type FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d ORDER BY order_item_id",
				$order_id
			)
		);

		$names_by_type = array();
		foreach ( $rows as $row ) {
			$names_by_type[ $row->order_item_type ][ (int) $row->order_item_id ] = $row->order_item_name;
		}

		return $names_by_type;
	}

	/**
	 * @testdox create_order_fee_lines sets tax status to 'none' for non-taxable cart fees and 'taxable' for taxable ones.
	 *
	 * @testWith [true, "taxable", ""]
	 *           [false, "none", ""]
	 *
	 * @param bool   $taxable Whether the cart fee is taxable.
	 * @param string $expected_tax_status The expected tax status for the created fee order item.
	 * @param string $expected_tax_class The expected tax class for the created fee order item.
	 */
	public function test_create_order_fee_lines_sets_correct_tax_status( $taxable, $expected_tax_status, $expected_tax_class ): void {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$add_fee = static function ( $cart ) use ( $taxable ) {
			$cart->add_fee( 'Test fee', 10, $taxable );
		};
		add_action( 'woocommerce_cart_calculate_fees', $add_fee );

		try {
			WC()->cart->calculate_totals();
			$order = wc_get_order( $this->sut->create_order( array( 'payment_method' => WC_Gateway_BACS::ID ) ) );
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $add_fee );
		}

		$fee_items = $order->get_fees();

		$this->assertCount( 1, $fee_items );

		/** @var WC_Order_Item_Fee $fee_item */
		$fee_item = array_values( $fee_items )[0];
		$this->assertSame( $expected_tax_status, $fee_item->get_tax_status() );
		$this->assertSame( $expected_tax_class, $fee_item->get_tax_class() );
	}

	/**
	 * @testdox Checkout page contains login form for guests.
	 */
	public function test_checkout_page_contains_login_form_for_guests() {
		// Ensure the user is logged out.
		wp_logout();

		// Add a product to the cart.
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );

		// Simulate visiting the checkout page.
		ob_start();
		echo do_shortcode( '[woocommerce_checkout]' );
		$output = ob_get_clean();

		// Assert that the login form is present.
		$this->assertStringContainsString( 'woocommerce-form-login', $output );
	}

	/**
	 * @testdox The woocommerce_checkout_after_cart_item_meta action fires for visible cart items in the review order template.
	 */
	public function test_checkout_after_cart_item_meta_action_fires_for_visible_items() {
		$product       = WC_Helper_Product::create_simple_product();
		$cart_item_key = WC()->cart->add_to_cart(
			$product->get_id(),
			1,
			'',
			'',
			array(
				'test_meta' => 'TEST_ITEM_META_DATA',
			)
		);

		$fired    = array();
		$callback = static function ( $cart_item, $cart_item_key ) use ( &$fired ) {
			$fired[ $cart_item_key ] = $cart_item;
			echo 'TEST_CHECKOUT_AFTER_CART_ITEM_META';
		};
		add_action( 'woocommerce_checkout_after_cart_item_meta', $callback, 10, 2 );

		$get_item_data = static function () {
			return array(
				array(
					'key'     => 'test_meta',
					'display' => 'TEST_ITEM_META_DATA',
				),
			);
		};
		add_filter( 'woocommerce_get_item_data', $get_item_data );

		$output = wc_get_template_html( 'checkout/review-order.php' );

		remove_action( 'woocommerce_checkout_after_cart_item_meta', $callback, 10 );
		remove_filter( 'woocommerce_get_item_data', $get_item_data );

		$this->assertCount( 1, $fired, 'The action should fire once for the visible cart item.' );
		$this->assertArrayHasKey( $cart_item_key, $fired, 'The action should receive the cart item key.' );
		$this->assertSame( $product->get_id(), $fired[ $cart_item_key ]['product_id'], 'The action should receive the cart item.' );
		$this->assertStringContainsString( 'TEST_ITEM_META_DATA', $output, 'The cart item data should be rendered for the test to be meaningful.' );
		$this->assertStringContainsString( 'TEST_CHECKOUT_AFTER_CART_ITEM_META', $output );

		$cell_start = strpos( $output, '<td class="product-name">' );
		$cell_end   = strpos( $output, '</td>', $cell_start );
		$marker_pos = strpos( $output, 'TEST_CHECKOUT_AFTER_CART_ITEM_META' );
		$meta_pos   = strpos( $output, 'TEST_ITEM_META_DATA' );

		$this->assertGreaterThan(
			$cell_start,
			$marker_pos,
			'The action output should be rendered inside the product name cell.'
		);
		$this->assertLessThan(
			$cell_end,
			$marker_pos,
			'The action output should be rendered inside the product name cell.'
		);
		$this->assertGreaterThan(
			$meta_pos,
			$marker_pos,
			'The action output should be rendered after the cart item data.'
		);
	}

	/**
	 * @testdox The woocommerce_checkout_after_cart_item_meta action does not fire for items hidden by woocommerce_checkout_cart_item_visible.
	 */
	public function test_checkout_after_cart_item_meta_action_does_not_fire_for_hidden_items() {
		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );

		add_filter( 'woocommerce_checkout_cart_item_visible', '__return_false' );

		$fired    = 0;
		$callback = static function () use ( &$fired ) {
			++$fired;
			echo 'TEST_CHECKOUT_AFTER_CART_ITEM_META';
		};
		add_action( 'woocommerce_checkout_after_cart_item_meta', $callback );

		$output = wc_get_template_html( 'checkout/review-order.php' );

		remove_filter( 'woocommerce_checkout_cart_item_visible', '__return_false' );
		remove_action( 'woocommerce_checkout_after_cart_item_meta', $callback );

		$this->assertSame( 0, $fired, 'The action should not fire for hidden cart items.' );
		$this->assertStringNotContainsString( 'TEST_CHECKOUT_AFTER_CART_ITEM_META', $output );
	}

	/**
	 * @testdox Returns WP_Error when line items fail to persist to the DB despite save() completing.
	 */
	public function test_create_order_returns_error_when_items_not_persisted() {
		global $wpdb;

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );

		$simulate_silent_insert_failure = function ( $order ) use ( $wpdb ) {
			$wpdb->delete(
				$wpdb->prefix . 'woocommerce_order_items',
				array( 'order_id' => $order->get_id() )
			);
			wp_cache_flush();
		};
		add_action( 'woocommerce_after_order_object_save', $simulate_silent_insert_failure );

		$data = array(
			'ship_to_different_address' => false,
			'payment_method'            => WC_Gateway_BACS::ID,
			'billing_email'             => 'customer@example.com',
		);

		try {
			$result = $this->sut->create_order( $data );
		} finally {
			remove_action( 'woocommerce_after_order_object_save', $simulate_silent_insert_failure );
			WC()->cart->empty_cart();
		}

		$this->assertInstanceOf( WP_Error::class, $result, 'create_order() should return a WP_Error when line items were not persisted.' );
		$this->assertSame( 'checkout-error', $result->get_error_code(), 'Error code should come from the checkout try/catch path.' );
		$this->assertStringContainsString( 'Order items could not be saved', $result->get_error_message(), 'Error message should surface the defense-in-depth guard message.' );
	}

	/**
	 * @testdox create_order() decides a repeat submit by the session order's status: "$status" leads to "$expected".
	 *
	 * @testWith ["processing", "refuse"]
	 *           ["completed", "refuse"]
	 *           ["on-hold", "refuse"]
	 *           ["pending", "resume"]
	 *           ["failed", "resume"]
	 *           ["cancelled", "new-order"]
	 *           ["refunded", "new-order"]
	 *
	 * @param string $status   Status the session order is in when the form is submitted again.
	 * @param string $expected What create_order() does with it: refuse, resume or new-order.
	 */
	public function test_create_order_decides_a_repeat_submit_by_the_session_order_status( string $status, string $expected ): void {
		$first_order_id = $this->leave_session_order_in_status( $status );

		$result = $this->sut->create_order( self::COD_POSTED_DATA );

		switch ( $expected ) {
			case 'refuse':
				$this->assertWPError( $result, 'A repeat submit for an order that went through must not build a new order.' );
				$this->assertSame( 'checkout-order-already-placed', $result->get_error_code() );
				$this->assertSame( array( 'order_id' => $first_order_id ), $result->get_error_data() );
				$this->assertSame( array( $first_order_id ), $this->order_ids(), 'No second order should exist.' );
				break;
			case 'resume':
				$this->assertSame( $first_order_id, $result, 'The order awaiting payment should be resumed.' );
				break;
			case 'new-order':
				$this->assertNotWPError( $result );
				$this->assertNotSame( $first_order_id, $result, 'A new order should be built.' );
				break;
			default:
				$this->fail( "Unknown expectation '{$expected}'." );
		}
	}

	/**
	 * @testdox create_order() does not treat a status the site declares payable as a repeat submit.
	 */
	public function test_create_order_does_not_treat_a_site_declared_payable_status_as_a_repeat_submit(): void {
		add_filter(
			'woocommerce_valid_order_statuses_for_payment',
			function ( $statuses ) {
				$statuses[] = OrderStatus::ON_HOLD;

				return $statuses;
			}
		);
		$this->leave_session_order_in_status( OrderStatus::ON_HOLD );

		$result = $this->sut->create_order( self::COD_POSTED_DATA );

		$this->assertNotWPError( $result, 'An on-hold order the site still lets the shopper pay for is not a repeat submit.' );
	}

	/**
	 * Leave the session the way a gateway that died right after its status change does: the order it points at
	 * has the cart's hash and the given status, and the cart was never emptied.
	 *
	 * @param string $status Status to put the order in.
	 * @return int The order ID.
	 */
	private function leave_session_order_in_status( string $status ): int {
		$product = WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) );
		WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->calculate_totals();

		$order_id = $this->sut->create_order( self::COD_POSTED_DATA );
		$this->assertNotWPError( $order_id );
		WC()->session->set( 'order_awaiting_payment', $order_id );
		wc_get_order( $order_id )->update_status( $status );

		return $order_id;
	}

	/**
	 * @testdox process_checkout() answers a repeat submit with the order-received redirect when the session order already moved past payment.
	 */
	public function test_process_checkout_answers_a_repeat_submit_with_the_order_received_redirect(): void {
		$this->use_real_session();
		$this->make_gateway_available( WC_Gateway_COD::ID );
		// What a failure the checkout could not recover leaves behind: the session order moved on, the cart was never emptied.
		$order = wc_get_order( $this->leave_session_order_in_status( OrderStatus::PROCESSING ) );
		$this->post_checkout_form( WC_Gateway_COD::ID );

		$response = $this->submit_checkout_over_ajax();

		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
		$this->assertSame( array( $order->get_id() ), $this->order_ids(), 'The retry must not build a second order.' );
		$this->assertStringContainsString( 'No second order was created', $this->latest_note( $order ), 'The merchant should see the repeat submit on the order.' );
	}

	/**
	 * @testdox process_checkout() answers a repeat submit after a card gateway's payment_complete() cleared order_awaiting_payment and the request died.
	 */
	public function test_process_checkout_answers_a_repeat_submit_after_payment_complete_cleared_the_session(): void {
		$this->use_real_session();
		$this->make_gateway_available( WC_Gateway_COD::ID );
		// What an exit inside a card gateway's status change leaves: the order paid, the older pointer cleared, the cart full.
		$order = wc_get_order( $this->leave_session_order_in_status( OrderStatus::PENDING ) );
		PaymentRecovery::remember_order_sent_to_gateway( $order->get_id() );
		$order->payment_complete( 'txn_died_in_transition' );
		$this->post_checkout_form( WC_Gateway_COD::ID );

		$response = $this->submit_checkout_over_ajax();

		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
		$this->assertSame( array( $order->get_id() ), $this->order_ids(), 'The retry must not build and charge a second order.' );
	}

	/**
	 * @testdox process_checkout() answers a repeat submit before the stock check, when the first order took the last unit.
	 */
	public function test_process_checkout_answers_a_repeat_submit_before_the_stock_check(): void {
		$this->use_real_session();
		$this->make_gateway_available( WC_Gateway_COD::ID );
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'virtual'        => true,
				'manage_stock'   => true,
				'stock_quantity' => 1,
			)
		);
		WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->calculate_totals();
		$order = wc_get_order( $this->sut->create_order( self::COD_POSTED_DATA ) );
		PaymentRecovery::remember_order_sent_to_gateway( $order->get_id() );
		$order->payment_complete( 'txn_took_the_last_unit' );
		// The retry is a new request, so its cart holds the product as it is now: out of stock.
		WC()->cart->get_cart_from_session();
		$this->post_checkout_form( WC_Gateway_COD::ID );

		$response = $this->submit_checkout_over_ajax();

		$this->assertSame( 0, wc_get_product( $product->get_id() )->get_stock_quantity(), 'The first order took the last unit.' );
		$this->assertSame( 'success', $response['result'] ?? null, 'The shopper should be sent to the order, not told the product sold out: ' . wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
	}

	/**
	 * @testdox process_checkout() answers a repeat submit for a free order whose request died after it moved past payment.
	 */
	public function test_process_checkout_answers_a_repeat_submit_for_a_free_order(): void {
		$this->use_real_session();
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'virtual'       => true,
				'regular_price' => 0,
				'price'         => 0,
			)
		);
		WC()->cart->add_to_cart( $product->get_id() );
		$this->post_checkout_form( '' );
		// A free order skips the gateway, but payment_complete() still runs its status change; a plugin dying there is the reported shape.
		$die_in_transition = function () {
			throw new Error( 'Call to a member function push_order() on null' );
		};
		add_action( 'woocommerce_order_status_processing', $die_in_transition );

		try {
			$this->submit_checkout_over_ajax();
			$this->fail( 'A free order is not recovered on the first attempt, so the Error should escape.' );
		} catch ( Error $e ) {
			$this->assertSame( 'Call to a member function push_order() on null', $e->getMessage() );
		}
		remove_action( 'woocommerce_order_status_processing', $die_in_transition );
		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->post_checkout_form( '' );

		$response = $this->submit_checkout_over_ajax();

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertTrue( $order->has_status( OrderStatus::PROCESSING ), 'The first submit completed the free order before the request died.' );
		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
		$this->assertSame( array( $order->get_id() ), $this->order_ids(), 'The retry must not build a second free order.' );
	}

	/**
	 * @testdox process_checkout() recovers an order the gateway moved on when an Error is raised inside the status transition.
	 */
	public function test_process_checkout_recovers_an_order_the_gateway_moved_on_when_the_transition_throws(): void {
		$this->use_real_session();
		$this->make_gateway_available( WC_Gateway_BACS::ID );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( WC_Gateway_BACS::ID );
		// BACS moves the order on-hold and only then empties the cart; a plugin dying in between is the reported shape.
		add_action(
			'woocommerce_order_status_on-hold',
			function () {
				throw new Error( 'Call to a member function push_order() on null' );
			}
		);

		$response = $this->submit_checkout_over_ajax();

		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
		$this->assertTrue( $order->has_status( OrderStatus::ON_HOLD ), 'The status the gateway set must stand.' );
		$this->assertTrue( WC()->cart->is_empty(), 'The cart the gateway never got to empty should be emptied.' );
		$this->assertStringContainsString( 'push_order() on null', $this->latest_note( $order ), 'The merchant should see the failure on the order.' );
		$this->assertLogged( 'error', 'push_order() on null' );
		$this->assertLogged( 'error', __FILE__ );
	}

	/**
	 * @testdox process_checkout() recovers when a gateway that calls payment_complete() dies inside the resulting status transition.
	 */
	public function test_process_checkout_recovers_when_a_payment_complete_gateway_dies_in_the_transition(): void {
		$this->use_real_session();
		$this->make_gateway_available(
			$this->create_gateway(
				'card_like',
				function ( WC_Order $order ) {
					$order->payment_complete( 'txn_1' );
				}
			)
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( 'card_like' );
		add_action(
			'woocommerce_order_status_processing',
			function () {
				throw new Error( 'Call to a member function push_order() on null' );
			}
		);

		$response = $this->submit_checkout_over_ajax();

		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertSame( $order->get_checkout_order_received_url(), $response['redirect'] ?? null );
		$this->assertTrue( $order->has_status( OrderStatus::PROCESSING ) );
		$this->assertTrue( WC()->cart->is_empty() );
	}

	/**
	 * @testdox process_checkout() recovers when an Exception follows a successful payment result.
	 */
	public function test_process_checkout_recovers_when_an_exception_follows_payment(): void {
		$this->use_real_session();
		$this->make_gateway_available( WC_Gateway_BACS::ID );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( WC_Gateway_BACS::ID );
		add_filter(
			'woocommerce_payment_successful_result',
			function () {
				throw new Exception( 'Analytics integration timed out' );
			}
		);

		$response = $this->submit_checkout_over_ajax();

		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'success', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertTrue( $order->has_status( OrderStatus::ON_HOLD ) );
		$this->assertStringContainsString( 'Analytics integration timed out', $this->latest_note( $order ) );
	}

	/**
	 * @testdox process_checkout() lets an Error raised before the gateway moved the order on escape unchanged.
	 */
	public function test_process_checkout_lets_an_error_raised_before_payment_escape(): void {
		$this->use_real_session();
		$this->make_gateway_available(
			$this->create_gateway(
				'exploding',
				function () {
					throw new Error( 'Gateway SDK not loaded' );
				}
			)
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( 'exploding' );

		try {
			$this->submit_checkout_over_ajax();
			$this->fail( 'An Error raised before payment should still reach the fatal handler.' );
		} catch ( Error $e ) {
			$this->assertSame( 'Gateway SDK not loaded', $e->getMessage() );
		}

		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertTrue( $order->has_status( OrderStatus::PENDING ), 'Nothing moved the order on, so nothing should be recovered.' );
		$this->assertFalse( WC()->cart->is_empty() );
		$this->assertStringNotContainsString( 'after payment', $this->latest_note( $order ) );
	}

	/**
	 * @testdox process_checkout() reports an Exception raised before the gateway moved the order on as a failure, as before.
	 */
	public function test_process_checkout_reports_an_exception_raised_before_payment_as_a_failure(): void {
		$this->use_real_session();
		$this->make_gateway_available(
			$this->create_gateway(
				'declining',
				function () {
					throw new Exception( 'Your card was declined.' );
				}
			)
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( 'declining' );

		$response = $this->submit_checkout_over_ajax();

		$order = wc_get_order( $this->order_ids()[0] ?? 0 );
		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( 'failure', $response['result'] ?? null, wp_json_encode( $response ) );
		$this->assertStringContainsString( 'Your card was declined.', $response['messages'] ?? '' );
		$this->assertTrue( $order->has_status( OrderStatus::PENDING ) );
		$this->assertFalse( WC()->cart->is_empty(), 'The shopper should be able to try again with the same cart.' );
	}

	/**
	 * @testdox process_checkout() remembers the order it hands to the gateway before the gateway runs.
	 */
	public function test_process_checkout_remembers_the_order_sent_to_gateway(): void {
		$this->use_real_session();

		$remembered_during_payment = null;
		$this->make_gateway_available(
			$this->create_gateway(
				'recording',
				function () use ( &$remembered_during_payment ) {
					$remembered_during_payment = WC()->session->get( 'order_sent_to_gateway' );
					throw new Exception( 'Stop after recording.' );
				}
			)
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) )->get_id() );
		$this->post_checkout_form( 'recording' );

		$this->submit_checkout_over_ajax();

		$this->assertSame( $this->order_ids()[0] ?? null, $remembered_during_payment, 'The gateway should run with its order already remembered, so a request that dies inside it can be traced back.' );
	}

	/**
	 * IDs of every order in the database, oldest first.
	 *
	 * @return int[]
	 */
	private function order_ids(): array {
		return wc_get_orders(
			array(
				'return'  => 'ids',
				'limit'   => -1,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
	}

	/**
	 * Content of the most recent note on an order, or an empty string.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	private function latest_note( WC_Order $order ): string {
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'limit'    => 1,
			)
		);

		return $notes[0]->content ?? '';
	}

	/**
	 * Build a throwaway gateway whose process_payment() runs the given callback with the order, then reports success.
	 *
	 * @param string   $id              Gateway ID.
	 * @param callable $process_payment Called with the WC_Order; throw from it to simulate a gateway failure.
	 * @return WC_Payment_Gateway
	 */
	private function create_gateway( string $id, callable $process_payment ): WC_Payment_Gateway {
		// phpcs:disable Generic.CodeAnalysis, Squiz.Commenting
		return new class( $id, $process_payment ) extends WC_Payment_Gateway {
			private $process_payment_callback;

			public function __construct( string $id, callable $process_payment ) {
				$this->id                       = $id;
				$this->title                    = $id;
				$this->enabled                  = 'yes';
				$this->process_payment_callback = $process_payment;
			}

			public function process_payment( $order_id ) {
				$order = wc_get_order( $order_id );
				( $this->process_payment_callback )( $order );

				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}
		};
		// phpcs:enable Generic.CodeAnalysis, Squiz.Commenting
	}

	/**
	 * Swap the test base's in-memory session for a real handler, which is what process_order_payment() needs (it calls save_data()).
	 *
	 * The customer is swapped for a fresh one too, because a full checkout writes the posted address into it.
	 */
	private function use_real_session(): void {
		$this->original_session = WC()->session;

		WC()->session = new WC_Session_Handler();
		WC()->session->init();
		WC()->session->set_customer_session_cookie( true );
		WC()->customer = new WC_Customer( 0, true );
	}

	/**
	 * Make a gateway available at checkout without touching stored settings: a registered one by ID, or an instance.
	 *
	 * @param string|WC_Payment_Gateway $gateway Gateway ID or gateway object.
	 */
	private function make_gateway_available( $gateway ): void {
		$gateway = $gateway instanceof WC_Payment_Gateway ? $gateway : WC()->payment_gateways()->payment_gateways()[ $gateway ];

		add_filter(
			'woocommerce_available_payment_gateways',
			function ( $gateways ) use ( $gateway ) {
				$gateways[ $gateway->id ] = $gateway;

				return $gateways;
			}
		);
	}

	/**
	 * Fill the request the way the classic checkout form posts it, for a guest buying a virtual product.
	 *
	 * Call it after use_real_session(): the nonce takes its logged-out user ID from the session, so one created
	 * before the swap fails verification after it.
	 *
	 * @param string $payment_method Gateway ID.
	 */
	private function post_checkout_form( string $payment_method ): void {
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );

		$_POST    = array(
			'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
			'payment_method'                     => $payment_method,
			'billing_first_name'                 => 'Ada',
			'billing_last_name'                  => 'Lovelace',
			'billing_address_1'                  => '1 Analytical Engine Way',
			'billing_city'                       => 'Los Angeles',
			'billing_state'                      => 'CA',
			'billing_postcode'                   => '90210',
			'billing_country'                    => 'US',
			'billing_email'                      => 'customer@example.com',
			'billing_phone'                      => '555-555-5555',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; the request carries the nonce created just above.
	}

	/**
	 * Run process_checkout() as the checkout JS does, returning the JSON it answers with.
	 *
	 * Anything other than the wp_send_json() exit, such as an Error a hook raises, propagates to the caller.
	 * The exit is an Error rather than an Exception because process_checkout() catches Exception itself.
	 *
	 * Cannot drive a gateway that returns success: its exit happens inside process_order_payment(), so
	 * process_checkout() catches it and recovers it as a post-payment failure, and two JSON bodies come back.
	 * Make the gateway throw before that point, or take the repeat-submit path, which exits outside the catch.
	 *
	 * @return array Decoded JSON response.
	 */
	private function submit_checkout_over_ajax(): array {
		$throw_instead_of_dying = function () {
			return function () {
				throw new Error( 'wp_die' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $throw_instead_of_dying );
		$outer_buffer_level = ob_get_level();
		ob_start();

		try {
			$this->sut->process_checkout();
			$this->fail( 'process_checkout() should end the request with wp_send_json().' );
		} catch ( Error $e ) {
			if ( 'wp_die' !== $e->getMessage() ) {
				throw $e;
			}
			$output = (string) ob_get_clean();
		} finally {
			while ( ob_get_level() > $outer_buffer_level ) {
				ob_end_clean();
			}
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $throw_instead_of_dying );
		}

		$decoded = json_decode( $output, true );
		$this->assertIsArray( $decoded, $output );

		return $decoded;
	}

	/**
	 * @testdox Checkout tolerates non-array cart variation data when building contextual item names.
	 */
	public function test_create_order_line_items_tolerates_malformed_variation_data(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Checkout Malformed Variation Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '',
			)
		);

		$order = wc_create_order();

		$malformed_variation_filter = function ( $cart_contents ) {
			foreach ( $cart_contents as &$cart_item ) {
				$cart_item['variation'] = 'malformed variation data';
			}
			unset( $cart_item );

			return $cart_contents;
		};

		try {
			$this->add_variation_to_cart( $product, $variation );
			add_filter( 'woocommerce_get_cart_contents', $malformed_variation_filter );

			$this->sut->create_order_line_items( $order, WC()->cart );
			$order->save();

			$items = array_values( wc_get_order( $order->get_id() )->get_items() );
			$this->assertCount( 1, $items );
			$this->assertSame( $variation->get_name(), $items[0]->get_name() );
			$this->assertCount( 0, $items[0]->get_meta_data(), 'Malformed variation data should not be stored as item meta.' );
		} finally {
			WC()->cart->empty_cart();
			$order->delete( true );
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox Checkout merges selected taxonomy Any attributes into the item name without duplicating them as metadata.
	 */
	public function test_create_order_line_items_merges_taxonomy_any_attributes_and_dedupes_meta(): void {
		list( $product, $variation ) = WC_Helper_Product::create_variation_product_with_global_attributes(
			'Checkout Taxonomy Any Product',
			array(
				'pa_size'   => 'huge',
				'pa_number' => '',
			)
		);

		$order = wc_create_order();

		try {
			$this->add_variation_to_cart( $product, $variation );
			$this->sut->create_order_line_items( $order, WC()->cart );
			$order->save();

			$items = array_values( $order->get_items() );
			$this->assertCount( 1, $items );
			$this->assertSame( 'Checkout Taxonomy Any Product - huge, 1', $items[0]->get_name() );
			$this->assertSame( '1', $items[0]->get_meta( 'pa_number' ), 'The selected Any value should remain stored as item meta.' );
			$this->assertCount( 0, $items[0]->get_formatted_meta_data(), 'Selected Any values included in the item name should not be duplicated as metadata.' );
		} finally {
			WC()->cart->empty_cart();
			$order->delete( true );
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * @testdox Persisted order item names use raw custom Any values so order meta dedup keeps working.
	 *
	 * @dataProvider custom_any_value_provider
	 *
	 * @param string $selected_value Selected custom attribute value.
	 * @param string $expected_name  Expected persisted order item name.
	 */
	public function test_create_order_line_items_persists_raw_custom_any_values( string $selected_value, string $expected_name ): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( 'finish' );
		$attribute->set_options( array( 'gloss', 'matte', 'Black & White' ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		$product->set_name( 'Canonical Name Product' );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'finish' => '' ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		$filter_option_name = static function ( $value ) {
			return 'gloss' === $value ? 'Polished' : $value;
		};
		add_filter( 'woocommerce_variation_option_name', $filter_option_name );

		$order = wc_create_order();

		try {
			$this->add_variation_to_cart( $product, $variation, array( 'attribute_finish' => $selected_value ) );
			$this->sut->create_order_line_items( $order, WC()->cart );
			$order->save();

			$items = array_values( $order->get_items() );
			$this->assertCount( 1, $items );
			$this->assertSame( $expected_name, $items[0]->get_name(), 'Persisted names must use raw values, not woocommerce_variation_option_name output.' );
			$this->assertCount( 0, $items[0]->get_formatted_meta_data(), 'The raw value in the name must keep order meta dedup working.' );
		} finally {
			WC()->cart->empty_cart();
			$order->delete( true );
			$variation->delete( true );
			$product->delete( true );
		}
	}

	/**
	 * Provides selected custom Any values and their expected persisted names.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function custom_any_value_provider(): array {
		return array(
			'raw value wins over filtered label' => array( 'gloss', 'Canonical Name Product - gloss' ),
			'entity-bearing value dedupes'       => array( 'Black & White', 'Canonical Name Product - Black & White' ),
		);
	}

	/**
	 * Adds a variation to the cart, asserting success, and calculates totals.
	 *
	 * @param WC_Product $product    Variable product.
	 * @param WC_Product $variation  Variation to add.
	 * @param array      $attributes Selected variation attributes.
	 */
	private function add_variation_to_cart( $product, $variation, array $attributes = array(
		'attribute_pa_size'   => 'huge',
		'attribute_pa_number' => '1',
	) ): void {
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1, $variation->get_id(), $attributes );
		$this->assertNotFalse( $cart_item_key, 'The variation should be added to the cart.' );
		WC()->cart->calculate_totals();
	}

	/**
	 * @testdox 'validate_checkout' refuses a billing country the store doesn't sell to.
	 */
	public function test_validate_checkout_refuses_a_billing_country_the_store_does_not_sell_to() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$data   = array(
			'billing_country'           => 'DE',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertEquals(
			'Sorry, we do not allow orders from the provided country (Germany)',
			$errors->get_error_message( 'billing_country_not_allowed' )
		);
		$this->assertEquals( array( 'id' => 'billing_country' ), $errors->get_error_data( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' accepts a billing country the store sells to.
	 *
	 * @testWith ["specific", "US"]
	 *           ["all", "DE"]
	 *
	 * @param string $allowed_countries Value of the 'woocommerce_allowed_countries' option.
	 * @param string $billing_country   Posted billing country.
	 */
	public function test_validate_checkout_accepts_a_billing_country_the_store_sells_to( $allowed_countries, $billing_country ) {
		update_option( 'woocommerce_allowed_countries', $allowed_countries );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$data   = array(
			'billing_country'           => $billing_country,
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertEquals( '', $errors->get_error_message( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' checks the customer's billing country when the field isn't posted.
	 */
	public function test_validate_checkout_falls_back_to_the_customers_billing_country() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$original_billing_country = WC()->customer->get_billing_country();

		// A store that removes the field posts no value, and the session country is what calculates tax.
		WC()->customer->set_billing_country( 'DE' );

		$data   = array( 'ship_to_different_address' => false );
		$errors = new WP_Error();

		try {
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			WC()->customer->set_billing_country( $original_billing_country );
		}

		$this->assertEquals(
			'Sorry, we do not allow orders from the provided country (Germany)',
			$errors->get_error_message( 'billing_country_not_allowed' )
		);
	}

	/**
	 * @testdox 'validate_checkout' refuses the order when the customer object isn't set up yet.
	 */
	public function test_validate_checkout_refuses_without_a_customer_object() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$original_customer = WC()->customer;

		WC()->customer = null;

		$data   = array( 'ship_to_different_address' => false );
		$errors = new WP_Error();

		try {
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			WC()->customer = $original_customer;
		}

		$this->assertSame(
			array( 'Please enter a billing country.' ),
			$errors->get_error_messages( 'billing_country_validation' ),
			'Without a customer object there is no billing country, so the order cannot be taxed or placed.'
		);
	}

	/**
	 * @testdox 'validate_checkout' still checks a billing country field a plugin has re-typed.
	 *
	 * 'validate_posted_data' only checks a field it still recognises as a country, so the selling location
	 * check can't assume it has already run.
	 */
	public function test_validate_checkout_checks_a_retyped_billing_country_field() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$this->retype_billing_country_field();

		$data   = array(
			'billing_country'           => 'ZZ',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( array( "'ZZ' is not a valid country code." ), $errors->get_error_messages( 'billing_country_validation' ) );
	}

	/**
	 * @testdox 'validate_checkout' refuses a billing country that isn't a string.
	 *
	 * 'wc_clean' maps over arrays, so 'billing_country[]=DE' arrives as one. Reaching 'country_exists' with it
	 * would be a TypeError, and letting it through would leave the order with no taxable country.
	 */
	public function test_validate_checkout_refuses_a_non_string_billing_country() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$this->retype_billing_country_field();

		$data   = array(
			'billing_country'           => array( 'DE' ),
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( array( 'Please enter a billing country.' ), $errors->get_error_messages( 'billing_country_validation' ) );
		$this->assertSame( array(), $errors->get_error_messages( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' refuses an empty billing country a plugin left unvalidated.
	 *
	 * 'WC_AJAX::update_order_review' writes whatever country it is sent onto the session customer, so a store
	 * whose checkout no longer has the field can reach 'validate_checkout' with nothing to tax.
	 */
	public function test_validate_checkout_refuses_an_empty_billing_country() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$remove_billing_country = function ( $fields ) {
			unset( $fields['billing']['billing_country'] );
			return $fields;
		};

		$this->extra_field_filters[] = $remove_billing_country;

		add_filter( 'woocommerce_checkout_fields', $remove_billing_country );

		$original_country = WC()->customer->get_billing_country();

		WC()->customer->set_billing_country( '' );

		$data   = array( 'ship_to_different_address' => false );
		$errors = new WP_Error();

		try {
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			WC()->customer->set_billing_country( $original_country );
		}

		$this->assertSame(
			array( 'This store cannot accept your order without a billing country.' ),
			$errors->get_error_messages( 'billing_country_validation' ),
			'With no field on the form the shopper cannot act on a notice asking for the country.'
		);
	}

	/**
	 * @testdox 'validate_checkout' leaves the required-field notice alone for an empty billing country.
	 */
	public function test_validate_checkout_does_not_duplicate_the_required_billing_country_notice() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$data   = array(
			'billing_country'           => '',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( array(), $errors->get_error_messages( 'billing_country_validation' ) );
		$this->assertNotEmpty(
			$errors->get_error_messages( 'billing_country_required' ),
			"'validate_posted_data' reports the empty field, so the shopper should only see that one notice."
		);
	}

	/**
	 * @testdox 'validate_checkout' prefers the posted billing country over the one stored on the customer.
	 */
	public function test_validate_checkout_prefers_the_posted_billing_country() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$original_billing_country = WC()->customer->get_billing_country();

		WC()->customer->set_billing_country( 'DE' );

		$data   = array(
			'billing_country'           => 'US',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		try {
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			WC()->customer->set_billing_country( $original_billing_country );
		}

		$this->assertEquals( '', $errors->get_error_message( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' reports an unknown billing country left on the customer.
	 */
	public function test_validate_checkout_reports_an_unknown_billing_country_left_on_the_customer() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$original_billing_country = WC()->customer->get_billing_country();

		// update_order_review() stores whatever country it is sent, so an unposted one is never checked elsewhere.
		WC()->customer->set_billing_country( 'XX' );

		$data   = array( 'ship_to_different_address' => false );
		$errors = new WP_Error();

		try {
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			WC()->customer->set_billing_country( $original_billing_country );
		}

		// An unknown code is not a selling-location refusal, so it gets the same message a posted one gets.
		$this->assertSame( array( "'XX' is not a valid country code." ), $errors->get_error_messages( 'billing_country_validation' ) );
		$this->assertSame( array(), $errors->get_error_messages( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' leaves a non-existing billing country to 'validate_posted_data'.
	 */
	public function test_validate_checkout_leaves_a_non_existing_billing_country_alone() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$data   = array(
			'billing_country'           => 'XX',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( array( "'XX' is not a valid country code." ), $errors->get_error_messages( 'billing_country_validation' ) );
		$this->assertSame( array(), $errors->get_error_messages( 'billing_country_not_allowed' ) );
	}

	/**
	 * @testdox 'validate_checkout' refuses a posted foreign billing address on a store with a physical product.
	 *
	 * Drives the real request path so the check is exercised against the shape 'get_posted_data' produces, and
	 * alongside the shipping check: both fieldsets hold the refused country, so both notices are expected.
	 */
	public function test_validate_checkout_refuses_a_posted_foreign_billing_country_with_shipping() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );
		add_filter( 'wc_shipping_enabled', '__return_true' );
		FunctionsMockerHack::add_function_mocks(
			array(
				'wc_get_shipping_method_count' => function () {
					return 1;
				},
			)
		);

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Restored in the finally block.
		$_POST         = array(
			'billing_first_name' => 'Test',
			'billing_last_name'  => 'Shopper',
			'billing_address_1'  => 'Unter den Linden 1',
			'billing_city'       => 'Berlin',
			'billing_postcode'   => '10117',
			'billing_phone'      => '5555555555',
			'billing_email'      => 'shopper@example.com',
			'billing_country'    => 'DE',
			'billing_state'      => 'DE-BE',
			'payment_method'     => 'cod',
		);

		$errors            = new WP_Error();
		$original_billing  = WC()->customer->get_billing( 'edit' );
		$original_shipping = WC()->customer->get_shipping( 'edit' );

		try {
			$data           = $this->sut->get_posted_data();
			$needs_shipping = WC()->cart->needs_shipping();

			// Writes the posted address onto the shared customer singleton, so it is restored below.
			$this->sut->update_session( $data );
			$this->sut->validate_checkout( $data, $errors );
		} finally {
			$_POST = $original_post;
			remove_filter( 'wc_shipping_enabled', '__return_true' );

			foreach ( $original_billing as $key => $value ) {
				WC()->customer->{"set_billing_$key"}( $value );
			}

			foreach ( $original_shipping as $key => $value ) {
				WC()->customer->{"set_shipping_$key"}( $value );
			}

			WC()->customer->save();
		}

		$this->assertTrue( $needs_shipping, 'The shipping check should have run alongside the billing one.' );
		$this->assertSame( 'DE', $data['shipping_country'], "'get_posted_data' copies the billing country when there is no separate shipping address." );
		$this->assertSame(
			array( 'Sorry, we do not allow orders from the provided country (Germany)' ),
			$errors->get_error_messages( 'billing_country_not_allowed' )
		);
		$this->assertSame(
			array( 'Unfortunately, <strong>we do not ship to Germany</strong>. Please enter an alternative shipping address.' ),
			$errors->get_error_messages( 'shipping' ),
			'Shipping countries default to the selling countries, so the copied shipping address is refused too.'
		);
	}

	/**
	 * @testdox 'validate_checkout' refuses a blank billing country the store made optional.
	 *
	 * 'validate_posted_data' skips the required check for an optional or hidden field, and 'update_session'
	 * copies the blank onto the customer, so the order would be placed with no taxable country.
	 *
	 * @testWith ["required", false, "Please enter a billing country."]
	 *           ["hidden", true, "This store cannot accept your order without a billing country."]
	 *
	 * @param string $property Field property a store commonly overrides.
	 * @param bool   $value    Value it is set to.
	 * @param string $message  Notice the shopper sees, which asks for the country only when the field is visible.
	 */
	public function test_validate_checkout_refuses_a_blank_billing_country_the_store_made_optional( $property, $value, $message ) {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$relax_billing_country = function ( $fields ) use ( $property, $value ) {
			$fields['billing']['billing_country'][ $property ] = $value;
			return $fields;
		};

		$this->extra_field_filters[] = $relax_billing_country;

		add_filter( 'woocommerce_checkout_fields', $relax_billing_country );

		$data   = array(
			'billing_country'           => '',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame( array(), $errors->get_error_messages( 'billing_country_required' ), "The store's own setting should keep 'validate_posted_data' quiet." );
		$this->assertSame( array( $message ), $errors->get_error_messages( 'billing_country_validation' ) );
	}

	/**
	 * @testdox 'validate_checkout' doesn't ask for a billing country the store renders as a hidden input.
	 *
	 * 'validate_posted_data' keys its required check on the 'hidden' flag, so a field hidden by its type alone
	 * has to be recognised here.
	 */
	public function test_validate_checkout_refuses_a_blank_billing_country_in_a_hidden_input() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );

		$hide_billing_country = function ( $fields ) {
			$fields['billing']['billing_country']['type']     = 'hidden';
			$fields['billing']['billing_country']['required'] = false;
			return $fields;
		};

		$this->extra_field_filters[] = $hide_billing_country;

		add_filter( 'woocommerce_checkout_fields', $hide_billing_country );

		$data   = array(
			'billing_country'           => '',
			'ship_to_different_address' => false,
		);
		$errors = new WP_Error();

		$this->sut->validate_checkout( $data, $errors );

		$this->assertSame(
			array( 'This store cannot accept your order without a billing country.' ),
			$errors->get_error_messages( 'billing_country_validation' )
		);
	}

	/**
	 * @testdox 'validate_checkout' reports a missing billing country once when the order needs shipping.
	 *
	 * 'get_posted_data' copies the billing country onto the shipping address, so one blank would otherwise
	 * raise the shipping notice as well.
	 */
	public function test_validate_checkout_does_not_add_the_shipping_notice_for_a_missing_billing_country() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'US' ) );
		add_filter( 'wc_shipping_enabled', '__return_true' );
		FunctionsMockerHack::add_function_mocks(
			array(
				'wc_get_shipping_method_count' => function () {
					return 1;
				},
			)
		);

		$remove_billing_country = function ( $fields ) {
			unset( $fields['billing']['billing_country'] );
			return $fields;
		};

		$this->extra_field_filters[] = $remove_billing_country;

		add_filter( 'woocommerce_checkout_fields', $remove_billing_country );

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$original_billing_country  = WC()->customer->get_billing_country();
		$original_shipping_country = WC()->customer->get_shipping_country();

		WC()->customer->set_billing_country( '' );
		WC()->customer->set_shipping_country( '' );

		$data   = array(
			'ship_to_different_address' => false,
			'payment_method'            => 'cod',
		);
		$errors = new WP_Error();

		try {
			$needs_shipping = WC()->cart->needs_shipping();

			$this->sut->validate_checkout( $data, $errors );
		} finally {
			remove_filter( 'wc_shipping_enabled', '__return_true' );
			WC()->customer->set_billing_country( $original_billing_country );
			WC()->customer->set_shipping_country( $original_shipping_country );
		}

		$this->assertTrue( $needs_shipping, 'The shipping check should have run alongside the billing one.' );
		$this->assertSame(
			array( 'This store cannot accept your order without a billing country.' ),
			$errors->get_error_messages( 'billing_country_validation' )
		);
		$this->assertSame( array(), $errors->get_error_messages( 'shipping' ), 'One missing country should raise one notice.' );
	}

	/**
	 * @testdox Classic checkout never asks for a password. A new account gets a generated one, even if a password is posted, and the shopper is not logged in.
	 */
	public function test_process_customer_creates_account_with_generated_password(): void {
		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		add_filter( 'pre_wp_mail', '__return_true' );
		$auth_cookies = did_action( 'set_auth_cookie' );

		$this->assertArrayNotHasKey( 'account_password', (array) $this->sut->get_checkout_fields( 'account' ), 'The form should not ask for a password.' );

		$this->sut->process_customer(
			array(
				'createaccount'    => 1,
				'billing_email'    => 'classic-generated@example.com',
				'account_password' => 'chosen-Password-123',
			)
		);

		$customer = get_user_by( 'email', 'classic-generated@example.com' );
		$this->assertInstanceOf( WP_User::class, $customer, 'The account should be created.' );
		$this->assertFalse( wp_check_password( 'chosen-Password-123', $customer->user_pass, $customer->ID ), 'A posted password should be ignored.' );
		$this->assertSame( $auth_cookies, did_action( 'set_auth_cookie' ), 'Checkout should not set a login cookie.' );
		$this->assertSame( $customer->ID, get_current_user_id(), 'The new account should be the current user while checkout creates the order.' );
		$this->assertSame( $customer->ID, $this->sut->customer_id, 'The new account should be the default order customer.' );
		$this->assertNull( WC()->session->get( 'reload_checkout' ), 'Checkout should not reload as the shopper is not logged in.' );
	}

	/**
	 * @testdox A retry after a failed payment reuses the new account without firing woocommerce_register_post again, so code that creates accounts elsewhere on that hook runs once.
	 */
	public function test_process_customer_retry_does_not_fire_register_post_again(): void {
		wp_set_current_user( 0 );
		WC()->session->set( 'new_account', null );
		add_filter( 'pre_wp_mail', '__return_true' );
		$register_post = 0;
		$count         = function () use ( &$register_post ) {
			++$register_post;
		};
		add_action( 'woocommerce_register_post', $count );
		$data = array(
			'createaccount' => 1,
			'billing_email' => 'classic-retry@example.com',
		);

		try {
			$this->sut->process_customer( $data );
			$first_id = $this->sut->customer_id;
			// The failed payment attempt ends logged out, as process_checkout() does.
			wc_get_container()->get( NewAccountSession::class )->reset_current_user_before_payment();

			$this->sut->process_customer( $data );
		} finally {
			remove_action( 'woocommerce_register_post', $count );
			wc_get_container()->get( NewAccountSession::class )->reset_current_user_before_payment();
			WC()->session->set( 'new_account', null );
		}

		$this->assertGreaterThan( 0, $first_id, 'The first attempt should create the account.' );
		$this->assertSame( $first_id, $this->sut->customer_id, 'The retry should reuse the account.' );
		$this->assertSame( 1, $register_post, 'woocommerce_register_post should only fire for the first attempt.' );
	}

	/**
	 * @testdox process_checkout() lets order hooks see the new account as the current user, then runs payment logged out.
	 */
	public function test_process_checkout_resets_new_account_user_before_payment(): void {
		wp_set_current_user( 0 );
		$account_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$product    = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );
		$order = WC_Helper_Order::create_order( 0 );
		$order->set_total( 10 );
		$order->save();
		$posted_data = array( 'payment_method' => 'test_gateway' );

		$user_on_order_processed = null;
		$user_on_payment         = null;
		$record_order_processed  = function () use ( &$user_on_order_processed ) {
			$user_on_order_processed = get_current_user_id();
		};

		$sut = $this->getMockBuilder( WC_Checkout::class )->onlyMethods(
			array( 'get_posted_data', 'update_session', 'validate_checkout', 'process_customer', 'create_order', 'process_order_payment', 'send_ajax_failure_response' )
		)->getMock();
		$sut->method( 'get_posted_data' )->willReturn( $posted_data );
		$sut->method( 'process_customer' )->willReturnCallback(
			function () use ( $account_id ) {
				wc_get_container()->get( NewAccountSession::class )->set_current_user_for_order( $account_id );
			}
		);
		$sut->method( 'create_order' )->willReturn( $order->get_id() );
		$sut->expects( $this->once() )->method( 'process_order_payment' )->willReturnCallback(
			function () use ( &$user_on_payment ) {
				$user_on_payment = get_current_user_id();
			}
		);

		add_action( 'woocommerce_checkout_order_processed', $record_order_processed );
		$original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test request.
		$_REQUEST         = array( 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
		try {
			$sut->process_checkout();
		} finally {
			$_REQUEST = $original_request;
			remove_action( 'woocommerce_checkout_order_processed', $record_order_processed );
		}

		$this->assertSame( $account_id, $user_on_order_processed, 'Order hooks should see the new account as the current user.' );
		$this->assertSame( 0, $user_on_payment, 'Payment should run logged out, so gateway nonces work on logged out follow-up requests.' );
		$this->assertSame( 0, get_current_user_id(), 'The visitor should be logged out after checkout.' );
	}

	/**
	 * @testdox process_checkout() makes the visitor logged out again before it sends a failure response.
	 */
	public function test_process_checkout_resets_new_account_user_on_failure(): void {
		wp_set_current_user( 0 );
		$account_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$product    = WC_Helper_Product::create_simple_product();
		WC()->cart->add_to_cart( $product->get_id() );
		$user_on_failure = null;

		$sut = $this->getMockBuilder( WC_Checkout::class )->onlyMethods(
			array( 'get_posted_data', 'update_session', 'validate_checkout', 'process_customer', 'create_order', 'process_order_payment', 'send_ajax_failure_response' )
		)->getMock();
		$sut->method( 'get_posted_data' )->willReturn( array( 'payment_method' => 'test_gateway' ) );
		$sut->method( 'process_customer' )->willReturnCallback(
			function () use ( $account_id ) {
				wc_get_container()->get( NewAccountSession::class )->set_current_user_for_order( $account_id );
			}
		);
		$sut->method( 'create_order' )->willThrowException( new Exception( 'Order creation failed.' ) );
		$sut->expects( $this->never() )->method( 'process_order_payment' );
		$sut->expects( $this->once() )->method( 'send_ajax_failure_response' )->willReturnCallback(
			function () use ( &$user_on_failure ) {
				$user_on_failure = get_current_user_id();
			}
		);

		$original_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test request.
		$_REQUEST         = array( 'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ) );
		try {
			$sut->process_checkout();
		} finally {
			$_REQUEST = $original_request;
		}

		$this->assertSame( 0, $user_on_failure, 'The failure response should be for a logged out visitor.' );
	}
}
