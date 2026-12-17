<?php
/**
 * Controller Tests.
 */

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Blocks\Helpers\ValidateSchema;
use Automattic\WooCommerce\StoreApi\Authentication;
use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use Spy_REST_Server;
use Automattic\WooCommerce\Enums\ProductStockStatus;

/**
 * Cart Controller Tests.
 */
class Cart extends ControllerTestCase {

	/**
	 * Product IDs shared by the class.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * Coupon ID shared by the class.
	 *
	 * @var int
	 */
	private static $coupon_id;

	/**
	 * Create immutable catalog rows shared by all test methods.
	 */
	public static function wpSetUpBeforeClass(): void {
		$fixtures = new FixtureData();
		$products = self::create_class_fixture_products(
			array(
				array(
					'name'          => 'Test Product 1',
					'stock_status'  => ProductStockStatus::IN_STOCK,
					'regular_price' => 10,
					'weight'        => 10,
				),
				array(
					'name'          => 'Test Product 2',
					'stock_status'  => ProductStockStatus::IN_STOCK,
					'regular_price' => 10,
					'weight'        => 10,
				),
				array(
					'name'          => 'Test Product 3',
					'stock_status'  => ProductStockStatus::IN_STOCK,
					'regular_price' => 10,
					'weight'        => 10,
				),
				array(
					'name'          => 'Test Product 4',
					'stock_status'  => ProductStockStatus::IN_STOCK,
					'regular_price' => 10,
					'weight'        => 10,
					'virtual'       => true,
				),
			),
		);

		$products[0]->set_cross_sell_ids( array( $products[2]->get_id() ) );
		$products[0]->save();

		self::$product_ids = array_map( fn( $product ) => $product->get_id(), $products );
		self::$coupon_id   = $fixtures->get_coupon(
			array(
				'code'          => 'test_coupon',
				'discount_type' => 'fixed_cart',
				'amount'        => 1,
			)
		)->get_id();
	}

	/**
	 * Delete class products through WooCommerce data stores.
	 */
	public static function wpTearDownAfterClass(): void {
		try {
			self::delete_class_fixture_products( self::$product_ids );
		} finally {
			$coupon = new \WC_Coupon( self::$coupon_id );
			$coupon->delete( true );
		}
	}

	/**
	 * Setup test product data. Called before every test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$fixtures = new FixtureData();
		$fixtures->shipping_add_flat_rate();

		$this->products = array_map( 'wc_get_product', self::$product_ids );
		$this->coupon   = new \WC_Coupon( self::$coupon_id );

		wc_empty_cart();
		$this->reset_customer_state();
		wc()->session->set( 'wc_notices', null );
		$this->keys   = array();
		$this->keys[] = wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		$this->keys[] = wc()->cart->add_to_cart( $this->products[1]->get_id() );
		wc()->cart->apply_coupon( $this->coupon->get_code() );

		// Draft order.
		$order = new \WC_Order();
		$order->set_status( 'checkout-draft' );
		$order->save();
		wc()->session->set( 'store_api_draft_order', $order->get_id() );
	}

	/**
	 * Resets customer state and remove any existing data from previous tests.
	 */
	private function reset_customer_state() {
		wc()->customer->set_billing_first_name( '' );
		wc()->customer->set_billing_last_name( '' );
		wc()->customer->set_billing_company( '' );
		wc()->customer->set_billing_address_1( '' );
		wc()->customer->set_billing_address_2( '' );
		wc()->customer->set_billing_city( '' );
		wc()->customer->set_billing_state( '' );
		wc()->customer->set_billing_postcode( '' );
		wc()->customer->set_billing_country( 'US' );
		wc()->customer->set_billing_email( '' );
		wc()->customer->set_billing_phone( '' );
		wc()->customer->set_shipping_first_name( '' );
		wc()->customer->set_shipping_last_name( '' );
		wc()->customer->set_shipping_company( '' );
		wc()->customer->set_shipping_address_1( '' );
		wc()->customer->set_shipping_address_2( '' );
		wc()->customer->set_shipping_city( '' );
		wc()->customer->set_shipping_state( '' );
		wc()->customer->set_shipping_postcode( '' );
		wc()->customer->set_shipping_country( 'US' );
	}

	/**
	 * Test getting cart.
	 */
	public function test_get_item() {
		$this->assertAPIResponse(
			'/wc/store/v1/cart',
			200,
			array(
				'items_count'    => 3,
				'needs_payment'  => true,
				'needs_shipping' => true,
				'items_weight'   => '30',
				'items'          => function ( $value ) {
					return count( $value ) === 2;
				},
				'cross_sells'    => array(
					array(
						'id' => $this->products[2]->get_id(),
					),
				),
				'totals'         => array(
					'currency_code'               => 'USD',
					'currency_minor_unit'         => 2,
					'currency_symbol'             => '$',
					'currency_decimal_separator'  => '.',
					'currency_thousand_separator' => ',',
					'currency_prefix'             => '$',
					'currency_suffix'             => '',
					'total_items'                 => '3000',
					'total_items_tax'             => '0',
					'total_fees'                  => '0',
					'total_fees_tax'              => '0',
					'total_discount'              => '100',
					'total_discount_tax'          => '0',
					'total_shipping'              => '1000',
					'total_shipping_tax'          => '0',
					'total_tax'                   => '0',
					'total_price'                 => '3900',
					'tax_lines'                   => array(),
				),
			)
		);
	}

	/**
	 * Test removing a nonexistent cart item. This should return 409 conflict with updated cart data.
	 */
	public function test_remove_bad_cart_item() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key' => 'bad_item_key_123',
			)
		);
		$this->assertAPIResponse(
			$request,
			409,
			array(
				'code' => 'woocommerce_rest_cart_invalid_key',
			)
		);
	}

	/**
	 * Test remove cart item.
	 */
	public function test_remove_cart_item() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key' => $this->keys[0],
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'items_count'  => 1,
				'items'        => function ( $value ) {
					return count( $value ) === 1;
				},
				'items_weight' => '10',
				'totals'       => array(
					'total_items' => '1000',
				),
			)
		);

		// Test removing same item again - should return 404 (item is already removed).
		$this->assertAPIResponse(
			$request,
			409,
			array(
				'code' => 'woocommerce_rest_cart_invalid_key',
			)
		);
	}

	/**
	 * @testdox A child keeps its parent key while the parent is in the cart and becomes standalone after removal.
	 */
	public function test_parent_item_key_is_null_after_removing_parent_item() {
		$parent_item_key_filter = function ( $parent_item_key, $cart_item, $cart_item_key ) {
			unset( $cart_item );

			return $this->keys[1] === $cart_item_key ? $this->keys[0] : $parent_item_key;
		};
		add_filter( 'woocommerce_store_api_cart_item_parent_item_key', $parent_item_key_filter, 10, 3 );

		$cart_response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$this->assertSame( 200, $cart_response->get_status() );
		$cart_items = array_column( $cart_response->get_data()['items'], null, 'key' );
		$this->assertSame( $this->keys[0], $cart_items[ $this->keys[1] ]['parent_item_key'] );
		$this->assertNull( $cart_items[ $this->keys[0] ]['parent_item_key'] );

		$remove_request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-item' );
		$remove_request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$remove_request->set_body_params( array( 'key' => $this->keys[0] ) );
		$remove_response = rest_get_server()->dispatch( $remove_request );

		$this->assertSame( 200, $remove_response->get_status() );
		$remaining_items = array_column( $remove_response->get_data()['items'], null, 'key' );
		$this->assertArrayNotHasKey( $this->keys[0], $remaining_items );
		$this->assertArrayHasKey( $this->keys[1], $remaining_items );
		$this->assertNull( $remaining_items[ $this->keys[1] ]['parent_item_key'] );
		$this->assertSame( 1, $remaining_items[ $this->keys[1] ]['quantity'] );

		$this->assertSame( $this->keys[0], wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 ) );
		$restored_response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		$restored_items    = array_column( $restored_response->get_data()['items'], null, 'key' );
		$this->assertSame( $this->keys[0], $restored_items[ $this->keys[1] ]['parent_item_key'] );
	}

	/**
	 * Test changing the quantity of a cart item.
	 */
	public function test_update_item() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 10,
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'items_count' => 11,
				'totals'      => array(
					'total_items' => '11000',
				),
				'items'       => array(
					0 => array(
						'quantity' => 10,
					),
				),
			)
		);
	}

	/**
	 * @testdox Cart updates do not synchronize an existing draft order.
	 */
	public function test_update_item_does_not_synchronize_draft_order(): void {
		$draft_order_id = wc()->session->get( 'store_api_draft_order' );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 10,
			)
		);

		$response    = rest_get_server()->dispatch( $request );
		$draft_order = wc_get_order( $draft_order_id );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 11, $response->get_data()['items_count'] );
		$this->assertInstanceOf( \WC_Order::class, $draft_order );
		$this->assertCount( 0, $draft_order->get_items(), 'Cart routes should leave draft orders unchanged.' );
	}

	/**
	 * Test getting updated shipping.
	 */
	public function test_update_customer() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'country' => 'US',
				),
			)
		);

		$action_callback = \Mockery::mock( 'ActionCallback' );
		$action_callback->shouldReceive( 'do_customer_callback' )->once();

		add_action(
			'woocommerce_store_api_cart_update_customer_from_request',
			array(
				$action_callback,
				'do_customer_callback',
			)
		);

		$this->assertAPIResponse(
			$request,
			200,
			array(
				'shipping_rates' => array(
					0 => array(
						'destination' => array(
							'address_1' => '',
							'address_2' => '',
							'city'      => '',
							'state'     => '',
							'postcode'  => '',
							'country'   => 'US',
						),
					),
				),
			)
		);
	}

	/**
	 * Test shipping address validation.
	 */
	public function test_update_customer_address() {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'AL',
					'postcode'   => '90210',
					'country'    => 'US',
				),
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'shipping_rates' => array(
					0 => array(
						'destination' => array(
							'address_1' => 'Test address 1',
							'address_2' => 'Test address 2',
							'city'      => 'Test City',
							'state'     => 'AL',
							'postcode'  => '90210',
							'country'   => 'US',
						),
					),
				),
			)
		);

		// Address with invalid country.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'AL',
					'postcode'   => '90210',
					'country'    => 'ZZZZZZZZ',
				),
			)
		);
		$this->assertAPIResponse(
			$request,
			400
		);

		// US address with named state.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'Alabama',
					'postcode'   => '90210',
					'country'    => 'US',
				),
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'shipping_rates' => array(
					0 => array(
						'destination' => array(
							'state'   => 'AL',
							'country' => 'US',
						),
					),
				),
			)
		);

		// US address with invalid state.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'ZZZZZZZZ',
					'postcode'   => '90210',
					'country'    => 'US',
				),
			)
		);
		$this->assertAPIResponse(
			$request,
			400
		);

		// US address with invalid postcode.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'shipping_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'AL',
					'postcode'   => 'ABCDE',
					'country'    => 'US',
				),
			)
		);
		$this->assertAPIResponse(
			$request,
			400
		);
	}

	/**
	 * Test updating customer with a virtual cart only, this should test the address copying functionality.
	 */
	public function test_update_customer_virtual_cart() {
		// Add a virtual item to cart.
		wc_empty_cart();
		$this->keys   = array();
		$this->keys[] = wc()->cart->add_to_cart( $this->products[3]->get_id() );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'billing_address' => (object) array(
					'first_name' => 'Han',
					'last_name'  => 'Solo',
					'address_1'  => 'Test address 1',
					'address_2'  => 'Test address 2',
					'city'       => 'Test City',
					'state'      => 'AL',
					'postcode'   => '90210',
					'country'    => 'US',
					'email'      => 'testaccount@test.com',
				),
			)
		);

		$this->assertAPIResponse(
			$request,
			200,
			array(
				'shipping_rates' => array(),
			)
		);
		// Restore cart for other tests.
		wc_empty_cart();
		$this->keys   = array();
		$this->keys[] = wc()->cart->add_to_cart( $this->products[0]->get_id(), 2 );
		$this->keys[] = wc()->cart->add_to_cart( $this->products[1]->get_id() );
		wc()->cart->apply_coupon( $this->coupon->get_code() );
	}

	/**
	 * Test applying coupon to cart.
	 */
	public function test_apply_coupon() {
		wc()->cart->remove_coupon( $this->coupon->get_code() );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/apply-coupon' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'code' => $this->coupon->get_code(),
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'totals' => array(
					'total_discount' => '100',
				),
			)
		);

		$fixtures = new FixtureData();

		// Test coupons with different case.
		$newcoupon = $fixtures->get_coupon( array( 'code' => 'testCoupon' ) );
		$request   = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/apply-coupon' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'code' => 'testCoupon',
			)
		);
		$this->assertAPIResponse(
			$request,
			200
		);

		// Test coupons with special chars in the code.
		$newcoupon = $fixtures->get_coupon( array( 'code' => '$5 off' ) );
		$request   = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/apply-coupon' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'code' => '$5 off',
			)
		);
		$this->assertAPIResponse(
			$request,
			200
		);
	}

	/**
	 * Test removing coupon from cart.
	 */
	public function test_remove_coupon() {
		// Invalid coupon.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-coupon' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'code' => 'doesnotexist',
			)
		);
		$this->assertAPIResponse(
			$request,
			400
		);

		// Applied coupon.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-coupon' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'code' => $this->coupon->get_code(),
			)
		);
		$this->assertAPIResponse(
			$request,
			200,
			array(
				'totals' => array(
					'total_discount' => '0',
				),
			)
		);
	}

	/**
	 * Test conversion of cart item to rest response.
	 */
	public function test_prepare_item() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart', 'v1' );
		$cart       = wc()->cart;
		$response   = $controller->prepare_item_for_response( $cart, new \WP_REST_Request() );
		$data       = $response->get_data();

		$this->assertArrayHasKey( 'items_count', $data );
		$this->assertArrayHasKey( 'items', $data );
		$this->assertArrayHasKey( 'shipping_rates', $data );
		$this->assertArrayHasKey( 'coupons', $data );
		$this->assertArrayHasKey( 'needs_payment', $data );
		$this->assertArrayHasKey( 'needs_shipping', $data );
		$this->assertArrayHasKey( 'items_weight', $data );
		$this->assertArrayHasKey( 'totals', $data );
		$this->assertArrayHasKey( 'cross_sells', $data );
	}

	/**
	 * Test schema matches responses.
	 */
	public function test_get_item_schema() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'cart', 'v1' );
		$cart       = wc()->cart;
		$response   = $controller->prepare_item_for_response( $cart, new \WP_REST_Request() );
		$schema     = $controller->get_item_schema();
		$validate   = new ValidateSchema( $schema );

		$diff = $validate->get_diff_from_object( $response->get_data() );
		$this->assertEmpty( $diff );
	}

	/**
	 * Tests for Cart-Token header presence and validity.
	 */
	public function test_cart_token_header() {

		/** @var Spy_REST_Server $server */
		$server = rest_get_server();

		$server->serve_request( '/wc/store/cart' );

		$this->assertArrayHasKey( 'Cart-Token', $server->sent_headers );

		$this->assertTrue(
			JsonWebToken::validate(
				$server->sent_headers['Cart-Token'],
				'@' . wp_salt()
			)
		);
	}

	/**
	 * Test Store API uses SessionHandler when Cart-Token is present via REQUEST_URI.
	 */
	public function test_store_api_uses_session_handler_for_cart_token() {
		$customer_id = (string) wc()->session->get_customer_id();
		$token       = CartTokenUtils::get_cart_token( $customer_id );

		// Preserve globals.
		$old_server = $_SERVER;

		try {
			// Simulate a Store API request with valid Cart-Token.
			$_SERVER['REQUEST_URI']     = '/' . rest_get_url_prefix() . '/wc/store/v1/cart';
			$_SERVER['HTTP_CART_TOKEN'] = $token;

			$authentication = new Authentication();
			$result         = $authentication->maybe_use_store_api_session_handler( 'WC_Session_Handler' );

			$this->assertSame( SessionHandler::class, $result );
		} finally {
			// Restore globals.
			$_SERVER = $old_server;
		}
	}

	/**
	 * Test Store API uses SessionHandler when rest_route GET parameter is present.
	 */
	public function test_rest_route_get_parameter_uses_store_api_session_handler() {
		$customer_id = (string) wc()->session->get_customer_id();
		$token       = CartTokenUtils::get_cart_token( $customer_id );

		// Preserve globals.
		$old_get    = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test context.
		$old_server = $_SERVER;

		try {
			// Simulate a Store API request via GET parameter with valid Cart-Token.
			$_GET['rest_route']         = '/wc/store/v1/cart';
			$_SERVER['HTTP_CART_TOKEN'] = $token;

			$authentication = new Authentication();
			$result         = $authentication->maybe_use_store_api_session_handler( 'WC_Session_Handler' );

			$this->assertSame( SessionHandler::class, $result );
		} finally {
			// Restore globals.
			$_GET    = $old_get;
			$_SERVER = $old_server;
		}
	}

	/**
	 * Test non-Store API routes do not switch to Store API session handler.
	 */
	public function test_non_store_api_route_does_not_use_store_api_session_handler() {
		$customer_id = (string) wc()->session->get_customer_id();
		$token       = CartTokenUtils::get_cart_token( $customer_id );

		// Preserve globals.
		$old_server = $_SERVER;

		try {
			// Simulate a non-Store API request (even with valid Cart-Token).
			$_SERVER['REQUEST_URI']     = '/' . rest_get_url_prefix() . '/wp/v2/posts';
			$_SERVER['HTTP_CART_TOKEN'] = $token;

			$authentication = new Authentication();
			$result         = $authentication->maybe_use_store_api_session_handler( 'WC_Session_Handler' );

			// Should return the default handler for non-Store API routes.
			$this->assertSame( 'WC_Session_Handler', $result );
		} finally {
			// Restore globals.
			$_SERVER = $old_server;
		}
	}

	/**
	 * @testdox A registered customer Cart-Token neither selects the Store API session handler nor waives the nonce unless that customer is logged in.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $log_in_other_user Whether another customer is logged in when the token is used.
	 */
	public function test_customer_cart_token_only_applies_to_that_customer( bool $log_in_other_user ): void {
		$customer_id = (string) $this->factory->user->create( array( 'role' => 'customer' ) );
		$token       = CartTokenUtils::get_cart_token( $customer_id );

		wp_set_current_user( $log_in_other_user ? $this->factory->user->create( array( 'role' => 'customer' ) ) : 0 );

		$old_server = $_SERVER;

		try {
			$_SERVER['REQUEST_URI']     = '/' . rest_get_url_prefix() . '/wc/store/v1/cart/add-item';
			$_SERVER['HTTP_CART_TOKEN'] = $token;

			$authentication = new Authentication();
			$this->assertSame( 'WC_Session_Handler', $authentication->maybe_use_store_api_session_handler( 'WC_Session_Handler' ), 'The token should not select the Store API session handler' );

			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
			$request->set_body_params(
				array(
					'id'       => $this->products[2]->get_id(),
					'quantity' => 1,
				)
			);
			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 401, $response->get_status(), 'The token should not waive the nonce check' );
			$this->assertSame( 'woocommerce_rest_missing_nonce', $response->get_data()['code'] ?? null, 'The request should fail the nonce check' );
		} finally {
			$_SERVER = $old_server;
		}
	}

	/**
	 * @testdox A registered customer Cart-Token loads that customer's cart and session data without a nonce, even if a guest cart was loaded before they were authenticated.
	 */
	public function test_customer_cart_token_replaces_a_cart_loaded_before_authentication(): void {
		global $wpdb;

		$customer_id = (string) $this->factory->user->create( array( 'role' => 'customer' ) );

		$draft_order = new \WC_Order();
		$draft_order->set_customer_id( (int) $customer_id );
		$draft_order->set_status( 'checkout-draft' );
		$draft_order->save();
		$product  = $this->products[0];
		$item_key = WC()->cart->generate_cart_id( $product->get_id() );
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			array(
				'session_key'    => $customer_id,
				'session_value'  => maybe_serialize(
					array(
						'cart'                  => maybe_serialize(
							array(
								$item_key => array(
									'key'          => $item_key,
									'product_id'   => $product->get_id(),
									'variation_id' => 0,
									'variation'    => array(),
									'quantity'     => 1,
									'data_hash'    => wc_get_cart_item_data_hash( $product ),
								),
							)
						),
						'store_api_draft_order' => $draft_order->get_id(),
					)
				),
				'session_expiry' => time() + DAY_IN_SECONDS,
			)
		);

		// The harness already loaded a guest cart, as an extension calling wc_load_cart() on init would before an
		// application password sets the current user. A guest calling the Store API headlessly has an empty one.
		$this->assertNotSame( $customer_id, (string) WC()->session->get_customer_id(), 'The preloaded cart should belong to a guest' );
		wc_empty_cart();

		$old_server   = $_SERVER;
		$old_session  = WC()->session;
		$old_customer = WC()->customer;
		$old_cart     = WC()->cart;
		wp_set_current_user( (int) $customer_id );

		try {
			$_SERVER['REQUEST_URI']     = '/' . rest_get_url_prefix() . '/wc/store/v1/cart/add-item';
			$_SERVER['HTTP_CART_TOKEN'] = CartTokenUtils::get_cart_token( $customer_id );

			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
			$request->set_body_params(
				array(
					'id'       => $this->products[2]->get_id(),
					'quantity' => 1,
				)
			);
			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 201, $response->get_status(), 'The token should waive the nonce check' );
			$this->assertInstanceOf( SessionHandler::class, WC()->session, 'The cart should load through the token session handler' );
			$this->assertSame( $customer_id, (string) WC()->session->get_customer_id(), 'The cart should be the session the token names' );
			$this->assertCount( 2, $response->get_data()['items'], 'The new item should join the customer cart' );
			$this->assertSame( $draft_order->get_id(), WC()->session->get( 'store_api_draft_order' ), 'The discarded guest cart should not write into the customer session' );
		} finally {
			$_SERVER = $old_server;
			\WC_Cart_Session::set_updates_enabled_for_cart( $old_cart, true );
			WC()->session  = $old_session;
			WC()->customer = $old_customer;
			WC()->cart     = $old_cart;
		}
	}

	/**
	 * Nested Cart-Token should be ignored in a batch request.
	 */
	public function test_batch_sub_request_cart_token_does_not_waive_nonce() {
		$token = CartTokenUtils::get_cart_token( (string) wc()->session->get_customer_id() );

		// Preserve globals.
		$old_server = $_SERVER;

		try {
			$_SERVER['REQUEST_URI'] = '/' . rest_get_url_prefix() . '/wc/store/v1/batch';
			unset( $_SERVER['HTTP_CART_TOKEN'] );

			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/batch' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				wp_json_encode(
					array(
						'requests' => array(
							array(
								'method'  => 'POST',
								'path'    => '/wc/store/v1/cart/update-customer',
								'headers' => array( 'Cart-Token' => $token ),
								'body'    => array( 'billing_address' => array( 'first_name' => 'Nonce-free' ) ),
							),
						),
					)
				)
			);

			$response = rest_get_server()->dispatch( $request );
			$data     = $response->get_data();

			$this->assertSame( 401, $data['responses'][0]['status'] ?? null, 'A sub-request token must not waive the nonce check.' );
		} finally {
			// Restore globals.
			$_SERVER = $old_server;
		}
	}

	/**
	 * Test that cart GET endpoint sends Cache-Control headers.
	 */
	public function test_cart_get_endpoint_cache_control_headers() {
		/** @var Spy_REST_Server $server */
		$server = rest_get_server();

		$server->serve_request( '/wc/store/cart' );

		$this->assertArrayHasKey( 'Cache-Control', $server->sent_headers );
		$this->assertStringContainsString( 'no-store', $server->sent_headers['Cache-Control'] );
	}

	/**
	 * Test that cart endpoint returns fresh data.
	 */
	public function test_cart_get_endpoint_returns_fresh_data() {
		wc_empty_cart();

		/** @var Spy_REST_Server $server */
		$server = rest_get_server();

		$server->serve_request( '/wc/store/cart' );
		$first_response = json_decode( $server->sent_body, true );
		$this->assertEquals( 0, $first_response['items_count'] );
		$this->assertEmpty( $first_response['items'] );

		wc()->cart->add_to_cart( $this->products[0]->get_id(), 1 );

		$server->serve_request( '/wc/store/cart' );
		$second_response = json_decode( $server->sent_body, true );
		$this->assertEquals( 1, $second_response['items_count'] );
		$this->assertCount( 1, $second_response['items'] );
		$this->assertEquals( $this->products[0]->get_id(), $second_response['items'][0]['id'] );

		$this->assertArrayHasKey( 'Cache-Control', $server->sent_headers );
		$this->assertStringContainsString( 'no-store', $server->sent_headers['Cache-Control'] );
	}

	/**
	 * @testdox Adding custom variations preserves percent escapes in cart storage and decodes them in the API display value.
	 * @testWith ["attribute_finish", "Black%20White"]
	 *           ["Finish", "Black%20White"]
	 *           ["finish", "Black%20White"]
	 *           ["attribute_finish", ""]
	 *           ["Finish", ""]
	 *           ["finish", ""]
	 *           ["Finish", "Black%20White", true]
	 *           ["Finish", "", true]
	 * @param string $attribute_name Posted attribute name.
	 * @param string $variation_value Fixed value or an Any variation.
	 * @param bool   $filter_label Whether the display label differs from the stored name.
	 */
	public function test_add_item_preserves_custom_attribute_percent_escapes( string $attribute_name, string $variation_value, bool $filter_label = false ): void {
		wc_empty_cart();

		if ( $filter_label ) {
			add_filter(
				'woocommerce_attribute_label',
				static function () {
					return 'Surface';
				}
			);
		}

		$product   = new \WC_Product_Variable();
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Finish' );
		$attribute->set_options( array( 'Black%20White', 'Gloss' ) );
		$attribute->set_variation( true );
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'finish' => $variation_value ) );
		$variation->set_regular_price( '10' );
		$variation->save();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'        => $variation->get_id(),
				'quantity'  => 1,
				'variation' => array(
					array(
						'attribute' => $attribute_name,
						'value'     => 'Black%20White',
					),
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), 'A matching custom attribute must be accepted.' );
		$data = $response->get_data();
		$this->assertCount( 1, $data['items'], 'The response should contain the added variation.' );
		$this->assertSame( 'Black White', $data['items'][0]['variation'][0]['value'], 'The display value must be decoded so Blocks matches the classic cart.' );
		$cart = WC()->cart->get_cart();
		$item = reset( $cart );
		$this->assertSame( $variation->get_id(), $item['variation_id'], 'The cart must contain the selected variation.' );
		$this->assertSame( 'Black%20White', $item['variation']['attribute_finish'], 'The cart must preserve the selected custom value.' );
	}

	/**
	 * Test adding a variable product to cart returns proper variation data.
	 */
	public function test_add_variable_product_to_cart_returns_variation_data() {
		wc_empty_cart();

		$fixtures = new FixtureData();

		$variable_product = $fixtures->get_variable_product(
			array(
				'name'          => 'Test Variable Product 4',
				'stock_status'  => ProductStockStatus::IN_STOCK,
				'regular_price' => 10,
				'weight'        => 10,
			),
			array(
				$fixtures->get_product_attribute( 'color', array( 'red', 'green', 'blue' ) ),
				$fixtures->get_product_attribute( 'size', array( 'small', 'medium', 'large' ) ),
			)
		);

		$variable_product->save();

		$variation = $fixtures->get_variation_product(
			$variable_product->get_id(),
			array(
				'pa_color' => 'red',
				'pa_size'  => 'small',
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );

		$request->set_body_params(
			array(
				'id'        => $variation->get_id(),
				'quantity'  => 1,
				'variation' => array( // intentionally alphabetically disordered.
					array(
						'attribute' => 'pa_color',
						'value'     => 'red',
					),
					array(
						'attribute' => 'pa_size',
						'value'     => 'small',
					),
				),
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'items' => array(
					array(
						'variation' => array( // order matters, alphabetical attribute order.
							array(
								'attribute' => 'color',
								'value'     => 'red',
							),
							array(
								'attribute' => 'size',
								'value'     => 'small',
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Test adding a variable product to cart with attribute_* attributes.
	 */
	public function test_add_variable_product_to_cart_with_attribute_data() {
		wc_empty_cart();

		$fixtures = new FixtureData();

		$variable_product = $fixtures->get_variable_product(
			array(
				'name'          => 'Test Variable Product with special characters',
				'stock_status'  => ProductStockStatus::IN_STOCK,
				'regular_price' => 10,
				'weight'        => 10,
			),
			array(
				// this will create a "taxonomy"/"global" attribute.
				$fixtures->get_product_attribute( 'Size', array( 'Small 🤏', 'Medium' ) ),
				// this will create a "local" attribute.
				[
					'attribute_id'       => 0,
					'attribute_taxonomy' => 'Autograph choice ✏️',
					'term_ids'           => [ 'Yes 👍', 'No 👎' ],
				],
			)
		);

		$variation = $fixtures->get_variation_product(
			$variable_product->get_id(),
			array(
				// if we need to create a variation product with a taxonomy attribute using special chars,
				// we need to use their encoded values.
				'pa_size'                             => 'small-%f0%9f%a4%8f',
				'autograph-choice-%e2%9c%8f%ef%b8%8f' => 'Yes 👍',
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );

		$request->set_body_params(
			array(
				'id'        => $variation->get_id(),
				'quantity'  => 1,
				'variation' => array(
					array(
						'attribute' => 'pa_size',
						'value'     => 'Small 🤏',
					),
					array(
						'attribute' => 'attribute_autograph-choice-%e2%9c%8f%ef%b8%8f',
						'value'     => 'Yes 👍',
					),
				),
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'items' => array(
					array(
						'variation' => array(
							array(
								'attribute' => 'Autograph choice ✏️',
								'value'     => 'Yes 👍',
							),
							array(
								'attribute' => 'Size',
								'value'     => 'small-%f0%9f%a4%8f',
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Test adding a variable product that doesn't exist to cart with attribute_* attributes.
	 */
	public function test_fails_add_variable_product_to_cart_with_wrong_attribute_data() {
		wc_empty_cart();

		$fixtures = new FixtureData();

		$variable_product = $fixtures->get_variable_product(
			array(
				'name'          => 'Test Variable Product with special characters',
				'stock_status'  => ProductStockStatus::IN_STOCK,
				'regular_price' => 10,
				'weight'        => 10,
			),
			array(
				[
					'attribute_id'       => 0,
					'attribute_taxonomy' => 'Autograph choice ✏️',
					'term_ids'           => [ 'Yes 👍', 'No 👎' ],
				],
			)
		);

		$variation = $fixtures->get_variation_product(
			$variable_product->get_id(),
			array(
				'autograph-choice-%e2%9c%8f%ef%b8%8f' => 'No 👎',
			)
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );

		$request->set_body_params(
			array(
				'id'        => $variation->get_id(),
				'quantity'  => 1,
				'variation' => array(
					array(
						// purposefully using the wrong attribute value, here.
						'attribute' => 'attribute_autograph-choice-%e2%9c%8f%ef%b8%8f',
						'value'     => 'Yes 👍',
					),
				),
			)
		);

		$this->assertAPIResponse(
			$request,
			400
		);
	}

	/**
	 * @testdox Add item errors do not name a variable product, or its attributes, when the shopper cannot view it.
	 * @testWith ["draft"]
	 *           ["pending"]
	 *           ["private"]
	 *           ["future"]
	 * @param string $status Status of the variable product.
	 */
	public function test_add_item_errors_do_not_name_products_the_shopper_cannot_view( string $status ) {
		wp_set_current_user( 0 );
		wc_empty_cart();

		$fixtures = new FixtureData();

		$variable_product = $fixtures->get_variable_product(
			array(
				'name'          => 'Unreleased Product',
				'status'        => $status,
				'date_created'  => 'future' === $status ? time() + DAY_IN_SECONDS : time(),
				'stock_status'  => ProductStockStatus::IN_STOCK,
				'regular_price' => 10,
			),
			array(
				array(
					'attribute_id'       => 0,
					'attribute_taxonomy' => 'Secret Finish',
					'term_ids'           => array( 'Matte', 'Gloss' ),
				),
			)
		);

		// The variation itself stays published and accepts any value.
		$variation = $fixtures->get_variation_product( $variable_product->get_id(), array( 'secret-finish' => '' ) );

		$requests = array(
			'no variation'      => array( $variable_product->get_id(), array() ),
			'missing attribute' => array( $variation->get_id(), array() ),
			'invalid attribute' => array( $variation->get_id(), array( 'Secret Finish' => 'Nope' ) ),
			'valid attribute'   => array( $variation->get_id(), array( 'Secret Finish' => 'Gloss' ) ),
		);

		foreach ( $requests as $label => list( $id, $attributes ) ) {
			$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
			$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
			$request->set_body_params(
				array(
					'id'        => $id,
					'quantity'  => 1,
					'variation' => array_map(
						fn( $attribute, $value ) => array(
							'attribute' => $attribute,
							'value'     => $value,
						),
						array_keys( $attributes ),
						$attributes
					),
				)
			);

			$response = rest_get_server()->dispatch( $request );

			$this->assertSame( 400, $response->get_status(), $label );
			$this->assertSame( 'woocommerce_rest_product_not_purchasable', $response->get_data()['code'], $label );
			$this->assertSame( 'This item is not available for purchase.', $response->get_data()['message'], $label );
		}
	}

	/**
	 * Test adding item to cart with quantity 0 shows an error.
	 */
	public function test_add_item_with_zero_quantity_shows_error() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 0,
			)
		);

		$this->assertAPIResponse(
			$request,
			400,
			array(
				'code' => 'woocommerce_rest_product_invalid_quantity',
			)
		);
	}

	/**
	 * Test adding item to cart with quantity "0" as string shows an error.
	 */
	public function test_add_item_with_string_zero_quantity_shows_error() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => '0',
			)
		);

		$this->assertAPIResponse(
			$request,
			400,
			array(
				'code' => 'woocommerce_rest_product_invalid_quantity',
			)
		);
	}

	/**
	 * Test adding item to cart without quantity adds 1 item.
	 */
	public function test_add_item_without_quantity_defaults_to_one() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id' => $this->products[0]->get_id(),
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'items_count' => 1, // Total number of items in cart (quantity sum).
				'items'       => function ( $value ) {
					// The callback function checks that:
					// 1. There is exactly 1 unique product in the cart
					// 2. The first (and only) product has a quantity of 1.
					return 1 === count( $value ) && 1 === $value[0]['quantity'];
				},
			)
		);

		// Test adding the same item again without quantity to verify it adds another 1.
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id' => $this->products[0]->get_id(),
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'items_count' => 2, // Total quantity of all items (same product added twice).
				'items'       => function ( $value ) {
					// The callback function checks that:
					// 1. There is still only 1 unique product in the cart
					// 2. That product now has a quantity of 2 (1 + 1 from second add).
					return 1 === count( $value ) && 2 === $value[0]['quantity'];
				},
			)
		);
	}

	/**
	 * Test adding item to cart with negative quantity shows an error.
	 */
	public function test_add_item_with_negative_quantity_shows_error() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => -1,
			)
		);

		$this->assertAPIResponse(
			$request,
			400,
			array(
				'code' => 'woocommerce_rest_product_invalid_quantity',
			)
		);
	}

	/**
	 * Test adding item to cart with negative quantity as string shows an error.
	 */
	public function test_add_item_with_string_negative_quantity_shows_error() {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => '-5',
			)
		);

		$this->assertAPIResponse(
			$request,
			400,
			array(
				'code' => 'woocommerce_rest_product_invalid_quantity',
			)
		);
	}

	/**
	 * @testdox Should add the item to the cart with the data returned by the woocommerce_store_api_add_to_cart_data filter.
	 */
	public function test_add_item_adds_filtered_data_to_cart(): void {
		wc_empty_cart();

		$filter_args = array();
		add_filter(
			'woocommerce_store_api_add_to_cart_data',
			function ( $add_to_cart_data, $request ) use ( &$filter_args ) {
				$filter_args                        = array( $add_to_cart_data, $request );
				$add_to_cart_data['quantity']       = 3;
				$add_to_cart_data['cart_item_data'] = array( 'test_gift_note' => 'Happy birthday' );
				return $add_to_cart_data;
			},
			10,
			2
		);

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 1,
			)
		);

		$this->assertAPIResponse(
			$request,
			201,
			array(
				'items_count' => 3,
			)
		);

		$this->assertSame( array( 'id', 'quantity', 'variation', 'cart_item_data' ), array_keys( $filter_args[0] ) );
		$this->assertSame( $this->products[0]->get_id(), $filter_args[0]['id'] );
		$this->assertEquals( 1, $filter_args[0]['quantity'] );
		$this->assertSame( array(), $filter_args[0]['cart_item_data'] );
		$this->assertSame( $request, $filter_args[1], 'The filter should receive the request' );

		$cart_items = wc()->cart->get_cart();
		$cart_item  = reset( $cart_items );
		$this->assertSame( 'Happy birthday', $cart_item['test_gift_note'], 'The filtered cart item data should be stored on the cart item' );
	}

	/**
	 * @testdox Should refuse to add an item when the request has a cart item key.
	 */
	public function test_add_item_with_key_shows_error(): void {
		wc_empty_cart();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 1,
				'key'      => 'existing-key',
			)
		);

		$this->assertAPIResponse(
			$request,
			400,
			array(
				'code' => 'woocommerce_rest_cart_item_exists',
			)
		);
		$this->assertTrue( wc()->cart->is_empty() );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request when adding an item.
	 */
	public function test_add_item_fires_add_action(): void {
		wc_empty_cart();

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 2,
			)
		);

		$this->assertAPIResponse( $request, 201 );

		$this->assertNotEmpty( $captured_args, 'The add action should have been fired' );
		$this->assertSame( $this->products[0]->get_id(), $captured_args['product_id'] );
		$this->assertEquals( 2, $captured_args['quantity'] );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request with default quantity of 1 when quantity is omitted.
	 */
	public function test_add_item_fires_add_action_when_quantity_omitted(): void {
		wc_empty_cart();

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id' => $this->products[0]->get_id(),
			)
		);

		$this->assertAPIResponse( $request, 201 );

		$this->assertNotEmpty( $captured_args, 'The add action should have been fired' );
		$this->assertSame( $this->products[0]->get_id(), $captured_args['product_id'] );
		$this->assertEquals( 1, $captured_args['quantity'] );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_updated_from_user_request when updating item quantity.
	 */
	public function test_update_item_fires_update_action(): void {
		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $quantity, $old_quantity, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'quantity', 'old_quantity', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 5,
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertNotEmpty( $captured_args, 'The update action should have been fired' );
		$this->assertSame( $this->keys[0], $captured_args['cart_item_key'] );
		$this->assertEquals( 5, $captured_args['quantity'] );
		$this->assertEquals( 2, $captured_args['old_quantity'] );
		$this->assertInstanceOf( \WC_Cart::class, $captured_args['cart'] );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_removed_from_user_request when removing a cart item.
	 */
	public function test_remove_item_fires_remove_action(): void {
		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_removed_from_user_request', $callback, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key' => $this->keys[0],
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertNotEmpty( $captured_args, 'The remove action should have been fired' );
		$this->assertSame( $this->keys[0], $captured_args['cart_item_key'] );
		$this->assertInstanceOf( \WC_Cart::class, $captured_args['cart'] );
	}

	/**
	 * @testdox Should not fire internal_woocommerce_cart_item_updated_from_user_request when quantity is unchanged.
	 */
	public function test_update_item_with_same_quantity_does_not_fire_update_action(): void {
		$action_fired = false;
		$callback     = function () use ( &$action_fired ) {
			$action_fired = true;
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 2,
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertFalse( $action_fired, 'The update action should not fire when quantity is unchanged' );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request with the variation ID when adding a variable product.
	 */
	public function test_add_item_fires_add_action_with_variation_id(): void {
		wc_empty_cart();

		$fixtures  = new FixtureData();
		$attribute = $fixtures->get_product_attribute( 'color', array( 'blue' ) );
		$product   = $fixtures->get_variable_product(
			array(
				'name' => 'Test Variable Product',
			),
			array( $attribute )
		);

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_color' => 'blue' ) );
		$variation->set_regular_price( 10 );
		$variation->save();

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $variation->get_id(),
				'quantity' => 1,
			)
		);

		$this->assertAPIResponse( $request, 201 );

		$this->assertNotEmpty( $captured_args, 'The add action should have been fired' );
		$this->assertSame( $variation->get_id(), $captured_args['product_id'], 'The product_id should be the variation ID, not the parent product ID' );
		$this->assertEquals( 1, $captured_args['quantity'] );
	}

	/**
	 * @testdox Should not fire internal_woocommerce_cart_item_updated_from_user_request when quantity is not set.
	 */
	public function test_update_item_without_quantity_does_not_fire_update_action(): void {
		$action_fired = false;
		$callback     = function () use ( &$action_fired ) {
			$action_fired = true;
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key' => $this->keys[0],
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertFalse( $action_fired, 'The update action should not fire when quantity is not set' );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_updated_from_user_request with untruncated quantities on stores with decimal quantities.
	 */
	public function test_update_item_fires_update_action_with_float_quantity(): void {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );
		$multiple_of_callback = function () {
			return 0.5;
		};
		add_filter( 'woocommerce_store_api_product_quantity_multiple_of', $multiple_of_callback );

		wc()->cart->set_quantity( $this->keys[0], 1.5 );

		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $quantity, $old_quantity, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'quantity', 'old_quantity', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 2.5,
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertNotEmpty( $captured_args, 'The update action should have been fired' );
		$this->assertSame( 2.5, $captured_args['quantity'], 'The new quantity should not be truncated' );
		$this->assertSame( 1.5, $captured_args['old_quantity'], 'The old quantity should not be truncated' );
		$this->assertSame( 2.5, wc()->cart->get_cart_item( $this->keys[0] )['quantity'], 'The cart item quantity should be the untruncated value' );

		remove_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback );
		remove_filter( 'woocommerce_store_api_product_quantity_multiple_of', $multiple_of_callback );
		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
	}

	/**
	 * @testdox Should not fire internal_woocommerce_cart_item_updated_from_user_request when a decimal quantity is unchanged.
	 */
	public function test_update_item_with_same_float_quantity_does_not_fire_update_action(): void {
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );
		$multiple_of_callback = function () {
			return 0.5;
		};
		add_filter( 'woocommerce_store_api_product_quantity_multiple_of', $multiple_of_callback );

		wc()->cart->set_quantity( $this->keys[0], 1.5 );

		$action_fired = false;
		$callback     = function () use ( &$action_fired ) {
			$action_fired = true;
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 1.5,
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertFalse( $action_fired, 'The update action should not fire when a decimal quantity is unchanged' );

		remove_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback );
		remove_filter( 'woocommerce_store_api_product_quantity_multiple_of', $multiple_of_callback );
		remove_filter( 'woocommerce_stock_amount', 'floatval' );
		add_filter( 'woocommerce_stock_amount', 'intval' );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_updated_from_user_request with numeric quantities when the cart contains a string quantity.
	 */
	public function test_update_item_fires_update_action_with_numeric_quantities_for_string_cart_quantity(): void {
		$cart_contents                               = wc()->cart->get_cart_contents();
		$cart_contents[ $this->keys[0] ]['quantity'] = '2';
		wc()->cart->set_cart_contents( $cart_contents );

		$captured_args = array();
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$callback = function ( $cart_item_key, $quantity, $old_quantity, $cart ) use ( &$captured_args ) {
			$captured_args = compact( 'cart_item_key', 'quantity', 'old_quantity', 'cart' );
		};

		add_action( 'internal_woocommerce_cart_item_updated_from_user_request', $callback, 10, 4 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/update-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'key'      => $this->keys[0],
				'quantity' => 3,
			)
		);

		$this->assertAPIResponse( $request, 200 );

		$this->assertNotEmpty( $captured_args, 'The update action should have been fired' );
		$this->assertSame( 3, $captured_args['quantity'], 'The new quantity should be a numeric value' );
		$this->assertSame( 2, $captured_args['old_quantity'], 'The old quantity should be normalized to a numeric value' );
	}

	/**
	 * @testdox Should fire internal_woocommerce_cart_item_added_from_user_request with a numeric quantity when a filter sets a string quantity.
	 */
	public function test_add_item_fires_add_action_with_numeric_quantity_for_string_quantity(): void {
		wc_empty_cart();

		$add_to_cart_data_callback = function ( $add_to_cart_data ) {
			$add_to_cart_data['quantity'] = '2';
			return $add_to_cart_data;
		};
		add_filter( 'woocommerce_store_api_add_to_cart_data', $add_to_cart_data_callback );

		$captured_args = array();
		$callback      = function ( $product_id, $quantity ) use ( &$captured_args ) {
			$captured_args = array(
				'product_id' => $product_id,
				'quantity'   => $quantity,
			);
		};

		add_action( 'internal_woocommerce_cart_item_added_from_user_request', $callback, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $this->products[0]->get_id(),
				'quantity' => 1,
			)
		);

		$this->assertAPIResponse( $request, 201 );

		$this->assertNotEmpty( $captured_args, 'The add action should have been fired' );
		$this->assertSame( 2, $captured_args['quantity'], 'The quantity should be normalized to a numeric value' );
	}

	/**
	 * @testdox Should return an error response when restoring the cart session throws.
	 */
	public function test_cart_session_failure_returns_error_response() {
		wc()->session->set( 'cart', wc()->cart->get_cart_for_session() );

		// The route restores the cart only when this action has not run yet, so reset
		// the counter to put the process back into the state a REST request starts in.
		$load_action_count = $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] ?? null;
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );

		$cart_backup = WC()->cart;
		$callback    = static function () {
			throw new \RuntimeException( 'Synthetic Store API cart-session failure.' );
		};
		add_filter( 'woocommerce_get_cart_item_from_session', $callback );

		try {
			$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		} finally {
			remove_filter( 'woocommerce_get_cart_item_from_session', $callback );
			\WC_Cart_Session::set_updates_enabled_for_cart( $cart_backup, true );
			WC()->cart = $cart_backup;
			if ( null === $load_action_count ) {
				unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action count changed by the test.
				$GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] = $load_action_count;
			}
		}

		$this->assertSame( 500, $response->get_status(), 'A cart session failure should return a Store API error response.' );
		$this->assertSame( 'woocommerce_rest_unknown_server_error', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $response->get_headers(), 'A failed cart response should not include a cart token.' );
		$this->assertArrayNotHasKey( 'Cart-Hash', $response->get_headers(), 'A failed cart response should not include a cart hash.' );
	}

	/**
	 * @testdox Should return an error response when the cart session fails before it is restored.
	 */
	public function test_cart_session_failure_before_restore_returns_error_response() {
		// This filter runs before `get_cart_from_session()` fires its action, so nothing
		// stops the response headers attempting a second load of the failed cart.
		$load_action_count = $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] ?? null;
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );

		// A REST request never runs `initialize_cart()`, so the route starts with no
		// cart at all. The test bootstrap leaves one behind.
		$cart_backup = WC()->cart;
		WC()->cart   = null;

		$callback = static function () {
			throw new \RuntimeException( 'Synthetic session handler failure.' );
		};
		add_filter( 'woocommerce_session_handler', $callback );

		try {
			$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );
		} finally {
			remove_filter( 'woocommerce_session_handler', $callback );
			\WC_Cart_Session::set_updates_enabled_for_cart( $cart_backup, true );
			WC()->cart = $cart_backup;
			if ( null === $load_action_count ) {
				unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the action count changed by the test.
				$GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] = $load_action_count;
			}
		}

		$this->assertSame( 500, $response->get_status(), 'A cart session failure should return a Store API error response.' );
	}

	/**
	 * @testdox A cart change does not save or forget the draft order.
	 */
	public function test_cart_change_does_not_save_or_forget_draft_order(): void {
		$draft_order_id = (int) wc()->session->get( 'store_api_draft_order' );
		$this->assertGreaterThan( 0, $draft_order_id );

		$save_attempted = false;
		$fail           = function ( $order ) use ( $draft_order_id, &$save_attempted ) {
			if ( $order->get_id() === $draft_order_id ) {
				$save_attempted = true;
				throw new \Exception( 'Cart routes must not save draft orders.' );
			}
		};
		add_action( 'woocommerce_before_order_object_save', $fail );

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/remove-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params( array( 'key' => $this->keys[0] ) );

		try {
			$response = rest_get_server()->dispatch( $request );
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $fail );
		}

		$this->assertSame( 200, $response->get_status(), 'The cart change itself should succeed.' );
		$this->assertFalse( $save_attempted, 'Cart routes should not save draft orders.' );
		$this->assertSame( $draft_order_id, (int) wc()->session->get( 'store_api_draft_order' ), 'Checkout should validate the draft order when it is next used.' );
	}
}
