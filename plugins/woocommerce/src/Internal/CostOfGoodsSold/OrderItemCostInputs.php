<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CostOfGoodsSold;

use Automattic\WooCommerce\Enums\OrderItemType;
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
		$products = self::capture_products( $order );
		$refunds  = $order instanceof WC_Order ? $order->get_refunds() : array();
		return array(
			'products' => $products,
			'refunds'  => $refunds ? self::custom_refund_costs( $order, $refunds ) : array(),
		);
	}

	/**
	 * Compare saved costs separately from the inputs so a hook can reprice a line itself.
	 *
	 * @since 11.5.0
	 * @param WC_Abstract_Order $order Order being edited.
	 */
	public static function capture_products( WC_Abstract_Order $order ): array {
		$products = array();
		foreach ( $order->get_items() as $item ) {
			$products[ $item->get_id() ] = array(
				'inputs' => self::capture( $item, array() ),
				'cost'   => $item->get_cogs_value( 'edit' ),
			);
		}
		ksort( $products );
		return $products;
	}

	/**
	 * A full recalculation can reprice refunds without saving the new line costs. Compare both
	 * possible deductions with the recorded total before deciding which refunds follow the sale.
	 *
	 * @param WC_Abstract_Order $order   Original order.
	 * @param array             $refunds Original refunds.
	 */
	private static function custom_refund_costs( WC_Abstract_Order $order, array $refunds ): array {
		// An order adjustment can mimic a custom refund. Without reliable evidence use the sale's unit cost.
		if ( has_filter( 'woocommerce_calculated_order_cogs_value' ) ) {
			return array();
		}

		$deduction = -$order->get_cogs_total_value();
		$lines     = array();
		foreach ( $order->get_items() as $line ) {
			$lines[ $line->get_id() ] = $line;
			$deduction               += $line->get_cogs_value( 'edit' );
		}

		foreach ( $order->get_items( array( OrderItemType::FEE, OrderItemType::SHIPPING, OrderItemType::TAX, OrderItemType::COUPON ) ) as $item ) {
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

		// Check both directions: one custom refund among standard refunds, or one repriced
		// standard refund among custom refunds. Never deduct an unexplained difference.
		$saved_adjustment = array_sum( $saved ) - $deduction;
		$custom           = array();
		$single_custom    = array();
		$single_standard  = array();
		foreach ( $saved as $id => $cost ) {
			$difference = $cost - $standard[ $id ];
			if ( abs( $difference ) < 0.000001 ) {
				continue;
			}
			$custom[ $id ] = $cost;
			if ( abs( $difference - $adjustment ) < 0.000001 ) {
				$single_custom[ $id ] = $cost;
			}
			if ( abs( $difference - $saved_adjustment ) < 0.000001 ) {
				$single_standard[ $id ] = $cost;
			}
		}

		if ( abs( $saved_adjustment ) < 0.000001 ) {
			return $custom;
		}
		if ( 1 === count( $single_custom ) ) {
			return $single_custom;
		}
		return 1 === count( $single_standard ) ? array_diff_key( $custom, $single_standard ) : array();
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
