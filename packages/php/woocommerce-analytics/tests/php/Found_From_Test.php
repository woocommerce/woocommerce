<?php
/**
 * Tests for Found_From.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WC_Order;
use WorDBless\BaseTestCase;

/**
 * Tests for Found_From.
 */
class Found_From_Test extends BaseTestCase {

	/**
	 * Product ids by slug, created per test.
	 *
	 * @var int[]
	 */
	private $products = array();

	/**
	 * Start each test with no referer, cookies, cart or cached visitor.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset_state();
		add_filter( 'post_link', array( $this, 'product_permalink' ), 10, 2 );
	}

	/**
	 * Leave no state behind.
	 */
	public function tear_down(): void {
		remove_filter( 'post_link', array( $this, 'product_permalink' ), 10 );
		$this->reset_state();
		parent::tear_down();
	}

	/**
	 * Product permalinks as `/product/<slug>/`.
	 *
	 * @param string   $link Permalink.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public function product_permalink( $link, $post ) {
		return home_url( '/product/' . $post->post_name . '/' );
	}

	/**
	 * Clear request, cart and order mock state.
	 */
	private function reset_state(): void {
		global $wc_cart_mock, $wc_get_orders_mock_return, $wc_get_orders_calls;
		unset( $_SERVER['HTTP_REFERER'], $_COOKIE[ Found_From::COOKIE ], $_COOKIE['tk_ai'] );
		$wc_cart_mock              = null;
		$wc_get_orders_mock_return = array();
		$wc_get_orders_calls       = array();

		$visitor = ( new \ReflectionClass( WC_Analytics_Tracking::class ) )->getProperty( 'cached_visitor_id' );
		$visitor->setAccessible( true );
		$visitor->setValue( null, null );
	}

	/**
	 * A product post with the given slug.
	 *
	 * @param string $slug Slug.
	 * @return int
	 */
	private function product( string $slug ): int {
		if ( ! isset( $this->products[ $slug ] ) ) {
			$this->products[ $slug ] = wp_insert_post(
				array(
					'post_title'  => $slug,
					'post_name'   => $slug,
					'post_status' => 'publish',
				)
			);
		}
		return $this->products[ $slug ];
	}

	/**
	 * Set the found-from cookie as PHP receives it.
	 *
	 * @param array $entries `[product ids, product page path, found-from path]` entries.
	 */
	private function set_cookie( array $entries ): void {
		$_COOKIE[ Found_From::COOKIE ] = wp_slash( wp_json_encode( $entries ) );
	}

	/**
	 * The page key remember() stores when a recorded shopper adds the product in this request.
	 *
	 * @param int $product_id Product id.
	 * @return string|null
	 */
	private function found_from_for_add( int $product_id ) {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$cart             = $this->cart_with( array( 'product_id' => $product_id ) );
		Found_From::remember( 'key1', $product_id );

		return $cart->cart_contents['key1'][ Found_From::CART_ITEM_KEY ] ?? null;
	}

	/**
	 * The page key stored for a grid add on the given URL or path.
	 *
	 * @param string $url URL or path of the page the button was pressed on.
	 * @return string|null
	 */
	private function page_key( string $url ) {
		$_SERVER['HTTP_REFERER'] = $url;

		return $this->found_from_for_add( $this->product( 'unrelated' ) );
	}

	/**
	 * A cart mock holding one item.
	 *
	 * @param array $item Cart item.
	 * @return object
	 */
	private function cart_with( array $item ): object {
		global $wc_cart_mock;
		$wc_cart_mock                = new \stdClass();
		$wc_cart_mock->cart_contents = array( 'key1' => $item );
		return $wc_cart_mock;
	}

	/**
	 * An order line item with meta.
	 *
	 * @param array $meta Meta, by key.
	 * @return object
	 */
	private function line_item( array $meta = array() ): object {
		return new class( $meta ) {
			/**
			 * Meta, by key.
			 *
			 * @var array
			 */
			public $meta;

			/**
			 * Constructor.
			 *
			 * @param array $meta Meta.
			 */
			public function __construct( array $meta ) {
				$this->meta = $meta;
			}

			/**
			 * Meta value.
			 *
			 * @param string $key Key.
			 * @return mixed
			 */
			public function get_meta( $key ) {
				return $this->meta[ $key ] ?? '';
			}

			/**
			 * Whether the key is set.
			 *
			 * @param string $key Key.
			 * @return bool
			 */
			public function meta_exists( $key ) {
				return array_key_exists( $key, $this->meta );
			}

			/**
			 * Set a meta value.
			 *
			 * @param string $key   Key.
			 * @param mixed  $value Value.
			 */
			public function update_meta_data( $key, $value ) {
				$this->meta[ $key ] = $value;
			}

			/**
			 * Delete a meta value.
			 *
			 * @param string $key Key.
			 */
			public function delete_meta_data( $key ) {
				unset( $this->meta[ $key ] );
			}
		};
	}

	/**
	 * Each page key rule, plus the off-site, `@`, account and order page cases.
	 *
	 * @return array[]
	 */
	public function page_key_cases(): array {
		return array(
			'nothing'                  => array( '', '' ),
			'store home, no path'      => array( '{home}', '/' ),
			'store home'               => array( '{home}/', '/' ),
			'upper case'               => array( '{home}/Shop/Summer-SALE/', '/shop/summer-sale' ),
			'query, fragment, page N'  => array( '/Page/3/?x=1#y', '/' ),
			'category page N'          => array( '/product-category/shoes/page/2/?orderby=price', '/product-category/shoes' ),
			'search term'              => array( '/search/Foo%20Bar/', '/search' ),
			'dates'                    => array( '/2024/05/post/', '/0/0/post' ),
			'numeric slug'             => array( '/product/12345/', '/product/0' ),
			'adjacent digit segments'  => array( '/12/34/', '/0/0' ),
			'double slash kept'        => array( '/a//b/', '/a//b' ),
			'my account under prefix'  => array( '/en/my-account/orders/', '' ),
			'order pay'                => array( '/checkout/order-pay/4821/', '' ),
			'order received'           => array( '/checkout/order-received/4821/?key=wc_order_x', '' ),
			'view order'               => array( '/my-orders/view-order/12/', '' ),
			'email in path'            => array( '/shop/a@b.com/', '' ),
			'encoded email in path'    => array( '/shop/a%40b.com/', '' ),
			'another host'             => array( 'https://other.example/shop/', '' ),
			'protocol-relative host'   => array( '//other.example/shop/', '' ),
			'www of the store host'    => array( '{www}/shop/', '/shop' ),
			'relative path'            => array( 'shop/', '' ),
			'long path'                => array( '/' . str_repeat( 'a', 600 ), '/' . str_repeat( 'a', 511 ) ),
			'long path cut at a slash' => array( '/' . str_repeat( 'a', 510 ) . '/b/c', '/' . str_repeat( 'a', 510 ) . '/' ),
			'page N twice'             => array( '/x/page/3/page/4/', '/x/page/0' ),
			'leading double slash'     => array( '{home}//shop/', '//shop' ),
			'not a word boundary'      => array( '/my-accounts/', '/my-accounts' ),
			'search inside a category' => array( '/category/search/term/', '/category/search' ),
		);
	}

	/**
	 * Page keys follow the ClickHouse page key rules, are empty for off-site or unrecordable pages, and read back unchanged once stored.
	 *
	 * @dataProvider page_key_cases
	 *
	 * @param string $input    URL or path; `{home}` is the store's home URL, `{www}` the same with `www.`.
	 * @param string $expected Page key.
	 */
	public function test_page_key( string $input, string $expected ): void {
		$home  = untrailingslashit( home_url() );
		$www   = (string) preg_replace( '~^(https?://)~', '$1www.', $home );
		$input = str_replace( array( '{home}', '{www}' ), array( $home, $www ), $input );

		$key = $this->page_key( $input );
		$this->assertSame( $expected, $key );
		if ( '' !== $key ) {
			$this->assertSame( $key, Found_From::from_cart_item( array( Found_From::CART_ITEM_KEY => $key ) ) );
		}
	}

	/**
	 * Account and order pages are dropped under the store's own slugs: a translated My Account page and renamed endpoints.
	 */
	public function test_page_key_drops_the_stores_own_account_and_order_pages(): void {
		$account = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Mon compte',
				'post_name'   => 'mon-compte',
				'post_status' => 'publish',
			)
		);
		$link    = static function () {
			return home_url( '/mon-compte/' );
		};
		update_option( 'woocommerce_myaccount_page_id', $account );
		update_option( 'woocommerce_checkout_order_received_endpoint', 'bestellung-erhalten' );
		update_option( 'woocommerce_checkout_pay_endpoint', 'bestätigen' );
		add_filter( 'page_link', $link );

		try {
			$this->assertSame( '', $this->page_key( '/mon-compte/' ) );
			$this->assertSame( '', $this->page_key( '/mon-compte/edit-address/billing/' ) );
			$this->assertSame( '', $this->page_key( '/checkout/bestellung-erhalten/1550/?key=wc_order_x' ) );
			$this->assertSame( '', $this->page_key( '/checkout/best%C3%A4tigen/1550/' ) );
			$this->assertSame( '', $this->page_key( '/checkout/order-received/1550/' ), 'The default slugs stay dropped.' );
			$this->assertSame( '/mon-compte-guide', $this->page_key( '/mon-compte-guide/' ), 'Only the account page and below.' );
		} finally {
			remove_filter( 'page_link', $link );
			delete_option( 'woocommerce_myaccount_page_id' );
			delete_option( 'woocommerce_checkout_order_received_endpoint' );
			delete_option( 'woocommerce_checkout_pay_endpoint' );
		}
	}

	/**
	 * A home page set as the My Account page does not hide every page.
	 */
	public function test_page_key_keeps_pages_when_the_account_page_is_the_home_page(): void {
		$account = wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_title'  => 'Account',
				'post_status' => 'publish',
			)
		);
		$link    = static function () {
			return home_url( '/' );
		};
		update_option( 'woocommerce_myaccount_page_id', $account );
		add_filter( 'page_link', $link );

		try {
			$this->assertSame( '/shop', $this->page_key( '/shop/' ) );
		} finally {
			remove_filter( 'page_link', $link );
			delete_option( 'woocommerce_myaccount_page_id' );
		}
	}

	/**
	 * A quick add on a grid is credited to the grid page.
	 */
	public function test_quick_add_credits_the_page_the_button_was_pressed_on(): void {
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/?orderby=price' );

		$this->assertSame( '/shop', $this->found_from_for_add( $this->product( 'shirt' ) ) );
	}

	/**
	 * An add on the product's own page is credited to the page that led there, from the cookie.
	 */
	public function test_add_on_the_product_page_credits_the_page_that_led_there(): void {
		$shirt                   = $this->product( 'shirt' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/shirt/' );
		$this->set_cookie( array( array( array( $shirt ), '/product/shirt/', '/product-category/Computers/' ) ) );

		$this->assertSame( '/product-category/computers', $this->found_from_for_add( $shirt ) );
	}

	/**
	 * Without a cookie entry, an add on the product's own page is unknown, never the product page.
	 */
	public function test_add_on_the_product_page_without_a_cookie_entry_is_unknown(): void {
		$shirt                   = $this->product( 'shirt' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/shirt/' );

		$this->assertSame( '', $this->found_from_for_add( $shirt ) );

		$this->set_cookie( array( array( array( $this->product( 'hat' ) ), '/product/hat/', '/shop/' ) ) );
		$this->assertSame( '', $this->found_from_for_add( $shirt ), 'Another product\'s entry does not apply.' );
	}

	/**
	 * A product reached from off the store has an entry with an empty path, so it stays unknown.
	 */
	public function test_add_on_a_product_page_reached_from_off_site_is_unknown(): void {
		$shirt                   = $this->product( 'shirt' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/shirt/' );
		$this->set_cookie( array( array( array( $shirt ), '/product/shirt/', '' ) ) );

		$this->assertSame( '', $this->found_from_for_add( $shirt ) );
	}

	/**
	 * A quick add from Related products on another product's page credits that page, even when the
	 * added product has an entry from its own page.
	 */
	public function test_related_products_quick_add_credits_the_page_it_was_pressed_on(): void {
		$hat                     = $this->product( 'hat' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/shirt/' );
		$this->set_cookie( array( array( array( $hat ), '/product/hat/', '/shop/' ) ) );

		$this->assertSame( '/product/shirt', $this->found_from_for_add( $hat ) );
	}

	/**
	 * Numeric slugs share a page key, so pages are told apart by their paths: a quick add of one numeric-slug
	 * product on another's page credits that page.
	 */
	public function test_numeric_slug_products_are_different_pages(): void {
		$first                   = $this->product( '1001' );
		$second                  = $this->product( '1002' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/1001/' );

		$this->assertSame( '/product/0', $this->found_from_for_add( $second ) );

		$this->set_cookie( array( array( array( $second ), '/product/1002/', '/sale/' ) ) );
		$this->assertSame( '/product/0', $this->found_from_for_add( $second ), 'Another page\'s entry does not apply.' );
		$this->assertSame( '', $this->found_from_for_add( $first ), 'On its own page without an entry: unknown.' );
	}

	/**
	 * One entry covers every product a page lists, so children added on a grouped product page use the page's entry.
	 */
	public function test_children_added_on_a_grouped_product_page_use_the_pages_entry(): void {
		$set      = $this->product( 'gift-set' );
		$children = array_map( array( $this, 'product' ), array( 'card-1', 'card-2', 'card-3' ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/gift-set/' );
		$this->set_cookie( array( array( array_merge( array( $set ), $children ), '/product/gift-set/', '/shop/' ) ) );

		foreach ( $children as $child ) {
			$this->assertSame( '/shop', $this->found_from_for_add( $child ) );
		}
	}

	/**
	 * An entry from another page that also lists the product, such as a grouped page in another tab, does not hide this page's entry.
	 */
	public function test_entry_for_the_page_added_on_wins_over_newer_entries_for_other_pages(): void {
		$card                    = $this->product( 'card' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/card/' );
		$this->set_cookie(
			array(
				array( array( $card ), '/product/card/', '/sale/' ),
				array( array( $this->product( 'gift-set' ), $card ), '/product/gift-set/', '/shop/' ),
			)
		);

		$this->assertSame( '/sale', $this->found_from_for_add( $card ) );
	}

	/**
	 * The newest entry for a product wins, and malformed entries are ignored.
	 */
	public function test_newest_valid_cookie_entry_wins(): void {
		$shirt                   = $this->product( 'shirt' );
		$_SERVER['HTTP_REFERER'] = home_url( '/product/shirt/' );
		$this->set_cookie(
			array(
				array( array( $shirt ), '/product/shirt/', '/old/' ),
				array( array( $shirt ), '/product/shirt/', '/new/', 'a field added later' ),
				array( array( (string) $shirt ), '/product/shirt/', '/string-id/' ),
				array( $shirt, '/product/shirt/', '/not-a-list/' ),
				array( array( $shirt ), '/product/shirt/' ),
				array( array( $shirt ), array( '/product/shirt/' ), '/not-a-path/' ),
				array( array( $shirt ), '/product/shirt/', array( '/not-a-path/' ) ),
				'junk',
			)
		);

		$this->assertSame( '/new', $this->found_from_for_add( $shirt ) );

		$_COOKIE[ Found_From::COOKIE ] = '{not json';
		$this->assertSame( '', $this->found_from_for_add( $shirt ) );
	}

	/**
	 * Adds with no referer, or from another site (an emailed `?add-to-cart=` link), are unknown.
	 */
	public function test_add_without_an_on_site_referer_is_unknown(): void {
		$shirt = $this->product( 'shirt' );
		$this->assertSame( '', $this->found_from_for_add( $shirt ) );

		$_SERVER['HTTP_REFERER'] = 'https://mail.example/inbox';
		$this->assertSame( '', $this->found_from_for_add( $shirt ) );
	}

	/**
	 * The first add stores the value; later adds of the same cart item keep it.
	 */
	public function test_remember_keeps_the_first_value(): void {
		$_COOKIE['tk_ai']        = 'test-visitor-id-1234567890ab';
		$shirt                   = $this->product( 'shirt' );
		$cart                    = $this->cart_with( array( 'product_id' => $shirt ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		Found_From::remember( 'key1', $shirt );
		$_SERVER['HTTP_REFERER'] = home_url( '/sale/' );
		Found_From::remember( 'key1', $shirt );

		$this->assertSame( '/shop', $cart->cart_contents['key1'][ Found_From::CART_ITEM_KEY ] );
		$this->assertSame( '/shop', Found_From::from_cart_item( $cart->cart_contents['key1'] ) );
	}

	/**
	 * An empty first value also counts as the first add.
	 */
	public function test_remember_keeps_an_empty_first_value(): void {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$shirt            = $this->product( 'shirt' );
		$cart             = $this->cart_with( array( 'product_id' => $shirt ) );

		Found_From::remember( 'key1', $shirt );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );
		Found_From::remember( 'key1', $shirt );

		$this->assertSame( '', $cart->cart_contents['key1'][ Found_From::CART_ITEM_KEY ] );
	}

	/**
	 * Nothing is stored for a shopper whose events are not recorded, and a missing item is ignored.
	 */
	public function test_remember_stores_nothing_when_events_are_not_recorded(): void {
		$shirt                   = $this->product( 'shirt' );
		$cart                    = $this->cart_with( array( 'product_id' => $shirt ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		Found_From::remember( 'key1', $shirt );
		Found_From::remember( 'missing', $shirt );

		$this->assertSame( array( 'key1' => array( 'product_id' => $shirt ) ), $cart->cart_contents );
	}

	/**
	 * Without consent nothing is stored, even with a visitor id.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_remember_stores_nothing_without_consent(): void {
		require_once __DIR__ . '/mocks/wp-has-consent-function.php';
		$_COOKIE['tk_ai']        = 'test-visitor-id-1234567890ab';
		$cart                    = $this->cart_with( array( 'product_id' => 5 ) );
		$_SERVER['HTTP_REFERER'] = home_url( '/shop/' );

		Found_From::remember( 'key1', 5 );

		$this->assertArrayNotHasKey( Found_From::CART_ITEM_KEY, $cart->cart_contents['key1'] );
	}

	/**
	 * The cart item's value goes to the order line; empty values and non-consenting shoppers add nothing.
	 */
	public function test_copy_to_order_line(): void {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$order            = new WC_Order();
		$item             = $this->line_item();
		$empty            = $this->line_item();

		Found_From::copy_to_order_line( $item, 'key1', array( Found_From::CART_ITEM_KEY => '/shop' ), $order );
		Found_From::copy_to_order_line( $empty, 'key2', array( Found_From::CART_ITEM_KEY => '' ), $order );
		Found_From::copy_to_order_line( $empty, 'key3', array(), $order );
		Found_From::copy_to_order_line( $empty, 'key4', array( Found_From::CART_ITEM_KEY => array( '/shop' ) ), $order );

		$this->assertSame( array( Found_From::META_KEY => '/shop' ), $item->meta );
		$this->assertSame( '/shop', Found_From::from_order_line( $item ) );
		$this->assertSame( array(), $empty->meta );
		$this->assertSame( '', Found_From::from_order_line( $empty ) );
		$this->assertSame( '', Found_From::from_order_line( new \stdClass() ) );

		unset( $_COOKIE['tk_ai'] );
		$this->reset_state();
		$late = $this->line_item();
		Found_From::copy_to_order_line( $late, 'key1', array( Found_From::CART_ITEM_KEY => '/shop' ), $order );
		$this->assertSame( array(), $late->meta, 'No visitor id at checkout: nothing copied.' );
	}

	/**
	 * Subscriptions are built through the same hook and copy their lines to every renewal, so they get nothing.
	 */
	public function test_copy_to_order_line_skips_subscriptions(): void {
		$_COOKIE['tk_ai'] = 'test-visitor-id-1234567890ab';
		$subscription     = new WC_Order();
		$subscription->set_type( 'shop_subscription' );
		$item = $this->line_item();

		Found_From::copy_to_order_line( $item, 'key1', array( Found_From::CART_ITEM_KEY => '/shop' ), $subscription );
		Found_From::copy_to_order_line( $item, 'key1', array( Found_From::CART_ITEM_KEY => '/shop' ) );

		$this->assertSame( array(), $item->meta );
	}

	/**
	 * Forgetting removes the value from every line and reports whether any had one.
	 */
	public function test_forget_removes_the_value_from_every_line(): void {
		$order = new WC_Order();
		$with  = $this->line_item( array( Found_From::META_KEY => '/shop', 'other' => 'kept' ) );
		$order->set_items( array( $with, $this->line_item() ) );

		$this->assertTrue( Found_From::forget( $order ) );
		$this->assertSame( array( 'other' => 'kept' ), $with->meta );
		$this->assertFalse( Found_From::forget( $order ) );
		$this->assertFalse( Found_From::forget( 'not an order' ) );
	}

	/**
	 * Refund lines copy their order lines' meta, so forgetting also clears and saves the refunds that had it.
	 */
	public function test_forget_also_removes_the_value_from_refunds(): void {
		$order    = new WC_Order();
		$refunded = new WC_Order();
		$refunded->set_items( array( $this->line_item( array( Found_From::META_KEY => '/shop' ) ) ) );
		$untouched = new WC_Order();
		$untouched->set_items( array( $this->line_item() ) );
		$order->set_refunds( array( $refunded, $untouched ) );

		$this->assertTrue( Found_From::forget( $order ) );
		$this->assertSame( '', Found_From::from_order_line( $refunded->get_items()[0] ) );
		$this->assertSame( 1, $refunded->saves );
		$this->assertSame( 0, $untouched->saves );
	}

	/**
	 * The eraser removes the values from the shopper's orders and fully saves only the orders it changed.
	 */
	public function test_erase_removes_values_from_the_shoppers_orders(): void {
		global $wc_get_orders_mock_return;
		$changed = new WC_Order();
		$changed->set_items( array( $this->line_item( array( Found_From::META_KEY => '/shop' ) ) ) );
		$untouched = new WC_Order();
		$untouched->set_items( array( $this->line_item() ) );
		$wc_get_orders_mock_return = array( $changed, $untouched );

		$response = Found_From::erase( 'shopper@example.com', 1 );

		$this->assertTrue( $response['items_removed'] );
		$this->assertTrue( $response['done'] );
		$this->assertCount( 1, $response['messages'] );
		$this->assertSame( 1, $changed->saves );
		$this->assertSame( 0, $untouched->saves );
	}

	/**
	 * A stored value that is not a page key, such as one another plugin wrote under the same key, is never sent or copied.
	 */
	public function test_stored_values_that_are_not_page_keys_read_as_empty(): void {
		$not_a_key = 'Jane Doe <jane@example.com>';

		$this->assertSame( '', Found_From::from_cart_item( array( Found_From::CART_ITEM_KEY => $not_a_key ) ) );
		$this->assertSame( '', Found_From::from_order_line( $this->line_item( array( Found_From::META_KEY => $not_a_key ) ) ) );
		$this->assertSame( '/product-category/0', Found_From::from_cart_item( array( Found_From::CART_ITEM_KEY => '/product-category/0' ) ) );
	}

	/**
	 * A refund that failed to save keeps its value, so the eraser reports the order as retained, not removed.
	 */
	public function test_erase_reports_a_refund_that_failed_to_save_as_retained(): void {
		global $wc_get_orders_mock_return;
		$order  = new WC_Order();
		$refund = new WC_Order();
		$refund->set_items( array( $this->line_item( array( Found_From::META_KEY => '/shop' ) ) ) );
		$refund->save_error = new \Exception( 'A save callback threw.' );
		$order->set_refunds( array( $refund ) );
		$wc_get_orders_mock_return = array( $order );

		$response = Found_From::erase( 'shopper@example.com', 1 );

		$this->assertFalse( $response['items_removed'] );
		$this->assertTrue( $response['items_retained'] );
	}

	/**
	 * The eraser and the retention hook are registered when the package loads.
	 */
	public function test_loading_the_package_registers_the_privacy_hooks(): void {
		remove_all_filters( 'wp_privacy_personal_data_erasers' );
		remove_all_actions( 'woocommerce_privacy_before_remove_order_personal_data' );

		require __DIR__ . '/../../src/actions.php';

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertSame( array( Found_From::class, 'erase' ), $erasers['woocommerce-analytics-found-from']['callback'] );
		$this->assertNotFalse( has_action( 'woocommerce_privacy_before_remove_order_personal_data', array( Found_From::class, 'forget' ) ) );
	}

	/**
	 * The cookie exactly as the client writes it, from the fixture its test also checks, is read back.
	 */
	public function test_reads_the_cookie_the_client_writes(): void {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/found-from-cookie.json' ), true );
		// PHP URL-decodes cookie values and adds slashes, as WordPress does to $_COOKIE.
		$_COOKIE[ $fixture['name'] ] = wp_slash( rawurldecode( $fixture['cookie'] ) );
		$_SERVER['HTTP_REFERER']     = home_url( $fixture['productPage'] );

		$this->assertSame( $fixture['foundFrom'], $this->found_from_for_add( $fixture['productId'] ) );
	}

	/**
	 * Names stored in orders, cart sessions and analytics tables keep their values.
	 */
	public function test_stored_names_keep_their_values(): void {
		$this->assertSame( '_wc_analytics_found_from', Found_From::META_KEY );
		$this->assertSame( 'wc_analytics_found_from', Found_From::CART_ITEM_KEY );
		$this->assertSame( 'found_from', Found_From::PROPERTY );
	}
}
