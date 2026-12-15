<?php
declare(strict_types=1);

namespace Automattic\WooCommerce\Blocks\SharedStores;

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
	 * How many times each place has been named in this request, by its name without a count.
	 *
	 * @var array<string, int>
	 */
	private static array $counts = array();

	/**
	 * Get the name of a product scope from the place it renders in.
	 *
	 * Call it once for each place, when the place renders, and pass the name of
	 * the place it renders in as `$parent`. Identify the place by data that is
	 * the same on every render of the page, such as attributes and product IDs.
	 *
	 * The n-th call for a given parent, kind and values returns the same name in
	 * every request, whatever is named before it. Two calls never return the same
	 * name. An integer and its decimal string are the same value.
	 *
	 * @since 11.5.0
	 *
	 * @param string      $kind   The kind of place, such as a Single Product block or a collection tile.
	 * @param array       $values The integers and strings that identify the place within its parent, in order.
	 * @param string|null $parent The name of the place it renders in, or null at the top level.
	 * @return string The scope name, starting with `wc:`, to declare as `scopeName` in the `woocommerce` context.
	 */
	public static function get_scope_name( string $kind, array $values = array(), ?string $parent = null ): string { // phpcs:ignore Universal.NamingConventions.NoReservedKeywordParameterNames.parentFound -- It names the parent place, and callers can pass it by name.
		$encoded_values = array_map(
			static fn( $value ): string => self::encode( is_int( $value ) || is_string( $value ) ? (string) $value : (string) wp_json_encode( $value ) ),
			$values
		);
		$segment        = self::encode( $kind ) . '(' . implode( ',', $encoded_values ) . ')';

		if ( null === $parent ) {
			$name = self::PREFIX . $segment;
		} else {
			// A name that is not the helper's is encoded, so it contains no `(` and can't match one that is.
			$is_scope_name = str_starts_with( $parent, self::PREFIX ) && str_contains( $parent, '(' );
			$name          = ( $is_scope_name ? $parent : self::PREFIX . rawurlencode( $parent ) ) . '/' . $segment;
		}

		$count                 = ( self::$counts[ $name ] ?? 0 ) + 1;
		self::$counts[ $name ] = $count;

		return 1 === $count ? $name : $name . '#' . $count;
	}

	/**
	 * Encode a kind or a value so it contains none of the characters that separate the parts of a name.
	 *
	 * @param string $text The kind or the value.
	 * @return string The encoded text. An empty value is `!`, so `( '' )` differs from `()`.
	 */
	private static function encode( string $text ): string {
		return '' === $text ? '!' : rawurlencode( $text );
	}
}
