<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartApplyCoupon route.
 */
class CartApplyCouponTest extends PosStoreApiTestCase {

	/**
	 * The operator's user id.
	 *
	 * @var int
	 */
	private int $operator_id;

	/**
	 * Token of a cart holding one product at 10.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Fill a cart.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures = new FixtureData();
		$product  = $fixtures->get_simple_product( array( 'regular_price' => 10 ) );
		$fixtures->get_coupon(
			array(
				'code'          => 'pos-two-off',
				'discount_type' => 'fixed_cart',
				'amount'        => 2,
			)
		);

		$this->operator_id = $this->log_in_as_operator();
		$this->token       = $this->pos_request( 'POST', '/cart/add-items', '', array( 'items' => array( array( 'id' => $product->get_id() ) ) ) )->get_headers()['Cart-Token'];
	}

	/**
	 * @testdox Should apply the coupon and return the cart in the shared schema.
	 */
	public function test_applies_a_coupon(): void {
		$response = $this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'POS-Two-Off' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'pos-two-off' ), wp_list_pluck( $data['coupons'], 'code' ) );
		$this->assertSame( '800', $data['totals']->total_price );

		$next = $this->pos_request( 'GET', '/cart', $this->token )->get_data();

		$this->assertSame( '800', $next['totals']->total_price, 'The coupon must be saved to the cart session.' );
	}

	/**
	 * @testdox Should report a used-up coupon in plain text, without sending the operator to the "my account" page.
	 */
	public function test_used_up_coupon_error_is_plain_text(): void {
		$coupon = ( new FixtureData() )->get_coupon(
			array(
				'code'        => 'pos-used-up',
				'amount'      => 1,
				'usage_limit' => 1,
			)
		);
		update_post_meta( $coupon->get_id(), '_coupon_held_' . ( time() + HOUR_IN_SECONDS ), 'another-order' );
		// The operator has an unpaid order of their own, which on web is what earns the "my account" link.
		$order = wc_create_order( array( 'customer_id' => $this->operator_id ) );
		$order->set_status( 'pending' );
		$order->save();

		$response = $this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'pos-used-up' ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_error', $data['code'] );
		$this->assertStringContainsString( 'pos-used-up', $data['message'] );
		$this->assertSame( wp_strip_all_tags( $data['message'] ), $data['message'] );
		$this->assertStringNotContainsStringIgnoringCase( 'my account', $data['message'] );
		$this->assertStringNotContainsString( 'href', $data['message'] );
	}

	/**
	 * @testdox Should refuse an unknown coupon and leave the cart as it was.
	 */
	public function test_unknown_coupon_is_refused(): void {
		$response = $this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'no-such-coupon' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_error', $response->get_data()['code'] );
		$this->assertSame( '1000', $this->pos_request( 'GET', '/cart', $this->token )->get_data()['totals']->total_price );
	}

	/**
	 * @testdox Should answer 404 when the store has coupons disabled.
	 */
	public function test_coupons_disabled(): void {
		update_option( 'woocommerce_enable_coupons', 'no' );

		$response = $this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'pos-two-off' ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_disabled', $response->get_data()['code'] );
	}

	/**
	 * @testdox Should refuse a request without a code, and a caller who cannot manage WooCommerce.
	 */
	public function test_refuses_bad_requests(): void {
		$this->assertSame( 400, $this->pos_request( 'POST', '/cart/apply-coupon', $this->token )->get_status() );

		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->pos_request( 'POST', '/cart/apply-coupon', $this->token, array( 'code' => 'pos-two-off' ) )->get_status() );
	}
}
