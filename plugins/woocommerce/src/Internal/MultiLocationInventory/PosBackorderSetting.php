<?php
/**
 * PosBackorderSetting class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a product can be backordered at locations with the POS capability. Separate from the
 * web setting, WC_Product::get_backorders().
 *
 * Every product here is the product or variation that manages the stock, as in ProductInventoryService.
 *
 * @internal
 */
class PosBackorderSetting {

	public const META_KEY = '_pos_backorders';

	/**
	 * Whether POS backorders are allowed. They are allowed by default, because POS stock starts at zero
	 * for every product, and staff must still be able to sell an item that is in front of them.
	 *
	 * @param \WC_Product $product Product or variation that manages the stock.
	 */
	public function is_allowed( \WC_Product $product ): bool {
		return 'no' !== $product->get_meta( self::META_KEY, true, 'edit' );
	}

	/**
	 * Set whether POS backorders are allowed. The caller saves the product.
	 *
	 * @param \WC_Product $product Product or variation that manages the stock.
	 * @param bool        $allowed Whether to allow POS backorders.
	 */
	public function set_allowed( \WC_Product $product, bool $allowed ): void {
		if ( $allowed !== $this->is_allowed( $product ) ) {
			$product->update_meta_data( self::META_KEY, wc_bool_to_string( $allowed ) );
		}
	}
}
