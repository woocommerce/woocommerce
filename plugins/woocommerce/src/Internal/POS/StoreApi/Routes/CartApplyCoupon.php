<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Utilities\ApplyCartCouponTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Applies a coupon to the POS cart: `POST /wc/internal/pos/v1/cart/apply-coupon`.
 *
 * @since 11.6.0
 * @internal
 */
class CartApplyCoupon extends AbstractPosRoute {
	use ApplyCartCouponTrait;

	const IDENTIFIER = 'pos-cart-apply-coupon';

	/**
	 * Get the path of this REST route.
	 *
	 * @since 11.6.0
	 */
	public function get_path() {
		return '/cart/apply-coupon';
	}

	/**
	 * Get method arguments for this REST route.
	 *
	 * @since 11.6.0
	 */
	public function get_args() {
		return array(
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'get_response' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'code' => array(
						'description' => __( 'Unique identifier for the coupon within the cart.', 'woocommerce' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			),
			'schema' => array( $this->schema, 'get_public_item_schema' ),
		);
	}

	/**
	 * Apply the coupon as the web route does and return the cart.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException When coupons are disabled or the coupon cannot be applied.
	 * @param \WP_REST_Request $request Request object.
	 */
	protected function get_route_post_response( \WP_REST_Request $request ) {
		$this->apply_coupon_from_request( $request );

		return rest_ensure_response( $this->schema->get_item_response( $this->cart_controller->get_cart_for_response() ) );
	}
}
