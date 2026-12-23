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
	 * The post meta cache of WordPress does not help here, because it has no meta IDs. A post whose data store reads
	 * its meta in another way is left out, so it loads its own meta with that data store.
	 *
	 * @param array<int, string> $data_stores Data store class of each post, keyed by post ID.
	 * @param string             $cache_group Cache group of the objects, such as `products`.
	 */
	private static function prime_post_meta( array $data_stores, string $cache_group ): void {
		global $wpdb;

		$standard = array_filter( array_unique( $data_stores ), static fn( $data_store ) => self::reads_standard_post_meta( $data_store ) );
		$keys     = array();
		foreach ( array_keys( array_intersect( $data_stores, $standard ) ) as $id ) {
			$keys[ $id ] = \WC_Data::generate_meta_cache_key( $id, $cache_group );
		}
		$cached = wc_cache_get_multiple( array_values( $keys ), $cache_group );
		$ids    = array_keys( array_filter( $keys, static fn( $key ) => ! is_array( $cached[ $key ] ?? false ) ) );
		if ( count( $ids ) < 2 ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$results      = $wpdb->get_results(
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
		foreach ( $results as $row ) {
			$meta[ (int) $row->post_id ][] = (object) array(
				'meta_id'    => $row->meta_id,
				'meta_key'   => $row->meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Not a query.
				'meta_value' => $row->meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Not a query.
			);
		}
		// The keys from before the query, so a save by another request in between does not get these rows.
		foreach ( $meta as $id => $rows ) {
			wp_cache_set( $keys[ $id ], $rows, $cache_group );
		}
	}

	/**
	 * Whether a data store reads meta from the post meta table with the code of WC_Data_Store_WP.
	 *
	 * An extension can replace a data store, and read the meta from its own table or change it.
	 *
	 * @param string $data_store Data store class.
	 * @return bool
	 */
	private static function reads_standard_post_meta( string $data_store ): bool {
		if ( ! is_subclass_of( $data_store, \WC_Data_Store_WP::class ) ) {
			return false;
		}
		foreach ( array( 'read_meta', 'get_db_info' ) as $method ) {
			if ( \WC_Data_Store_WP::class !== ( new \ReflectionMethod( $data_store, $method ) )->class ) {
				return false;
			}
		}
		$defaults = ( new \ReflectionClass( $data_store ) )->getDefaultProperties();
		return 'post' === $defaults['meta_type'] && empty( $defaults['object_id_field_for_meta'] );
	}
}
