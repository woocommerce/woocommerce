<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Sets the quantity of the cart item a request names, through the cart controller, and fires the internal item-updated action.
 *
 * @internal This trait is not part of the public API and may change at any time.
 *
 * @phpstan-require-extends \Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute
 */
trait UpdateCartItemTrait {
	/**
	 * Give the cart item the request names the quantity the request carries. A request without a quantity changes nothing.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request $request Request object.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return void
	 */
	protected function update_cart_item_from_request( \WP_REST_Request $request ) {
		if ( ! isset( $request['quantity'] ) ) {
			return;
		}

		$cart         = $this->cart_controller->get_cart_instance();
		$cart_item    = $cart->get_cart_item( $request['key'] );
		$old_quantity = wc_stock_amount( $cart_item['quantity'] ?? 0 );
		$new_quantity = wc_stock_amount( $request['quantity'] );
		$this->cart_controller->set_cart_item_quantity( $request['key'], $new_quantity );

		if ( $old_quantity !== $new_quantity ) {
			/**
			 * Fires when a cart item quantity is updated from a user request.
			 *
			 * @param string    $cart_item_key Cart item key.
			 * @param int|float $quantity      New quantity.
			 * @param int|float $old_quantity  Old quantity.
			 * @param \WC_Cart  $cart          Cart object.
			 *
			 * @since 10.6.0
			 */
			do_action( 'internal_woocommerce_cart_item_updated_from_user_request', $request['key'], $new_quantity, $old_quantity, $cart );
		}
	}
}
