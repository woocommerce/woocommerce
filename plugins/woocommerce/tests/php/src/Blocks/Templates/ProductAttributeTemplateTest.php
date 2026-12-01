<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Templates;

use Automattic\WooCommerce\Blocks\BlockTemplatesRegistry;
use Automattic\WooCommerce\Blocks\Templates\ProductAttributeTemplate;
use Automattic\WooCommerce\Blocks\Templates\ProductCatalogTemplate;
use WC_Unit_Test_Case;

/**
 * Tests for the Products by Attribute editor fallback.
 */
class ProductAttributeTemplateTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ProductAttributeTemplate
	 */
	private $sut;

	/**
	 * Active theme before each test, restored in tearDown.
	 *
	 * @var string
	 */
	private $original_theme;

	/**
	 * Set up a block theme so Product Catalog can resolve.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_theme = get_stylesheet();
		switch_theme( 'twentytwentytwo' );

		$registry = wc_get_container()->get( BlockTemplatesRegistry::class );
		if ( ! \WP_Block_Templates_Registry::get_instance()->is_registered( 'woocommerce//' . ProductCatalogTemplate::SLUG ) ) {
			$registry->init();
		}

		$this->sut = new ProductAttributeTemplate();
	}

	/**
	 * Restore the theme. Template posts roll back with the test transaction.
	 */
	public function tearDown(): void {
		switch_theme( $this->original_theme );
		parent::tearDown();
	}

	/**
	 * @testdox Should use Product Catalog content when the editor reads the plugin attribute file.
	 */
	public function test_pre_get_block_file_template_uses_catalog_content(): void {
		$template = $this->plugin_attribute_template( 'Attribute file content' );

		$result = $this->sut->handle_pre_get_block_file_template(
			$template,
			get_stylesheet() . '//' . ProductAttributeTemplate::SLUG,
			'wp_template'
		);

		$this->assertSame( ProductAttributeTemplate::SLUG, $result->slug, 'The attribute template should keep its slug.' );
		$this->assertSame( $this->catalog_content(), $result->content, 'The file read should use Product Catalog content.' );
	}

	/**
	 * @testdox Should use Product Catalog content when the editor queries the plugin attribute template.
	 */
	public function test_get_block_templates_uses_catalog_content(): void {
		$template = $this->plugin_attribute_template( 'Attribute file content' );

		$result = $this->sut->handle_get_block_templates( array( $template ), array(), 'wp_template' );

		$this->assertSame( ProductAttributeTemplate::SLUG, $result[0]->slug, 'The attribute template should keep its slug.' );
		$this->assertSame( $this->catalog_content(), $result[0]->content, 'The template query should use Product Catalog content.' );
	}

	/**
	 * @testdox Should leave the plugin attribute template unchanged when one has been saved.
	 */
	public function test_hooks_skip_fallback_when_attribute_template_is_saved(): void {
		$this->create_attribute_template( 'Saved attribute template' );
		$template = $this->plugin_attribute_template( 'Attribute file content' );

		$file  = $this->sut->handle_pre_get_block_file_template(
			$template,
			get_stylesheet() . '//' . ProductAttributeTemplate::SLUG,
			'wp_template'
		);
		$query = $this->sut->handle_get_block_templates( array( $template ), array(), 'wp_template' );

		$this->assertSame( 'Attribute file content', $file->content, 'The file read should not replace a saved attribute template.' );
		$this->assertSame( 'Attribute file content', $query[0]->content, 'The template query should not replace a saved attribute template.' );
	}

	/**
	 * Build the plugin Products by Attribute template passed into the hooks.
	 *
	 * @param string $content Template content.
	 * @return \WP_Block_Template
	 */
	private function plugin_attribute_template( string $content ): \WP_Block_Template {
		$template          = new \WP_Block_Template();
		$template->slug    = ProductAttributeTemplate::SLUG;
		$template->source  = 'plugin';
		$template->content = $content;
		$template->type    = 'wp_template';

		return $template;
	}

	/**
	 * Content of the resolved Product Catalog template.
	 *
	 * @return string
	 */
	private function catalog_content(): string {
		$templates = get_block_templates(
			array( 'slug__in' => array( ProductCatalogTemplate::SLUG ) ),
			'wp_template'
		);

		foreach ( $templates as $template ) {
			if ( $template instanceof \WP_Block_Template && ProductCatalogTemplate::SLUG === $template->slug && '' !== $template->content ) {
				return $template->content;
			}
		}

		$this->fail( 'Product Catalog should resolve.' );
	}

	/**
	 * Save a Products by Attribute template for the active theme.
	 *
	 * @param string $content Template content.
	 */
	private function create_attribute_template( string $content ): void {
		$theme = get_stylesheet();
		$term  = get_term_by( 'slug', $theme, 'wp_theme', ARRAY_A );
		if ( ! $term ) {
			$term = wp_insert_term( $theme, 'wp_theme' );
		}

		$post_id = wp_insert_post(
			array(
				'post_name'    => ProductAttributeTemplate::SLUG,
				'post_type'    => 'wp_template',
				'post_title'   => ProductAttributeTemplate::SLUG,
				'post_status'  => 'publish',
				'post_content' => $content,
			)
		);
		wp_set_post_terms( $post_id, array( (int) $term['term_id'] ), 'wp_theme' );
		wp_cache_delete( 'wp_template-ids', 'woocommerce_blocks' );
	}
}
