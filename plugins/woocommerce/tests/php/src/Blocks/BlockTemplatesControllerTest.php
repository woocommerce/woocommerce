<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks;

use Automattic\WooCommerce\Blocks\BlockTemplatesController;
use Automattic\WooCommerce\Blocks\Utils\BlockTemplateUtils;
use WC_Unit_Test_Case;

/**
 * Tests for the BlockTemplatesController class.
 */
class BlockTemplatesControllerTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var BlockTemplatesController
	 */
	private $sut;

	/**
	 * Post IDs created during a test.
	 *
	 * @var int[]
	 */
	private $created_template_part_ids = array();

	/**
	 * Active theme before each test, restored in tearDown.
	 *
	 * @var string
	 */
	private $original_theme;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_theme = get_stylesheet();
		switch_theme( 'twentytwentyfour' );
		$this->sut = new BlockTemplatesController();
		$this->flush_block_template_caches();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		foreach ( $this->created_template_part_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->created_template_part_ids = array();
		$this->flush_block_template_caches();
		switch_theme( $this->original_theme );
		parent::tearDown();
	}

	/**
	 * @testdox Should not prepend customised WooCommerce template parts when querying by wp_id.
	 */
	public function test_wp_id_query_does_not_prepend_unrelated_woo_templates(): void {
		$woo_template_part   = $this->create_template_part( 'woo-custom-template-part' . uniqid(), BlockTemplateUtils::PLUGIN_SLUG );
		$theme_template_part = $this->create_template_part( 'theme-custom-template-part' . uniqid(), get_stylesheet() );
		$this->flush_block_template_caches();

		$new_template = BlockTemplateUtils::build_template_result_from_post( $theme_template_part );
		$result       = $this->sut->add_db_templates_with_woo_slug(
			array( $new_template ),
			array( 'wp_id' => $theme_template_part->ID ),
			'wp_template_part'
		);

		$this->assertNotEmpty( $result, 'A wp_id query should return the requested template part.' );
		$this->assertSame(
			$theme_template_part->ID,
			(int) $result[0]->wp_id,
			'create_item uses the first result as the created template part.'
		);

		foreach ( $result as $template ) {
			$this->assertSame(
				$theme_template_part->ID,
				(int) ( $template->wp_id ?? 0 ),
				'A wp_id query must not include unrelated WooCommerce templates.'
			);
		}

		$this->assertNotContains(
			$woo_template_part->post_name,
			array_column( $result, 'slug' ),
			'Customised WooCommerce template parts must not leak into wp_id queries for other parts.'
		);
	}

	/**
	 * @testdox Should still return a customised WooCommerce template part when queried by its own wp_id.
	 */
	public function test_wp_id_query_returns_matching_customised_woo_template(): void {
		$woo_template_part = $this->create_template_part( 'woo-custom-template-part' . uniqid(), BlockTemplateUtils::PLUGIN_SLUG );
		$this->create_template_part( 'other-woo-custom-template-part' . uniqid(), BlockTemplateUtils::PLUGIN_SLUG );
		$this->flush_block_template_caches();

		$result = $this->sut->add_db_templates_with_woo_slug(
			array(),
			array( 'wp_id' => $woo_template_part->ID ),
			'wp_template_part'
		);

		$this->assertNotEmpty( $result, 'Customised WooCommerce template parts must remain findable by wp_id.' );
		$this->assertSame(
			$woo_template_part->ID,
			(int) $result[0]->wp_id,
			'The matching customised WooCommerce template part should be returned first.'
		);

		foreach ( $result as $template ) {
			$this->assertSame(
				$woo_template_part->ID,
				(int) ( $template->wp_id ?? 0 ),
				'A wp_id query must not include other customised WooCommerce templates.'
			);
		}
	}

	/**
	 * @testdox Should still include customised WooCommerce template parts when the query has no wp_id.
	 */
	public function test_query_without_wp_id_includes_customised_woo_templates(): void {
		$woo_template_part = $this->create_template_part( 'woo-custom-template-part' . uniqid(), BlockTemplateUtils::PLUGIN_SLUG );
		$this->flush_block_template_caches();

		$result = $this->sut->add_db_templates_with_woo_slug( array(), array(), 'wp_template_part' );

		$this->assertContains(
			$woo_template_part->post_name,
			array_column( $result, 'slug' ),
			'Unfiltered queries should still surface customised WooCommerce template parts.'
		);
	}

	/**
	 * Creates a template part post attributed to a theme.
	 *
	 * @param string $slug          Post slug.
	 * @param string $theme         Theme term name.
	 * @return \WP_Post
	 */
	private function create_template_part( string $slug, string $theme ): \WP_Post {
		$term = get_term_by( 'name', $theme, 'wp_theme', ARRAY_A );
		if ( ! $term ) {
			$term = wp_insert_term( $theme, 'wp_theme' );
		}

		$post_id = wp_insert_post(
			array(
				'post_name'    => $slug,
				'post_type'    => 'wp_template_part',
				'post_title'   => $slug,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->',
			)
		);

		wp_set_post_terms( $post_id, array( $term['term_id'] ), 'wp_theme' );
		$this->created_template_part_ids[] = $post_id;

		return get_post( $post_id );
	}

	/**
	 * @testdox WooCommerce template part is resolvable through get_block_template.
	 */
	public function test_woocommerce_template_part_renders_content(): void {
		$this->create_template_part( 'test-woo-part', BlockTemplateUtils::PLUGIN_SLUG );
		$this->flush_block_template_caches();

		$this->assertTrue( $this->sut->block_template_is_available( 'test-woo-part', 'wp_template_part' ), 'A customized template part should be available.' );
		$template_part = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//test-woo-part', 'wp_template_part' );
		$this->assertSame( '<!-- wp:paragraph --><p>Test</p><!-- /wp:paragraph -->', $template_part->content ?? null, 'Template part should contain the expected content.' );
	}

	/**
	 * @testdox Missing WooCommerce template part resolves to null.
	 */
	public function test_missing_woocommerce_template_part_resolves_to_null(): void {
		$template_part = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//non-existent-part-' . uniqid(), 'wp_template_part' );
		$this->assertNull( $template_part, 'Missing template part should resolve to null.' );
	}

	/**
	 * @testdox Shipped WooCommerce templates still resolve from files.
	 * @testWith ["checkout-header", "wp_template_part"]
	 *           ["single-product", "wp_template"]
	 *
	 * @param string $slug          Shipped template slug.
	 * @param string $template_type Template type.
	 */
	public function test_shipped_woocommerce_template_resolves( string $slug, string $template_type ): void {
		$this->sut->init();

		$this->assertTrue( $this->sut->block_template_is_available( $slug, $template_type ), 'The shipped template should be available.' );
		$template = get_block_template( BlockTemplateUtils::PLUGIN_SLUG . '//' . $slug, $template_type );

		$this->assertInstanceOf( \WP_Block_Template::class, $template, 'The shipped template should resolve.' );
		$this->assertSame( 'plugin', $template->source, 'The template should come from WooCommerce.' );
		$this->assertNotEmpty( $template->content, 'The shipped template should have content.' );
	}

	/**
	 * @testdox Template part slugs cannot read files outside the template parts directory.
	 */
	public function test_template_part_slug_cannot_escape_directory(): void {
		$slug = '../templates/single-product';
		$id   = BlockTemplateUtils::PLUGIN_SLUG . '//' . $slug;

		$this->assertFileExists( BlockTemplateUtils::get_templates_directory( 'wp_template_part' ) . '/' . $slug . '.html', 'The target outside the parts directory must exist.' );
		$this->assertNull( $this->sut->get_block_file_template( null, $id, 'wp_template_part' ), 'An invalid slug must not return a file template.' );
		$this->assertNull( get_block_template( $id, 'wp_template_part' ), 'An invalid slug must not resolve through WordPress.' );
	}

	/**
	 * @testdox BC filters (render_block_data, render_block, render_block_core/template-part) fire for WooCommerce template parts.
	 */
	public function test_bc_filters_fire_for_woocommerce_template_part(): void {
		$this->sut->init();

		$this->create_template_part( 'test-filtered-part', BlockTemplateUtils::PLUGIN_SLUG );
		$this->flush_block_template_caches();

		$block_filter  = static fn( $block ) => array_merge_recursive( $block, ( 'core/template-part' === ( $block['blockName'] ?? null ) ? array( 'attrs' => array( 'className' => 'injected-by-filter' ) ) : array() ) );
		$output_filter = static fn( $content, $block ) => $content . ( 'core/template-part' === ( $block['blockName'] ?? null ) ? '<!-- filtered -->' : '' );
		add_filter( 'render_block_data', $block_filter, 10, 1 );
		add_filter( 'render_block', $output_filter, 10, 2 );
		add_filter( 'render_block_core/template-part', $output_filter, 10, 2 );

		$parsed_block = array(
			'blockName' => 'core/template-part',
			'attrs'     => array(
				'theme'   => 'woocommerce/woocommerce',
				'slug'    => 'test-filtered-part',
				'tagName' => 'span',
			),
		);
		$result       = $this->sut->pre_render_woocommerce_template_part( null, $parsed_block );

		remove_filter( 'render_block_data', $block_filter, 10 );
		remove_filter( 'render_block', $output_filter, 10 );
		remove_filter( 'render_block_core/template-part', $output_filter, 10 );

		$expected = '<span class="injected-by-filter wp-block-template-part"><p class="wp-block-paragraph">Test</p></span><!-- filtered --><!-- filtered -->';
		$this->assertSame( $expected, $result, 'render_block_data, render_block, and render_block_core/template-part filter output should all be included.' );
	}

	/**
	 * @testdox WooCommerce template part with className renders it in the wrapper.
	 */
	public function test_woocommerce_template_part_renders_classname_in_wrapper(): void {
		$this->sut->init();

		$this->create_template_part( 'test-classed-part', BlockTemplateUtils::PLUGIN_SLUG );
		$this->flush_block_template_caches();

		$markup = '<!-- wp:template-part {"slug":"test-classed-part","theme":"woocommerce/woocommerce","className":"my-custom-class"} /-->';
		$output = do_blocks( $markup );

		$expected = '<div class="my-custom-class wp-block-template-part"><p class="wp-block-paragraph">Test</p></div>';
		$this->assertSame( $expected, $output, 'Custom className should appear in the rendered wrapper.' );
	}

	/**
	 * Clears template ID caches so newly created posts are visible.
	 */
	private function flush_block_template_caches(): void {
		wp_cache_delete( 'wp_template-ids', 'woocommerce_blocks' );
		wp_cache_delete( 'wp_template_part-ids', 'woocommerce_blocks' );
	}
}
