<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\RecentSearches;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsApiCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsPagesCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearchUI;
use WC_Unit_Test_Case;

/**
 * Tests for the SettingsSearchUI class.
 */
class SettingsSearchUITest extends WC_Unit_Test_Case {

	private const TABS = array(
		'general'  => 'General',
		'advanced' => 'Advanced',
	);

	/**
	 * The System Under Test.
	 *
	 * @var SettingsSearchUI
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);
		add_action(
			'woocommerce_settings_search_register_providers',
			function ( $registry ) {
				$registry->register(
					'my-plugin',
					function () {
						return array(
							array(
								'id'          => 'flux_capacitor',
								'tab'         => 'advanced',
								'title'       => 'Flux & "capacitor"',
								'description' => 'Needs 1.21 > gigawatts',
							),
							array(
								'id'       => 'warp_core',
								'tab'      => 'advanced',
								'section'  => 'keys',
								'title'    => 'Warp core',
								'url'      => admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks&wc_settings_highlight=warp_core' ),
								'selector' => '#warp-core',
							),
						);
					}
				);
			}
		);

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['page'] = 'wc-settings';

		$this->sut = $this->create_sut( $this->create_search() );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		unset( $_GET['page'], $_GET['tab'], $_GET['section'], $_GET[ SearchEntries::SEARCH_ARG ], $_GET[ SearchEntries::HIGHLIGHT_ARG ] );

		parent::tearDown();
	}

	/**
	 * Create a search service that doesn't share collected entries with other tests.
	 *
	 * @return SettingsSearch
	 */
	private function create_search(): SettingsSearch {
		$registry = new SearchProviderRegistry();
		$cache    = new SearchCache();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );

		$search = new SettingsSearch();
		$search->init( new SettingsPagesCrawler(), new SettingsApiCrawler(), $providers, $cache );
		return $search;
	}

	/**
	 * Create the class to test.
	 *
	 * @param SettingsSearch $search The search service to use.
	 * @return SettingsSearchUI
	 */
	private function create_sut( SettingsSearch $search ): SettingsSearchUI {
		$sut    = new SettingsSearchUI();
		$recent = new RecentSearches();
		$recent->init( new SearchOptions() );
		$sut->init( $search, new SearchOptions(), $recent );
		return $sut;
	}

	/**
	 * @testdox Should give the selector of a provider's item to the screen that its link opens, not to the one it is listed under.
	 */
	public function test_selector_follows_the_link_of_the_item(): void {
		$get_hints = new \ReflectionMethod( $this->sut, 'get_highlight_hints' );
		$get_hints->setAccessible( true );
		$_GET['tab']                          = 'advanced';
		$_GET[ SearchEntries::HIGHLIGHT_ARG ] = 'warp_core';

		$_GET['section'] = 'webhooks';
		$opened          = $get_hints->invoke( $this->sut );
		$_GET['section'] = 'keys';
		$listed          = $get_hints->invoke( $this->sut );

		$this->assertSame( '#warp-core', $opened['selector'] );
		$this->assertSame( '', $listed['selector'] );
	}

	/**
	 * @testdox Should not mark the searched text in the results screen when the marks are turned off.
	 */
	public function test_results_screen_without_marks(): void {
		update_option( SearchOptions::RESULT_MARKS_OPTION, 'no' );
		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';

		$found = (string) $this->sut->get_results_screen( self::TABS );

		$this->assertStringContainsString( 'Flux &amp; &quot;capacitor&quot;', $found );
		$this->assertStringNotContainsString( '<mark>', $found );
	}

	/**
	 * @testdox Should escape the searched text and the texts of the results in the results screen.
	 */
	public function test_results_screen_escapes_texts(): void {
		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';
		$found                             = (string) $this->sut->get_results_screen( self::TABS );

		$_GET[ SearchEntries::SEARCH_ARG ] = 'zzyzx "a" & b';
		$not_found                         = (string) $this->sut->get_results_screen( self::TABS );

		$this->assertStringContainsString( '<mark>Flux</mark> &amp; &quot;capacitor&quot;', $found );
		$this->assertStringContainsString( 'Needs 1.21 &gt; gigawatts', $found );
		$this->assertStringContainsString( 'Search results for: “zzyzx &quot;a&quot; &amp; b”', $not_found );
		$this->assertStringNotContainsString( '"a" & b', $not_found );
	}

	/**
	 * @testdox Should show the name of the plugin of a result only when the option is on.
	 */
	public function test_plugin_badge(): void {
		$search                            = new class() extends SettingsSearch {
			/**
			 * Find one result from a plugin.
			 *
			 * @param string $query The text to search for.
			 * @param array  $args  Arguments.
			 * @return array
			 */
			public function search( string $query, array $args = array() ): array {
				$result = SearchEntries::create(
					array(
						'kind'       => 'item',
						'tab'        => 'advanced',
						'title'      => 'Flux capacitor',
						'url'        => admin_url( 'admin.php?page=wc-settings&tab=advanced' ),
						'breadcrumb' => array(
							array(
								'label' => 'Advanced',
								'url'   => '',
							),
						),
						'source'     => 'flux-capacitor',
					)
				);
				return array(
					'results'     => array(
						$result + array(
							'source_name' => SearchEntries::get_source_name( 'flux-capacitor' ),
							'highlights'  => array(),
							'matched'     => array( 'title' ),
						),
					),
					'total'       => 1,
					'total_pages' => 1,
					'page'        => 1,
					'per_page'    => 10,
					'tabs'        => array(),
					'kinds'       => array(),
					'fuzzy'       => false,
				);
			}
		};
		$sut                               = $this->create_sut( $search );
		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';

		$without = (string) $sut->get_results_screen( self::TABS );
		update_option( SearchOptions::SOURCE_BADGES_OPTION, 'yes' );
		$with = (string) $sut->get_results_screen( self::TABS );

		$this->assertStringNotContainsString( 'wc-settings-search-badge--source', $without );
		$this->assertStringContainsString( '<span class="wc-settings-search-badge wc-settings-search-badge--source">flux-capacitor</span>', $with );
	}

	/**
	 * @testdox Should suggest other searches that find something when a search finds nothing.
	 */
	public function test_recent_searches(): void {
		foreach ( array( 'flux', 'zzyzx', 'shipping' ) as $search ) {
			$_GET[ SearchEntries::SEARCH_ARG ] = $search;
			$this->sut->get_results_screen( self::TABS );
		}

		$_GET[ SearchEntries::SEARCH_ARG ] = 'qwxzy';
		$html                              = (string) $this->sut->get_results_screen( self::TABS );
		$_GET[ SearchEntries::SEARCH_ARG ] = 'shipping';
		$this->sut->get_results_screen( self::TABS );
		$_GET[ SearchEntries::SEARCH_ARG ] = 'zzyzx';
		$again                             = (string) $this->sut->get_results_screen( self::TABS );

		$this->assertSame( array( 'shipping', 'flux' ), $this->get_suggested_searches( $html ), 'Most recent first, and only searches that found something' );
		$this->assertStringContainsString( 'wc-settings-search-results__recent-footer', $html );
		$this->assertStringContainsString( 'name="action" value="' . SettingsSearchUI::CLEAR_RECENT_ACTION . '"', $html );
		$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( SettingsSearchUI::CLEAR_RECENT_ACTION ) . '"', $html );
		$this->assertSame( array( 'shipping', 'flux' ), $this->get_suggested_searches( $again ), 'The search on the screen is not suggested' );
	}

	/**
	 * Get the searches suggested in a results screen that found nothing.
	 *
	 * @param string $html The results screen.
	 * @return string[]
	 */
	private function get_suggested_searches( string $html ): array {
		$this->assertSame( 1, preg_match( '#<ul class="wc-settings-search-results__suggestions">(.*?)</ul>#s', $html, $list ), 'The suggestions are shown' );
		preg_match_all( '/wc_settings_search=([^"&]+)/', $list[1], $matches );

		return array_map( 'rawurldecode', $matches[1] );
	}

	/**
	 * @testdox Should clear the recent searches of the user and go back to the results screen.
	 */
	public function test_clear_recent_searches(): void {
		$recent = new RecentSearches();
		$recent->init( new SearchOptions() );
		$recent->add( 'tax' );
		$back                 = admin_url( 'admin.php?page=wc-settings&wc_settings_search=zzyzx' );
		$_POST['redirect_to'] = $back;
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsSearchUI::CLEAR_RECENT_ACTION );
		$location             = '';
		add_filter(
			'wp_redirect',
			function ( $url ) use ( &$location ) {
				$location = $url;
				throw new \RuntimeException( 'Redirected.' );
			}
		);

		try {
			$this->sut->handle_admin_post_clear_recent();
			$this->fail( 'Expected a redirect.' );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			unset( $_POST['redirect_to'], $_REQUEST['_wpnonce'] );
		}

		$this->assertSame( array(), $recent->get() );
		$this->assertSame( $back, $location );
	}

	/**
	 * @testdox Should not clear the recent searches without a valid nonce.
	 */
	public function test_clear_recent_searches_needs_a_nonce(): void {
		$this->assert_clear_refused( 'not-a-nonce' );
	}

	/**
	 * @testdox Should not clear the recent searches for a user who can't use the search, even with a valid nonce.
	 */
	public function test_clear_recent_searches_needs_the_capability(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assert_clear_refused( wp_create_nonce( SettingsSearchUI::CLEAR_RECENT_ACTION ) );
	}

	/**
	 * @testdox Should go back to the settings screen, not to another site, after clearing the recent searches.
	 */
	public function test_clear_recent_searches_stays_on_the_site(): void {
		$_POST['redirect_to'] = 'https://example.org/somewhere-else';
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsSearchUI::CLEAR_RECENT_ACTION );
		$location             = '';
		add_filter(
			'wp_redirect',
			function ( $url ) use ( &$location ) {
				$location = $url;
				throw new \RuntimeException( 'Redirected.' );
			}
		);

		try {
			$this->sut->handle_admin_post_clear_recent();
			$this->fail( 'Expected a redirect.' );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			unset( $_POST['redirect_to'], $_REQUEST['_wpnonce'] );
		}

		$this->assertSame( admin_url(), $location );
	}

	/**
	 * Assert that clearing the recent searches is refused, and that they are kept.
	 *
	 * @param string $nonce The nonce of the request.
	 */
	private function assert_clear_refused( string $nonce ): void {
		$recent = new RecentSearches();
		$recent->init( new SearchOptions() );
		$recent->add( 'tax' );
		$_REQUEST['_wpnonce'] = $nonce;

		try {
			$this->sut->handle_admin_post_clear_recent();
			$this->fail( 'Expected the request to be refused.' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		} finally {
			unset( $_REQUEST['_wpnonce'] );
		}

		$this->assertSame( array( 'tax' ), $recent->get() );
	}

	/**
	 * @testdox Should keep a search when a settings screen is opened from one of its results.
	 */
	public function test_opening_a_result_keeps_the_search(): void {
		$_GET['tab']                          = 'advanced';
		$_GET[ SearchEntries::SEARCH_ARG ]    = 'lost password';
		$_GET[ SearchEntries::HIGHLIGHT_ARG ] = 'woocommerce_myaccount_lost_password_endpoint';
		$recent                               = new RecentSearches();
		$recent->init( new SearchOptions() );

		try {
			$this->sut->handle_admin_enqueue_scripts();
		} finally {
			unset( $_GET[ SearchEntries::HIGHLIGHT_ARG ] );
		}

		$this->assertSame( array( 'lost password' ), $recent->get() );

		// Results that are tabs or sections have no setting to locate.
		$_GET['tab']                       = 'checkout';
		$_GET[ SearchEntries::SEARCH_ARG ] = 'payments';
		$this->sut->handle_admin_enqueue_scripts();

		$this->assertSame( array( 'payments', 'lost password' ), $recent->get() );

		// A link with any text in it doesn't add that text to the recent searches.
		$_GET[ SearchEntries::SEARCH_ARG ] = 'Call 555-0199 to win';
		$this->sut->handle_admin_enqueue_scripts();

		$this->assertSame( array( 'payments', 'lost password' ), $recent->get() );
	}

	/**
	 * Run an AJAX handler, which ends the request, keeping what it prints.
	 *
	 * @param callable $handler The handler.
	 * @return string What it printed.
	 */
	private function run_ending_handler( callable $handler ): string {
		$die_handler = function () {
			return function ( $message ) {
				throw new \WPDieException( is_scalar( $message ) ? esc_html( (string) $message ) : '' );
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();
		try {
			$handler();
			$this->fail( 'Expected the handler to end the request.' );
		} catch ( \WPDieException $e ) {
			unset( $e );
		} finally {
			$output = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}

		return $output;
	}

	/**
	 * @testdox Should collect the settings screens for other requests when the script of a settings screen asks for it.
	 */
	public function test_collect_request(): void {
		set_current_screen( 'woocommerce_page_wc-settings' );
		try {
			$search                  = $this->create_search();
			$sut                     = $this->create_sut( $search );
			$_REQUEST['_ajax_nonce'] = wp_create_nonce( SettingsSearchUI::COLLECT_ACTION );
			$before                  = $search->needs_collection();
			$output                  = $this->run_ending_handler( array( $sut, 'handle_wp_ajax_collect' ) );
			$after                   = $this->create_search()->needs_collection();
		} finally {
			unset( $_REQUEST['_ajax_nonce'] );
			set_current_screen( 'front' );
		}

		$this->assertTrue( $before );
		$this->assertFalse( $after );
		$this->assertSame( array( 'collected' => true ), json_decode( $output, true )['data'] ?? null );
	}

	/**
	 * @testdox Should refuse to collect for users who can't use the search, and without a valid nonce.
	 * @testWith ["customer", true]
	 *           ["administrator", false]
	 *
	 * @param string $role          Role of the user.
	 * @param bool   $is_nonce_valid Whether the request has a valid nonce.
	 */
	public function test_collect_request_refused( string $role, bool $is_nonce_valid ): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => $role ) ) );
		set_current_screen( 'woocommerce_page_wc-settings' );
		try {
			$_REQUEST['_ajax_nonce'] = $is_nonce_valid ? wp_create_nonce( SettingsSearchUI::COLLECT_ACTION ) : 'not-a-nonce';
			$this->run_ending_handler( array( $this->sut, 'handle_wp_ajax_collect' ) );
			$needs_collection = $this->create_search()->needs_collection();
		} finally {
			unset( $_REQUEST['_ajax_nonce'] );
			set_current_screen( 'front' );
		}

		$this->assertTrue( $needs_collection );
	}

	/**
	 * @testdox Should print nothing while building the results screen.
	 */
	public function test_results_screen_is_returned_not_printed(): void {
		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';

		ob_start();
		try {
			$html   = $this->sut->get_results_screen( self::TABS );
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$this->assertSame( '', $output );
		$this->assertStringContainsString( 'wc-settings-search-screen', (string) $html );
	}

	/**
	 * @testdox Should take a request as one for the results screen only with a search, without a tab, for a user who can manage WooCommerce and with the feature enabled.
	 */
	public function test_is_results_request(): void {
		$this->assertFalse( $this->sut->is_results_request(), 'Without a search' );

		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';
		$this->assertTrue( $this->sut->is_results_request() );

		$_GET['tab'] = 'advanced';
		$this->assertFalse( $this->sut->is_results_request(), 'With a tab the search text is only there to be marked' );
		unset( $_GET['tab'] );

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );
		$this->assertFalse( $this->sut->is_results_request(), 'For a user who can not manage WooCommerce' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		$this->assertFalse( $this->sut->is_results_request(), 'With the feature disabled' );
		$this->assertNull( $this->sut->get_results_screen( self::TABS ) );
	}

	/**
	 * @testdox Should return no results screen, print nothing and log the error when the search fails.
	 */
	public function test_results_screen_when_the_search_fails(): void {
		$failing = new class() extends SettingsSearch {
			/**
			 * Fail.
			 *
			 * @param string $query The text to search for.
			 * @param array  $args  Arguments.
			 * @throws \RuntimeException Always.
			 */
			public function search( string $query, array $args = array() ): array {
				throw new \RuntimeException( 'Search is broken.' );
			}
		};
		$sut     = $this->create_sut( $failing );
		$logged  = array();
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return null;
			}
		);
		$_GET[ SearchEntries::SEARCH_ARG ] = 'flux';

		ob_start();
		try {
			$html   = $sut->get_results_screen( self::TABS );
			$output = ob_get_contents();
		} finally {
			ob_end_clean();
		}

		$this->assertNull( $html );
		$this->assertSame( '', $output );
		$this->assertNotEmpty( $logged );
		$this->assertStringContainsString( 'RuntimeException: Search is broken.', $logged[0] );
	}
}
