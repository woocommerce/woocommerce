<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WP_Theme_JSON_Data;
use WP_UnitTestCase;

/**
 * Tests for the Breadcrumbs block type.
 */
class BreadcrumbsTest extends WP_UnitTestCase {

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		\WP_Theme_JSON_Resolver::clean_cached_data();
		parent::tearDown();
	}

	/**
	 * Render the Breadcrumbs block via do_blocks().
	 *
	 * @param string $attrs_json JSON object string for block attributes, e.g. '{"fontSize":"large"}'.
	 * @return string Rendered markup.
	 */
	private function render_breadcrumbs( string $attrs_json = '' ): string {
		$attrs = '' !== $attrs_json ? ' ' . $attrs_json : '';
		return do_blocks( "<!-- wp:woocommerce/breadcrumbs{$attrs} /-->" );
	}

	/**
	 * Inject a theme.json font size for the breadcrumbs block via user global styles.
	 *
	 * @param string $font_size CSS font-size value, e.g. var(--wp--preset--font-size--large).
	 */
	private function set_breadcrumbs_theme_font_size( string $font_size ): void {
		add_filter(
			'wp_theme_json_data_user',
			function ( $theme_json ) use ( $font_size ) {
				$data = $theme_json->get_data();
				$data['styles']['blocks']['woocommerce/breadcrumbs']['typography']['fontSize'] = $font_size;
				return new WP_Theme_JSON_Data( $data, 'user' );
			}
		);
		\WP_Theme_JSON_Resolver::clean_cached_data();
	}

	/**
	 * Get the merged global styles font size for the Breadcrumbs block.
	 *
	 * @return string|null
	 */
	private function get_block_styles_font_size(): ?string {
		\WP_Theme_JSON_Resolver::clean_cached_data();
		$data = \WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data();
		return $data['styles']['blocks']['woocommerce/breadcrumbs']['typography']['fontSize'] ?? null;
	}

	/**
	 * @testdox Should render the default wrapper with base classes and no default font size class.
	 */
	public function test_default_wrapper_has_base_classes(): void {
		$markup = $this->render_breadcrumbs();

		$this->assertStringContainsString( 'wc-block-breadcrumbs', $markup, 'Wrapper should include the block class.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'The default font size should not be added as a class.' );
		$this->assertStringContainsString( 'alignwide', $markup, 'Default align from block.json should be wide.' );
	}

	/**
	 * @testdox Should apply preset large font-size class and remove the default small class.
	 */
	public function test_preset_large_font_size(): void {
		$markup = $this->render_breadcrumbs( '{"fontSize":"large"}' );

		$this->assertStringContainsString( 'has-large-font-size', $markup, 'Preset large font size class should be present.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'Default small font size class should be removed for large preset.' );
	}

	/**
	 * @testdox Should keep has-small-font-size when preset font size is small.
	 */
	public function test_preset_small_font_size(): void {
		$markup = $this->render_breadcrumbs( '{"fontSize":"small"}' );

		$this->assertStringContainsString( 'has-small-font-size', $markup, 'Preset small font size class should be present.' );
	}

	/**
	 * @testdox Should apply custom typography font-size inline style and remove the default small class.
	 */
	public function test_custom_typography_font_size(): void {
		$markup = $this->render_breadcrumbs( '{"style":{"typography":{"fontSize":"2rem"}}}' );

		// Fluid typography may render the size as clamp(..., 2rem), so only
		// require that 2rem appears within the font-size declaration itself.
		$this->assertMatchesRegularExpression( '/font-size:[^;"]*2rem/', $markup, 'Custom font size should be applied as inline style.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'Default small font size class should be removed for custom typography.' );
	}

	/**
	 * @testdox Should apply other styling attributes.
	 */
	public function test_align_full(): void {
		$markup = $this->render_breadcrumbs( '{"align":"full","textColor":"contrast"}' );

		$this->assertStringContainsString( 'alignfull', $markup, 'Full alignment class should be present.' );
		$this->assertStringContainsString( 'has-contrast-color', $markup, 'Text color class from palette slug should be present.' );
	}

	/**
	 * @testdox Should provide the small default font size through the block styles.
	 */
	public function test_default_font_size_comes_from_block_styles(): void {

		$this->assertSame( 'var(--wp--preset--font-size--small)', $this->get_block_styles_font_size(), 'The block styles should default to the small font size.' );
	}

	/**
	 * @testdox Should let a theme.json font size replace the default.
	 */
	public function test_theme_font_size_replaces_default(): void {
		$this->set_breadcrumbs_theme_font_size( 'var(--wp--preset--font-size--large)' );

		$this->assertSame( 'var(--wp--preset--font-size--large)', $this->get_block_styles_font_size(), 'The theme.json font size should replace the default.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $this->render_breadcrumbs(), 'The default small class should not be added.' );
	}

	/**
	 * @testdox Should apply preset font-size class when theme font size is also set.
	 */
	public function test_preset_font_size_with_theme_override(): void {
		$this->set_breadcrumbs_theme_font_size( 'var(--wp--preset--font-size--large)' );

		$markup = $this->render_breadcrumbs( '{"fontSize":"small"}' );

		$this->assertStringContainsString( 'has-font-size', $markup, 'Preset small font size should add the has-font-size class.' );
		$this->assertStringContainsString( 'has-small-font-size', $markup, 'Breadcrumbs block font size should take priority over theme font size.' );
		$this->assertStringNotContainsString( 'has-large-font-size', $markup, 'Theme large font size should not be applied.' );
	}

	/**
	 * @testdox Should apply custom typography font size and remove default small class when theme font size is also set.
	 */
	public function test_custom_typography_takes_precedence_over_theme(): void {
		$this->set_breadcrumbs_theme_font_size( 'var(--wp--preset--font-size--large)' );

		$markup = $this->render_breadcrumbs( '{"style":{"typography":{"fontSize":"3rem"}}}' );

		$this->assertStringContainsString( 'font-size:', $markup, 'Custom typography font size should be applied as inline style.' );
		$this->assertStringContainsString( '3rem', $markup, 'Custom typography value should appear in the rendered style.' );
		$this->assertStringNotContainsString( 'has-small-font-size', $markup, 'Custom typography should remove the default small class.' );
		$this->assertStringNotContainsString( 'has-large-font-size', $markup, 'Theme large font size should not be applied.' );
	}
}
