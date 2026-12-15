<?php
/**
 * ProductResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ProductType;

defined( 'ABSPATH' ) || exit;

/**
 * The `product` resource: products and variations.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ProductResource extends WCDataResource {

	/**
	 * Slug of the resource.
	 *
	 * @return string
	 */
	protected static function get_name(): string {
		return 'product';
	}

	/**
	 * A variation, also one of an extension product type, counts as the `variation` type too.
	 *
	 * @param \WC_Product $subject The product.
	 * @return string[]
	 */
	public static function get_parent_types( $subject ): array {
		return $subject instanceof \WC_Product_Variation ? array( ProductType::VARIATION ) : array();
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'meta_query', 'tax_query', 'include_ids', 'exclude_ids' );
	}
}
