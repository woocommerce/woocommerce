<?php
/**
 * The name WooCommerce Analytics events give the page they come from.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WP_Term;

/**
 * Names a store page by what it shows rather than by its URL, so its numbers survive a slug or
 * permalink change and the name never carries personal data: `front`, `shop`, `search`,
 * `product:<id>`, `post:<id>`, `term:<term_id>` or `other`.
 *
 * @since 0.20.0
 */
class Page_Name {

	/**
	 * The store's home URL that recent page hashes include, from the option: a language plugin's directory changes
	 * home_url() per request, so the page that writes a hash and the request that reads it could disagree.
	 *
	 * @return string The URL with a trailing slash.
	 */
	public static function site() {
		return trailingslashit( (string) get_option( 'home' ) );
	}

	/**
	 * Whether a value is a name `current()` gives, so a stored value can't carry anything else.
	 *
	 * @param mixed $value Value to check.
	 * @return bool
	 */
	public static function is_page_name( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^(?:front|shop|search|other|(?:product|post|term):[1-9][0-9]*)$/D', $value );
	}

	/**
	 * The name of the page the main query is showing.
	 *
	 * @return string
	 */
	public static function current() {
		// Before the shop: WooCommerce shows product search results on the shop archive.
		if ( is_search() ) {
			return 'search';
		}

		if ( is_front_page() ) {
			return 'front';
		}

		if ( is_home() ) {
			// Only the posts page itself has a queried object: the latest posts at the root are the front page,
			// even when a posts page is set but no front page is.
			$posts_page = (int) get_queried_object_id();
			return $posts_page > 0 ? 'post:' . $posts_page : 'front';
		}

		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return 'shop';
		}

		if ( is_singular() ) {
			$id = (int) get_queried_object_id();
			if ( $id > 0 ) {
				return ( is_singular( 'product' ) ? 'product:' : 'post:' ) . $id;
			}
		}

		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			if ( $term instanceof WP_Term ) {
				return 'term:' . $term->term_id;
			}
		}

		// Author archives too, so a user ID never becomes a page name.
		return 'other';
	}

	/**
	 * Whether a value is a page name current() gives, so a stored or client-written value can't carry anything else.
	 * Same as `PAGE_NAME` in src/client/page-name.ts.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_valid( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^(?:front|shop|search|other|(?:product|post|term):[1-9][0-9]{0,18})$/D', $value );
	}
}
