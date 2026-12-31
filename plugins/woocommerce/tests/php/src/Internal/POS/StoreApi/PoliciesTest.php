<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\Internal\POS\StoreApi\Policies;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\StoreApi\Utilities\CartController;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Tests for the Policies class.
 */
class PoliciesTest extends PosStoreApiTestCase {

	/**
	 * Create a POS cart holding one of the product.
	 *
	 * @param \WC_Product $product  Product to add.
	 * @param int         $quantity Quantity to add.
	 * @return \WP_REST_Response The add-items response.
	 */
	private function add_to_pos_cart( \WC_Product $product, int $quantity = 1 ): \WP_REST_Response {
		return $this->pos_request(
			'POST',
			'/cart/add-items',
			'',
			array(
				'items' => array(
					array(
						'id'       => $product->get_id(),
						'quantity' => $quantity,
					),
				),
			)
		);
	}

	/**
	 * Read the cart of a POS response through the web cart route, as a shopper holding that session would.
	 *
	 * @param \WP_REST_Response $pos_response Response of a POS route.
	 * @return array<string, mixed> The web cart.
	 */
	private function get_web_cart( \WP_REST_Response $pos_response ): array {
		$operator_id = get_current_user_id();
		wp_set_current_user( 0 );
		$this->set_request_cart_token( CartTokenUtils::get_cart_token( (string) $this->get_response_session_id( $pos_response ) ) );

		try {
			return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) )->get_data();
		} finally {
			$this->end_http_request();
			wp_set_current_user( $operator_id );
		}
	}

	/**
	 * @testdox Should not need shipping for a POS cart of shippable products, while the same cart needs it on web.
	 */
	public function test_pos_cart_needs_no_shipping(): void {
		( new FixtureData() )->shipping_add_flat_rate();
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'weight'        => 10,
			)
		);
		$this->log_in_as_operator();
		$this->register_probe_route(
			static function () {
				( new OrderController() )->validate_selected_shipping_methods( WC()->cart->needs_shipping(), array() );

				return array( 'needs_shipping_address' => WC()->cart->needs_shipping_address() );
			}
		);

		$response = $this->add_to_pos_cart( $product );
		$pos_cart = $response->get_data();
		$probe    = $this->pos_request( 'GET', '/test-probe', $response->get_headers()['Cart-Token'] );
		$web_cart = $this->get_web_cart( $response );

		$this->assertTrue( $web_cart['needs_shipping'], 'The cart must be one that needs shipping on web.' );
		$this->assertNotEmpty( $web_cart['shipping_rates'] );
		$this->assertFalse( $pos_cart['needs_shipping'] );
		$this->assertSame( array(), $pos_cart['shipping_rates'] );
		$this->assertSame( '1000', $pos_cart['totals']->total_price );
		$this->assertSame( 200, $probe->get_status(), 'Checkout\'s shipping method validation must pass without a chosen method.' );
		$this->assertFalse( $probe->get_data()['needs_shipping_address'] );
	}

	/**
	 * @testdox Should leave the shipping filters alone outside a POS request.
	 */
	public function test_shipping_policy_does_nothing_on_web(): void {
		$this->assertTrue( Policies::handle_cart_needs_shipping( true ) );
		$this->assertFalse( Policies::handle_cart_needs_shipping( false ) );
	}

	/**
	 * @testdox Should let a later callback of an extension change a POS rule, and pass an earlier callback's value on outside a POS request.
	 */
	public function test_extension_callback_can_override_a_pos_rule(): void {
		( new FixtureData() )->shipping_add_flat_rate();
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price' => 10,
				'weight'        => 10,
			)
		);
		$this->log_in_as_operator();
		$token = $this->add_to_pos_cart( $product )->get_headers()['Cart-Token'];

		add_filter( 'woocommerce_cart_needs_shipping', '__return_true', 20 );
		$pos_cart = $this->pos_request( 'GET', '/cart', $token )->get_data();
		remove_filter( 'woocommerce_cart_needs_shipping', '__return_true', 20 );

		$this->assertTrue( $pos_cart['needs_shipping'], 'A callback after the POS one must have the last word in a POS request.' );
		$this->assertNotEmpty( $pos_cart['shipping_rates'] );

		add_filter(
			'woocommerce_cart_needs_shipping',
			static function () {
				return 'set-before-pos';
			},
			9
		);

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in WC_Cart::needs_shipping().
		$this->assertSame( 'set-before-pos', apply_filters( 'woocommerce_cart_needs_shipping', true ), 'Outside a POS request the POS callback must return what it was given.' );
	}

	/**
	 * @testdox Should register the POS callback on $hook at the default priority.
	 * @testWith ["woocommerce_cart_needs_shipping", "handle_cart_needs_shipping"]
	 *           ["woocommerce_cart_needs_shipping_address", "handle_cart_needs_shipping"]
	 *           ["woocommerce_product_is_in_stock", "handle_product_stock_check"]
	 *           ["woocommerce_product_backorders_allowed", "handle_product_stock_check"]
	 *           ["woocommerce_customer_taxable_address", "handle_customer_taxable_address"]
	 *           ["woocommerce_order_get_tax_location", "handle_order_get_tax_location"]
	 *           ["woocommerce_checkout_registration_required", "handle_checkout_registration"]
	 *           ["woocommerce_checkout_registration_enabled", "handle_checkout_registration"]
	 *           ["woocommerce_valid_order_statuses_for_payment", "handle_valid_order_statuses_for_payment"]
	 *           ["woocommerce_order_needs_payment", "handle_order_needs_payment"]
	 *
	 * @param string $hook   Filter name.
	 * @param string $method Policies method hooked to it.
	 */
	public function test_pos_rules_run_at_the_default_priority( string $hook, string $method ): void {
		$this->assertSame( 10, has_filter( $hook, array( Policies::class, $method ) ) );
	}

	/**
	 * Add a product to the web cart through the web add-item route.
	 *
	 * @param \WC_Product $product  Product to add.
	 * @param int         $quantity Quantity to add.
	 * @return \WP_REST_Response
	 */
	private function add_to_web_cart( \WC_Product $product, int $quantity = 1 ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body_params(
			array(
				'id'       => $product->get_id(),
				'quantity' => $quantity,
			)
		);

		try {
			return rest_get_server()->dispatch( $request );
		} finally {
			$this->end_http_request();
		}
	}

	/**
	 * @testdox Should sell a product on POS that web refuses for its stock: $_dataName.
	 * @dataProvider provide_products_without_enough_stock
	 *
	 * @param array<string, mixed> $props     Product props.
	 * @param string               $web_error Error code of the web add-item route.
	 */
	public function test_pos_sells_products_without_stock( array $props, string $web_error ): void {
		$product = ( new FixtureData() )->get_simple_product( array_merge( array( 'regular_price' => 10 ), $props ) );

		$web_response = $this->add_to_web_cart( $product, 3 );
		$this->log_in_as_operator();
		$pos_response = $this->add_to_pos_cart( $product, 3 );

		$this->assertSame( 400, $web_response->get_status() );
		$this->assertSame( $web_error, $web_response->get_data()['code'] );
		$this->assertSame( 201, $pos_response->get_status() );
		$this->assertSame( 3, $pos_response->get_data()['items'][0]['quantity'] );
		$this->assertFalse( $pos_response->get_data()['items'][0]['show_backorder_badge'] );
	}

	/**
	 * Products the web cart refuses to sell three of.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function provide_products_without_enough_stock(): array {
		return array(
			'out of stock'       => array( array( 'stock_status' => 'outofstock' ), 'woocommerce_rest_product_out_of_stock' ),
			'not enough managed' => array(
				array(
					'manage_stock'   => true,
					'stock_quantity' => 1,
				),
				'woocommerce_rest_product_partially_out_of_stock',
			),
		);
	}

	/**
	 * @testdox Should pass checkout's cart validation, hold no stock for the unpaid order, and still reduce stock when it is paid.
	 */
	public function test_pos_checkout_stock_steps(): void {
		$product = ( new FixtureData() )->get_simple_product(
			array(
				'regular_price'  => 10,
				'manage_stock'   => true,
				'stock_quantity' => 1,
			)
		);
		$this->log_in_as_operator();
		$token = $this->add_to_pos_cart( $product, 3 )->get_headers()['Cart-Token'];
		$this->register_probe_route(
			static function () use ( $product ) {
				( new CartController() )->validate_cart();

				$order = ( new OrderController() )->create_order_from_cart();
				( new ReserveStock() )->reserve_stock_for_order( $order );
				$reserved = ( new ReserveStock() )->get_reserved_stock( $product );

				wc_reduce_stock_levels( $order );

				return array(
					'reserved' => $reserved,
					'order_id' => $order->get_id(),
				);
			}
		);

		$response = $this->pos_request( 'POST', '/test-probe', $token );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, $response->get_data()['reserved'] );
		$this->assertSame( -2, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * @testdox Should leave the stock filters alone outside a POS request.
	 */
	public function test_stock_policy_does_nothing_on_web(): void {
		$product = ( new FixtureData() )->get_simple_product( array( 'stock_status' => 'outofstock' ) );

		$this->assertFalse( Policies::handle_product_stock_check( false ) );
		$this->assertFalse( $product->is_in_stock() );
		$this->assertFalse( $product->backorders_allowed() );
	}

	/**
	 * @testdox Should tax a POS cart and its order at the store base address when tax is based on the $tax_based_on address, while web taxes the same cart at the customer's.
	 * @testWith ["shipping"]
	 *           ["billing"]
	 *
	 * @param string $tax_based_on The "Calculate tax based on" setting.
	 */
	public function test_pos_cart_is_taxed_at_the_store_base( string $tax_based_on ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_store_postcode', '94110' );
		update_option( 'woocommerce_store_city', 'San Francisco' );
		foreach ( array( array( 'US', 'CA', '10.0000' ), array( 'GB', '', '20.0000' ) ) as $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country' => $rate[0],
					'tax_rate_state'   => $rate[1],
					'tax_rate'         => $rate[2],
					'tax_rate_name'    => 'TAX ' . $rate[0],
				)
			);
		}
		// The guest customer of the cart is located outside the store's base.
		add_filter(
			'woocommerce_customer_default_location',
			static function () {
				return 'GB';
			}
		);
		$product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) );
		$this->log_in_as_operator();
		$this->register_probe_route(
			static function () {
				$order = ( new OrderController() )->create_order_from_cart();

				return array(
					'billing_country' => $order->get_billing_country(),
					'total_tax'       => $order->get_total_tax(),
				);
			}
		);

		$response = $this->add_to_pos_cart( $product );
		$pos_cart = $response->get_data();
		$order    = $this->pos_request( 'POST', '/test-probe', $response->get_headers()['Cart-Token'] )->get_data();
		$web_cart = $this->get_web_cart( $response );

		$this->assertSame( '200', $web_cart['totals']->total_tax, 'On web the cart must be taxed at the customer location.' );
		$this->assertSame( '100', $pos_cart['totals']->total_tax );
		$this->assertSame( '1100', $pos_cart['totals']->total_price );
		$this->assertSame( 'GB', $order['billing_country'], 'The order must carry an address outside the base for this test to mean anything.' );
		$this->assertSame( '1', $order['total_tax'] );
	}

	/**
	 * @testdox Should leave the tax location filters alone outside a POS request.
	 */
	public function test_tax_policy_does_nothing_on_web(): void {
		$address  = array( 'GB', '', 'SW1A 1AA', 'London' );
		$location = array(
			'country' => 'GB',
			'city'    => 'London',
		);

		$this->assertSame( $address, Policies::handle_customer_taxable_address( $address ) );
		$this->assertSame( $location, Policies::handle_order_get_tax_location( $location ) );
		$this->assertSame( $location, Policies::handle_order_get_tax_location( $location, wc_create_order() ) );
	}

	/**
	 * @testdox Should neither require nor offer an account at POS checkout when guest checkout is off and account creation at checkout is $signup, while web follows the settings.
	 * @testWith ["yes"]
	 *           ["no"]
	 *
	 * @param string $signup The "Allow customers to create an account during checkout" setting.
	 */
	public function test_pos_checkout_is_always_a_guest_checkout( string $signup ): void {
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', $signup );
		$this->log_in_as_operator();
		$this->register_probe_route(
			static function () {
				return array(
					'required' => WC()->checkout()->is_registration_required(),
					'enabled'  => WC()->checkout()->is_registration_enabled(),
				);
			}
		);

		$pos = $this->pos_request( 'POST', '/test-probe' )->get_data();

		$this->assertSame(
			array(
				'required' => false,
				'enabled'  => false,
			),
			$pos
		);
		$this->assertTrue( WC()->checkout()->is_registration_required(), 'Web checkout must still require an account.' );
		$this->assertSame( 'yes' === $signup, WC()->checkout()->is_registration_enabled(), 'Web checkout must still follow the account creation setting.' );
	}

	/**
	 * @testdox Should leave the registration filters alone outside a POS request.
	 */
	public function test_guest_checkout_policy_does_nothing_on_web(): void {
		$this->assertTrue( Policies::handle_checkout_registration( true ) );
		$this->assertFalse( Policies::handle_checkout_registration( false ) );
	}

	/**
	 * @testdox Should take an auto-draft order for one awaiting payment in a POS request, and not anywhere else.
	 */
	public function test_auto_draft_order_awaits_payment_in_a_pos_request_only(): void {
		$order = new \WC_Order();
		$order->set_status( OrderStatus::AUTO_DRAFT );
		$order->set_total( '10' );
		$order->save();
		$this->log_in_as_operator();
		$this->register_probe_route(
			static function () use ( $order ) {
				return array(
					'needs_payment'      => $order->needs_payment(),
					'moved_past_payment' => PaymentRecovery::order_moved_past_payment( $order ),
				);
			}
		);

		$pos = $this->pos_request( 'POST', '/test-probe' )->get_data();

		$this->assertSame(
			array(
				'needs_payment'      => true,
				'moved_past_payment' => false,
			),
			$pos
		);
		$this->assertFalse( $order->needs_payment(), 'Outside a POS request an auto-draft is not payable.' );
		$this->assertSame( array( OrderStatus::PENDING ), Policies::handle_valid_order_statuses_for_payment( array( OrderStatus::PENDING ) ) );
	}
}
