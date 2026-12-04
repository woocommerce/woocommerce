<?php
/**
 * The store page a shopper found a product on, carried from the product page to the purchase event.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

/**
 * Remembers on each cart item the page key of the page its product was found on, for the cart and purchase events.
 * Nothing is kept on orders: purchase events read the cart, which checkout empties only after sending them.
 *
 * @since 0.20.0
 */
class Found_From {

	/**
	 * Event property, and the ClickHouse column it fills.
	 */
	const PROPERTY = 'found_from';

	/**
	 * Cart item key holding the page key.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	const CART_ITEM_KEY = 'wc_analytics_found_from';

	/**
	 * Cookie the tracker client writes on product pages: a list of `[product ids, product page path, found-from path]`, one per page.
	 * Only the first three fields are read, so a field can be added at the end.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	const COOKIE = 'woocommerceanalytics_found_from';

	/**
	 * Longest page key. The analytics tables cut page keys at this length, so keys match on both sides.
	 */
	private const MAX_KEY_LENGTH = 512;

	/**
	 * Profile and referral page prefixes: the segment after one is a person's name, so page keys store it as `0`.
	 */
	private const PERSON_PREFIXES = 'author|members|member|profile|profiles|user|users|ref|referral|affiliate|affiliates';

	/**
	 * A UUID, which page keys store as `0`: in a path it is usually a private link, such as a shared wishlist.
	 */
	private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

	/**
	 * Whether found-from pages are recorded. Only the ClickHouse events use them.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return Features::is_clickhouse_enabled();
	}

	/**
	 * Register the hook that records the page key on cart items.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	public static function init_cart_hooks() {
		// Before Universal::capture_add_to_cart(), which sends the stored value.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'remember' ), 5, 2 );
	}

	/**
	 * Store the page key on a newly added cart item. The first add wins: later adds and quantity changes keep it.
	 *
	 * @param string $cart_item_key Cart item key.
	 * @param int    $product_id    Product id (the parent for variations).
	 */
	public static function remember( $cart_item_key, $product_id ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! is_object( $cart ) || ! isset( $cart->cart_contents[ $cart_item_key ] ) || ! is_array( $cart->cart_contents[ $cart_item_key ] ) ) {
			return;
		}
		if ( array_key_exists( self::CART_ITEM_KEY, $cart->cart_contents[ $cart_item_key ] ) || ! self::is_enabled() || ! WC_Analytics_Tracking::can_record_events() ) {
			return;
		}

		// Written after the item exists, not through cart item data, which would give the same product a new cart line per page.
		$cart->cart_contents[ $cart_item_key ][ self::CART_ITEM_KEY ] = self::for_add_to_cart( (int) $product_id );
	}

	/**
	 * The event property for a cart item's page key, or none when found-from pages are not recorded.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return array
	 */
	public static function cart_item_props( $cart_item ) {
		return self::is_enabled() ? array( self::PROPERTY => self::from_cart_item( $cart_item ) ) : array();
	}

	/**
	 * The event property for an order line's page key, or none when found-from pages are not recorded.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed $item  Order line item.
	 * @param mixed $order The order the line belongs to.
	 * @return array
	 */
	public static function order_line_props( $item, $order ) {
		return self::is_enabled() ? array( self::PROPERTY => self::for_order_line( $item, $order ) ) : array();
	}

	/**
	 * The page key stored on a cart item, or an empty string.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return string
	 */
	public static function from_cart_item( $cart_item ) {
		return self::stored_page_key( is_array( $cart_item ) ? ( $cart_item[ self::CART_ITEM_KEY ] ?? '' ) : '' );
	}

	/**
	 * A stored value if it has the shape of a page key, or an empty string: anything could have written it.
	 * Not normalized again, since page_key() can change its own output, such as a key cut at a slash.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private static function stored_page_key( $value ) {
		if ( ! is_string( $value ) || 0 !== strpos( $value, '/' ) || mb_strlen( $value, 'UTF-8' ) > self::MAX_KEY_LENGTH ) {
			return '';
		}
		// A key cut at the length limit can end in part of a segment, such as `/123` from `/123x`.
		$whole_segments = self::MAX_KEY_LENGTH === mb_strlen( $value, 'UTF-8' ) ? (string) preg_replace( '~/[^/]*$~', '', $value ) : $value;
		// No query, fragment, email, upper-case letter, UUID, or all-digit segment or name after a profile prefix other than `0`.
		if (
			preg_match( '~[?#@A-Z]|%40|' . self::UUID . '~', $value )
			|| preg_match( '~/(?!0(?:/|$))[0-9]+(?=/|$)|/(?:' . self::PERSON_PREFIXES . ')/(?!0(?:/|$))[^/]+~', $whole_segments )
			|| self::is_account_or_order_page( $value )
		) {
			return '';
		}

		return $value;
	}

	/**
	 * The page key for an order line, from the cart item it was made from: purchase events fire before checkout empties the cart.
	 * Order lines do not keep their cart item key, so they are matched by product and variation; cart items that match but disagree give an empty string.
	 *
	 * @param mixed $item  Order line item.
	 * @param mixed $order The order the line belongs to.
	 * @return string
	 */
	private static function for_order_line( $item, $order ) {
		$cart = function_exists( 'WC' ) ? WC()->cart : null;
		if ( ! is_callable( array( $cart, 'get_cart' ) ) || ! is_callable( array( $item, 'get_product_id' ) ) || ! is_callable( array( $item, 'get_variation_id' ) ) ) {
			return '';
		}
		// Paying an existing order fires the same purchase hooks, with whatever unrelated cart the shopper has now.
		$order_hash = is_callable( array( $order, 'get_cart_hash' ) ) ? (string) $order->get_cart_hash() : '';
		if ( '' === $order_hash || ! is_callable( array( $cart, 'get_cart_hash' ) ) || $order_hash !== $cart->get_cart_hash() ) {
			return '';
		}

		$keys = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( (int) ( $cart_item['product_id'] ?? 0 ) === (int) $item->get_product_id() && (int) ( $cart_item['variation_id'] ?? 0 ) === (int) $item->get_variation_id() ) {
				$keys[] = self::from_cart_item( $cart_item );
			}
		}
		$keys = array_values( array_unique( $keys ) );

		return 1 === count( $keys ) ? $keys[0] : '';
	}

	/**
	 * The page key to credit for adding a product to the cart in this request.
	 *
	 * On the product's own page it is the page that led there, from the client's cookie, since the add
	 * request's referer is the product page itself. Anywhere else it is the page the button was pressed on.
	 *
	 * @param int $product_id Product id (the parent for variations).
	 * @return string Page key, or an empty string when unknown, off-site or not recordable.
	 */
	private static function for_add_to_cart( $product_id ) {
		// Not wp_get_raw_referer(): its `_wp_http_referer` parameter would let an off-site link pick the page credited.
		$referer    = isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? sanitize_url( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';
		$pressed_on = self::page_key( $referer );
		if ( '' === $pressed_on ) {
			return '';
		}

		$entry_from = self::cookie_entry( $product_id, $referer );
		if ( null !== $entry_from ) {
			return self::page_key( $entry_from );
		}

		$permalink = get_permalink( $product_id );
		if ( is_string( $permalink ) && self::same_page( $permalink, $referer ) ) {
			return '';
		}

		return $pressed_on;
	}

	/**
	 * Normalize a URL or path into a page key, with the same rules as the analytics tables' page key.
	 *
	 * Lower-case path without query or fragment; a trailing `/page/N/` dropped; all-digit segments become `0`;
	 * `/search/<anything>` becomes `/search`; the segment after a profile prefix (`/author/<name>`) and any UUID
	 * become `0`; trailing slashes dropped (`/` stays); cut at 512 characters.
	 *
	 * @param string $url A URL, or a path starting with `/`.
	 * @return string The page key, or an empty string for no URL, another host, or a page that may not be stored.
	 */
	private static function page_key( $url ) {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( isset( $parts['host'] ) && self::host_without_www( $parts['host'] ) !== self::host_without_www( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return '';
		}
		if ( ! isset( $parts['host'] ) && 0 !== strpos( $url, '/' ) ) {
			return '';
		}

		$path = self::ascii_lower( (string) ( $parts['path'] ?? '' ) );
		// Private pages are checked before numbers become `0` too, so an all-digit endpoint slug still matches.
		if ( false !== strpos( $path, '@' ) || false !== strpos( $path, '%40' ) || self::is_account_or_order_page( rtrim( $path, '/' ) ) ) {
			return '';
		}

		// Mirrors the analytics tables' SQL step by step; doubling the slashes lets adjacent digit segments both match.
		$path    = (string) preg_replace( '~/page/[0-9]+/?$~', '/', $path );
		$doubled = str_replace( '/', '//', $path . '/' );
		$path    = str_replace( '//', '/', (string) preg_replace( '~/[0-9]+/~', '/0/', $doubled ) );
		$path    = (string) preg_replace( '~/search/.*$~', '/search', $path );
		$path    = (string) preg_replace( '~/(' . self::PERSON_PREFIXES . ')/[^/]+~', '/$1/0', $path );
		$path    = (string) preg_replace( '~' . self::UUID . '~', '0', $path );
		$path    = rtrim( $path, '/' );
		$key     = '' === $path ? '/' : $path;
		$key     = mb_substr( $key, 0, self::MAX_KEY_LENGTH, 'UTF-8' );

		return self::is_account_or_order_page( $key ) ? '' : $key;
	}

	/**
	 * The store's order endpoint slugs, defaults included, and the paths of its My Account and Review Order pages: pages never recorded.
	 * The client gets the same rules, so these pages never sit in its cookie either.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @return array{segments: string[], prefixes: string[]}
	 */
	public static function private_pages() {
		$segments = array( 'order-received', 'order-pay', 'view-order', 'my-account' );
		foreach ( self::order_endpoint_slugs() as $slug ) {
			if ( is_string( $slug ) && '' !== $slug ) {
				$segments[] = self::ascii_lower( rawurlencode( $slug ) );
			}
		}

		$home     = self::lower_path( home_url() );
		$prefixes = array();
		foreach ( array( 'myaccount', 'review_order' ) as $page ) {
			$page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( $page ) : 0;
			$path    = $page_id > 0 ? self::lower_path( (string) get_permalink( $page_id ) ) : '';
			// Set as the home page, it would cover the whole store.
			if ( '' !== $path && $home !== $path ) {
				$prefixes[] = $path;
			}
		}

		return array(
			'segments' => array_values( array_unique( $segments ) ),
			'prefixes' => $prefixes,
		);
	}

	/**
	 * The order-received, order-pay and view-order endpoint slugs, as the store's URLs use them.
	 *
	 * @return array
	 */
	private static function order_endpoint_slugs() {
		$query = function_exists( 'WC' ) && isset( WC()->query ) ? WC()->query : null;
		// Endpoint URLs are built from these, which `woocommerce_get_query_vars` can rename.
		$vars = is_callable( array( $query, 'get_query_vars' ) ) ? $query->get_query_vars() : null;
		if ( is_array( $vars ) ) {
			return array_intersect_key( $vars, array_flip( array( 'order-received', 'order-pay', 'view-order' ) ) );
		}

		return array(
			get_option( 'woocommerce_checkout_order_received_endpoint' ),
			get_option( 'woocommerce_checkout_pay_endpoint' ),
			get_option( 'woocommerce_myaccount_view_order_endpoint' ),
		);
	}

	/**
	 * Whether a page key is under the My Account or Review Order page, or an order endpoint.
	 *
	 * @param string $key Page key.
	 * @return bool
	 */
	private static function is_account_or_order_page( $key ) {
		$private = self::private_pages();
		if ( array() !== array_intersect( explode( '/', $key ), $private['segments'] ) ) {
			return true;
		}
		foreach ( $private['prefixes'] as $prefix ) {
			if ( $key === $prefix || 0 === strpos( $key, $prefix . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The found-from path of the newest cookie entry that lists a product on the page it was added from, or null.
	 *
	 * @param int    $product_id Product id.
	 * @param string $referer    URL of the page the product was added on.
	 * @return string|null
	 */
	private static function cookie_entry( $product_id, $referer ) {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Decoded JSON; every value is checked below and only used through page_key().
		$entries = json_decode( wp_unslash( $_COOKIE[ self::COOKIE ] ), true );
		if ( ! is_array( $entries ) ) {
			return null;
		}

		// Newest last, so search from the end.
		foreach ( array_reverse( $entries ) as $entry ) {
			if ( self::is_cookie_entry( $entry ) && in_array( $product_id, $entry[0], true ) && self::same_page( $entry[1], $referer ) ) {
				return $entry[2];
			}
		}

		return null;
	}

	/**
	 * Whether a decoded cookie value has the shape the client writes.
	 *
	 * @param mixed $entry Decoded entry.
	 * @return bool
	 */
	private static function is_cookie_entry( $entry ) {
		return isset( $entry[0], $entry[1], $entry[2] ) && is_array( $entry[0] ) && is_string( $entry[1] ) && is_string( $entry[2] );
	}

	/**
	 * Whether two URLs or paths are the same page, comparing lower-cased paths: page keys fold all-digit slugs together.
	 *
	 * @param string $a URL or path.
	 * @param string $b URL or path.
	 * @return bool
	 */
	private static function same_page( $a, $b ) {
		return self::lower_path( $a ) === self::lower_path( $b );
	}

	/**
	 * A URL's path, lower-cased and without trailing slashes.
	 *
	 * @param string $url URL or path.
	 * @return string
	 */
	private static function lower_path( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return rtrim( self::ascii_lower( is_string( $path ) ? $path : '' ), '/' );
	}

	/**
	 * A host lower-cased and without a leading `www.`, as ClickHouse's domainWithoutWWW() compares them.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private static function host_without_www( $host ) {
		$host = self::ascii_lower( $host );

		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Lower-case ASCII letters only, as ClickHouse's lower() does, whatever the PHP locale.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function ascii_lower( $value ) {
		return strtr( $value, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
	}
}
