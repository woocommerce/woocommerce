<?php
/**
 * ProductTermResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Abilities\Resources\AbstractResource;

defined( 'ABSPATH' ) || exit;

/**
 * Product terms are WP_Term objects, typed by their taxonomy.
 *
 * @since 11.5.0
 */
final class ProductTermResource extends AbstractResource {

	/**
	 * Core's `product_term` resource.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'product_term';
	}

	/**
	 * Clauses that the product terms list ability runs.
	 *
	 * @var string[]|null
	 */
	protected ?array $query_clauses = array( 'meta_query', 'include_ids', 'exclude_ids' );

	/**
	 * Zero while the term is not saved yet.
	 *
	 * @param \WP_Term $subject A term.
	 * @return int
	 */
	public function get_object_id( $subject ): int {
		return (int) $subject->term_id;
	}

	/**
	 * The taxonomy, such as `product_cat`.
	 *
	 * @param \WP_Term $subject A term.
	 * @return string
	 */
	public function get_object_type( $subject ): string {
		return (string) $subject->taxonomy;
	}

	/**
	 * The term meta cache is separate from the caches clean_term_cache() drops.
	 *
	 * @param \WP_Term $subject A term.
	 * @return void
	 */
	public function clean_cache( $subject ): void {
		clean_term_cache( $subject->term_id, $subject->taxonomy );
		wp_cache_delete( $subject->term_id, 'term_meta' );
	}
}
