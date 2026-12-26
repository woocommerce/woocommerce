<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CostOfGoodsSold;

use Automattic\WooCommerce\Internal\Tax\EnteredLinePrice;
use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

/**
 * Order item values that can affect costs during an admin update.
 *
 * @internal
 * @since 11.5.0
 */
final class OrderItemCostInputs {

	/**
	 * Capture the sale before the editor or an extension changes its items or refunds.
	 *
	 * @since 11.5.0
	 * @param WC_Abstract_Order $order Order being edited.
	 * @return array
	 */
	public static function capture_order( WC_Abstract_Order $order ): array {
		$products = array();
		$total    = 0.0;
		foreach ( $order->get_items() as $item ) {
			// Filters can renumber the collection. Unsaved items still need their first calculation.
			if ( $item->get_id() ) {
				$products[ $item->get_id() ] = self::capture_product( $item );
				$total                      += $item->get_cogs_value( 'edit' );
			}
		}

		$refunds = $order instanceof WC_Order ? $order->get_refunds() : array();
		foreach ( $refunds as $refund ) {
			foreach ( $refund->get_items() as $item ) {
				$total -= abs( $item->get_cogs_value( 'edit' ) );
			}
		}

		// A saved refund may include a custom adjustment. Trust it when it explains the recorded total,
		// even if the extension that calculated it is no longer active.
		return array(
			'products'          => $products,
			'keep_refund_costs' => $refunds && abs( $total - $order->get_cogs_total_value() ) < 0.000001,
		);
	}

	/**
	 * Include extension fields when a cost filter can use them, excluding WooCommerce bookkeeping.
	 *
	 * @since 11.5.0
	 * @param WC_Order_Item $item Product line.
	 * @return array
	 */
	public static function capture_product( WC_Order_Item $item ): array {
		$keys = array();
		if ( has_filter( 'woocommerce_calculated_order_item_cogs_value' ) ) {
			foreach ( $item->get_meta_data() as $meta ) {
				if ( ! in_array( $meta->key, array( '_reduced_stock', '_restock_refunded_items', EnteredLinePrice::META_KEY ), true ) ) {
					$keys[ $meta->id ] = true;
				}
			}
		}
		return self::capture( $item, $keys );
	}

	/**
	 * Capture the product details and submitted custom fields before or after save hooks run.
	 *
	 * @since 11.5.0
	 * @param WC_Order_Item $item      Order item.
	 * @param array         $meta_keys Submitted field names indexed by metadata ID.
	 * @return array
	 */
	public static function capture( WC_Order_Item $item, array $meta_keys ): array {
		$inputs = array();
		if ( $item instanceof WC_Order_Item_Product ) {
			$inputs['product_id']   = $item->get_product_id( 'edit' );
			$inputs['variation_id'] = $item->get_variation_id( 'edit' );
			$inputs['quantity']     = $item->get_quantity( 'edit' );
		}

		if ( $meta_keys ) {
			foreach ( $item->get_meta_data() as $meta ) {
				if ( ! isset( $meta_keys[ $meta->id ] ) ) {
					continue;
				}

				// Browsers submit CRLF even for unchanged textareas.
				$value = $meta->value;
				if ( is_scalar( $value ) ) {
					$value = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
				}
				$inputs['meta'][ $meta->id ] = array( $meta->key, $value );
			}
		}

		return $inputs;
	}
}
