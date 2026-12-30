<?php
/**
 * CacheVersionTrait file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\DataStores\Orders;

use Automattic\WooCommerce\Caching\WPCacheEngine;

/**
 * Per-object cache versions for the HPOS data caches.
 *
 * A write gives each object it clears a new version. A read takes the versions before its database
 * query and, after caching the result, removes the entries whose version changed in the meantime,
 * since the data it read may already be outdated. The using class provides get_cache_group().
 *
 * @internal
 */
trait CacheVersionTrait {

	/**
	 * Get the current cache versions of a set of objects.
	 *
	 * Reads straight from the cache backend ($force = true): persistent object cache drop-ins keep a
	 * copy of each value they read for the rest of the request, which would hide a version changed by
	 * another request.
	 *
	 * @param int[] $ids The object IDs.
	 * @return array<int|string, mixed> The cache versions keyed by the object IDs, null for objects that have none.
	 */
	private function get_cache_versions( array $ids ): array {
		if ( empty( $ids ) ) {
			return array();
		}

		$cache_group = $this->get_cache_group();
		$prefix      = WPCacheEngine::get_cache_prefix( $cache_group );
		$keys        = array();
		foreach ( $ids as $id ) {
			$keys[ $id ] = $prefix . $this->get_cache_version_key( $id );
		}

		$versions = wp_cache_get_multiple( array_values( $keys ), $cache_group, true );
		$result   = array();
		foreach ( $keys as $id => $key ) {
			$result[ $id ] = isset( $versions[ $key ] ) && false !== $versions[ $key ] ? $versions[ $key ] : null;
		}

		return $result;
	}

	/**
	 * Give a set of objects a new cache version.
	 *
	 * A version only has to outlive the reads running when it changes, so it expires after an hour
	 * rather than staying in the cache for good. If the cache evicts a new version before an
	 * overlapping read that saw no earlier version checks it again, that read keeps its entry, as it
	 * did before versions existed.
	 *
	 * @param int[] $ids The object IDs.
	 * @return void
	 */
	private function bump_cache_versions( array $ids ): void {
		if ( empty( $ids ) ) {
			return;
		}

		$versions = array();
		foreach ( $ids as $id ) {
			$versions[ $this->get_cache_version_key( $id ) ] = wp_generate_uuid4();
		}

		wc_get_container()->get( WPCacheEngine::class )->cache_objects( $versions, HOUR_IN_SECONDS, $this->get_cache_group() );
	}

	/**
	 * Remove the cached entries of objects whose version changed since the given versions were read.
	 *
	 * @param int[] $ids            The IDs of the entries just cached.
	 * @param array $cache_versions Cache versions read before the database query, keyed by the object IDs.
	 * @return void
	 */
	private function remove_entries_with_changed_versions( array $ids, array $cache_versions ): void {
		$cache_engine = wc_get_container()->get( WPCacheEngine::class );
		$cache_group  = $this->get_cache_group();

		foreach ( $this->get_cache_versions( $ids ) as $id => $version ) {
			if ( ( $cache_versions[ $id ] ?? null ) !== $version ) {
				$cache_engine->delete_cached_object( (string) $id, $cache_group );
			}
		}
	}

	/**
	 * Get the cache key that holds the cache version of an object.
	 *
	 * @param int|string $id The object ID.
	 * @return string The cache key, without the group prefix.
	 */
	private function get_cache_version_key( $id ): string {
		return 'version_' . $id;
	}
}
