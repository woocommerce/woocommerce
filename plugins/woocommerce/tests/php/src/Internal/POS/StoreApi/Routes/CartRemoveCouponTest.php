<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartRemoveCoupon route.
 */
class CartRemoveCouponTest extends PosStoreApiTestCase {

	/**
	 * The operator's user id.
	 *
	 * @var int
	 */
	private int $operator_id;

	/**
	 * Token of a cart holding two of a product at 10 and one of a product at 4.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Cart item keys of the two products, the one at 10 first.
	 *
	 * @var string[]
	 */
	private array $keys;

	/**
	 * The product at 10.
	 *
	 * @var \WC_Product
	 */
	private \WC_Product $product;

	/**
	 * Fill a cart.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures      = new FixtureData();
		$this->product = $fixtures->get_simple_product( array( 'regular_price' => 10 ) );
		$other         = $fixtures->get_simple_product( array( 'regular_price' => 4 ) );
		foreach ( array( 'pos-two-off', 'pos-not-applied' ) as $code ) {
			$fixtures->get_coupon(
				array(
					'code'          => $code,
					'discount_type' => 'fixed_cart',
					'amount'        => 2,
				)
			);
		}

		$this->operator_id = $this->log_in_as_operator();
		$response          = $this->pos_add_items(
			array(
				array(
					'id'       => $this->product->get_id(),
					'quantity' => 2,
				),
				array( 'id' => $other->get_id() ),
			)
		);
		$this->token       = $response->get_headers()['Cart-Token'];
		$this->keys        = wp_list_pluck( $response->get_data()['items'], 'key' );
		$this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'pos-two-off' ) );
	}

	/**
	 * Send a remove-coupon request on the cart of setUp().
	 *
	 * @param array<string, mixed> $body Body parameters.
	 * @return \WP_REST_Response
	 */
	private function send( array $body ): \WP_REST_Response {
		return $this->pos_request( 'POST', '/cart/remove-coupon', $this->token, $body );
	}

	/**
	 * The cart of setUp() as it is now.
	 *
	 * @return array<string, mixed>
	 */
	private function get_cart(): array {
		return $this->pos_request( 'GET', '/cart', $this->token )->get_data();
	}

	/**
	 * @testdox Should remove the coupon, return the cart, keep the change for the next request and restore the operator.
	 */
	public function test_removes_the_coupon(): void {
		$before   = $this->get_cart();
		$response = $this->send( array( 'code' => 'POS-Two-Off' ) );
		$data     = $response->get_data();

		$this->assertSame( '2200', $before['totals']->total_price );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array(), $data['coupons'] );
		$this->assertSame( '2400', $data['totals']->total_price );
		$this->assertArrayHasKey( 'Cart-Token', $response->get_headers() );
		$this->assertSame( $this->operator_id, get_current_user_id(), 'The operator must be the current user again.' );
		$this->assertSame( '2400', $this->get_cart()['totals']->total_price, 'The removal must be saved to the cart session.' );
	}

	/**
	 * @testdox Should refuse a code that is not a coupon, and a coupon that is not on the cart, and leave the cart as it was.
	 */
	public function test_refuses_unknown_and_unapplied_coupons(): void {
		$unknown     = $this->send( array( 'code' => 'no-such-coupon' ) );
		$not_applied = $this->send( array( 'code' => 'pos-not-applied' ) );

		$this->assertSame( 400, $unknown->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_error', $unknown->get_data()['code'] );
		$this->assertSame( 409, $not_applied->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_invalid_code', $not_applied->get_data()['code'] );
		$this->assertSame( '2200', $this->get_cart()['totals']->total_price );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}

	/**
	 * @testdox Should answer 404 when the store has coupons disabled.
	 */
	public function test_coupons_disabled(): void {
		update_option( 'woocommerce_enable_coupons', 'no' );

		$response = $this->send( array( 'code' => 'pos-two-off' ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_disabled', $response->get_data()['code'] );
	}

	/**
	 * @testdox Should refuse a request without its parameter, a bad cart token and a caller who cannot manage WooCommerce, and leave the cart as it was.
	 */
	public function test_refuses_bad_requests(): void {
		$body = array( 'code' => 'pos-two-off' );

		$missing = $this->send( array() );
		$this->set_request_cart_token( 'garbage' );
		$request = new \WP_REST_Request( 'POST', '/wc/internal/pos/v1/cart/remove-coupon' );
		$request->set_body_params( $body );
		$bad_token = rest_get_server()->dispatch( $request );
		$operator  = get_current_user_id();
		wp_set_current_user( 0 );
		$guest = $this->send( $body );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$customer = $this->send( $body );
		wp_set_current_user( $this->operator_id );

		$this->assertSame( 400, $missing->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $missing->get_data()['code'] );
		$this->assertSame( 400, $bad_token->get_status() );
		$this->assertSame( 'woocommerce_pos_invalid_cart_token', $bad_token->get_data()['code'] );
		$this->assertSame( $this->operator_id, $operator, 'The operator must be the current user again after a refused token.' );
		$this->assertSame( 401, $guest->get_status() );
		$this->assertSame( 403, $customer->get_status() );
		$this->assertSame( 'woocommerce_pos_cannot_access', $customer->get_data()['code'] );
		$this->assertSame( '2200', $this->get_cart()['totals']->total_price );
	}

	/**
	 * @testdox Should work as a step of a batch, on the cart token of the batch.
	 */
	public function test_works_in_a_batch(): void {
		$response = $this->pos_request(
			'POST',
			'/batch',
			$this->token,
			array(
				'requests' => array(
					array(
						'path' => '/wc/internal/pos/v1/cart/remove-coupon',
						'body' => array( 'code' => 'pos-two-off' ),
					),
					array(
						'method' => 'GET',
						'path'   => '/wc/internal/pos/v1/cart',
					),
				),
			)
		);

		$this->assertSame( 207, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$steps = $response->get_data()['responses'];
		$this->assertSame( array( 200, 200 ), array_column( $steps, 'status' ), (string) wp_json_encode( $steps ) );
		$this->assertSame( '2400', $steps[0]['body']['totals']->total_price );
		$this->assertSame( '2400', $steps[1]['body']['totals']->total_price );
		$this->assertSame( $this->operator_id, get_current_user_id() );
	}
}
