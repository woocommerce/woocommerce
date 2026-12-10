<?php
/**
 * The store page a shopper found a product on, carried from the add to the cart to the purchase event.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

/**
 * Remembers on each cart item the name of the page its product was found on, for the cart and purchase events.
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
	 * Cart item key holding the page name.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	const CART_ITEM_KEY = 'wc_analytics_found_from';

	/**
	 * Cookie the tracker client writes with the recent pages: `<URL hash>~<page name>~<name of the page before>`, joined by `|`.
	 * Same as `RECENT_PAGES_COOKIE` in src/client/page-name.ts.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	const RECENT_PAGES_COOKIE = 'woocommerceanalytics_pages';

	/**
	 * Whether found-from pages are recorded. Only the ClickHouse events use them.
	 *
	 * @return bool
	 */
	private static function is_enabled() {
		return Features::is_clickhouse_enabled();
	}

	/**
	 * Register the hook that records the page name on cart items.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 */
	public static function init_cart_hooks() {
		// Classic carts and the Store API both apply it to new cart items only, after the item key is set and before
		// `woocommerce_add_to_cart`, where Universal::capture_add_to_cart() sends the stored value. An item already in
		// the cart keeps what it has, so adds and purchases always agree.
		add_filter( 'woocommerce_add_cart_item', array( __CLASS__, 'remember' ), 10, 1 );
	}

	/**
	 * Store the page name on a new cart item.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return mixed The cart item.
	 */
	public static function remember( $cart_item ) {
		if ( ! is_array( $cart_item ) || array_key_exists( self::CART_ITEM_KEY, $cart_item ) || ! self::is_enabled() || ! WC_Analytics_Tracking::can_record_events() ) {
			return $cart_item;
		}

		// An unknown page stores nothing, so the cart hash stays as it was before this package stored pages.
		$name = self::for_add_to_cart( (int) ( $cart_item['product_id'] ?? 0 ) );
		if ( '' !== $name ) {
			$cart_item[ self::CART_ITEM_KEY ] = $name;
		}

		return $cart_item;
	}

	/**
	 * The event property for a cart item's page name, or none when found-from pages are not recorded.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed  $cart          The cart, such as `WC()->cart`.
	 * @param string $cart_item_key Key of the item in the cart.
	 * @return array
	 */
	public static function cart_item_props( $cart, $cart_item_key ) {
		if ( ! self::is_enabled() ) {
			return array();
		}
		$cart_item = is_object( $cart ) ? ( $cart->cart_contents[ $cart_item_key ] ?? null ) : null;

		return array( self::PROPERTY => self::from_cart_item( $cart_item ) );
	}

	/**
	 * The shopper's cart when the order was made from it, for order_line_props(); null otherwise, or when found-from pages are not recorded.
	 * Paying an existing order fires the same purchase hooks, with whatever unrelated cart the shopper has now.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Cart|null
	 */
	public static function cart_for_order( $order ) {
		$cart = self::is_enabled() ? WC()->cart : null;
		// WC_Cart::get_cart_hash() is new in WooCommerce 3.6.
		if ( ! is_callable( array( $cart, 'get_cart_hash' ) ) ) {
			return null;
		}
		$order_hash = (string) $order->get_cart_hash();

		return '' !== $order_hash && $order_hash === $cart->get_cart_hash() ? $cart : null;
	}

	/**
	 * The event property for an order line's page name, or none when found-from pages are not recorded.
	 *
	 * @internal Not for use outside this package; the contract may change.
	 *
	 * @param mixed         $item Order line item.
	 * @param \WC_Cart|null $cart The cart the order was made from, from cart_for_order().
	 * @return array
	 */
	public static function order_line_props( $item, $cart ) {
		return self::is_enabled() ? array( self::PROPERTY => self::for_order_line( $item, $cart ) ) : array();
	}

	/**
	 * The page name stored on a cart item, or an empty string: anything could have written that key.
	 *
	 * @param mixed $cart_item Cart item.
	 * @return string
	 */
	private static function from_cart_item( $cart_item ) {
		$value = is_array( $cart_item ) ? ( $cart_item[ self::CART_ITEM_KEY ] ?? '' ) : '';

		return Page_Name::is_valid( $value ) ? $value : '';
	}

	/**
	 * The page name for an order line, from the cart item it was made from: purchase events fire before checkout empties the cart.
	 * Order lines do not keep their cart item key, so they are matched by product and variation; cart items that match but disagree give an empty string.
	 *
	 * @param mixed         $item Order line item.
	 * @param \WC_Cart|null $cart The cart the order was made from.
	 * @return string
	 */
	private static function for_order_line( $item, $cart ) {
		if ( null === $cart || ! is_callable( array( $item, 'get_product_id' ) ) || ! is_callable( array( $item, 'get_variation_id' ) ) ) {
			return '';
		}

		$names = array();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( (int) ( $cart_item['product_id'] ?? 0 ) === (int) $item->get_product_id() && (int) ( $cart_item['variation_id'] ?? 0 ) === (int) $item->get_variation_id() ) {
				$names[] = self::from_cart_item( $cart_item );
			}
		}
		$names = array_values( array_unique( $names ) );

		return 1 === count( $names ) ? $names[0] : '';
	}

	/**
	 * The page name to credit for adding a product to the cart in this request.
	 *
	 * On the product's own page, or a published grouped product page listing it, it is the page that led there.
	 * Anywhere else, such as a grid or another product's related products, it is the page the button was pressed on.
	 *
	 * @param int $product_id Product id (the parent for variations).
	 * @return string Page name, or an empty string when unknown.
	 */
	private static function for_add_to_cart( $product_id ) {
		$page = self::recent_page( self::referer() );
		if ( null === $page ) {
			return '';
		}

		list( $name, $from ) = $page;

		return self::is_product_page_of( $name, $product_id ) ? $from : $name;
	}

	/**
	 * The page this request was sent from, exactly as the browser sent it: it is only hashed, never stored or output.
	 *
	 * @return string
	 */
	private static function referer() {
		// Not wp_get_raw_referer(): its `_wp_http_referer` parameter would let an off-site link pick the page credited.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only hashed and compared.
		return isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
	}

	/**
	 * The `[page name, name of the page before]` the client stored for a URL, or null when it stored none.
	 *
	 * @param string $url URL of a page on this store.
	 * @return array|null
	 */
	private static function recent_page( $url ) {
		if ( '' === $url || ! isset( $_COOKIE[ self::RECENT_PAGES_COOKIE ] ) || ! is_string( $_COOKIE[ self::RECENT_PAGES_COOKIE ] ) ) {
			return null;
		}

		// The client hashes with the same home URL, so a store sharing the domain never matches another's pages.
		$url_hash = self::hash( Page_Name::site() . ' ' . $url );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every field is checked below.
		$entries = explode( '|', wp_unslash( $_COOKIE[ self::RECENT_PAGES_COOKIE ] ) );
		foreach ( array_reverse( $entries ) as $entry ) {
			$fields = explode( '~', $entry );
			if ( 3 === count( $fields ) && $url_hash === $fields[0] && Page_Name::is_valid( $fields[1] ) ) {
				return array( $fields[1], Page_Name::is_valid( $fields[2] ) ? $fields[2] : '' );
			}
		}

		return null;
	}

	/**
	 * Whether a page is the product's own page, or a published grouped product page that lists it.
	 *
	 * @param string $name       Page name.
	 * @param int    $product_id Product id.
	 * @return bool
	 */
	private static function is_product_page_of( $name, $product_id ) {
		if ( 'product:' . $product_id === $name ) {
			return true;
		}
		if ( 0 !== strpos( $name, 'product:' ) || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$page_product = wc_get_product( (int) substr( $name, strlen( 'product:' ) ) );
		if ( ! is_callable( array( $page_product, 'is_type' ) ) || ! is_callable( array( $page_product, 'get_children' ) ) || ! $page_product->is_type( 'grouped' ) ) {
			return false;
		}
		// A page the shopper cannot read is treated like a missing one, so the cart hash does not reveal its children.
		if ( 'publish' !== $page_product->get_status() || post_password_required( $page_product->get_id() ) ) {
			return false;
		}

		return in_array( $product_id, array_map( 'intval', (array) $page_product->get_children() ), true );
	}

	/**
	 * 32-bit FNV-1a hash in base 36, as the client computes it over the same UTF-8 bytes.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function hash( $value ) {
		return base_convert( hash( 'fnv1a32', $value ), 16, 36 );
	}
}
