<?php
/**
 * RefundRoundingGap class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Orders;

use Automattic\WooCommerce\Internal\Utilities\CurrencyUtil;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * Finds the gap between an order's lines and its total when the total was calculated at the store's precision.
 *
 * An order in a currency with more decimals than the store can have its total calculated at the store's precision
 * (a manual order, a recalculation, an order created through REST). Each line amount, each line tax and the total
 * are then rounded, so the total can differ from the lines by up to half a store unit for each of them. A refund
 * of everything left on the lines refunds what is left of the total instead, as it does when both use one precision.
 *
 * @since 11.5.0
 */
final class RefundRoundingGap {
	/**
	 * Get what is left on an order's lines and what is left of its total, when they can differ by rounding.
	 *
	 * @since 11.5.0
	 * @param WC_Order $order The order being refunded.
	 * @return array{lines_left: string, remaining: string}|null Both amounts at the order currency's precision, or
	 *                                                           null when the order's precision is the store's or the
	 *                                                           gap is wider than rounding explains.
	 */
	public static function get( WC_Order $order ): ?array {
		$store_decimals = wc_get_price_decimals();
		$order_decimals = CurrencyUtil::get_price_decimals( $order->get_currency() );
		if ( $order_decimals <= $store_decimals ) {
			return null;
		}

		$lines_left      = 0.0;
		$rounded_amounts = 1;
		foreach ( array_merge( array( $order ), $order->get_refunds() ) as $source ) {
			foreach ( $source->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
					continue;
				}
				$taxes       = array_map( 'floatval', $item->get_taxes()['total'] ?? array() );
				$lines_left += (float) $item->get_total() + array_sum( $taxes );
				if ( $source === $order ) {
					$rounded_amounts += 1 + count( $taxes );
				}
			}
		}

		$remaining = $order->get_remaining_refund_amount();
		if ( 0 >= (float) $remaining || abs( (float) $remaining - $lines_left ) > $rounded_amounts * 0.5 * 10 ** -$store_decimals ) {
			return null;
		}

		return array(
			'lines_left' => wc_format_decimal( $lines_left, $order_decimals ),
			'remaining'  => $remaining,
		);
	}
}
