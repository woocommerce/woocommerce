<?php
declare(strict_types=1);
namespace Automattic\WooCommerce\StoreApi\Utilities;

/**
 * Drops the cart session a request has in memory, so the next load_cart() builds a new one.
 *
 * @internal This trait is not part of the public API and may change at any time.
 */
trait DiscardLoadedCartSessionTrait {
	/**
	 * Reset to the cart state a REST request starts from, before anything called wc_load_cart().
	 *
	 * Clearing the session, cart, customer and the one-time load marker lets load_cart()
	 * rebuild through the session handler in force, whatever ran earlier in the request.
	 *
	 * @since 11.6.0
	 *
	 * @return void
	 */
	protected function discard_loaded_cart_session(): void {
		WC()->session  = null; // @phpstan-ignore assign.propertyType (Defaults to null; reset so load_cart() rebuilds it.)
		WC()->customer = null; // @phpstan-ignore assign.propertyType (Same.)
		WC()->cart     = null; // @phpstan-ignore assign.propertyType (Same.)
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Clears the per-process marker so load_cart() reloads.
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'] );
	}
}
