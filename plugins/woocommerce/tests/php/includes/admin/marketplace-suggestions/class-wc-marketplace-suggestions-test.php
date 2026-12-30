<?php
declare( strict_types = 1 );

/**
 * Tests for WC_Marketplace_Suggestions.
 */
class WC_Marketplace_Suggestions_Test extends WC_Unit_Test_Case {

	/**
	 * Request query vars before the test, restored in tearDown().
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * Number of ExPlat assignment requests made in the test.
	 *
	 * @var int
	 */
	private $explat_requests = 0;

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
	 * Restore the request query vars, and reset the product tab test cookie, screen and cached variation.
	 */
	public function tearDown(): void {
		try {
			$_GET = $this->original_get;
			unset( $_COOKIE['tk_ai'] );
			$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the admin screen set in setUp().
			$this->set_product_tab_variation( null );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox Should leave users out of the product tab test, without an ExPlat request or backoff, when they aren't eligible.
	 *
	 * @testWith ["screen"]
	 *           ["tracking"]
	 *           ["site_locale"]
	 *           ["user_locale"]
	 *           ["suggestions"]
	 *           ["anon_id"]
	 *
	 * @param string $condition The eligibility condition that fails.
	 */
	public function test_product_tab_test_skips_ineligible_users( string $condition ): void {
		$this->set_up_product_tab_test( array( 'add_features' ) );
		switch ( $condition ) {
			case 'screen':
				set_current_screen( 'dashboard' );
				break;
			case 'tracking':
				update_option( 'woocommerce_allow_tracking', 'no' );
				break;
			case 'site_locale':
				$this->set_site_language( 'de_DE' );
				update_user_meta( get_current_user_id(), 'locale', 'en_US' );
				break;
			case 'user_locale':
				update_user_meta( get_current_user_id(), 'locale', 'de_DE' );
				break;
			case 'suggestions':
				update_option( 'woocommerce_show_marketplace_suggestions', 'no' );
				break;
			case 'anon_id':
				$_COOKIE['tk_ai'] = '';
				break;
		}

		$this->assertSame( 'none', $this->resolve_product_tab_variation() );
		$this->assertSame( 0, $this->explat_requests, 'ExPlat should not be called.' );
		$this->assertFalse( get_transient( 'wc_marketplace_product_tab_experiment_backoff' ) );
	}

	/**
	 * @testdox Should stop calling ExPlat at the product tab test end date.
	 *
	 * @testWith [-1, "add_features", 1]
	 *           [0, "none", 0]
	 *
	 * @param int    $offset    Seconds from the end date.
	 * @param string $expected  Expected variation.
	 * @param int    $requests  Expected ExPlat requests.
	 */
	public function test_product_tab_test_ends_at_end_date( int $offset, string $expected, int $requests ): void {
		$this->set_up_product_tab_test( array( 'add_features' ) );

		$this->assertSame( $expected, $this->resolve_product_tab_variation( strtotime( '2027-05-01T00:00:00Z' ) + $offset ) );
		$this->assertSame( $requests, $this->explat_requests );
	}

	/**
	 * @testdox Should return the assigned product tab variation, and control for unknown ones, without a backoff.
	 *
	 * @testWith ["add_features", "add_features"]
	 *           [null, "control"]
	 *           ["treatment", "control"]
	 *
	 * @param string|null $assigned Variation ExPlat returns, null for control.
	 * @param string      $expected Expected variation.
	 */
	public function test_product_tab_test_returns_assigned_variation( ?string $assigned, string $expected ): void {
		$this->set_up_product_tab_test( array( $assigned ) );

		$this->assertSame( $expected, $this->resolve_product_tab_variation() );
		$this->assertFalse( get_transient( 'wc_marketplace_product_tab_experiment_backoff' ) );
	}

	/**
	 * @testdox Should leave the user out of the test after a failed or throwing ExPlat request, and not call ExPlat again for an hour.
	 *
	 * @testWith ["error"]
	 *           ["exception"]
	 *
	 * @param string $failure How the request fails.
	 */
	public function test_product_tab_test_backs_off_after_failure( string $failure ): void {
		$this->set_up_product_tab_test( $failure );

		$this->assertSame( 'none', $this->resolve_product_tab_variation() );
		$this->assertSame( 'none', $this->resolve_product_tab_variation() );
		$this->assertSame( 1, $this->explat_requests, 'The second resolve should not call ExPlat.' );
		$timeout = (int) get_option( '_transient_timeout_wc_marketplace_product_tab_experiment_backoff' );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, $timeout, 5 );
	}

	/**
	 * @testdox Should label the product data tab per product tab variation.
	 *
	 * @testWith ["control", "Get more options", []]
	 *           ["add_features", "Add features", ["marketplace-suggestions-tab-test"]]
	 *           ["extensions", "Extensions", ["marketplace-suggestions-tab-test"]]
	 *
	 * @param string $variation Product tab variation.
	 * @param string $label     Expected tab label.
	 * @param array  $classes   Expected tab classes.
	 */
	public function test_product_data_tab_label_per_variation( string $variation, string $label, array $classes ): void {
		$this->set_product_tab_variation( $variation );

		$tab = WC_Marketplace_Suggestions::product_data_tabs( array() )['marketplace-suggestions'];

		$this->assertSame( $label, $tab['label'] );
		$this->assertSame( $classes, $tab['class'] );
	}

	/**
	 * @testdox Should send the treatment footer link to the in-app Marketplace, like the control footer.
	 */
	public function test_treatment_footer_links_to_in_app_marketplace(): void {
		$this->set_product_tab_variation( 'add_features' );

		ob_start();
		WC_Marketplace_Suggestions::product_data_panels();
		$tags  = new WP_HTML_Tag_Processor( ob_get_clean() );
		$hrefs = array();
		while ( $tags->next_tag( 'A' ) ) {
			$hrefs[ $tags->get_attribute( 'data-slug' ) ] = $tags->get_attribute( 'href' );
		}

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&tab=extensions&path=/extensions' ), $hrefs['product-edit-meta-tab-footer-browse-all'] ?? null );
		$this->assertStringStartsWith( 'https://woocommerce.com/product-category/woocommerce-extensions/', $hrefs['product-edit-empty-footer-browse-all'] ?? '' );
	}

	/**
	 * Resolve the product tab variation without the per-request cache.
	 *
	 * @param int|null $now Unix timestamp, defaults to a time while the test runs.
	 * @return string
	 */
	private function resolve_product_tab_variation( ?int $now = null ): string {
		$method = new ReflectionMethod( WC_Marketplace_Suggestions::class, 'resolve_product_tab_variation' );
		$method->setAccessible( true );

		return $method->invoke( null, $now ?? strtotime( '2027-01-15T00:00:00Z' ) );
	}

	/**
	 * Set the per-request product tab variation cache.
	 *
	 * @param string|null $variation Variation, or null to resolve it again.
	 */
	private function set_product_tab_variation( ?string $variation ): void {
		$property = new ReflectionProperty( WC_Marketplace_Suggestions::class, 'product_tab_variation' );
		$property->setAccessible( true );
		$property->setValue( null, $variation );
	}

	/**
	 * Make the user eligible for the product tab test, and mock the ExPlat assignment request and count calls.
	 *
	 * @param array|string $result Array with the assigned variation (null for control), or 'error' / 'exception'.
	 */
	private function set_up_product_tab_test( $result ): void {
		set_current_screen( 'product' );
		update_option( 'woocommerce_allow_tracking', 'yes' );
		$_COOKIE['tk_ai'] = 'anon-id';

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( $result ) {
				if ( false === strpos( $url, '/experiments/0.1.0/assignments/' ) ) {
					return $response;
				}
				++$this->explat_requests;
				if ( 'exception' === $result ) {
					throw new Exception( 'ExPlat failed.' );
				}
				if ( 'error' === $result ) {
					return new WP_Error( 'http_request_failed' );
				}
				return array(
					'body'     => wp_json_encode(
						array(
							'variations' => array( 'woocommerce_marketplace_product_edit_tab_202701' => $result[0] ),
							'ttl'        => 7200,
						)
					),
					'response' => array( 'code' => 200 ),
				);
			},
			10,
			3
		);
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
		$this->set_feed( array(), 5, $feed_locale );
		if ( $retry_pending ) {
			WC_Marketplace_Updater::retry();
		}

		WC_Marketplace_Suggestions::get_suggestions_api_data();

		$next = WC()->queue()->get_next( 'woocommerce_update_marketplace_suggestions' );
		$when = $next ? ( $next->getTimestamp() > time() ? 'later' : 'now' ) : null;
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
	 * @param array       $items  Feed items.
	 * @param int         $count  Feed recommendations-count.
	 * @param string|null $locale Locale the feed was requested in, null for feeds stored before it was recorded.
	 */
	private function set_feed( array $items, int $count = 5, ?string $locale = null ): void {
		$data = array(
			'suggestions' => array_merge( array( array( 'recommendations-count' => $count ) ), $items ),
			'updated'     => time(),
		);
		if ( $locale ) {
			$data['locale'] = $locale;
		}
		update_option( 'woocommerce_marketplace_suggestions', $data );
	}

	/**
	 * Change the site language, including locales without an installed language pack.
	 *
	 * @param string $locale Locale.
	 */
	private function set_site_language( string $locale ): void {
		add_filter( 'pre_option_WPLANG', static fn() => $locale );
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

	/**
	 * @testdox Should save one or several dismissed slugs in one request, keeping earlier ones and skipping duplicates.
	 *
	 * @testWith ["b", ["a", "b"]]
	 *           [["a", "b", "c"], ["a", "b", "c"]]
	 *
	 * @param string|array $slug     Posted slug value.
	 * @param array        $expected Dismissed slugs after the request.
	 */
	public function test_dismiss_handler_saves_posted_slugs( $slug, array $expected ): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		update_user_meta( $user_id, 'wc_marketplace_suggestions_dismissed_suggestions', array( 'a' ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'add_dismissed_marketplace_suggestion' );
		$_POST['slug']        = $slug;
		add_filter(
			'wp_die_handler',
			function () {
				return function () {
					throw new WPDieException();
				};
			}
		);

		try {
			WC_Marketplace_Suggestions::post_add_dismissed_suggestion_handler();
		} catch ( WPDieException $e ) {
			unset( $_REQUEST['_wpnonce'], $_POST['slug'] );
		}

		$this->assertSame( $expected, get_user_meta( $user_id, 'wc_marketplace_suggestions_dismissed_suggestions', true ) );
	}
}
