<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\StoreApi\Utilities;

/**
 * Utilities for identifying Store API routes.
 */
class RouteUtils {
	/**
	 * Checks whether a REST route path starts with the Store API namespace.
	 *
	 * Full URLs are not routes. Query strings and fragments are ignored, and paths are not decoded or normalized.
	 *
	 * @since 11.6.0
	 * @param string $route REST route, without the REST URL prefix.
	 * @return bool
	 */
	public static function is_store_api_route( string $route ): bool {
		$parts = wp_parse_url( $route );

		if ( ! is_array( $parts ) || isset( $parts['scheme'] ) || isset( $parts['host'] ) ) {
			return false;
		}

		return 0 === stripos( $parts['path'] ?? '', '/wc/store/' );
	}
}
