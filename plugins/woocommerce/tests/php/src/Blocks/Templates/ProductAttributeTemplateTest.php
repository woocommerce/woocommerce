<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Templates;

use Automattic\WooCommerce\Blocks\Templates\ProductAttributeTemplate;
use Automattic\WooCommerce\Blocks\Templates\ProductCatalogTemplate;
use WC_Unit_Test_Case;

/**
 * Tests for the Products by Attribute editor fallback.
 */
class ProductAttributeTemplateTest extends WC_Unit_Test_Case {

	/**
	 * Content saved as the customized Product Catalog template.
	 */
	private const CATALOG_MARKER = 'custom-catalog-marker';

	/**
	 * Content saved as a customized Products by Attribute template.
	 */
	private const ATTRIBUTE_MARKER = 'saved-attribute-marker';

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
	 * Set up a block theme and the Products by Attribute plugin template.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->original_theme = get_stylesheet();
		switch_theme( 'twentytwentytwo' );

		$this->sut = new ProductAttributeTemplate();
		$this->sut->init();

		// Drop templates an earlier test registered, then register only this one.
		$this->clear_registered_templates();
		register_block_template(
			'woocommerce//' . ProductAttributeTemplate::SLUG,
			array(
				'title'       => $this->sut->get_template_title(),
				'description' => $this->sut->get_template_description(),
			)
		);
	}

	/**
	 * Restore the theme and clear plugin templates. Template posts roll back with the test transaction.
	 */
	public function tearDown(): void {
		try {
			$this->clear_registered_templates();
			switch_theme( $this->original_theme );
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * Empty the plugin template registry.
	 */
	private function clear_registered_templates(): void {
		$property = new \ReflectionProperty( \WP_Block_Templates_Registry::class, 'registered_templates' );
		$property->setAccessible( true );
		$property->setValue( \WP_Block_Templates_Registry::get_instance(), array() );
	}

	/**
	 * @testdox Should use a saved Product Catalog when the editor opens Products by Attribute.
	 */
	public function test_get_block_template_uses_saved_catalog_content(): void {
		$this->save_block_template( ProductCatalogTemplate::SLUG, self::CATALOG_MARKER );

		$result  = get_block_template( get_stylesheet() . '//' . ProductAttributeTemplate::SLUG, 'wp_template' );
		$catalog = get_block_template( get_stylesheet() . '//' . ProductCatalogTemplate::SLUG, 'wp_template' );

		$this->assertInstanceOf( \WP_Block_Template::class, $result, 'Products by Attribute should resolve.' );
		$this->assertInstanceOf( \WP_Block_Template::class, $catalog, 'Product Catalog should resolve.' );
		$this->assertSame( ProductAttributeTemplate::SLUG, $result->slug, 'The attribute template should keep its slug.' );
		$this->assertStringContainsString( self::CATALOG_MARKER, $result->content, 'Opening Products by Attribute should show the saved Product Catalog.' );
		$this->assertSame( 'plugin', $result->source, 'Products by Attribute should use the Product Catalog source.' );
		$this->assertSame( $catalog->origin, $result->origin, 'Products by Attribute should use the Product Catalog origin.' );
		$this->assertSame( $catalog->has_theme_file, $result->has_theme_file, 'Products by Attribute should use the Product Catalog theme file flag.' );
	}

	/**
	 * @testdox Should use a saved Product Catalog when the editor lists Products by Attribute.
	 */
	public function test_get_block_templates_uses_saved_catalog_content(): void {
		$this->save_block_template( ProductCatalogTemplate::SLUG, self::CATALOG_MARKER );

		$templates = get_block_templates( array(), 'wp_template' );
		$attribute = $this->find_block_template( $templates, ProductAttributeTemplate::SLUG );
		$catalog   = $this->find_block_template( $templates, ProductCatalogTemplate::SLUG );

		$this->assertInstanceOf( \WP_Block_Template::class, $attribute, 'Products by Attribute should be listed.' );
		$this->assertInstanceOf( \WP_Block_Template::class, $catalog, 'Product Catalog should be listed.' );
		$this->assertSame( ProductAttributeTemplate::SLUG, $attribute->slug, 'The attribute template should keep its slug.' );
		$this->assertStringContainsString( self::CATALOG_MARKER, $catalog->content, 'The saved Product Catalog should be the one listed.' );
		$this->assertSame( $catalog->content, $attribute->content, 'The template list should show the saved Product Catalog on Products by Attribute.' );
		$this->assertSame( 'plugin', $attribute->source, 'Products by Attribute should use the Product Catalog source.' );
		$this->assertSame( $catalog->origin, $attribute->origin, 'Products by Attribute should use the Product Catalog origin.' );
		$this->assertSame( $catalog->has_theme_file, $attribute->has_theme_file, 'Products by Attribute should use the Product Catalog theme file flag.' );
	}

	/**
	 * @testdox Should leave a saved Products by Attribute template unchanged.
	 */
	public function test_saved_attribute_template_is_left_unchanged(): void {
		$this->save_block_template( ProductCatalogTemplate::SLUG, self::CATALOG_MARKER );
		$this->save_block_template( ProductAttributeTemplate::SLUG, self::ATTRIBUTE_MARKER );

		$template = get_block_template( get_stylesheet() . '//' . ProductAttributeTemplate::SLUG, 'wp_template' );

		$this->assertInstanceOf( \WP_Block_Template::class, $template, 'The saved attribute template should resolve.' );
		$this->assertStringContainsString( self::ATTRIBUTE_MARKER, $template->content, 'The saved attribute template should keep its own content.' );
		$this->assertStringNotContainsString( self::CATALOG_MARKER, $template->content, 'The saved attribute template should not be replaced with Product Catalog.' );
	}

	/**
	 * @testdox Should keep Product Catalog content when the editor reads the original Products by Attribute file after a saved override.
	 * @testWith ["theme"]
	 *           ["plugin"]
	 *
	 * @param string $source Requested original template source.
	 */
	public function test_original_file_keeps_catalog_content_after_saved_attribute_override( string $source ): void {
		$this->save_block_template( ProductCatalogTemplate::SLUG, self::CATALOG_MARKER );
		$this->save_block_template( ProductAttributeTemplate::SLUG, self::ATTRIBUTE_MARKER );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'GET', '/wp/v2/templates/' . get_stylesheet() . '//' . ProductAttributeTemplate::SLUG );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'source', $source );
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'The original Products by Attribute file should resolve.' );
		$this->assertIsArray( $data['content'], 'The original file response should include template content.' );
		$this->assertStringContainsString( self::CATALOG_MARKER, $data['content']['raw'], 'The original file should stay the Product Catalog after an attribute override is saved.' );
		$this->assertStringNotContainsString( self::ATTRIBUTE_MARKER, $data['content']['raw'], 'The original file should leave out the saved attribute override.' );
	}

	/**
	 * @testdox Should create a Products by Attribute override when Product Catalog is already saved.
	 */
	public function test_rest_save_creates_attribute_override_when_catalog_is_saved(): void {
		$this->save_block_template( ProductCatalogTemplate::SLUG, self::CATALOG_MARKER );
		$catalog = get_block_template( get_stylesheet() . '//' . ProductCatalogTemplate::SLUG, 'wp_template' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$request = new \WP_REST_Request( 'PUT', '/wp/v2/templates/' . get_stylesheet() . '//' . ProductAttributeTemplate::SLUG );
		$request->set_body_params(
			array(
				'content' => '<!-- wp:paragraph --><p>' . self::ATTRIBUTE_MARKER . '</p><!-- /wp:paragraph -->',
			)
		);
		$response = rest_do_request( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status(), 'Saving Products by Attribute should succeed.' );
		$this->assertSame( 'custom', $data['source'], 'Saving should create a Products by Attribute override.' );
		$this->assertNotSame( (int) $catalog->wp_id, (int) $data['wp_id'], 'Saving should leave the Product Catalog post alone.' );

		$saved = get_block_template( get_stylesheet() . '//' . ProductAttributeTemplate::SLUG, 'wp_template' );
		$this->assertInstanceOf( \WP_Block_Template::class, $saved, 'The saved attribute template should resolve.' );
		$this->assertStringContainsString( self::ATTRIBUTE_MARKER, $saved->content, 'The Products by Attribute override should persist.' );
		$this->assertStringNotContainsString( self::CATALOG_MARKER, $saved->content, 'The Products by Attribute override should keep its own content.' );

		$catalog_after = get_block_template( get_stylesheet() . '//' . ProductCatalogTemplate::SLUG, 'wp_template' );
		$this->assertStringContainsString( self::CATALOG_MARKER, $catalog_after->content, 'Product Catalog should keep its saved content.' );
	}

	/**
	 * Save a block template for the active theme.
	 *
	 * @param string $slug    Template slug.
	 * @param string $content Template content.
	 */
	private function save_block_template( string $slug, string $content ): void {
		$theme = get_stylesheet();
		$term  = get_term_by( 'slug', $theme, 'wp_theme', ARRAY_A );
		if ( ! $term ) {
			$term = wp_insert_term( $theme, 'wp_theme' );
		}

		$post_id = wp_insert_post(
			array(
				'post_name'    => $slug,
				'post_type'    => 'wp_template',
				'post_title'   => $slug,
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>' . $content . '</p><!-- /wp:paragraph -->',
			)
		);
		wp_set_post_terms( $post_id, array( (int) $term['term_id'] ), 'wp_theme' );
		wp_cache_delete( 'wp_template-ids', 'woocommerce_blocks' );
	}

	/**
	 * Find a template with the given slug.
	 *
	 * @param \WP_Block_Template[] $templates Templates to search.
	 * @param string               $slug      Template slug.
	 * @return \WP_Block_Template|null
	 */
	private function find_block_template( array $templates, string $slug ): ?\WP_Block_Template {
		foreach ( $templates as $template ) {
			if ( $template instanceof \WP_Block_Template && $slug === $template->slug ) {
				return $template;
			}
		}

		return null;
	}
}
