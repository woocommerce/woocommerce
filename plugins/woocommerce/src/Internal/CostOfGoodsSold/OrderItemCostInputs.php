<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\CostOfGoodsSold;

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
	 * Capture the product details and submitted custom fields before or after save hooks run.
	 *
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
