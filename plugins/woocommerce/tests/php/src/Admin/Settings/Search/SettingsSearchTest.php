<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SettingsSearch;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchEntries;
use WC_Unit_Test_Case;

/**
 * Tests for the public SettingsSearch class.
 */
class SettingsSearchTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var SettingsSearch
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

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$this->sut = wc_get_container()->get( SettingsSearch::class );
	}

	/**
	 * @testdox Should be available from the WooCommerce container, and say whether the feature is enabled.
	 */
	public function test_is_enabled(): void {
		$this->assertInstanceOf( SettingsSearch::class, $this->sut );
		$this->assertTrue( SettingsSearch::is_enabled() );

		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		$this->assertFalse( SettingsSearch::is_enabled() );
	}

	/**
	 * @testdox Should search the settings screens for the current user.
	 */
	public function test_search(): void {
		$found = $this->sut->search( 'lost password', array( 'per_page' => 100 ) );

		$this->assertGreaterThan( 0, $found['total'] );
		$this->assertContains( 'woocommerce_myaccount_lost_password_endpoint', array_column( $found['results'], 'id' ) );
	}

	/**
	 * @testdox Should make what the search collected out of date.
	 */
	public function test_invalidate(): void {
		$generation = get_option( SearchCache::GENERATION_OPTION );

		$this->sut->invalidate();

		$this->assertNotSame( $generation, get_option( SearchCache::GENERATION_OPTION ) );
	}

	/**
	 * @testdox Should name the query arguments that the settings screens use for the search.
	 */
	public function test_query_arguments(): void {
		$this->assertSame( 'wc_settings_search', SettingsSearch::SEARCH_ARG );
		$this->assertSame( 'wc_settings_highlight', SettingsSearch::HIGHLIGHT_ARG );
		$this->assertSame( SettingsSearch::SEARCH_ARG, SearchEntries::SEARCH_ARG );
		$this->assertSame( SettingsSearch::HIGHLIGHT_ARG, SearchEntries::HIGHLIGHT_ARG );
	}
}
