<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Removes the coupon a request names from the cart.
 *
 * @internal This trait is not part of the public API and may change at any time.
 *
 * @phpstan-require-extends \Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute
 */
trait RemoveCartCouponTrait {
	/**
	 * Remove the coupon the request names from the cart.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When coupons are disabled, the code is not a valid coupon, or the coupon is not applied.
	 * @param \WP_REST_Request $request Request object.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return void
	 */
	protected function remove_coupon_from_request( \WP_REST_Request $request ) {
		if ( ! wc_coupons_enabled() ) {
			throw new RouteException( 'woocommerce_rest_cart_coupon_disabled', esc_html__( 'Coupons are disabled.', 'woocommerce' ), 404 );
		}

		$cart        = $this->cart_controller->get_cart_instance();
		$coupon_code = wc_format_coupon_code( $request['code'] );
		$coupon      = new \WC_Coupon( $coupon_code );
		$discounts   = new \WC_Discounts( $cart );

		if ( ! wc_is_same_coupon( $coupon->get_code(), $coupon_code ) || is_wp_error( $discounts->is_coupon_valid( $coupon ) ) ) {
			throw new RouteException( 'woocommerce_rest_cart_coupon_error', esc_html__( 'Invalid coupon code.', 'woocommerce' ), 400 );
		}

		if ( ! $this->cart_controller->has_coupon( $coupon_code ) ) {
			throw new RouteException( 'woocommerce_rest_cart_coupon_invalid_code', esc_html__( 'Coupon cannot be removed because it is not already applied to the cart.', 'woocommerce' ), 409 );
		}

		$cart->remove_coupon( $coupon_code );
	}
}
