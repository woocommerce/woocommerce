<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Removes the cart item a request names, fires the internal item-removed action and releases the stock the
 * session's draft order holds.
 *
 * @internal This trait is not part of the public API and may change at any time.
 *
 * @phpstan-require-extends \Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute
 */
trait RemoveCartItemTrait {
	/**
	 * Remove the cart item the request names.
	 *
	 * @since 11.6.0
	 *
	 * @throws RouteException On error.
	 * @param \WP_REST_Request $request Request object.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return void
	 */
	protected function remove_cart_item_from_request( \WP_REST_Request $request ) {
		$cart      = $this->cart_controller->get_cart_instance();
		$cart_item = $this->cart_controller->get_cart_item( $request['key'] );

		if ( empty( $cart_item ) ) {
			throw new RouteException( 'woocommerce_rest_cart_invalid_key', __( 'Cart item no longer exists or is invalid.', 'woocommerce' ), 409 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$removed = $cart->remove_cart_item( $request['key'] );

		if ( $removed ) {
			/**
			 * Fires when a cart item is removed from a user request.
			 *
			 * @param string   $cart_item_key Cart item key.
			 * @param \WC_Cart $cart          Cart object.
			 *
			 * @since 10.6.0
			 */
			do_action( 'internal_woocommerce_cart_item_removed_from_user_request', $request['key'], $cart );
		}

		$this->maybe_release_stock();
	}

	/**
	 * If there is a draft order, releases stock.
	 *
	 * @return void
	 */
	protected function maybe_release_stock() {
		$draft_order_id = $this->get_draft_order_id();

		if ( ! $draft_order_id || ! OrderController::lock_order( $draft_order_id, 0 ) ) {
			return;
		}

		wc_release_stock_for_order( $draft_order_id );
	}
}
