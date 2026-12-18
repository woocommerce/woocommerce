<?php
declare( strict_types = 1 );

/**
 * Tests for WC_Marketplace_Suggestions feed filtering, the products list empty state setting and the feed's site language.
 */
class WC_Marketplace_Suggestions_Test extends WC_Unit_Test_Case {

	/**
	 * Request query vars before the test, restored in tearDown().
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * Set up an admin user, one active extension and a fresh feed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshot for tearDown(), not form handling.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'active_plugins', array( 'woocommerce/woocommerce.php', 'woocommerce-subscriptions/woocommerce-subscriptions.php' ) );
		$this->set_feed(
			array(
				$this->item( 'bookings', 'woocommerce-bookings' ),
				$this->item( 'subscriptions', 'woocommerce-subscriptions' ),
				$this->item( 'dismissed', 'product-bundles' ),
				array_merge( $this->item( 'orders', 'shipstation' ), array( 'context' => 'orders-list-empty-body' ) ),
				array_merge( $this->item( 'memberships', 'woocommerce-memberships' ), array( 'context' => array( 'products-list-empty-body', 'product-edit-meta-tab-body' ) ) ),
				array_merge( $this->item( 'deposits', 'woocommerce-deposits' ), array( 'show-if-active' => array( 'woocommerce-bookings' ) ) ),
				array_merge( $this->item( 'gifting', 'gifting-for-subscriptions' ), array( 'show-if-active' => array( 'woocommerce-subscriptions' ) ) ),
				array_merge( $this->item( 'untitled', 'plugin-untitled' ), array( 'title' => '' ) ),
				array_merge( $this->item( 'bad-url', 'plugin-bad-url' ), array( 'url' => 'javascript:alert(1)' ) ),
			)
		);
		update_user_meta( get_current_user_id(), 'wc_marketplace_suggestions_dismissed_suggestions', array( 'dismissed' ) );
	}

	/**
	 * Restore the request query vars.
	 */
	public function tearDown(): void {
		$_GET = $this->original_get;
		parent::tearDown();
	}

	/**
	 * @testdox Should show the product tab and list empty states in any site language, and the English-only surfaces in English only.
	 *
	 * @testWith ["en_US", true]
	 *           ["pt_PT", false]
	 *
	 * @param string $locale       Site language.
	 * @param bool   $english_only Whether allow_suggestions() should allow it.
	 */
	public function test_feed_suggestions_follow_any_site_language( string $locale, bool $english_only ): void {
		add_filter(
			'locale',
			function () use ( $locale ) {
				return $locale;
			}
		);

		remove_all_filters( 'woocommerce_product_data_tabs' );
		WC_Marketplace_Suggestions::init();

		$this->assertNotFalse( has_filter( 'woocommerce_product_data_tabs', array( WC_Marketplace_Suggestions::class, 'product_data_tabs' ) ) );
		$this->assertTrue( WC_Marketplace_Suggestions::show_suggestions_for_screen( 'product' ) );
		$this->assertSame( $english_only, WC_Marketplace_Suggestions::allow_suggestions() );
	}

	/**
	 * @testdox Should request suggestions in the site language.
	 */
	public function test_requests_suggestions_in_site_language(): void {
		$this->set_site_language( 'pt_PT' );
		$requested_url = '';
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( &$requested_url ) {
				$requested_url = $url;
				return new WP_Error( 'http_request_failed' );
			},
			10,
			3
		);

		WC_Marketplace_Updater::update_marketplace_suggestions();

		parse_str( (string) wp_parse_url( $requested_url, PHP_URL_QUERY ), $query );
		$this->assertSame( array( 'locale' => 'pt_PT' ), $query );
		$this->assertSame( 'pt_PT', get_option( 'woocommerce_marketplace_suggestions' )['locale'] );
	}

	/**
	 * @testdox Should queue an update of a fresh feed right away when it is in another language than the site, even with a retry pending.
	 *
	 * @testWith [null, "en_US", false, null]
	 *           [null, "pt_PT", true, "now"]
	 *           ["pt_PT", "pt_PT", true, "later"]
	 *           ["pt_PT", "pt_PT", false, null]
	 *
	 * @param string|null $feed_locale   Locale stored with the feed, null for feeds stored before it was recorded.
	 * @param string      $site_locale   Site language.
	 * @param bool        $retry_pending Whether a retry is scheduled a day out.
	 * @param string|null $next_update   When the next update runs: now, later, or null for none.
	 */
	public function test_queues_update_when_feed_language_differs( ?string $feed_locale, string $site_locale, bool $retry_pending, ?string $next_update ): void {
		$this->set_site_language( $site_locale );
		if ( $feed_locale ) {
			update_option( 'woocommerce_marketplace_suggestions', array_merge( get_option( 'woocommerce_marketplace_suggestions' ), array( 'locale' => $feed_locale ) ) );
		}
		if ( $retry_pending ) {
			WC_Marketplace_Updater::retry();
		}

		WC_Marketplace_Suggestions::get_suggestions_api_data();

		$next = WC()->queue()->get_next( 'woocommerce_update_marketplace_suggestions' );
		$when = $next ? ( $next->getTimestamp() > time() + HOUR_IN_SECONDS ? 'later' : 'now' ) : null;
		$this->assertSame( $next_update, $when );
	}

	/**
	 * @testdox Should return items for the context, skipping dismissed ones, active plugins, unmet show-if-active rules and items without a title or valid URL.
	 */
	public function test_filters_suggestions_for_context(): void {
		$slugs = array_column( $this->get_products_list_suggestions(), 'slug' );

		$this->assertSame( array( 'bookings', 'memberships', 'gifting' ), $slugs );
	}

	/**
	 * @testdox Should treat network-activated plugins as active.
	 */
	public function test_treats_network_activated_plugins_as_active(): void {
		update_site_option( 'active_sitewide_plugins', array( 'woocommerce-bookings/woocommerce-bookings.php' => time() ) );

		$slugs = array_column( $this->get_products_list_suggestions(), 'slug' );

		$this->assertSame( array( 'memberships', 'deposits', 'gifting' ), $slugs );
	}

	/**
	 * @testdox Should cap results at a recommendations-count between 1 and 50, and at 5 otherwise.
	 *
	 * @testWith [1, 1]
	 *           [51, 5]
	 *
	 * @param int $count    Feed recommendations-count.
	 * @param int $expected Expected number of suggestions.
	 */
	public function test_caps_at_recommendations_count( int $count, int $expected ): void {
		$items = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$items[] = $this->item( "item-$i", "plugin-$i" );
		}
		$this->set_feed( $items, $count );

		$this->assertCount( $expected, $this->get_products_list_suggestions() );
	}

	/**
	 * @testdox Should add the setting on the add products page reached from the products list.
	 */
	public function test_adds_setting_from_products_list(): void {
		$this->assertSame(
			array(
				'slug'     => 'bookings',
				'product'  => 'woocommerce-bookings',
				'title'    => 'bookings',
				'copy'     => 'Copy.',
				'icon'     => 'https://woocommerce.com/icon.png',
				'url'      => 'https://woocommerce.com/products/woocommerce-bookings/',
				'promoted' => '',
			),
			$this->get_products_list_suggestions()[0]
		);
	}

	/**
	 * @testdox Should leave settings unchanged when the page wasn't reached from the products list.
	 */
	public function test_leaves_settings_on_other_pages(): void {
		$_GET = array(
			'page' => 'wc-admin',
			'path' => '/add-product',
		);

		$this->assertSame( array(), WC_Marketplace_Suggestions::add_products_list_empty_suggestions_setting( array() ) );
	}

	/**
	 * Get the productsListEmptySuggestions setting as added on the add products page reached from the products list.
	 *
	 * @return array[]
	 */
	private function get_products_list_suggestions(): array {
		$_GET = array(
			'page' => 'wc-admin',
			'path' => '/add-product',
			'from' => 'products-list',
		);

		return WC_Marketplace_Suggestions::add_products_list_empty_suggestions_setting( array() )['productsListEmptySuggestions'];
	}

	/**
	 * Store a feed in the suggestions option, marked fresh so no update gets queued.
	 *
	 * @param array $items Feed items.
	 * @param int   $count Feed recommendations-count.
	 */
	private function set_feed( array $items, int $count = 5 ): void {
		update_option(
			'woocommerce_marketplace_suggestions',
			array(
				'suggestions' => array_merge( array( array( 'recommendations-count' => $count ) ), $items ),
				'updated'     => time(),
			)
		);
	}

	/**
	 * Change the site language, allowing locales without an installed language pack.
	 *
	 * @param string $locale Locale.
	 */
	private function set_site_language( string $locale ): void {
		add_filter(
			'sanitize_option_WPLANG',
			function ( $value, $option, $original_value ) {
				return $original_value;
			},
			10,
			3
		);
		update_option( 'WPLANG', $locale );
	}

	/**
	 * Build a products-list-empty-body feed item.
	 *
	 * @param string $slug    Suggestion slug.
	 * @param string $product Plugin slug.
	 * @return array
	 */
	private function item( string $slug, string $product ): array {
		return array(
			'slug'    => $slug,
			'context' => 'products-list-empty-body',
			'product' => $product,
			'title'   => $slug,
			'copy'    => 'Copy.',
			'icon'    => 'https://woocommerce.com/icon.png',
			'url'     => 'https://woocommerce.com/products/' . $product . '/',
		);
	}
}
