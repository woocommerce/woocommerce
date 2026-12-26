<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WP_Theme_JSON_Data;

/**
 * Tests for the CatalogSorting block type
 */
class CatalogSorting extends \WP_UnitTestCase {
	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// Create a test product and set up loop.
		$temp_product = \WC_Helper_Product::create_simple_product();
		$temp_product->set_name( 'Test Product' );
		$temp_product->save();

		wc_setup_loop();
		wc_set_loop_prop( 'is_paginated', true );
		wc_set_loop_prop( 'total', 1 );
		wc_set_loop_prop( 'per_page', 1 );
		wc_set_loop_prop( 'current_page', 1 );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		\WP_Theme_JSON_Resolver::clean_cached_data();
		parent::tearDown();
	}

	/**
	 * Get the merged global styles font size for the Catalog Sorting block.
	 *
	 * @return string|null
	 */
	private function get_block_styles_font_size(): ?string {
		\WP_Theme_JSON_Resolver::clean_cached_data();
		$data = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
		return $data['styles']['blocks']['woocommerce/catalog-sorting']['typography']['fontSize'] ?? null;
	}

	/**
	 * @testdox Should not add a default font size class.
	 */
	public function test_catalog_sorting_has_no_default_font_size_class() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting /-->' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'The default font size should not be added as a class.' );
	}

	/**
	 * @testdox Should provide the small default font size through the block styles.
	 */
	public function test_default_font_size_comes_from_block_styles() {
		$this->assertSame( 'var(--wp--preset--font-size--small)', $this->get_block_styles_font_size(), 'The block styles should default to the small font size.' );
	}

	/**
	 * @testdox Should let a theme.json font size replace the default.
	 */
	public function test_theme_font_size_replaces_default() {
		add_filter(
			'wp_theme_json_data_user',
			function ( $theme_json ) {
				$data = $theme_json->get_data();
				$data['styles']['blocks']['woocommerce/catalog-sorting']['typography']['fontSize'] = 'var(--wp--preset--font-size--large)';
				return new WP_Theme_JSON_Data( $data, 'user' );
			}
		);
		$this->assertSame( 'var(--wp--preset--font-size--large)', $this->get_block_styles_font_size(), 'The theme.json font size should replace the default.' );
	}

	/**
	 * @testdox Should apply a preset font size saved on the block.
	 */
	public function test_block_preset_font_size() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting {"fontSize":"x-large"} /-->' );
		$this->assertStringContainsString( 'has-x-large-font-size', $markup, 'Block preset font size should be applied.' );
	}

	/**
	 * @testdox Should apply a custom font size set on the block.
	 */
	public function test_block_custom_font_size() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting {"style":{"typography":{"fontSize":"2rem"}}} /-->' );
		$this->assertMatchesRegularExpression( '/font-size:[^;"]*2rem/', $markup, 'Custom font size should be applied as inline style.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'The default small class should not be added.' );
	}

	/**
	 * Tests that Interactivity API directive is added to the form element.
	 */
	public function test_form_has_interactive_directive() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting /-->' );
		$this->assertStringContainsString( 'data-wp-interactive="woocommerce/catalog-sorting"', $markup, 'Form should have data-wp-interactive directive.' );
	}

	/**
	 * Tests that form submit prevention directive is added to the form element.
	 */
	public function test_form_has_submit_prevention_directive() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting /-->' );
		$this->assertStringContainsString( 'data-wp-on--submit="actions.preventSubmit"', $markup, 'Form should have submit prevention directive.' );
	}

	/**
	 * Tests that change handler directive is added to the select element.
	 */
	public function test_select_has_change_handler_directive() {
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting /-->' );
		$this->assertStringContainsString( 'data-wp-on--change="actions.handleSortChange"', $markup, 'Select should have change handler directive.' );
	}

	/**
	 * Tests that the block renders without errors when no products exist.
	 */
	public function test_renders_empty_when_no_pagination() {
		wc_set_loop_prop( 'is_paginated', false );
		$markup = do_blocks( '<!-- wp:woocommerce/catalog-sorting /-->' );
		$this->assertEmpty( trim( $markup ), 'Block should not render when pagination is disabled.' );
	}
}
