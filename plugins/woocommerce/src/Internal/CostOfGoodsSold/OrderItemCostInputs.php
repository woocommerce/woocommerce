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
		$lines    = array();
		foreach ( $order->get_items() as $item ) {
			// Filters can renumber the collection. Unsaved items still need their first calculation.
			if ( $item->get_id() ) {
				$products[ $item->get_id() ] = self::capture_product( $item );
				$lines[ $item->get_id() ]    = $item;
			}
		}

		$refunds = $order instanceof WC_Order ? $order->get_refunds() : array();
		return array(
			'products' => $products,
			'refunds'  => $refunds ? self::capture_refunds( $order, $lines, $refunds ) : array(),
		);
	}

	/**
	 * A full recalculation can reprice refunds without saving the new line costs. Compare both
	 * possible deductions with the recorded total before deciding which refunds follow the sale.
	 *
	 * @param WC_Abstract_Order $order   Original order.
	 * @param array             $lines   Sale lines by ID.
	 * @param array             $refunds Original refunds.
	 */
	private static function capture_refunds( WC_Abstract_Order $order, array $lines, array $refunds ): array {
		$deduction = -$order->get_cogs_total_value();
		foreach ( $lines as $line ) {
			$deduction += $line->get_cogs_value( 'edit' );
		}

		foreach ( $order->get_items( array( 'fee', 'shipping', 'tax', 'coupon' ) ) as $item ) {
			if ( $item->has_cogs() ) {
				$deduction += $item->get_cogs_value( 'edit' );
			}
		}

		$saved    = array();
		$standard = array();
		foreach ( $refunds as $refund ) {
			foreach ( $refund->get_items() as $item ) {
				if ( $item->has_cogs() ) {
					$id              = $item->get_id();
					$saved[ $id ]    = abs( $item->get_cogs_value( 'edit' ) );
					$standard[ $id ] = self::refund_cost( $item, $lines );
				}
			}
		}

		$adjustment = $deduction - array_sum( $standard );
		if ( abs( $adjustment ) < 0.000001 ) {
			return array();
		}

		$custom  = array();
		$matches = array();
		foreach ( $saved as $id => $cost ) {
			$difference = $cost - $standard[ $id ];
			if ( abs( $difference ) >= 0.000001 ) {
				$custom[ $id ] = $cost;
				if ( abs( $difference - $adjustment ) < 0.000001 ) {
					$matches[ $id ] = $cost;
				}
			}
		}

		// With mixed historical rates the total can be the only surviving record of the deduction.
		// Do not attribute an order-level adjustment to refunds.
		if ( $custom && abs( array_sum( $saved ) - $deduction ) >= 0.000001 && ! has_filter( 'woocommerce_calculated_order_cogs_value' ) ) {
			// With two conflicting costs, one saved adjustment can explain the total exactly.
			if ( 2 === count( $custom ) && 1 === count( $matches ) ) {
				return array( 'custom' => $matches );
			}
			return array(
				'ids'       => array_keys( $saved ),
				'deduction' => $deduction,
				'custom'    => $custom,
			);
		}
		return array( 'custom' => $custom );
	}

	/**
	 * Prorate only a standard refund of the same product and variation.
	 *
	 * @since 11.5.0
	 * @param WC_Order_Item $item  Refund item.
	 * @param array         $lines Sale lines by ID.
	 */
	public static function refund_cost( WC_Order_Item $item, array $lines ): float {
		$line = $lines[ absint( $item->get_meta( '_refunded_item_id', true, 'edit' ) ) ] ?? null;
		if ( ! $line || WC_Order_Item_Product::class !== get_class( $item ) || WC_Order_Item_Product::class !== get_class( $line )
			|| $line->get_quantity( 'edit' ) <= 0
			|| $line->get_product_id( 'edit' ) !== $item->get_product_id( 'edit' )
			|| $line->get_variation_id( 'edit' ) !== $item->get_variation_id( 'edit' ) ) {
			return abs( $item->get_cogs_value( 'edit' ) );
		}

		return abs( $line->get_cogs_value( 'edit' ) / $line->get_quantity( 'edit' ) * $item->get_quantity( 'edit' ) );
	}

	/**
	 * Include extension fields when a cost filter can use them, excluding WooCommerce bookkeeping.
	 *
	 * @since 11.5.0
	 * @param WC_Order_Item $item Product line.
	 * @return array
	 */
	public static function capture_product( WC_Order_Item $item ): array {
		$keys   = array();
		$inputs = array();
		if ( has_filter( 'woocommerce_calculated_order_item_cogs_value' ) ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$inputs['total']    = (float) $item->get_total( 'edit' );
				$inputs['subtotal'] = (float) $item->get_subtotal( 'edit' );
			}
			foreach ( $item->get_meta_data() as $meta ) {
				if ( ! in_array( $meta->key, array( '_reduced_stock', '_restock_refunded_items', EnteredLinePrice::META_KEY ), true ) ) {
					$keys[ (int) $meta->id ] = true;
				}
			}
		}
		return $inputs + self::capture( $item, $keys );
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
				if ( ! isset( $meta_keys[ (int) $meta->id ] ) ) {
					continue;
				}

				// Browsers submit CRLF even for unchanged textareas.
				$value = $meta->value;
				if ( is_scalar( $value ) ) {
					$value = str_replace( array( "\r\n", "\r" ), "\n", (string) $value );
				}
				$inputs['meta'][ (int) $meta->id ] = array( $meta->key, maybe_serialize( $value ) );
			}
		}

		return $inputs;
	}
}
