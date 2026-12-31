<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;

/**
 * Tests for the Policies class.
 */
class PoliciesTest extends PosStoreApiTestCase {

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

		$response = $this->pos_add_items( array( array( 'id' => $product->get_id() ) ) );
		$pos_cart = $response->get_data();
		$web_cart = $this->get_web_cart( $response );

		$this->assertTrue( $web_cart['needs_shipping'], 'The cart must be one that needs shipping on web.' );
		$this->assertNotEmpty( $web_cart['shipping_rates'] );
		$this->assertFalse( $pos_cart['needs_shipping'] );
		$this->assertSame( array(), $pos_cart['shipping_rates'] );
		$this->assertSame( '1000', $pos_cart['totals']->total_price );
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
		$token = $this->pos_add_item( $product );

		add_filter( 'woocommerce_cart_needs_shipping', '__return_true', 20 );
		$pos_cart = $this->pos_get_cart( $token );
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
		$pos_response = $this->pos_add_items(
			array(
				array(
					'id'       => $product->get_id(),
					'quantity' => 3,
				),
			)
		);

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
	 * @testdox Should tax a POS cart at the store base address when tax is based on the $tax_based_on address, while web taxes the same cart at the customer's.
	 * @testWith ["shipping"]
	 *           ["billing"]
	 *
	 * @param string $tax_based_on The "Calculate tax based on" setting.
	 */
	public function test_pos_cart_is_taxed_at_the_store_base( string $tax_based_on ): void {
		$this->tax_the_store_base_at_10_and_gb_at_20( $tax_based_on );
		// The guest customer of the cart is located outside the store's base.
		add_filter(
			'woocommerce_customer_default_location',
			static function () {
				return 'GB';
			}
		);
		$product = ( new FixtureData() )->get_simple_product( array( 'regular_price' => 10 ) );
		$this->log_in_as_operator();

		$response = $this->pos_add_items( array( array( 'id' => $product->get_id() ) ) );
		$pos_cart = $response->get_data();
		$web_cart = $this->get_web_cart( $response );

		$this->assertSame( '200', $web_cart['totals']->total_tax, 'On web the cart must be taxed at the customer location.' );
		$this->assertSame( '100', $pos_cart['totals']->total_tax );
		$this->assertSame( '1100', $pos_cart['totals']->total_price );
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
	}

	/**
	 * @testdox Should pass the value of $hook on unchanged outside a POS request (the auto-draft test covers the payable statuses).
	 * @testWith ["woocommerce_cart_needs_shipping"]
	 *           ["woocommerce_cart_needs_shipping_address"]
	 *           ["woocommerce_product_is_in_stock"]
	 *           ["woocommerce_product_backorders_allowed"]
	 *           ["woocommerce_customer_taxable_address"]
	 *           ["woocommerce_order_get_tax_location"]
	 *           ["woocommerce_checkout_registration_required"]
	 *           ["woocommerce_checkout_registration_enabled"]
	 *           ["woocommerce_order_needs_payment"]
	 *
	 * @param string $hook Filter a POS rule is hooked to.
	 */
	public function test_pos_rules_do_nothing_outside_a_pos_request( string $hook ): void {
		$this->assertNotFalse( has_filter( $hook ), 'The POS rule must be hooked for this test to mean anything.' );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce hooks, documented where they are fired.
		$this->assertSame( 'given', apply_filters( $hook, 'given', wc_create_order(), array( OrderStatus::PENDING ) ) );
	}
}
