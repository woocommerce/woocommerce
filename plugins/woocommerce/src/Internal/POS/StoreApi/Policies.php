<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\POS\StoreApi;

defined( 'ABSPATH' ) || exit;

/**
 * What a POS cart and checkout do differently from the web ones, as callbacks on existing filters.
 *
 * Every callback returns the value it was given unless a POS Store API route is being handled.
 *
 * @since 11.5.0
 * @internal
 */
final class Policies {

	/**
	 * Register the hooks.
	 *
	 * @since 11.5.0
	 */
	public static function register(): void {
		add_filter( 'woocommerce_cart_needs_shipping', array( self::class, 'handle_cart_needs_shipping' ), PHP_INT_MAX );
		add_filter( 'woocommerce_cart_needs_shipping_address', array( self::class, 'handle_cart_needs_shipping' ), PHP_INT_MAX );
	}

	/**
	 * Handle the woocommerce_cart_needs_shipping and woocommerce_cart_needs_shipping_address hooks.
	 *
	 * A POS sale is handed over at the counter, so its cart needs no shipping method and no shipping address.
	 *
	 * @internal
	 *
	 * @param mixed $needs_shipping Whether the cart needs shipping, or a shipping address.
	 * @return mixed
	 */
	public static function handle_cart_needs_shipping( $needs_shipping ) {
		return Context::is_pos_request() ? false : $needs_shipping;
	}
}
