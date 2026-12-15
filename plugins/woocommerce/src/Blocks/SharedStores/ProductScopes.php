<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\SharedStores;

use Automattic\WooCommerce\Internal\ProductFilters\Params;

/**
 * Names the product scopes of the `woocommerce` Interactivity API store, so a
 * scope gets the same `scopeName` on every render of its page and finds its
 * state again after a client-side navigation.
 *
 * Experimental: not for extensions to rely on. It may change without notice.
 *
 * @internal
 * @since 11.5.0
 */
final class ProductScopes {

	/**
	 * The prefix of every scope name, shared with the name of a scope that declares none.
	 */
	private const PREFIX = 'wc:';

	/**
	 * Separates the form name from the page in a name for one page. The encoded form name never contains it.
	 */
	private const PAGE_SEPARATOR = '@';

	/**
	 * Query variables that change how a page is shown, not which page it is: pagination and sorting.
	 */
	private const VIEW_QUERY_VARS = array( 'paged', 'page', 'cpage', 'orderby', 'order' );

	/**
	 * Get the scope name for a form name.
	 *
	 * Calls with the same form name and the same choice get the same name, wherever
	 * they are made. A name for one page stays the same when WooCommerce's client-side
	 * navigations page, sort or filter it, and differs on another page.
	 *
	 * @since 11.5.0
	 *
	 * @param string $form_name The form name, used exactly as given. Scopes that should share their state share it.
	 * @param bool   $per_page  True for a name for the current page only, false for a name for every page.
	 * @return string The scope name, starting with `wc:`, to declare as `scopeName` in the `woocommerce` context.
	 */
	public static function get_scope_name( string $form_name, bool $per_page = true ): string {
		$name = self::PREFIX . ( '' === $form_name ? '!' : rawurlencode( $form_name ) );

		if ( ! $per_page ) {
			return $name;
		}

		return $name . self::PAGE_SEPARATOR . wp_unique_id_from_values( array( 'page' => self::get_page() ) );
	}

	/**
	 * Get the page of the current request: its public query variables without pagination,
	 * sorting and product-filter parameters.
	 *
	 * @return array Query variables by name, sorted by name at every level. Empty when WordPress hasn't parsed a request.
	 */
	private static function get_page(): array {
		global $wp;

		if ( ! $wp instanceof \WP || ! is_array( $wp->query_vars ) || ! is_array( $wp->public_query_vars ) ) {
			return array();
		}

		$page = array_intersect_key( $wp->query_vars, array_flip( $wp->public_query_vars ) );
		$page = array_diff_key( $page, array_flip( self::VIEW_QUERY_VARS ) );

		if ( empty( $page ) ) {
			return array();
		}

		$page = array_diff_key( $page, array_flip( wc_get_container()->get( Params::class )->get_param_keys() ) );

		return self::sort_by_key( $page );
	}

	/**
	 * Sort an array by key at every level, so the same variables give the same page in any order.
	 *
	 * @param array $values The array to sort.
	 * @return array The sorted array.
	 */
	private static function sort_by_key( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) ) {
				$values[ $key ] = self::sort_by_key( $value );
			}
		}

		ksort( $values );

		return $values;
	}
}
