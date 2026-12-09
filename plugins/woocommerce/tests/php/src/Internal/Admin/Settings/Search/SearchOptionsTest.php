<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Enums\SettingsSearchFilterLinks;
use Automattic\WooCommerce\Enums\SettingsSearchLayout;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use WC_Unit_Test_Case;

/**
 * Tests for the SearchOptions class.
 */
class SearchOptionsTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var SearchOptions
	 */
	private $sut;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new SearchOptions();
	}

	/**
	 * @testdox Should give the behavior of the search before it had options when nothing is saved.
	 */
	public function test_defaults(): void {
		$this->assertSame( 6, $this->sut->get_preview_results() );
		$this->assertSame( 10, $this->sut->get_per_page() );
		$this->assertSame( SettingsSearchFilterLinks::BY_TAB, $this->sut->get_filter_links() );
		$this->assertSame( SettingsSearchLayout::FLAT_LIST, $this->sut->get_layout() );
		$this->assertTrue( $this->sut->is_highlight_enabled() );
		$this->assertTrue( $this->sut->are_result_marks_enabled() );
		$this->assertTrue( $this->sut->are_badges_enabled() );
		$this->assertTrue( $this->sut->are_network_requests_allowed() );
		$this->assertTrue( $this->sut->is_shortcut_enabled() );
		$this->assertTrue( $this->sut->is_preview_enabled() );
		$this->assertFalse( $this->sut->are_source_badges_enabled() );
		$this->assertSame( 5, $this->sut->get_recent_searches() );
	}

	/**
	 * @testdox Should return the saved values.
	 */
	public function test_saved_values(): void {
		update_option( SearchOptions::PREVIEW_RESULTS_OPTION, '3' );
		update_option( SearchOptions::PER_PAGE_OPTION, '25' );
		update_option( SearchOptions::FILTER_LINKS_OPTION, SettingsSearchFilterLinks::BY_KIND->value );
		update_option( SearchOptions::LAYOUT_OPTION, SettingsSearchLayout::GROUPED_BY_TAB->value );
		update_option( SearchOptions::HIGHLIGHT_OPTION, 'no' );
		update_option( SearchOptions::RESULT_MARKS_OPTION, 'no' );
		update_option( SearchOptions::BADGES_OPTION, 'no' );
		update_option( SearchOptions::SHORTCUT_OPTION, 'no' );
		update_option( SearchOptions::PREVIEW_OPTION, 'no' );
		update_option( SearchOptions::NETWORK_OPTION, 'no' );
		update_option( SearchOptions::SOURCE_BADGES_OPTION, 'yes' );
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '0' );

		$this->assertSame( 3, $this->sut->get_preview_results() );
		$this->assertSame( 25, $this->sut->get_per_page() );
		$this->assertSame( SettingsSearchFilterLinks::BY_KIND, $this->sut->get_filter_links() );
		$this->assertSame( SettingsSearchLayout::GROUPED_BY_TAB, $this->sut->get_layout() );
		$this->assertFalse( $this->sut->is_highlight_enabled() );
		$this->assertFalse( $this->sut->are_result_marks_enabled() );
		$this->assertFalse( $this->sut->are_badges_enabled() );
		$this->assertFalse( $this->sut->are_network_requests_allowed() );
		$this->assertFalse( $this->sut->is_shortcut_enabled() );
		$this->assertFalse( $this->sut->is_preview_enabled() );
		$this->assertTrue( $this->sut->are_source_badges_enabled() );
		$this->assertSame( 0, $this->sut->get_recent_searches() );
	}

	/**
	 * @testdox Should keep the numbers within their limits and fall back to the defaults for values that make no sense.
	 */
	public function test_invalid_values(): void {
		update_option( SearchOptions::PREVIEW_RESULTS_OPTION, '500' );
		update_option( SearchOptions::PER_PAGE_OPTION, '0' );
		update_option( SearchOptions::FILTER_LINKS_OPTION, 'bogus' );
		update_option( SearchOptions::LAYOUT_OPTION, 'bogus' );
		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '-3' );

		$this->assertSame( SearchOptions::MAX_PREVIEW_RESULTS, $this->sut->get_preview_results() );
		$this->assertSame( 1, $this->sut->get_per_page() );
		$this->assertSame( SettingsSearchLayout::FLAT_LIST, $this->sut->get_layout() );
		$this->assertSame( SettingsSearchFilterLinks::BY_TAB, $this->sut->get_filter_links() );
		$this->assertSame( 0, $this->sut->get_recent_searches() );

		update_option( SearchOptions::RECENT_SEARCHES_OPTION, '500' );
		$this->assertSame( SearchOptions::MAX_RECENT_SEARCHES, $this->sut->get_recent_searches() );

		update_option( SearchOptions::PER_PAGE_OPTION, 'many' );
		$this->assertSame( SearchOptions::DEFAULT_PER_PAGE, $this->sut->get_per_page() );
	}

	/**
	 * @testdox Should add its section to the Advanced tab only when the settings search feature is enabled.
	 */
	public function test_section(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		$this->assertArrayNotHasKey( SearchOptions::SECTION_ID, $this->sut->handle_woocommerce_get_sections_advanced( array() ) );
		$this->assertSame( array(), $this->sut->handle_woocommerce_get_settings_advanced( array(), SearchOptions::SECTION_ID ) );

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		$this->assertArrayHasKey( SearchOptions::SECTION_ID, $this->sut->handle_woocommerce_get_sections_advanced( array() ) );

		$ids = array_column( $this->sut->handle_woocommerce_get_settings_advanced( array(), SearchOptions::SECTION_ID ), 'id' );
		$this->assertContains( SearchOptions::NETWORK_OPTION, $ids );
		$this->assertSame( array( 'other' ), $this->sut->handle_woocommerce_get_settings_advanced( array( 'other' ), 'features' ) );
	}
}
