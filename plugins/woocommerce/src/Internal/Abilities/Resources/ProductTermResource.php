<?php
/**
 * ProductTermResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

defined( 'ABSPATH' ) || exit;

/**
 * The `product_term` resource: product categories, tags, brands and attribute terms, as WP_Term objects. A
 * `meta_query` reads term meta.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ProductTermResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return string
	 */
	protected static function get_name(): string {
		return 'product_term';
	}

	/**
	 * The ID of the term.
	 *
	 * @param \WP_Term $subject The term.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return $subject->term_id;
	}

	/**
	 * The taxonomy of the term.
	 *
	 * @param \WP_Term $subject The term.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->taxonomy;
	}

	/**
	 * Drop the caches of the term.
	 *
	 * @param \WP_Term $subject The term.
	 * @return void
	 */
	public static function clean_cache( $subject ): void {
		clean_term_cache( $subject->term_id, $subject->taxonomy );
		wp_cache_delete( $subject->term_id, 'term_meta' );
	}

	/**
	 * The query clauses the list ability runs.
	 *
	 * @return string[]
	 */
	protected static function get_query_clauses(): array {
		return array( 'meta_query', 'include_ids', 'exclude_ids' );
	}
}
