<?php
/**
 * Tests for the page names sent with analytics events.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

use WorDBless\BaseTestCase;
use WP_Post;
use WP_Query;
use WP_Term;

/**
 * Tests for Page_Name and the page name in the page output.
 */
class Page_Name_Test extends BaseTestCase {

	/**
	 * Options the reading settings tests change.
	 */
	private const READING_OPTIONS = array( 'show_on_front', 'page_on_front', 'page_for_posts' );

	/**
	 * The main query before each test.
	 *
	 * @var WP_Query
	 */
	private $original_query;

	/**
	 * Keep the main query, so each test can replace it.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->original_query = $GLOBALS['wp_query'];
	}

	/**
	 * Put back the main query, the reading settings and the shop flag.
	 */
	public function tear_down(): void {
		global $wc_is_shop;

		$GLOBALS['wp_query'] = $this->original_query;
		$wc_is_shop          = false;
		foreach ( self::READING_OPTIONS as $option ) {
			delete_option( $option );
		}
		remove_all_filters( 'woocommerce_analytics_clickhouse_enabled' );
		parent::tear_down();
	}

	/**
	 * Pages, as the main query and the reading settings describe them, and their names.
	 *
	 * @return array<string, array{0: string[], 1: WP_Post|WP_Term|null, 2: array<string, mixed>, 3: string}>
	 */
	public function page_cases(): array {
		$static_front = new WP_Post( (object) array( 'ID' => 7, 'post_type' => 'page' ) );
		$posts_page   = new WP_Post( (object) array( 'ID' => 9, 'post_type' => 'page' ) );
		$shop_page    = new WP_Post( (object) array( 'ID' => 5, 'post_type' => 'page' ) );

		return array(
			'latest posts on the front page'        => array( array( 'is_home' ), null, array( 'show_on_front' => 'posts' ), 'front' ),
			'a static front page'                   => array( array( 'is_page', 'is_singular' ), $static_front, array( 'show_on_front' => 'page', 'page_on_front' => 7 ), 'front' ),
			'the posts page'                        => array( array( 'is_home' ), $posts_page, array( 'show_on_front' => 'page', 'page_on_front' => 7, 'page_for_posts' => 9 ), 'post:9' ),
			'latest posts with no pages chosen'     => array( array( 'is_home' ), null, array( 'show_on_front' => 'page' ), 'front' ),
			'latest posts with only a posts page'   => array( array( 'is_home' ), null, array( 'show_on_front' => 'page', 'page_for_posts' => 9 ), 'front' ),
			'the shop'                              => array( array( 'is_post_type_archive', 'is_archive', 'shop' ), null, array(), 'shop' ),
			'the shop set as the front page'        => array( array( 'is_page', 'is_singular', 'shop' ), $shop_page, array( 'show_on_front' => 'page', 'page_on_front' => 5 ), 'front' ),
			'product search on the shop'            => array( array( 'is_search', 'is_post_type_archive', 'is_archive', 'shop' ), null, array(), 'search' ),
			'a product'                             => array( array( 'is_single', 'is_singular' ), new WP_Post( (object) array( 'ID' => 12, 'post_type' => 'product' ) ), array(), 'product:12' ),
			'a page, such as the cart or checkout'  => array( array( 'is_page', 'is_singular' ), new WP_Post( (object) array( 'ID' => 8, 'post_type' => 'page' ) ), array(), 'post:8' ),
			'a blog post'                           => array( array( 'is_single', 'is_singular' ), new WP_Post( (object) array( 'ID' => 30, 'post_type' => 'post' ) ), array(), 'post:30' ),
			'a product category'                    => array( array( 'is_tax', 'is_archive' ), new WP_Term( (object) array( 'term_id' => 45, 'taxonomy' => 'product_cat' ) ), array(), 'term:45' ),
			'a product tag'                         => array( array( 'is_tax', 'is_archive' ), new WP_Term( (object) array( 'term_id' => 46, 'taxonomy' => 'product_tag' ) ), array(), 'term:46' ),
			'a blog category'                       => array( array( 'is_category', 'is_archive' ), new WP_Term( (object) array( 'term_id' => 3, 'taxonomy' => 'category' ) ), array(), 'term:3' ),
			'an author archive, without the author' => array( array( 'is_author', 'is_archive' ), null, array(), 'other' ),
			'a page that is not found'              => array( array( 'is_404' ), null, array(), 'other' ),
		);
	}

	/**
	 * Each page gets the name of what it shows, never a path.
	 *
	 * @dataProvider page_cases
	 *
	 * @param string[]             $flags   WP_Query flags to set, and `shop` for is_shop().
	 * @param WP_Post|WP_Term|null $object  The queried object.
	 * @param array<string, mixed> $options Reading settings.
	 * @param string               $name    Expected page name.
	 */
	public function test_names_the_page( array $flags, $object, array $options, string $name ): void {
		$this->show( $flags, $object, $options );

		$this->assertSame( $name, Page_Name::current() );
		$this->assertTrue( Page_Name::is_valid( $name ), 'The server reads back every name the page gives.' );
	}

	/**
	 * The page output carries the page name for stores with ClickHouse enabled, the only ones that send it.
	 */
	public function test_page_output_carries_the_page_name_with_clickhouse(): void {
		$this->show( array( 'is_single', 'is_singular' ), new WP_Post( (object) array( 'ID' => 12, 'post_type' => 'product' ) ), array() );

		$without_clickhouse = $this->render_analytics_data();
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$with_clickhouse = $this->render_analytics_data();

		$this->assertStringNotContainsString( 'wcAnalytics.page =', $without_clickhouse );
		$this->assertStringContainsString( 'wcAnalytics.page = "product:12";', $with_clickhouse );
		$this->assertStringContainsString( 'wcAnalytics.loadedUrl = window.location.href;', $with_clickhouse );
		$this->assertStringContainsString( 'wcAnalytics.site = ' . wp_json_encode( trailingslashit( get_option( 'home' ) ), JSON_UNESCAPED_SLASHES ) . ';', $with_clickhouse );
		$this->assertStringNotContainsString( 'wcAnalytics.site =', $without_clickhouse );
	}

	/**
	 * The page output carries the store's pagination base, so the browser can tell block pagination from another page.
	 */
	public function test_page_output_carries_the_pagination_base(): void {
		global $wp_rewrite;
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$original_base               = $wp_rewrite->pagination_base;
		$wp_rewrite->pagination_base = 'pagina';
		$output                      = $this->render_analytics_data();
		$wp_rewrite->pagination_base = $original_base;

		$this->assertStringContainsString( 'wcAnalytics.paginationBase = "pagina";', $output );
	}

	/**
	 * A language plugin's directory in home_url() leaves the site unchanged, so a request in another language,
	 * such as a Store API add to cart, hashes URLs the same way as the page that stored them.
	 */
	public function test_site_ignores_a_language_directory_in_the_home_url(): void {
		$add_language = static function ( $url ) {
			return untrailingslashit( $url ) . '/fr/';
		};
		add_filter( 'home_url', $add_language );
		$site = Page_Name::site();
		remove_filter( 'home_url', $add_language );

		$this->assertSame( trailingslashit( get_option( 'home' ) ), $site );
	}

	/**
	 * The page output always carries the store's path, so consent withdrawal can remove the cookie under it.
	 *
	 * @dataProvider cookie_path_cases
	 *
	 * @param string $home The home option.
	 * @param string $path Expected cookie path.
	 */
	public function test_page_output_carries_the_store_path_for_the_recent_pages_cookie( string $home, string $path ): void {
		// A filter rather than update_option(): saving a non-ASCII URL needs the database's charset.
		$home_option = static function () use ( $home ) {
			return $home;
		};
		add_filter( 'pre_option_home', $home_option );

		$without_clickhouse = $this->render_analytics_data();
		add_filter( 'woocommerce_analytics_clickhouse_enabled', '__return_true' );
		$with_clickhouse = $this->render_analytics_data();
		remove_filter( 'pre_option_home', $home_option );

		$this->assertStringContainsString( 'wcAnalytics.cookiePath = ' . wp_json_encode( $path, JSON_UNESCAPED_SLASHES ) . ';', $without_clickhouse );
		$this->assertStringContainsString( 'wcAnalytics.cookiePath = ' . wp_json_encode( $path, JSON_UNESCAPED_SLASHES ) . ';', $with_clickhouse );
	}

	/**
	 * Home URLs and the cookie path for each.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function cookie_path_cases(): array {
		return array(
			'a store at the domain root'     => array( 'https://example.com', '/' ),
			'a store in a subdirectory'      => array( 'https://example.com/store-a', '/store-a/' ),
			'a subdirectory with a slash'    => array( 'https://example.com/store-a/', '/store-a/' ),
			'a non-ASCII subdirectory'       => array( 'https://example.com/магазин', '/%D0%BC%D0%B0%D0%B3%D0%B0%D0%B7%D0%B8%D0%BD/' ),
		);
	}

	/**
	 * Replace the main query with one showing the given page.
	 *
	 * @param string[]             $flags   WP_Query flags to set, and `shop` for is_shop().
	 * @param WP_Post|WP_Term|null $object  The queried object.
	 * @param array<string, mixed> $options Reading settings.
	 */
	private function show( array $flags, $object, array $options ): void {
		global $wc_is_shop;

		foreach ( $options as $option => $value ) {
			update_option( $option, $value );
		}

		$query = new WP_Query();
		foreach ( $flags as $flag ) {
			if ( 'shop' === $flag ) {
				$wc_is_shop = true;
			} else {
				$query->$flag = true;
			}
		}
		if ( $object instanceof WP_Post ) {
			$query->queried_object    = $object;
			$query->queried_object_id = $object->ID;
		} elseif ( $object instanceof WP_Term ) {
			$query->queried_object    = $object;
			$query->queried_object_id = $object->term_id;
		}

		$GLOBALS['wp_query'] = $query;
	}

	/**
	 * Render the injected analytics script and return its markup.
	 *
	 * @return string
	 */
	private function render_analytics_data(): string {
		ob_start();
		( new Universal() )->inject_analytics_data();
		return (string) ob_get_clean();
	}
}
