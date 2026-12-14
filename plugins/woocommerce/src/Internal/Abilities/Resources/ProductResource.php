<?php
/**
 * ProductResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\DataResource;
use Automattic\WooCommerce\Enums\ProductType;

defined( 'ABSPATH' ) || exit;

/**
 * Every variation, such as a `subscription_variation`, also counts as `variation`.
 *
 * @since 11.5.0
 */
final class ProductResource extends DataResource {

	/**
	 * Core's `product` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'product';
	}

	/**
	 * Clauses that the products list ability runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'meta_query', 'tax_query', 'include_ids', 'exclude_ids' );

	/**
	 * `variation` for every variation, nothing for other products.
	 *
	 * @param \WC_Product $subject A product.
	 * @return string[]
	 */
	public function get_parent_types( $subject ): array {
		return $subject instanceof \WC_Product_Variation ? array( ProductType::VARIATION ) : array();
	}
}
