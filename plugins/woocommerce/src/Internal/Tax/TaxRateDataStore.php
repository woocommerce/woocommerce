<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Tax;

/**
 * Data store for tax rates.
 */
class TaxRateDataStore {
	/**
	 * Fetch multiple tax rate rows in a single query, keyed by tax_rate_id.
	 *
	 * Rows are cached in the `taxes` group under its cache prefix, so any change to the tax rates invalidates them.
	 *
	 * @since 11.0.0
	 *
	 * @param int[] $ids Tax rate IDs to fetch.
	 * @return array<int,object>
	 */
	public function get_rate_objects_for_ids( array $ids ): array {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', array_unique( $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$cache_prefix = \WC_Cache_Helper::get_cache_prefix( 'taxes' ) . 'tax_rate_';
		$cached       = wp_cache_get_multiple(
			array_map(
				static fn( int $id ): string => $cache_prefix . $id,
				$ids
			),
			'taxes'
		);

		$rows         = array();
		$uncached_ids = array();
		foreach ( $ids as $id ) {
			$row = $cached[ $cache_prefix . $id ] ?? false;
			if ( false === $row ) {
				$uncached_ids[] = $id;
			} else {
				$rows[ $id ] = $row;
			}
		}

		if ( ! empty( $uncached_ids ) ) {
			$list = implode( ', ', $uncached_ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id IN ( $list )" ) as $row ) {
				$rows[ (int) $row->tax_rate_id ] = $row;
				wp_cache_set( $cache_prefix . $row->tax_rate_id, $row, 'taxes' );
			}
		}

		$result = array();
		foreach ( $ids as $id ) {
			if ( isset( $rows[ $id ] ) ) {
				$result[ $id ] = $rows[ $id ];
			}
		}

		return $result;
	}
}
