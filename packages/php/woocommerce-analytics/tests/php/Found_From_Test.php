<?php
/**
 * Tests for Found_From.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WorDBless\BaseTestCase;

/**
 * Tests for Found_From.
 */
class Found_From_Test extends BaseTestCase {

	/**
	 * Start each test with ClickHouse on, and no referer, cookies, cart, products or cached visitor.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_state();
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
	}

	/**
	 * Leave no state behind.
	 */
	public function tear_down(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		$this->reset_state();
		parent::tear_down();
	}

	/**
	 * Clear request, cart, product and visitor state.
	 */
	private function reset_state(): void {
		global $wc_cart_mock, $wc_products_mock;
		unset( $_SERVER['HTTP_REFERER'], $_REQUEST['_wp_http_referer'], $_COOKIE[ Found_From::RECENT_PAGES_COOKIE ], $_COOKIE['tk_ai'] );
		$wc_cart_mock     = null;
		$wc_products_mock = array();

		$visitor = ( new \ReflectionClass( WC_Analytics_Tracking::class ) )->getProperty( 'cached_visitor_id' );
		$visitor->setAccessible( true );
		$visitor->setValue( null, null );
	}

	/**
	 * A recent pages cookie entry for a page on this store, as the client writes it.
	 *
	 * @param string $path      Path of the page.
	 * @param string $page      Its page name.
	 * @param string $from_page Name of the page before it.
	 * @param string $site      Home URL the client hashes with.
	 * @return string
	 */
	private function entry( string $path, string $page, string $from_page = '', string $site = '' ): string {
		$hash = ( new \ReflectionClass( Found_From::class ) )->getMethod( 'hash' );
		$hash->setAccessible( true );

		return $hash->invoke( null, ( '' === $site ? Page_Name::site() : $site ) . ' ' . home_url( $path ) ) . '~' . $page . '~' . $from_page;
	}

	/**
	 * Set the recent pages cookie as PHP receives it.
	 *
	 * @param string[] $entries Entries, oldest first.
	 */
	private function set_cookie( array $entries ): void {
		$_COOKIE[ Found_From::RECENT_PAGES_COOKIE ] = wp_slash( implode( '|', $entries ) );
	}

	/**
	 * The page name remember() stores when a recorded shopper adds the product on the given page.
	 *
	 * @param int    $product_id Product id.
	 * @param string $path       Path of the page the button was pressed on, or empty for no referer.
	 * @return string|null
	 */
	private function found_from_for_add( int $product_id, string $path = '' ) {
		if ( '' !== $path ) {
			$_SERVER['HTTP_REFERER'] = home_url( $path );
		}
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';

		return Found_From::remember( array( 'product_id' => $product_id ) )[ Found_From::CART_ITEM_KEY ] ?? null;
	}

	/**
	 * Make wc_get_product() return a grouped product with the given children.
	 *
	 * @param int    $id       Product id.
	 * @param int[]  $children Child product ids.
	 * @param string $status   Post status.
	 */
	private function grouped_product( int $id, array $children, string $status = 'publish' ): void {
		global $wc_products_mock;
		$wc_products_mock[ $id ] = new class( $id, $children, $status ) {
			/**
			 * Product id.
			 *
			 * @var int
			 */
			private $id;

			/**
			 * Child product ids.
			 *
			 * @var int[]
			 */
			private $children;

			/**
			 * Post status.
			 *
			 * @var string
			 */
			private $status;

			/**
			 * Constructor.
			 *
			 * @param int    $id       Product id.
			 * @param int[]  $children Child product ids.
			 * @param string $status   Post status.
			 */
			public function __construct( int $id, array $children, string $status ) {
				$this->id       = $id;
				$this->children = $children;
				$this->status   = $status;
			}

			/**
			 * Product id.
			 *
			 * @return int
			 */
			public function get_id() {
				return $this->id;
			}

			/**
			 * Post status.
			 *
			 * @return string
			 */
			public function get_status() {
				return $this->status;
			}

			/**
			 * Whether the product is of a type.
			 *
			 * @param string $type Product type.
			 * @return bool
			 */
			public function is_type( $type ) {
				return 'grouped' === $type;
			}

			/**
			 * Child product ids.
			 *
			 * @return int[]
			 */
			public function get_children() {
				return $this->children;
			}
		};
	}

	/**
	 * A cart holding the given items, keyed `key1`, `key2`, ...
	 *
	 * @param array[] $items Cart items.
	 * @return object
	 */
	private function cart_of( array $items ): object {
		global $wc_cart_mock;
		$wc_cart_mock = new class() {
			/**
			 * Cart items, by key.
			 *
			 * @var array
			 */
			public $cart_contents = array();

			/**
			 * Cart items.
			 *
			 * @return array
			 */
			public function get_cart() {
				return $this->cart_contents;
			}

			/**
			 * Cart hash.
			 *
			 * @var string
			 */
			public $cart_hash = 'cart-hash';

			/**
			 * Cart hash.
			 *
			 * @return string
			 */
			public function get_cart_hash() {
				return $this->cart_hash;
			}
		};
		foreach ( array_values( $items ) as $i => $item ) {
			$wc_cart_mock->cart_contents[ 'key' . ( $i + 1 ) ] = $item;
		}
		return $wc_cart_mock;
	}

	/**
	 * An order made from the cart with the given hash; cart_of() carts hash to `cart-hash`.
	 *
	 * @param string $cart_hash Cart hash.
	 * @return \WC_Order
	 */
	private function order_from_cart( string $cart_hash = 'cart-hash' ): \WC_Order {
		$order = new \WC_Order();
		$order->set_cart_hash( $cart_hash );
		return $order;
	}

	/**
	 * An order line for a product, and a variation when given.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id, or 0.
	 * @return object
	 */
	private function order_line( int $product_id, int $variation_id = 0 ): object {
		return new class( $product_id, $variation_id ) {
			/**
			 * Product id.
			 *
			 * @var int
			 */
			private $product_id;

			/**
			 * Variation id.
			 *
			 * @var int
			 */
			private $variation_id;

			/**
			 * Constructor.
			 *
			 * @param int $product_id   Product id.
			 * @param int $variation_id Variation id.
			 */
			public function __construct( int $product_id, int $variation_id ) {
				$this->product_id   = $product_id;
				$this->variation_id = $variation_id;
			}

			/**
			 * Product id.
			 *
			 * @return int
			 */
			public function get_product_id() {
				return $this->product_id;
			}

			/**
			 * Variation id.
			 *
			 * @return int
			 */
			public function get_variation_id() {
				return $this->variation_id;
			}
		};
	}

	/**
	 * A quick add on a grid is credited to the grid page.
	 */
	public function test_quick_add_credits_the_page_the_button_was_pressed_on(): void {
		$this->set_cookie( array( $this->entry( '/shop/?orderby=price', 'shop', 'front' ) ) );

		$this->assertSame( 'shop', $this->found_from_for_add( 12, '/shop/?orderby=price' ) );
	}

	/**
	 * An add on the product's own page is credited to the page that led there.
	 */
	public function test_add_on_the_product_page_credits_the_page_that_led_there(): void {
		$this->set_cookie( array( $this->entry( '/product/boot/', 'product:12', 'term:45' ) ) );

		$this->assertSame( 'term:45', $this->found_from_for_add( 12, '/product/boot/' ) );
	}

	/**
	 * A product page reached from off the store, or by its URL, stays unknown, never the product page itself.
	 */
	public function test_add_on_a_product_page_reached_from_off_site_is_unknown(): void {
		$this->set_cookie( array( $this->entry( '/product/boot/', 'product:12' ) ) );

		$this->assertNull( $this->found_from_for_add( 12, '/product/boot/' ) );
	}

	/**
	 * A quick add from Related products on another product's page credits that page.
	 */
	public function test_related_products_quick_add_credits_the_page_it_was_pressed_on(): void {
		$this->set_cookie( array( $this->entry( '/product/boot/', 'product:12', 'term:45' ) ) );

		$this->assertSame( 'product:12', $this->found_from_for_add( 30, '/product/boot/' ) );
	}

	/**
	 * Children added on a grouped product page are credited to the page that led there; other products are not.
	 */
	public function test_children_added_on_a_grouped_product_page_credit_the_page_that_led_there(): void {
		$this->grouped_product( 20, array( 21, 22 ) );
		$this->set_cookie( array( $this->entry( '/product/gift-set/', 'product:20', 'term:45' ) ) );

		$this->assertSame( 'term:45', $this->found_from_for_add( 21, '/product/gift-set/' ) );
		$this->assertSame( 'term:45', $this->found_from_for_add( 22, '/product/gift-set/' ) );
		$this->assertSame( 'product:20', $this->found_from_for_add( 30, '/product/gift-set/' ) );
	}

	/**
	 * A grouped product page the shopper cannot read credits that page for every product, like a missing one.
	 */
	public function test_an_unreadable_grouped_product_page_does_not_reveal_its_children(): void {
		$this->grouped_product( 20, array( 21 ), 'private' );
		$protected_id = wp_insert_post(
			array(
				'post_type'     => 'product',
				'post_status'   => 'publish',
				'post_title'    => 'Gift set',
				'post_password' => 'secret',
			)
		);
		$this->grouped_product( $protected_id, array( 21 ) );
		$this->set_cookie(
			array(
				$this->entry( '/product/private-set/', 'product:20', 'term:45' ),
				$this->entry( '/product/gift-set/', 'product:' . $protected_id, 'term:45' ),
			)
		);

		$this->assertSame( 'product:20', $this->found_from_for_add( 21, '/product/private-set/' ) );
		$this->assertSame( 'product:' . $protected_id, $this->found_from_for_add( 21, '/product/gift-set/' ) );
	}

	/**
	 * Each tab's page has its own entry, so the add is credited by the page it was made on, not the newest page.
	 */
	public function test_the_entry_for_the_page_added_on_wins_over_newer_pages(): void {
		$this->set_cookie(
			array(
				$this->entry( '/product/boot/', 'product:12', 'term:45' ),
				$this->entry( '/product/hat/', 'product:13', 'shop' ),
			)
		);

		$this->assertSame( 'term:45', $this->found_from_for_add( 12, '/product/boot/' ) );
	}

	/**
	 * Adds with no referer, from a page with no entry, or from another site (an emailed `?add-to-cart=` link) are unknown.
	 */
	public function test_add_from_a_page_without_an_entry_is_unknown(): void {
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );

		$this->assertNull( $this->found_from_for_add( 12 ) );
		$this->assertNull( $this->found_from_for_add( 12, '/sale/' ) );

		$_SERVER['HTTP_REFERER'] = 'https://mail.example/inbox';
		$this->assertNull( $this->found_from_for_add( 12 ) );

		unset( $_SERVER['HTTP_REFERER'] );
		$_REQUEST['_wp_http_referer'] = home_url( '/shop/' );
		$this->assertNull( $this->found_from_for_add( 12 ), 'A link cannot name the page through `_wp_http_referer`.' );
	}

	/**
	 * Another store on the same domain hashes with its own home URL, so its entries never match.
	 */
	public function test_ignores_pages_another_store_on_the_domain_remembered(): void {
		$this->set_cookie( array( $this->entry( '/shop/', 'shop', '', 'https://example.org/de/' ) ) );

		$this->assertNull( $this->found_from_for_add( 12, '/shop/' ) );
	}

	/**
	 * A request whose home_url() a language plugin extends, such as a Store API add to cart, still finds the page.
	 */
	public function test_a_language_directory_in_the_home_url_still_finds_the_page(): void {
		$this->set_cookie( array( $this->entry( '/fr/boutique/', 'shop' ) ) );
		$add_language = static function ( $url ) {
			return untrailingslashit( $url ) . '/fr/';
		};
		add_filter( 'home_url', $add_language );
		$_SERVER['HTTP_REFERER'] = untrailingslashit( Page_Name::site() ) . '/fr/boutique/';
		$found_from              = $this->found_from_for_add( 12 );
		remove_filter( 'home_url', $add_language );

		$this->assertSame( 'shop', $found_from );
	}

	/**
	 * Malformed entries and names are ignored; a malformed page before reads as unknown.
	 */
	public function test_ignores_malformed_entries(): void {
		$this->set_cookie(
			array(
				'junk',
				$this->entry( '/shop/', 'Jane Doe', '' ),
				$this->entry( '/shop/', 'shop' ) . '~extra',
				$this->entry( '/sale/', 'product:12', '/author/jane' ),
			)
		);

		$this->assertNull( $this->found_from_for_add( 12, '/shop/' ) );
		$this->assertNull( $this->found_from_for_add( 12, '/sale/' ) );
	}

	/**
	 * The cookie exactly as the client writes it, from the fixture its test also checks, is matched to the page.
	 */
	public function test_reads_the_cookie_the_client_writes(): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/recent-pages-cookie.json' ), true );

		foreach ( $fixture['cases'] as $case ) {
			$home = static function () use ( $case ) {
				return untrailingslashit( $case['site'] );
			};
			add_filter( 'pre_option_home', $home );
			$_COOKIE[ $fixture['name'] ] = wp_slash( $case['cookie'] );
			$_SERVER['HTTP_REFERER']     = $case['url'];

			try {
				$this->assertSame( $case['page'], $this->found_from_for_add( 999 ), $case['site'] );
			} finally {
				remove_filter( 'pre_option_home', $home );
			}
		}
	}

	/**
	 * The server accepts exactly the page names the client keeps, from the fixture the client test also reads.
	 */
	public function test_accepts_the_page_names_the_client_keeps(): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/recent-pages-cookie.json' ), true );

		foreach ( $fixture['pageNames']['valid'] as $name ) {
			$this->assertTrue( Page_Name::is_valid( $name ), $name );
		}
		foreach ( $fixture['pageNames']['invalid'] as $name ) {
			$this->assertFalse( Page_Name::is_valid( $name ), $name );
		}
	}

	/**
	 * A value already on the item, even an empty one, is kept.
	 */
	public function test_remember_keeps_a_value_already_on_the_item(): void {
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );
		$_COOKIE['tk_ai']        = 'test-visitor-id-1234567890ab';
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		foreach ( array( 'post:9', '' ) as $value ) {
			$item = array(
				'product_id'              => 12,
				Found_From::CART_ITEM_KEY => $value,
			);
			$this->assertSame( $item, Found_From::remember( $item ) );
		}
	}

	/**
	 * Nothing is stored for a shopper whose events are not recorded, and anything that is not a cart item is passed through.
	 */
	public function test_remember_stores_nothing_when_events_are_not_recorded(): void {
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		$this->assertSame( array( 'product_id' => 12 ), Found_From::remember( array( 'product_id' => 12 ) ) );
		$this->assertNull( Found_From::remember( null ) );
	}

	/**
	 * An add without `tk_ai` records no event even with proxy tracking's IP-based id, so nothing is stored either.
	 */
	public function test_remember_stores_nothing_without_tk_ai_under_proxy_tracking(): void {
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );
		$remote_addr             = $_SERVER['REMOTE_ADDR'] ?? null;
		$_SERVER['REMOTE_ADDR']  = '8.8.8.8';
		$ip                      = ( new \ReflectionClass( WC_Analytics_Tracking::class ) )->getProperty( 'cached_ip' );
		$ip->setAccessible( true );
		$ip->setValue( null, null );
		add_filter( 'woocommerce_analytics_experimental_proxy_tracking_enabled', '__return_true' );

		try {
			$item = Found_From::remember( array( 'product_id' => 12 ) );
		} finally {
			remove_all_filters( 'woocommerce_analytics_experimental_proxy_tracking_enabled' );
			$ip->setValue( null, null );
			$_SERVER['REMOTE_ADDR'] = $remote_addr;
		}

		$this->assertArrayNotHasKey( Found_From::CART_ITEM_KEY, $item );
	}

	/**
	 * Without consent nothing is stored, even with a visitor id.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_remember_stores_nothing_without_consent(): void {
		require_once __DIR__ . '/mocks/wp-has-consent-function.php';
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );
		$_COOKIE['tk_ai']        = 'test-visitor-id-1234567890ab';
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		$this->assertArrayNotHasKey( Found_From::CART_ITEM_KEY, Found_From::remember( array( 'product_id' => 12 ) ) );
	}

	/**
	 * A cookie sent as an array, which a shopper controls, reads as unknown instead of failing the add to the cart.
	 */
	public function test_a_cookie_sent_as_an_array_is_unknown(): void {
		$_COOKIE[ Found_From::RECENT_PAGES_COOKIE ] = array( $this->entry( '/shop/', 'shop' ) );

		$this->assertNull( $this->found_from_for_add( 12, '/shop/' ) );
	}

	/**
	 * With ClickHouse off, nothing is stored on the cart item and the events get no found-from property.
	 */
	public function test_nothing_is_stored_or_sent_when_clickhouse_is_off(): void {
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		$this->set_cookie( array( $this->entry( '/shop/', 'shop' ) ) );

		$this->assertNull( $this->found_from_for_add( 12, '/shop/' ) );
		$cart = $this->cart_of( array( array( 'product_id' => 12, Found_From::CART_ITEM_KEY => 'shop' ) ) );
		$this->assertSame( array(), Found_From::cart_item_props( $cart, 'key1' ) );
		$this->assertSame( array(), Found_From::order_line_props( $this->order_line( 12 ), Found_From::cart_for_order( $this->order_from_cart() ) ) );
	}

	/**
	 * A purchase line gets the page of the cart item for its product and variation, and none when that item has none or matching items disagree.
	 */
	public function test_order_line_props_read_the_matching_cart_item(): void {
		$this->cart_of(
			array(
				array( 'product_id' => 5, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'term:45' ),
				array( 'product_id' => 6, 'variation_id' => 0 ),
				array( 'product_id' => 7, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'post:9' ),
				array( 'product_id' => 7, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'shop' ),
				array( 'product_id' => 8, 'variation_id' => 81, Found_From::CART_ITEM_KEY => 'post:9' ),
				array( 'product_id' => 8, 'variation_id' => 82, Found_From::CART_ITEM_KEY => 'shop' ),
				array( 'product_id' => 9, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'shop' ),
				array( 'product_id' => 9, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'shop' ),
			)
		);
		$found_from = function ( int $product_id, int $variation_id = 0 ) {
			return Found_From::order_line_props( $this->order_line( $product_id, $variation_id ), Found_From::cart_for_order( $this->order_from_cart() ) )[ Found_From::PROPERTY ];
		};

		$this->assertSame( 'term:45', $found_from( 5 ) );
		$this->assertSame( '', $found_from( 6 ), 'The cart item has no page.' );
		$this->assertSame( '', $found_from( 7 ), 'Two cart items for the product disagree.' );
		$this->assertSame( 'post:9', $found_from( 8, 81 ), 'Variations are told apart.' );
		$this->assertSame( 'shop', $found_from( 9 ), 'Matching cart items agree.' );
		$this->assertSame( '', $found_from( 10 ), 'No cart item, as after the cart is emptied.' );
	}

	/**
	 * Paying an order not made from the current cart, as `POST /checkout/{id}` does, reads nothing from that cart.
	 */
	public function test_order_line_props_ignore_a_cart_the_order_was_not_made_from(): void {
		$this->cart_of( array( array( 'product_id' => 5, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'shop' ) ) );

		$this->assertSame( '', Found_From::order_line_props( $this->order_line( 5 ), Found_From::cart_for_order( $this->order_from_cart( 'other-cart' ) ) )[ Found_From::PROPERTY ] );
		$this->assertSame( '', Found_From::order_line_props( $this->order_line( 5 ), Found_From::cart_for_order( $this->order_from_cart( '' ) ) )[ Found_From::PROPERTY ], 'An order made in the admin has no cart hash.' );
	}

	/**
	 * A woocommerce_cart_hash filter that returns an empty hash makes every cart look like an order without one, so
	 * paying an admin-made order never reads the shopper's cart.
	 */
	public function test_order_line_props_ignore_a_cart_hash_filtered_to_empty(): void {
		$this->cart_of( array( array( 'product_id' => 5, 'variation_id' => 0, Found_From::CART_ITEM_KEY => 'shop' ) ) )->cart_hash = '';

		$this->assertSame( '', Found_From::order_line_props( $this->order_line( 5 ), Found_From::cart_for_order( $this->order_from_cart( '' ) ) )[ Found_From::PROPERTY ] );
	}

	/**
	 * A stored value that is not a page name, such as one another plugin wrote under the same key, is never sent.
	 */
	public function test_stored_values_that_are_not_page_names_read_as_empty(): void {
		$cart = $this->cart_of(
			array(
				array( 'product_id' => 5, Found_From::CART_ITEM_KEY => 'Jane Doe <jane@example.com>' ),
				array( 'product_id' => 6, Found_From::CART_ITEM_KEY => '/product-category/shoes' ),
				array( 'product_id' => 7, Found_From::CART_ITEM_KEY => 'product:0' ),
				array( 'product_id' => 8, Found_From::CART_ITEM_KEY => 'term:45' ),
			)
		);
		$found_from = function ( string $cart_item_key ) use ( $cart ) {
			return Found_From::cart_item_props( $cart, $cart_item_key )[ Found_From::PROPERTY ];
		};

		$this->assertSame( '', $found_from( 'key1' ) );
		$this->assertSame( '', $found_from( 'key2' ) );
		$this->assertSame( '', $found_from( 'key3' ) );
		$this->assertSame( 'term:45', $found_from( 'key4' ) );
	}
}
