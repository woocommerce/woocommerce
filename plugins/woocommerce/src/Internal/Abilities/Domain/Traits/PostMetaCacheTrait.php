<?php
/**
 * PostMetaCacheTrait class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the meta of a list of post-based WC_Data objects, such as products and coupons, in one query.
 */
trait PostMetaCacheTrait {

	/**
	 * Put the meta of the posts in the cache that WC_Data::read_meta_data() reads, so an object does not query its own.
	 *
	 * The post meta cache of WordPress does not help here, because it has no meta IDs.
	 *
	 * @param int[]  $ids         Post IDs.
	 * @param string $cache_group Cache group of the objects, such as `products`.
	 */
	private static function prime_post_meta( array $ids, string $cache_group ): void {
		global $wpdb;

		$keys = array();
		foreach ( $ids as $id ) {
			$keys[ $id ] = \WC_Data::generate_meta_cache_key( $id, $cache_group );
		}
		$cached = wc_cache_get_multiple( array_values( $keys ), $cache_group );
		$ids    = array_keys( array_filter( $keys, static fn( $key ) => ! is_array( $cached[ $key ] ?? false ) ) );
		if ( count( $ids ) < 2 ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ( $placeholders ) ORDER BY meta_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only placeholders are interpolated.
				$ids
			)
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return;
		}

		// An object without meta gets an empty list, so it does not query either.
		$meta = array_fill_keys( $ids, array() );
		foreach ( $rows as $row ) {
			$meta[ (int) $row->post_id ][] = (object) array(
				'meta_id'    => $row->meta_id,
				'meta_key'   => $row->meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Not a query.
				'meta_value' => $row->meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Not a query.
			);
		}
		\WC_Data::prime_raw_meta_data_cache( $meta, $cache_group );
	}
}
