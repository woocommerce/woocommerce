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
		add_filter( 'woocommerce_customer_taxable_address', array( self::class, 'handle_customer_taxable_address' ), PHP_INT_MAX );
		add_filter( 'woocommerce_order_get_tax_location', array( self::class, 'handle_order_get_tax_location' ), PHP_INT_MAX );
		add_filter( 'woocommerce_checkout_registration_required', array( self::class, 'handle_checkout_registration' ), PHP_INT_MAX );
		add_filter( 'woocommerce_checkout_registration_enabled', array( self::class, 'handle_checkout_registration' ), PHP_INT_MAX );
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

	/**
	 * Handle the woocommerce_customer_taxable_address hook: a POS cart is taxed at the store's base address.
	 *
	 * The sale happens in the store, whatever "Calculate tax based on" says and wherever the guest
	 * customer's default location is.
	 *
	 * @internal
	 *
	 * @param mixed $address Country, state, postcode and city the customer is taxed at.
	 * @return mixed
	 */
	public static function handle_customer_taxable_address( $address ) {
		return Context::is_pos_request() ? array_values( self::get_base_location() ) : $address;
	}

	/**
	 * Handle the woocommerce_order_get_tax_location hook: an order built from a POS cart is taxed where the cart was.
	 *
	 * The order recalculates its taxes from its own addresses, which for a POS order are empty or the customer's.
	 *
	 * @internal
	 *
	 * @param mixed $location Tax location of the order.
	 * @return mixed
	 */
	public static function handle_order_get_tax_location( $location ) {
		if ( ! Context::is_pos_request() ) {
			return $location;
		}

		return array_merge( is_array( $location ) ? $location : array(), self::get_base_location() );
	}

	/**
	 * The store's base address, in the order WC_Customer::get_taxable_address() returns it.
	 *
	 * @return array{country: string, state: string, postcode: string, city: string}
	 */
	private static function get_base_location(): array {
		return array(
			'country'  => (string) WC()->countries->get_base_country(),
			'state'    => (string) WC()->countries->get_base_state(),
			'postcode' => (string) WC()->countries->get_base_postcode(),
			'city'     => (string) WC()->countries->get_base_city(),
		);
	}

	/**
	 * Handle the woocommerce_checkout_registration_required and woocommerce_checkout_registration_enabled hooks.
	 *
	 * A POS sale is always a guest sale: checkout neither asks for an account nor creates one, whatever
	 * the store's guest checkout and account creation settings say.
	 *
	 * @internal
	 *
	 * @param mixed $registration Whether checkout requires, or offers, creating an account.
	 * @return mixed
	 */
	public static function handle_checkout_registration( $registration ) {
		return Context::is_pos_request() ? false : $registration;
	}
}
