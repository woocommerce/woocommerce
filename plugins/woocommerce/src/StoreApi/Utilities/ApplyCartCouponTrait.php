<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Applies the coupon a request names to the cart.
 *
 * @internal This trait is not part of the public API and may change at any time.
 *
 * @phpstan-require-extends \Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute
 */
trait ApplyCartCouponTrait {
	/**
	 * Apply the coupon the request names to the cart.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When coupons are disabled or the coupon cannot be applied.
	 * @param \WP_REST_Request $request Request object.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return void
	 */
	protected function apply_coupon_from_request( \WP_REST_Request $request ) {
		if ( ! wc_coupons_enabled() ) {
			throw new RouteException( 'woocommerce_rest_cart_coupon_disabled', esc_html__( 'Coupons are disabled.', 'woocommerce' ), 404 );
		}

		$coupon_code = wc_format_coupon_code( $request['code'] );

		try {
			$this->cart_controller->apply_coupon( $coupon_code );
		} catch ( \WC_REST_Exception $e ) {
			throw new RouteException( $e->getErrorCode(), $e->getMessage(), $e->getCode() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
