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
	 * The `created_via` value of a POS order, which PointOfSaleOrderUtil::is_pos_order() looks for.
	 */
	public const POS_CREATED_VIA = 'pos-rest-api';

	/**
	 * The `created_via` value the shared checkout code gives the orders it creates.
	 */
	private const WEB_CREATED_VIA = 'store-api';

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
		add_filter( 'internal_woocommerce_store_api_checkout_payment_method_required', array( self::class, 'handle_checkout_requirement' ), PHP_INT_MAX );
		add_filter( 'internal_woocommerce_store_api_checkout_billing_email_required', array( self::class, 'handle_checkout_billing_email_required' ), PHP_INT_MAX, 2 );
		add_filter( 'internal_woocommerce_store_api_checkout_validate_addresses', array( self::class, 'handle_checkout_requirement' ), PHP_INT_MAX );
		add_filter( 'woocommerce_order_needs_payment', array( self::class, 'handle_order_needs_payment' ), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_before_order_object_save', array( self::class, 'handle_before_order_object_save' ) );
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

	/**
	 * Handle the internal checkout hooks for the payment method requirement and the address validation.
	 *
	 * A POS order is paid for after checkout, at the counter, by a customer who may give no address.
	 *
	 * @internal
	 *
	 * @param mixed $required Whether checkout requires the payment method, or validates the addresses.
	 * @return mixed
	 */
	public static function handle_checkout_requirement( $required ) {
		return Context::is_pos_request() ? false : $required;
	}

	/**
	 * Handle the internal checkout hook for the billing email requirement.
	 *
	 * A customer at the counter may give no email, so a POS order needs one only when it sells something
	 * that is delivered by email: a downloadable product, whose download links go to the billing email.
	 *
	 * @internal
	 *
	 * @param mixed $required Whether checkout requires a billing email.
	 * @param mixed $order    Order being placed.
	 * @return mixed
	 */
	public static function handle_checkout_billing_email_required( $required, $order = null ) {
		if ( ! Context::is_pos_request() || ! $order instanceof \WC_Order ) {
			return $required;
		}

		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;

			if ( $product instanceof \WC_Product && $product->is_downloadable() ) {
				return $required;
			}
		}

		return false;
	}

	/**
	 * Handle the woocommerce_order_needs_payment hook: a POS order with nothing to pay still waits for the app.
	 *
	 * Core takes an order with a zero total for paid as soon as it is placed. A free POS sale is placed pending
	 * like every other one, and the app completes it once the cashier has finished the sale.
	 *
	 * @internal
	 *
	 * @param mixed $needs_payment        Whether the order needs payment.
	 * @param mixed $order                Order being asked about.
	 * @param mixed $valid_order_statuses Statuses an order can be paid in.
	 * @return mixed
	 */
	public static function handle_order_needs_payment( $needs_payment, $order = null, $valid_order_statuses = array() ) {
		if ( ! Context::is_pos_request() || ! $order instanceof \WC_Order || ! is_array( $valid_order_statuses ) ) {
			return $needs_payment;
		}

		return $needs_payment || ( (float) $order->get_total() <= 0 && $order->has_status( $valid_order_statuses ) );
	}

	/**
	 * Handle the woocommerce_before_order_object_save hook: mark the order a POS checkout creates as a POS order.
	 *
	 * The shared checkout code creates the order as a Store API order and saves it right away. The marker and the
	 * operator are set here, before that first save, so the order is never stored as a web order.
	 *
	 * @internal
	 *
	 * @param mixed $order The order about to be saved.
	 */
	public static function handle_before_order_object_save( $order ): void {
		if ( ! Context::is_pos_request() || ! $order instanceof \WC_Order || 0 !== $order->get_id() || self::WEB_CREATED_VIA !== $order->get_created_via() ) {
			return;
		}

		$order->set_created_via( self::POS_CREATED_VIA );
		$order->update_meta_data( OperatorSwap::ORDER_META_KEY, (string) OperatorSwap::get_operator_id() );
	}
}
