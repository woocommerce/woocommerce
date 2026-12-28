<?php
/**
 * PosStockSupport class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\POSProductVisibilitySync;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which products can have POS stock: the products that POS can sell.
 *
 * @internal
 */
class PosStockSupport {

	/**
	 * POS product visibility, which defines the products that POS supports.
	 *
	 * @var POSProductVisibilitySync
	 */
	private $pos_visibility;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param POSProductVisibilitySync $pos_visibility POS product visibility.
	 */
	final public function init( POSProductVisibilitySync $pos_visibility ): void {
		$this->pos_visibility = $pos_visibility;
	}

	/**
	 * Whether POS can sell a product. A variation follows its parent.
	 *
	 * @param \WC_Product $product Product or variation to check.
	 */
	public function supports_product( \WC_Product $product ): bool {
		if ( $product->is_type( ProductType::VARIATION ) ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		return $product instanceof \WC_Product && $this->pos_visibility->is_product_supported( $product );
	}
}
