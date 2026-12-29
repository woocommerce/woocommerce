<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\Policies;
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
}
