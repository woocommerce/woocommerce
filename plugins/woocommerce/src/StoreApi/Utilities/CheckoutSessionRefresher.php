<?php
/**
 * Takes in session changes that cannot alter the order being placed.
 */

declare(strict_types=1);

namespace Automattic\WooCommerce\StoreApi\Utilities;

use Automattic\WooCommerce\Internal\Checkout\PaymentRecovery;
use WC_Cart;
use WC_Customer;
use WC_Data_Store;
use WC_Session;

/**
 * Brings the session of an order request up to date with what other requests saved after it was loaded, unless they
 * changed what is being ordered.
 *
 * The Checkout block saves addresses and fields while the shopper types, so one of these saves can end while the order
 * is being placed. The order request carries the same data, and calculates its totals after this check.
 *
 * @internal
 */
final class CheckoutSessionRefresher {

	/**
	 * Keys that decide what is ordered, or which order is being placed. A change to one of them is never taken in.
	 *
	 * The cart and the customer are handled separately: cart items are saved with their calculated totals, and only some
	 * changes of the customer can be taken in.
	 */
	private const ORDER_KEYS = array(
		'applied_coupons',
		'chosen_shipping_methods',
		'store_api_draft_order',
		'order_awaiting_payment',
		PaymentRecovery::ORDER_SENT_TO_GATEWAY,
		PaymentRecovery::CART_SENT_TO_GATEWAY,
	);

	/**
	 * Keys the order request either carries itself or calculates again before the order is created.
	 */
	private const REFRESHABLE_KEYS = array(
		'cart_totals',
		'chosen_payment_method',
		'coupon_discount_tax_totals',
		'coupon_discount_totals',
		'previous_shipping_methods',
		'removed_cart_contents',
		'shipping_method_counts',
		'store_api_customer_note',
	);

	/**
	 * Cart item values that are calculated with the totals.
	 */
	private const CALCULATED_ITEM_KEYS = array(
		'line_subtotal'     => true,
		'line_subtotal_tax' => true,
		'line_tax'          => true,
		'line_tax_data'     => true,
		'line_total'        => true,
	);

	/**
	 * Take in what other requests saved to the session, unless it can change the order.
	 *
	 * @since 11.5.0
	 *
	 * @param WC_Session $session          Session handler.
	 * @param bool       $is_total_checked Whether the request carries the total the shopper confirmed. Keys this class
	 *                                     does not know, e.g. an extension's, are only taken in when it does, since they
	 *                                     can change fees.
	 * @return bool Whether the session is up to date. False when the order must be refused.
	 */
	public static function refresh( WC_Session $session, bool $is_total_checked ): bool {
		$changes = SessionConcurrencyGuard::get_changes( $session );

		foreach ( $changes as $key => list( $loaded, $persisted ) ) {
			if ( ! self::can_refresh( (string) $key, $loaded, $persisted, $is_total_checked ) ) {
				return false;
			}
		}

		$session->take_in_stored_values( array_map( static fn( $values ) => $values[1], $changes ) );

		if ( isset( $changes['customer'] ) && WC()->customer instanceof WC_Customer ) {
			// The customer was read from the session when the request started.
			$customer = WC()->customer;
			WC_Data_Store::load( 'customer-session' )->read( $customer );
		}

		if ( isset( $changes['removed_cart_contents'] ) && WC()->cart instanceof WC_Cart ) {
			// The cart writes its own copy back to the session when totals are calculated.
			WC()->cart->set_removed_cart_contents( (array) $session->get( 'removed_cart_contents', array() ) );
		}

		return true;
	}

	/**
	 * Whether a changed key can be taken in without changing the order.
	 *
	 * @param string $key              Session key.
	 * @param mixed  $loaded           Value this request loaded.
	 * @param mixed  $persisted        Value stored now.
	 * @param bool   $is_total_checked Whether the request carries the total the shopper confirmed.
	 * @return bool
	 */
	private static function can_refresh( string $key, $loaded, $persisted, bool $is_total_checked ): bool {
		if ( in_array( $key, self::ORDER_KEYS, true ) ) {
			return false;
		}

		if ( 'cart' === $key ) {
			return self::get_ordered_items( $loaded ) === self::get_ordered_items( $persisted );
		}

		if ( 'customer' === $key ) {
			// Reading a removed customer would leave the loaded one as it is, and package rates saved under another VAT
			// exemption would be reused, so the total checked would not be the total of the order.
			return null !== $persisted && self::is_vat_exempt( $loaded ) === self::is_vat_exempt( $persisted );
		}

		return $is_total_checked || in_array( $key, self::REFRESHABLE_KEYS, true ) || 0 === strpos( $key, 'shipping_for_package_' );
	}

	/**
	 * Whether a customer is exempt from VAT.
	 *
	 * @param mixed $customer Customer as stored in the session, null when it is not stored.
	 * @return bool
	 */
	private static function is_vat_exempt( $customer ): bool {
		$customer = (array) maybe_unserialize( $customer );

		return wc_string_to_bool( $customer['is_vat_exempt'] ?? false );
	}

	/**
	 * Get the cart items without their calculated totals.
	 *
	 * @param mixed $cart Cart as stored in the session.
	 * @return array
	 */
	private static function get_ordered_items( $cart ): array {
		return array_map(
			static fn( $item ) => is_array( $item ) ? array_diff_key( $item, self::CALCULATED_ITEM_KEYS ) : $item,
			(array) maybe_unserialize( $cart )
		);
	}
}
