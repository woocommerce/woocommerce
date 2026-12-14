<?php
/**
 * Checkout session refresh tests.
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\StoreApi\Utilities\SessionConcurrencyGuard;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Tests for orders placed while another request of the same shopper saves the session.
 */
class CheckoutSessionRefreshTests extends \WC_Unit_Test_Case {
	use StoreApiRestTestCaseTrait {
		with_direct_product_attribute_lookup_updates as public; // As WC_Unit_Test_Case declares it.
	}

	/**
	 * Product in the cart.
	 *
	 * @var \WC_Product
	 */
	private $product;

	/**
	 * Session as this request loaded it.
	 *
	 * @var array
	 */
	private $loaded;

	/**
	 * Cookies before the test.
	 *
	 * @var array
	 */
	private $cookies_before_test;

	/**
	 * Fill the cart and save the session, as a request that has just loaded it.
	 */
	public function setUp(): void {
		parent::setUp();
		// These tests need a session that is stored.
		remove_filter( 'woocommerce_session_handler', array( $this, 'set_mock_session_handler' ) );

		$this->cookies_before_test = $_COOKIE;
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		$this->initialize_store_api_server();

		$fixtures = new FixtureData();
		$fixtures->payments_enable_bacs();
		$fixtures->shipping_add_flat_rate();
		$fixtures->shipping_add_flat_rate_instance();
		foreach ( \WC_Shipping_Zones::get_zone( 0 )->get_shipping_methods() as $instance_id => $method ) {
			update_option(
				'woocommerce_flat_rate_' . $instance_id . '_settings',
				array(
					'title'      => 'Flat rate',
					'tax_status' => 'none',
					'cost'       => '10',
				)
			);
		}
		\WC_Cache_Helper::get_transient_version( 'shipping', true );

		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		update_option( 'woocommerce_checkout_phone_field', 'optional' );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );
		WC()->session = null;
		WC()->initialize_session();
		WC()->customer = new \WC_Customer( get_current_user_id(), true );

		$this->product = \WC_Helper_Product::create_simple_product();
		$this->product->set_regular_price( '10' );
		$this->product->save();
		wc_empty_cart();
		WC()->cart->add_to_cart( $this->product->get_id(), 1 );
		WC()->customer->set_billing_city( 'Loaded' );
		WC()->customer->set_shipping_country( 'GB' );
		WC()->customer->set_shipping_postcode( 'cb241ab' );
		WC()->customer->save();
		WC()->cart->calculate_totals();
		WC()->session->save_data();

		$this->loaded = WC()->session->get_session_data_from_storage();
		$this->assertFalse( SessionConcurrencyGuard::has_changed( WC()->session ), 'Setup: the guard should start from the stored session.' );
		$this->assertCount( 1, WC()->session->get( 'chosen_shipping_methods' ), 'Setup: a shipping rate should be chosen in the session.' );
		$this->assertStringStartsWith( 'flat_rate:', WC()->session->get( 'chosen_shipping_methods' )[0] );
		$this->assertArrayHasKey( 'chosen_shipping_methods', $this->loaded, 'Setup: the chosen rate should be stored.' );
		$this->assertArrayHasKey( 'shipping_for_package_0', $this->loaded, 'Setup: the package rates should be stored.' );
		$this->assertArrayHasKey( 'cart', $this->loaded, 'Setup: the cart should be stored.' );
		$this->assertArrayHasKey( 'customer', $this->loaded, 'Setup: the customer should be stored.' );
	}

	/**
	 * Restore the globals.
	 */
	public function tearDown(): void {
		$_COOKIE                   = $this->cookies_before_test;
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( 0 );
		// Before the parent restores the hooks, so that those of the new session are removed with the others.
		WC()->session = null;
		WC()->initialize_session();
		parent::tearDown();
	}

	/**
	 * Store session values as another request of the shopper would, after this one loaded the session.
	 *
	 * @param array $values Values by session key, null to remove a key.
	 */
	private function store_from_another_request( array $values ): void {
		global $wpdb;

		$data = $this->loaded;
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				unset( $data[ $key ] );
			} else {
				$data[ $key ] = maybe_serialize( $value );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulates another request.
		$updated = $wpdb->update( $wpdb->prefix . 'woocommerce_sessions', array( 'session_value' => maybe_serialize( $data ) ), array( 'session_key' => WC()->session->get_customer_id() ) );
		$this->assertSame( 1, $updated, 'Setup: the stored session should change.' );
		$this->assertTrue( SessionConcurrencyGuard::has_changed( WC()->session ), 'Setup: the guard should see the change.' );
	}

	/**
	 * Get a value of the loaded session.
	 *
	 * @param string $key Session key.
	 * @return mixed
	 */
	private function loaded_value( string $key ) {
		return maybe_unserialize( $this->loaded[ $key ] ?? null );
	}

	/**
	 * Place an order.
	 *
	 * @param array $params Parameters to add to the request, null to leave one out.
	 * @return \WP_REST_Response
	 */
	private function place_order( array $params = array() ): \WP_REST_Response {
		$address = array(
			'first_name' => 'Ada',
			'last_name'  => 'Lovelace',
			'address_1'  => '12 Test Street',
			'city'       => 'Posted',
			'state'      => '',
			'postcode'   => 'cb241ab',
			'country'    => 'GB',
			'email'      => 'ada@example.com',
		);
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array_filter(
				array_merge(
					array(
						'billing_address'  => (object) $address,
						'shipping_address' => (object) array_diff_key( $address, array( 'email' => true ) ),
						'payment_method'   => 'bacs',
						'expected_total'   => '100000',
					),
					$params
				),
				static fn( $value ) => null !== $value
			)
		);

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Assert that the order was refused because the session changed.
	 *
	 * @param \WP_REST_Response $response Response.
	 */
	private function assert_refused( \WP_REST_Response $response ): void {
		$this->assertSame( 409, $response->get_status(), print_r( $response->get_data(), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertSame( 'woocommerce_rest_checkout_session_changed', $response->get_data()['code'] );
		$this->assertSame( array(), wc_get_orders( array( 'customer_id' => get_current_user_id() ) ), 'A refused request must not leave an order.' );
	}

	/**
	 * Assert that the order was placed and return it.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @return \WC_Order
	 */
	private function assert_placed( \WP_REST_Response $response ): \WC_Order {
		$this->assertSame( 200, $response->get_status(), print_r( $response->get_data(), true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
		return wc_get_order( $response->get_data()['order_id'] );
	}

	/**
	 * @testdox An order is placed, with the data it carries, when the checkout page saved an address and a field meanwhile.
	 *
	 * @testWith ["100000"]
	 *           [null]
	 * @param string|null $expected_total Total the shopper confirmed, null for a client that does not send it.
	 */
	public function test_order_placed_when_the_page_saved_data_meanwhile( ?string $expected_total ): void {
		$cart = $this->loaded_value( 'cart' );
		foreach ( $cart as &$item ) {
			$item['line_subtotal']     = 8.77;
			$item['line_subtotal_tax'] = 1.23;
			$item['line_tax']          = 1.23;
			$item['line_total']        = 8.77;
			$item['line_tax_data']     = array(
				'subtotal' => array( 1 => 1.23 ),
				'total'    => array( 1 => 1.23 ),
			);
		}
		unset( $item );

		$this->store_from_another_request(
			array(
				'cart'                       => $cart,
				'cart_totals'                => array_merge( $this->loaded_value( 'cart_totals' ), array( 'total_tax' => 1.23 ) ),
				'customer'                   => array_merge( $this->loaded_value( 'customer' ), array( 'city' => 'Saved' ) ),
				'chosen_payment_method'      => 'cheque',
				'store_api_customer_note'    => 'Saved note',
				'shipping_for_package_0'     => array(
					'package_hash' => 'other',
					'rates'        => array(),
				),
				'coupon_discount_totals'     => array( 'saved' => 1.0 ),
				'coupon_discount_tax_totals' => array( 'saved' => 0.2 ),
				'removed_cart_contents'      => array( 'saved' => array( 'key' => 'saved' ) ),
				'previous_shipping_methods'  => array( array( 'flat_rate:saved' ) ),
				'shipping_method_counts'     => array( 1 ),
			)
		);

		$order = $this->assert_placed( $this->place_order( array( 'expected_total' => $expected_total ) ) );

		$this->assertSame( 'Posted', $order->get_billing_city() );
		$this->assertSame( 'bacs', $order->get_payment_method() );
		$this->assertCount( 1, $order->get_items() );
		$this->assertEquals( 10, $order->get_subtotal() );
		$this->assertEquals( 0, $order->get_total_tax() );
		$this->assertCount( 1, $order->get_shipping_methods(), 'The chosen shipping rate must be ordered, not the stale rates the page saved.' );
		$this->assertEquals( 10, $order->get_shipping_total() );
	}

	/**
	 * @testdox An address the request leaves out comes from the latest saved session.
	 */
	public function test_address_left_out_of_the_request_is_the_latest_saved(): void {
		$this->store_from_another_request( array( 'customer' => array_merge( $this->loaded_value( 'customer' ), array( 'address_2' => 'Saved line' ) ) ) );

		$order = $this->assert_placed( $this->place_order() );

		$this->assertSame( 'Saved line', $order->get_billing_address_2() );
	}

	/**
	 * @testdox An order is refused when another request changed what it is made of: $key.
	 *
	 * @testWith ["applied_coupons", ["other"]]
	 *           ["chosen_shipping_methods", ["other:1"]]
	 *           ["store_api_draft_order", 123456]
	 *           ["order_awaiting_payment", 123456]
	 *           ["order_sent_to_gateway", 123456]
	 *           ["cart_sent_to_gateway", "other"]
	 *           ["cart", null]
	 * @param string $key   Session key.
	 * @param mixed  $value Value stored by the other request.
	 */
	public function test_order_refused_when_its_content_changed( string $key, $value ): void {
		$this->store_from_another_request( array( $key => $value ) );

		$this->assert_refused( $this->place_order() );
	}

	/**
	 * @testdox An order is refused when another request removed the customer from the session.
	 */
	public function test_order_refused_when_the_customer_was_removed(): void {
		$this->store_from_another_request( array( 'customer' => null ) );

		$this->assert_refused( $this->place_order() );
	}

	/**
	 * @testdox An order is refused when another request changed the VAT exemption of the customer.
	 *
	 * @testWith [false]
	 *           [true]
	 * @param bool $is_exempt Whether the customer is exempt in the session this request loaded.
	 */
	public function test_order_refused_when_the_vat_exemption_changed( bool $is_exempt ): void {
		WC()->customer->set_is_vat_exempt( $is_exempt );
		WC()->customer->save();
		WC()->session->save_data();
		$this->loaded = WC()->session->get_session_data_from_storage();

		$this->store_from_another_request( array( 'customer' => array_merge( $this->loaded_value( 'customer' ), array( 'is_vat_exempt' => $is_exempt ? '' : '1' ) ) ) );

		$this->assert_refused( $this->place_order() );
	}

	/**
	 * @testdox The history of removed items another request saved is not replaced by the one this request loaded.
	 *
	 * @testWith [null]
	 *           [{"saved": {"key": "saved"}}]
	 * @param array|null $saved Removed items saved by the other request, null when it cleared them.
	 */
	public function test_removed_items_taken_in_are_not_written_back( ?array $saved ): void {
		WC()->cart->set_removed_cart_contents( array( 'loaded' => array( 'key' => 'loaded' ) ) );
		WC()->cart->set_session();
		WC()->session->save_data();
		$this->loaded = WC()->session->get_session_data_from_storage();
		$this->assertArrayHasKey( 'removed_cart_contents', $this->loaded, 'Setup: the removed items should be stored.' );
		$this->store_from_another_request( array( 'removed_cart_contents' => $saved ) );

		// The total check refuses the order after the totals are calculated, so the cart is not emptied.
		$response = $this->place_order( array( 'expected_total' => '1' ) );
		$this->assertSame( 'woocommerce_rest_checkout_total_mismatch', $response->get_data()['code'] );
		WC()->session->save_data();

		$stored  = WC()->session->get_session_data_from_storage();
		$removed = maybe_unserialize( $stored['removed_cart_contents'] ?? null );
		if ( null === $saved ) {
			$this->assertNull( $removed );
		} else {
			$this->assertArrayHasKey( 'saved', $removed );
			$this->assertSame( 'saved', $removed['saved']['key'] );
			$this->assertArrayNotHasKey( 'loaded', $removed );
		}
	}

	/**
	 * @testdox The keys of the payment recovery are the ones tested above.
	 */
	public function test_payment_recovery_keys(): void {
		$this->assertSame( 'order_sent_to_gateway', PaymentRecovery::ORDER_SENT_TO_GATEWAY );
		$this->assertSame( 'cart_sent_to_gateway', PaymentRecovery::CART_SENT_TO_GATEWAY );
	}

	/**
	 * @testdox An order is refused when another request changed a cart item.
	 *
	 * @testWith ["quantity", 2]
	 *           ["gift_message", "From an extension"]
	 * @param string $key   Cart item key.
	 * @param mixed  $value Value stored by the other request.
	 */
	public function test_order_refused_when_a_cart_item_changed( string $key, $value ): void {
		$cart                                     = $this->loaded_value( 'cart' );
		$cart[ array_key_first( $cart ) ][ $key ] = $value;
		$this->store_from_another_request( array( 'cart' => $cart ) );

		$this->assert_refused( $this->place_order() );
	}

	/**
	 * @testdox An order is refused when another request added a free item, although the total is the same.
	 */
	public function test_order_refused_when_an_item_was_added(): void {
		$cart          = $this->loaded_value( 'cart' );
		$item          = reset( $cart );
		$item['key']   = 'other';
		$cart['other'] = $item;
		$this->store_from_another_request( array( 'cart' => $cart ) );

		$this->assert_refused( $this->place_order() );
	}

	/**
	 * @testdox A key of an extension is taken in when the request carries the total the shopper confirmed.
	 */
	public function test_extension_key_is_taken_in_with_the_expected_total(): void {
		$this->store_from_another_request( array( 'my_extension' => 'saved' ) );
		$seen = null;
		add_action(
			'woocommerce_cart_calculate_fees',
			static function () use ( &$seen ) {
				$seen = WC()->session->get( 'my_extension' );
			}
		);

		$this->assert_placed( $this->place_order() );

		$this->assertSame( 'saved', $seen, 'Totals must be calculated with the latest session.' );
	}

	/**
	 * @testdox A fee that a key of an extension adds is refused by the total check.
	 */
	public function test_extension_key_that_raises_the_total_is_refused(): void {
		$total = (string) ( (int) round( 100 * WC()->cart->get_total( 'edit' ) ) );
		$this->store_from_another_request( array( 'my_extension' => 'saved' ) );
		add_action(
			'woocommerce_cart_calculate_fees',
			static function ( $cart ) {
				if ( WC()->session->get( 'my_extension' ) ) {
					$cart->add_fee( 'Gift wrap', 500 );
				}
			}
		);

		$response = $this->place_order( array( 'expected_total' => $total ) );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_checkout_total_mismatch', $response->get_data()['code'] );
	}

	/**
	 * @testdox A key of an extension is refused when the request does not carry the total the shopper confirmed.
	 */
	public function test_extension_key_is_refused_without_the_expected_total(): void {
		$this->store_from_another_request( array( 'my_extension' => 'saved' ) );

		$this->assert_refused( $this->place_order( array( 'expected_total' => null ) ) );
	}

	/**
	 * @testdox Values taken in are not written back over what a later request saved.
	 */
	public function test_values_taken_in_are_not_written_back(): void {
		$this->store_from_another_request(
			array(
				'my_extension'    => 'saved',
				'removed_by_test' => 'x',
			)
		);
		add_action(
			'woocommerce_store_api_checkout_order_processed',
			function () {
				$this->loaded = WC()->session->get_session_data_from_storage();
				$this->store_from_another_request( array( 'my_extension' => 'later' ) );
			}
		);

		$this->assert_placed( $this->place_order() );
		WC()->session->save_data();

		$stored = WC()->session->get_session_data_from_storage();
		$this->assertSame( 'later', $stored['my_extension'] ?? null );
		$this->assertArrayNotHasKey( 'cart', $stored, 'The order must still empty the cart.' );
	}

	/**
	 * @testdox A save of the checkout page is still refused when the session changed.
	 */
	public function test_update_request_is_still_refused(): void {
		$this->store_from_another_request( array( 'store_api_customer_note' => 'Saved note' ) );

		$request = new \WP_REST_Request( 'PUT', '/wc/store/v1/checkout' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( array( 'payment_method' => 'bacs' ) );

		$this->assert_refused( rest_get_server()->dispatch( $request ) );
	}
}
