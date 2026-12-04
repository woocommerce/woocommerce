<?php
/**
 * The store page a shopper found a product on, carried from the cart to the order.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WC_Order;

/**
 * Remembers on each cart item the page key of the page its product was found on, copies it to the
 * order line, and removes it when the shopper's personal data is erased.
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
	 * Order line item meta key holding the page key. Hidden from admin and emails by its underscore.
	 */
	const META_KEY = '_wc_analytics_found_from';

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
	 * Register the hooks that remove the page key when a shopper's personal data is erased.
	 */
	public static function init_privacy_hooks() {
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'forget' ) );
	}

	/**
	 * Register the hooks that record the page key on cart items and order lines.
	 *
	 * Classic checkout copies it from the order: since WooCommerce 11.4, any per-line callback makes
	 * `WC_Checkout::has_order_item_callbacks()` rebuild a resumed order's items. Other checkouts use the per-line hook.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	public static function init_cart_hooks() {
		// Before Universal::capture_add_to_cart(), which sends the stored value.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'remember' ), 5, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'copy_to_order_line' ), 10, 4 );
		add_action( 'woocommerce_before_checkout_process', array( __CLASS__, 'use_order_hook_for_classic_checkout' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'copy_to_new_order_lines' ) );
	}

	/**
	 * Drop the per-line hook for the rest of a classic checkout request, before WooCommerce checks whether it can keep a resumed order's items.
	 */
	public static function use_order_hook_for_classic_checkout() {
		remove_action( 'woocommerce_checkout_create_order_line_item', array( __CLASS__, 'copy_to_order_line' ), 10 );
	}

	/**
	 * Copy the page key to the lines classic checkout just created from the cart; kept lines already have theirs.
	 *
	 * @param WC_Order $order The order being created.
	 */
	public static function copy_to_new_order_lines( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		foreach ( $order->get_items() as $item ) {
			if ( is_object( $item ) ) {
				self::copy_to_order_line( $item, $item->legacy_cart_item_key ?? '', $item->legacy_values ?? null, $order );
			}
		}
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
		if ( array_key_exists( self::CART_ITEM_KEY, $cart->cart_contents[ $cart_item_key ] ) || ! WC_Analytics_Tracking::can_record_events() ) {
			return;
		}

		// Written after the item exists, not through cart item data, which would give the same product a new cart line per page.
		$cart->cart_contents[ $cart_item_key ][ self::CART_ITEM_KEY ] = self::for_add_to_cart( (int) $product_id );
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
		// No query, fragment, email, upper-case letter, or all-digit segment other than `0`.
		if ( preg_match( '~[?#@A-Z]|%40|/(?!0(?:/|$))[0-9]+(?=/|$)~', $value ) || self::is_account_or_order_page( $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Copy the cart item's page key to the order line, while the shopper still consents.
	 *
	 * Only on orders: WooCommerce Subscriptions builds subscriptions through the same hook and copies their lines to every renewal.
	 *
	 * @param \WC_Order_Item_Product $item          Order line item.
	 * @param string                 $cart_item_key Cart item key.
	 * @param array                  $values        Cart item.
	 * @param WC_Order|null          $order         Order or subscription the line belongs to.
	 */
	public static function copy_to_order_line( $item, $cart_item_key, $values, $order = null ) {
		$value = self::from_cart_item( $values );
		if ( '' === $value || ! is_object( $item ) || ! is_callable( array( $item, 'update_meta_data' ) ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! WC_Analytics_Tracking::can_record_events() ) {
			return;
		}

		$item->update_meta_data( self::META_KEY, $value );
	}

	/**
	 * The page key stored on an order line, or an empty string.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed $item Order line item.
	 * @return string
	 */
	public static function from_order_line( $item ) {
		if ( ! is_object( $item ) || ! is_callable( array( $item, 'get_meta' ) ) ) {
			return '';
		}
		return self::stored_page_key( $item->get_meta( self::META_KEY, true, 'edit' ) );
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
		$referer    = (string) wp_get_raw_referer();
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
	 * `/search/<anything>` becomes `/search`; trailing slashes dropped (`/` stays); cut at 512 characters.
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
		if ( false !== strpos( $path, '@' ) || false !== strpos( $path, '%40' ) ) {
			return '';
		}

		// Mirrors the analytics tables' SQL step by step; doubling the slashes lets adjacent digit segments both match.
		$path    = (string) preg_replace( '~/page/[0-9]+/?$~', '/', $path );
		$doubled = str_replace( '/', '//', $path . '/' );
		$path    = str_replace( '//', '/', (string) preg_replace( '~/[0-9]+/~', '/0/', $doubled ) );
		$path    = (string) preg_replace( '~/search/.*$~', '/search', $path );
		$path    = rtrim( $path, '/' );
		$key     = '' === $path ? '/' : $path;
		$key     = mb_substr( $key, 0, self::MAX_KEY_LENGTH, 'UTF-8' );

		return self::is_account_or_order_page( $key ) ? '' : $key;
	}

	/**
	 * The store's account and order endpoint slugs, defaults included, and its My Account path: pages never recorded.
	 * The client gets the same rules, so these pages never sit in its cookie either.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @return array{segments: string[], account: string}
	 */
	public static function private_pages() {
		$segments = array( 'order-received', 'order-pay', 'view-order', 'my-account' );
		foreach ( array( 'woocommerce_checkout_order_received_endpoint', 'woocommerce_checkout_pay_endpoint', 'woocommerce_myaccount_view_order_endpoint' ) as $option ) {
			$slug = get_option( $option );
			if ( is_string( $slug ) && '' !== $slug ) {
				$segments[] = self::ascii_lower( rawurlencode( $slug ) );
			}
		}
		$account_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'myaccount' ) : 0;

		return array(
			'segments' => array_values( array_unique( $segments ) ),
			'account'  => $account_id > 0 ? self::lower_path( (string) get_permalink( $account_id ) ) : '',
		);
	}

	/**
	 * Whether a page key is under the My Account page or an order endpoint.
	 *
	 * @param string $key Page key.
	 * @return bool
	 */
	private static function is_account_or_order_page( $key ) {
		$private = self::private_pages();
		if ( array() !== array_intersect( explode( '/', $key ), $private['segments'] ) ) {
			return true;
		}
		$account = $private['account'];

		return '' !== $account && ( $key === $account || 0 === strpos( $key, $account . '/' ) );
	}

	/**
	 * Drop the page key from every line of the order and of its refunds. Changed refunds are saved here; the caller saves the order.
	 *
	 * @param WC_Order $order The order.
	 * @return bool Whether any line had one.
	 */
	public static function forget( $order ) {
		$changed = self::forget_unsaved( $order );
		foreach ( $changed as $object ) {
			if ( $object !== $order ) {
				$object->save();
			}
		}

		return array() !== $changed;
	}

	/**
	 * Drop the page key from the lines of the order and of its refunds, which copy their lines' meta, without saving.
	 *
	 * @param WC_Order $order The order.
	 * @return array The order and refunds that had one.
	 */
	private static function forget_unsaved( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return array();
		}

		$changed = self::forget_on_lines( $order ) ? array( $order ) : array();
		foreach ( $order->get_refunds() as $refund ) {
			if ( self::forget_on_lines( $refund ) ) {
				$changed[] = $refund;
			}
		}

		return $changed;
	}

	/**
	 * Drop the page key from the lines of an order or refund.
	 *
	 * @param object $order Order or refund.
	 * @return bool Whether any line had one.
	 */
	private static function forget_on_lines( $order ) {
		$removed = false;
		foreach ( $order->get_items() as $item ) {
			if ( is_object( $item ) && is_callable( array( $item, 'meta_exists' ) ) && $item->meta_exists( self::META_KEY ) ) {
				$item->delete_meta_data( self::META_KEY );
				$removed = true;
			}
		}

		return $removed;
	}

	/**
	 * Add the eraser that removes page keys from a shopper's orders.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		if ( ! is_array( $erasers ) || ! function_exists( 'wc_get_orders' ) ) {
			return $erasers;
		}
		$erasers['woocommerce-analytics-found-from'] = array(
			'eraser_friendly_name' => __( 'WooCommerce Analytics pages products were found on', 'woocommerce-analytics' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Remove the page keys from one page of a shopper's orders, whether or not the store removes personal data from orders.
	 *
	 * @param string $email_address The shopper's email address.
	 * @param int    $page          Page, from 1.
	 * @return array Eraser response.
	 */
	public static function erase( $email_address, $page = 1 ) {
		return Order_Reference::erase_from_orders(
			$email_address,
			$page,
			static function ( $order ) {
				return self::forget_unsaved( $order );
			},
			__( 'Removed the pages WooCommerce Analytics recorded products were found on.', 'woocommerce-analytics' )
		);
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
