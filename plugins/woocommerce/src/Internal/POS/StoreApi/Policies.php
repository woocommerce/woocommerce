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
		add_filter( 'woocommerce_product_is_in_stock', array( self::class, 'handle_product_stock_check' ), PHP_INT_MAX );
		add_filter( 'woocommerce_product_backorders_allowed', array( self::class, 'handle_product_stock_check' ), PHP_INT_MAX );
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

	/**
	 * Handle the woocommerce_product_is_in_stock and woocommerce_product_backorders_allowed hooks.
	 *
	 * The cashier holds the product, so the stock the store has on record does not stop a POS sale: every
	 * product counts as in stock and as backorderable. That passes the add-to-cart and checkout stock
	 * checks and puts no stock hold on the unpaid order. Stock is still reduced when the order is paid.
	 *
	 * @internal
	 *
	 * @param mixed $allowed Whether the product is in stock, or can be backordered.
	 * @return mixed
	 */
	public static function handle_product_stock_check( $allowed ) {
		return Context::is_pos_request() ? true : $allowed;
	}
}
