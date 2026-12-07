<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderRegistry;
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
		unset( $_GET['page'], $_GET['tab'], $_GET[ SearchEntries::SEARCH_ARG ] );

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
		$registry->init( new SearchOptions(), $cache );

		$search = new SettingsSearch();
		$search->init( new SettingsPagesCrawler(), new SettingsApiCrawler(), $registry, $cache );
		return $search;
	}

	/**
	 * Create the class to test.
	 *
	 * @param SettingsSearch $search The search service to use.
	 * @return SettingsSearchUI
	 */
	private function create_sut( SettingsSearch $search ): SettingsSearchUI {
		$sut = new SettingsSearchUI();
		$sut->init( $search, new SearchOptions() );
		return $sut;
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
