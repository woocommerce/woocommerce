<?php
/**
 * Currency precision utilities.
 *
 * @package Automattic\WooCommerce\Internal\Utilities
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Utilities;

use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * Resolves price precision without reducing the configured store precision.
 *
 * @since 11.5.0
 */
final class CurrencyUtil {
	/**
	 * Currency decimals indexed by currency code.
	 *
	 * @var array<string, int>|null
	 */
	private static $currency_decimals;

	/**
	 * Get price decimals for an order currency.
	 *
	 * Compares against the saved store currency rather than the filtered one, so loading an order never runs
	 * `woocommerce_currency` callbacks.
	 *
	 * @since 11.5.0
	 * @param mixed $currency Currency code.
	 * @return int
	 */
	public static function get_price_decimals( $currency ): int {
		$store_decimals = wc_get_price_decimals();
		if ( ! is_string( $currency ) || '' === $currency || get_option( 'woocommerce_currency' ) === $currency ) {
			return $store_decimals;
		}

		if ( null === self::$currency_decimals ) {
			self::$currency_decimals = array_column( include WC_ABSPATH . 'i18n/locale-info.php', 'num_decimals', 'currency_code' );
		}

		return max( $store_decimals, self::$currency_decimals[ $currency ] ?? $store_decimals );
	}

	/**
	 * Get the price decimals an order's amounts are refunded at.
	 *
	 * An order in a currency with more decimals than the store is refunded at the currency's precision when its
	 * total has those decimals, or when every line amount is exact at that precision and they add up to the total.
	 * Any other total was rounded at the store's precision (a manual order, a recalculation), and the order is
	 * refunded at the store's precision, where its lines add up to its total.
	 *
	 * @since 11.5.0
	 * @param WC_Order $order The order being refunded.
	 * @return int
	 */
	public static function get_refund_price_decimals( WC_Order $order ): int {
		$store_decimals = wc_get_price_decimals();
		$order_decimals = self::get_price_decimals( $order->get_currency() );
		if ( $order_decimals <= $store_decimals ) {
			return $store_decimals;
		}

		// Amounts are compared in the currency's smallest unit, so sums are exact.
		$unit  = 10 ** $order_decimals;
		$total = (int) round( (float) $order->get_total() * $unit );
		if ( 0 !== $total % ( 10 ** ( $order_decimals - $store_decimals ) ) ) {
			return $order_decimals;
		}

		$lines = 0;
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
				continue;
			}
			foreach ( array_merge( array( $item->get_total() ), $item->get_taxes()['total'] ?? array() ) as $amount ) {
				$amount = (float) $amount * $unit;
				if ( abs( $amount - round( $amount ) ) > 0.000001 ) {
					return $store_decimals;
				}
				$lines += (int) round( $amount );
			}
		}

		return $lines === $total ? $order_decimals : $store_decimals;
	}
}
