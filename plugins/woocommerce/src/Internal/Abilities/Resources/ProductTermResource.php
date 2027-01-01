<?php
/**
 * ProductTermResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `product_term` resource: the terms of the product taxonomies that the term abilities accept, as WP_Term objects. A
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
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::PRODUCT_TERM;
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
	 * @param int      $id      The term ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		global $wpdb;
		// A rolled-back delete restores the term's relationships and its children's parent, which the delete may have cached without it.
		$child_ids = array_map(
			'intval',
			$wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE parent = %d AND taxonomy = %s", $id, $subject->taxonomy ) )
		);
		clean_term_cache( array_merge( array( $id ), $child_ids ), $subject->taxonomy );
		wp_cache_delete( $id, 'term_meta' );
		$object_ids = get_objects_in_term( $id, $subject->taxonomy );
		if ( is_array( $object_ids ) && $object_ids ) {
			clean_object_term_cache( $object_ids, get_taxonomy( $subject->taxonomy )->object_type ?? array() );
		}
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
