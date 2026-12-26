<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CostOfGoodsSold;

use WC_Abstract_Order;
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
	 * Capture the product details by line ID before the editor or an extension adds or changes items.
	 *
	 * @since 11.5.0
	 * @param WC_Abstract_Order $order Order being edited.
	 * @return array
	 */
	public static function capture_products( WC_Abstract_Order $order ): array {
		$products = array();
		foreach ( $order->get_items() as $key => $item ) {
			$id = $item->get_id();

			// Filters can renumber the collection. Only unsaved items need a temporary key.
			// A callback can change only the recorded cost. Re-sum it without pricing the line again.
			$products[ $id ? $id : 'new-' . $key ] = array(
				'inputs' => self::capture( $item, array() ),
				'cost'   => $item->get_cogs_value( 'edit' ),
			);
		}
		return $products;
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
