<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS CartApplyCoupon and CartRemoveCoupon routes.
 */
class CartCouponRoutesTest extends PosStoreApiTestCase {

	/**
	 * The operator's user id.
	 *
	 * @var int
	 */
	private int $operator_id;

	/**
	 * Token of a cart holding one product at 10, with the coupon "pos-applied" taking 2 off.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Fill a cart and apply one of two coupons.
	 */
	public function setUp(): void {
		parent::setUp();

		$fixtures = new FixtureData();
		foreach ( array( 'pos-applied', 'pos-other' ) as $code ) {
			$fixtures->get_coupon(
				array(
					'code'          => $code,
					'discount_type' => 'fixed_cart',
					'amount'        => 2,
				)
			);
		}

		$this->operator_id = $this->log_in_as_operator();
		$this->token       = $this->pos_add_item( $fixtures->get_simple_product( array( 'regular_price' => 10 ) ) );
		$this->pos_apply_coupon( $this->token, 'pos-applied' );
	}

	/**
	 * @testdox Should apply the coupon, return the cart and keep the change for the next request.
	 */
	public function test_applies_a_coupon(): void {
		$response = $this->pos_apply_coupon( $this->token, 'POS-Other' );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array( 'pos-applied', 'pos-other' ), wp_list_pluck( $data['coupons'], 'code' ) );
		$this->assertSame( '600', $data['totals']->total_price );
		$this->assertSame( '600', $this->pos_get_cart( $this->token )['totals']->total_price, 'The coupon must be saved to the cart session.' );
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

		$response = $this->pos_apply_coupon( $this->token, 'pos-used-up' );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_cart_coupon_error', $data['code'] );
		$this->assertStringContainsString( 'pos-used-up', $data['message'] );
		$this->assertSame( wp_strip_all_tags( $data['message'] ), $data['message'] );
		$this->assertStringNotContainsStringIgnoringCase( 'my account', $data['message'] );
		$this->assertStringNotContainsString( 'href', $data['message'] );
	}

	/**
	 * @testdox Should remove the coupon, return the cart and keep the change for the next request.
	 */
	public function test_removes_the_coupon(): void {
		$response = $this->pos_request( 'POST', '/cart/remove-coupon', $this->token, array( 'code' => 'POS-Applied' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( array(), $data['coupons'] );
		$this->assertSame( '1000', $data['totals']->total_price );
		$this->assertSame( '1000', $this->pos_get_cart( $this->token )['totals']->total_price, 'The removal must be saved to the cart session.' );
	}

	/**
	 * @testdox Should refuse the request and leave the cart as it was: $_dataName.
	 * @dataProvider provide_refused_requests
	 *
	 * @param string               $path            Path of the route.
	 * @param array<string, mixed> $body            Body parameters.
	 * @param int                  $status          Expected response status.
	 * @param string               $code            Expected error code.
	 * @param bool                 $coupons_enabled Whether the store has coupons enabled.
	 */
	public function test_refuses_invalid_requests( string $path, array $body, int $status, string $code, bool $coupons_enabled = true ): void {
		update_option( 'woocommerce_enable_coupons', $coupons_enabled ? 'yes' : 'no' );

		$response = $this->pos_request( 'POST', $path, $this->token, $body );
		update_option( 'woocommerce_enable_coupons', 'yes' );

		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( '800', $this->pos_get_cart( $this->token )['totals']->total_price );
	}

	/**
	 * Requests the coupon routes must refuse.
	 *
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: int, 3: string, 4?: bool}>
	 */
	public function provide_refused_requests(): array {
		return array(
			'apply-coupon without a code'             => array( '/cart/apply-coupon', array(), 400, 'rest_missing_callback_param' ),
			'apply-coupon with an unknown code'       => array( '/cart/apply-coupon', array( 'code' => 'no-such-coupon' ), 400, 'woocommerce_rest_cart_coupon_error' ),
			'apply-coupon with coupons disabled'      => array( '/cart/apply-coupon', array( 'code' => 'pos-other' ), 404, 'woocommerce_rest_cart_coupon_disabled', false ),
			'remove-coupon without a code'            => array( '/cart/remove-coupon', array(), 400, 'rest_missing_callback_param' ),
			'remove-coupon with an unknown code'      => array( '/cart/remove-coupon', array( 'code' => 'no-such-coupon' ), 400, 'woocommerce_rest_cart_coupon_error' ),
			'remove-coupon with a coupon not applied' => array( '/cart/remove-coupon', array( 'code' => 'pos-other' ), 409, 'woocommerce_rest_cart_coupon_invalid_code' ),
			'remove-coupon with coupons disabled'     => array( '/cart/remove-coupon', array( 'code' => 'pos-applied' ), 404, 'woocommerce_rest_cart_coupon_disabled', false ),
		);
	}
}
