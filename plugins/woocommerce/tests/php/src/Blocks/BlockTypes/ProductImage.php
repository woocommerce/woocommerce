<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\BlockTypes;

use WC_Helper_Product;

/**
 * Tests for the ProductImage block type
 */
class ProductImage extends \WP_UnitTestCase {

	/**
	 * Previous thumbnail cropping option values to restore after tests.
	 *
	 * @var array<string, mixed>
	 */
	private $prev_thumbnail_cropping_options = array();

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();

		$option_names = array(
			'woocommerce_thumbnail_cropping',
			'woocommerce_thumbnail_cropping_custom_width',
			'woocommerce_thumbnail_cropping_custom_height',
		);

		foreach ( $option_names as $option_name ) {
			$this->prev_thumbnail_cropping_options[ $option_name ] = get_option( $option_name, null );
		}
	}

	/**
	 * Tear down.
	 */
	public function tearDown(): void {
		foreach ( $this->prev_thumbnail_cropping_options as $option_name => $value ) {
			if ( null === $value ) {
				delete_option( $option_name );
			} else {
				update_option( $option_name, $value );
			}
		}

		// Core keeps these counters in static variables, which no base class resets.
		$this->reset_loading_optimization_state();

		parent::tearDown();
	}

	/**
	 * Reset core's content media counter and high priority flag.
	 */
	private function reset_loading_optimization_state() {
		wp_increase_content_media_count( -wp_increase_content_media_count( 0 ) );
		wp_high_priority_element_flag( true );
	}

	/**
	 * Helper method to create a simple product with an 800x800 image (large enough for `fetchpriority="high"`) and a smaller size, so core builds a srcset.
	 *
	 * @param int $index Index used in the image file name.
	 * @return \WC_Product
	 */
	private function create_product_with_sized_image( $index ) {
		$product = WC_Helper_Product::create_simple_product();
		$file    = 'product-image-' . $index . '.jpg';

		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Product Image ' . $index,
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			),
			$file
		);
		wp_update_attachment_metadata(
			$image_id,
			array(
				'width'  => 800,
				'height' => 800,
				'file'   => $file,
				'sizes'  => array(
					'medium' => array(
						'file'      => 'product-image-' . $index . '-300x300.jpg',
						'width'     => 300,
						'height'    => 300,
						'mime-type' => 'image/jpeg',
					),
				),
			)
		);

		$product->set_image_id( $image_id );
		$product->save();

		return $product;
	}

	/**
	 * Helper to make the global main query a product archive query, which an inherited Product Collection clones.
	 *
	 * `go_to()` is not enough: WooCommerce's `pre_get_posts` hook does not see its query as the main one.
	 */
	private function set_product_archive_main_query() {
		global $wp_query, $wp_the_query;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test needs a known main query; the base class resets it.
		$wp_query     = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$wp_the_query = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- See above.
	}

	/**
	 * Helper to render a Product Collection with a Product Image in its template.
	 *
	 * @param bool  $inherit Whether the collection uses the main query.
	 * @param array $display_layout The collection's `displayLayout` attribute.
	 * @return string Rendered block markup.
	 */
	private function render_product_collection( $inherit, $display_layout = array(
		'type'    => 'flex',
		'columns' => 3,
	) ) {
		$attributes = array(
			'queryId'       => 1,
			'query'         => array(
				'perPage'                       => 9,
				'pages'                         => 0,
				'offset'                        => 0,
				'postType'                      => 'product',
				'order'                         => 'asc',
				'orderBy'                       => 'title',
				'search'                        => '',
				'exclude'                       => array(),
				'inherit'                       => $inherit,
				'taxQuery'                      => array(),
				'isProductCollectionBlock'      => true,
				'woocommerceOnSale'             => false,
				'woocommerceStockStatus'        => array( 'instock', 'outofstock', 'onbackorder' ),
				'woocommerceAttributes'         => array(),
				'woocommerceHandPickedProducts' => array(),
			),
			'displayLayout' => $display_layout,
		);

		return do_blocks(
			'<!-- wp:woocommerce/product-collection ' . wp_json_encode( $attributes ) . ' -->' .
			'<div class="wp-block-woocommerce-product-collection">' .
			'<!-- wp:woocommerce/product-template --><!-- wp:woocommerce/product-image /--><!-- /wp:woocommerce/product-template -->' .
			'</div>' .
			'<!-- /wp:woocommerce/product-collection -->'
		);
	}

	/**
	 * Helper to read the loading related attributes of every product image in some markup.
	 *
	 * @param string $markup Rendered markup.
	 * @return array<int, array<string, mixed>> One entry per image, in document order.
	 */
	private function get_product_image_loading_attributes( $markup ) {
		$processor = new \WP_HTML_Tag_Processor( $markup );
		$images    = array();

		while ( $processor->next_tag( array( 'tag_name' => 'img' ) ) ) {
			if ( 'product-image' !== $processor->get_attribute( 'data-testid' ) ) {
				continue;
			}
			$images[] = array(
				'loading'       => $processor->get_attribute( 'loading' ),
				'fetchpriority' => $processor->get_attribute( 'fetchpriority' ),
				'sizes'         => $processor->get_attribute( 'sizes' ),
			);
		}

		return $images;
	}

	/**
	 * Helper method to create a simple product with an image.
	 *
	 * @param string $image_title Optional title for the image.
	 * @return array Array containing 'product' and 'image_id'.
	 */
	private function create_product_with_image( $image_title = 'Test Product Image' ) {
		$product = WC_Helper_Product::create_simple_product();

		$image_id = wp_insert_attachment(
			array(
				'post_title'     => $image_title,
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$product->set_image_id( $image_id );
		$product->save();

		return array(
			'product'  => $product,
			'image_id' => $image_id,
		);
	}

	/**
	 * Helper method to create a variable product with main image, gallery images, and variation images.
	 *
	 * @param int $gallery_count Number of gallery images to create.
	 * @param int $variation_count Number of variations to create images for.
	 * @return array Array containing 'product', 'main_image_id', 'gallery_image_ids', and 'variation_image_ids'.
	 */
	private function create_variable_product_with_images( $gallery_count = 2, $variation_count = 1 ) {
		$variable_product = WC_Helper_Product::create_variation_product();

		// Create and set the main product image.
		$main_image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Main Product Image',
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$variable_product->set_image_id( $main_image_id );

		// Create gallery images.
		$gallery_image_ids = array();
		for ( $i = 0; $i < $gallery_count; $i++ ) {
			$gallery_image_ids[] = wp_insert_attachment(
				array(
					'post_title'     => 'Gallery Image ' . ( $i + 1 ),
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			);
		}
		$variable_product->set_gallery_image_ids( $gallery_image_ids );
		$variable_product->save();

		// Create variation images.
		$variation_image_ids = array();
		$variations          = $variable_product->get_children();
		$variations_count    = min( $variation_count, count( $variations ) );

		for ( $i = 0; $i < $variations_count; $i++ ) {
			$variation_image_id = wp_insert_attachment(
				array(
					'post_title'     => 'Variation Image ' . ( $i + 1 ),
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			);

			$variation = wc_get_product( $variations[ $i ] );
			$variation->set_image_id( $variation_image_id );
			$variation->save();

			$variation_image_ids[] = $variation_image_id;
		}

		return array(
			'product'             => $variable_product,
			'main_image_id'       => $main_image_id,
			'gallery_image_ids'   => $gallery_image_ids,
			'variation_image_ids' => $variation_image_ids,
		);
	}

	/**
	 * Helper to render a product image block for a product.
	 *
	 * @param \WC_Product $product Product object.
	 * @param string      $block_attributes Optional JSON attributes for the block.
	 * @return string Rendered block markup.
	 */
	private function render_product_image_block( $product, $block_attributes = '' ) {
		$attrs = '' !== $block_attributes ? ' ' . $block_attributes : '';

		return do_blocks(
			'<!-- wp:woocommerce/single-product {"productId":' . $product->get_id() . '} -->' .
			'<!-- wp:woocommerce/product-image' . $attrs . ' /-->' .
			'<!-- /wp:woocommerce/single-product -->'
		);
	}

	/**
	 * Test that the ProductImage block renders correctly for a simple product.
	 */
	public function test_product_image_render_simple_product() {
		$data = $this->create_product_with_image();

		$markup = $this->render_product_image_block( $data['product'] );

		$this->assertStringContainsString( 'wc-block-components-product-image', $markup );
		$this->assertStringContainsString( 'data-testid="product-image"', $markup );
		$this->assertStringContainsString( 'data-image-id="' . $data['image_id'] . '"', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block renders a link by default.
	 */
	public function test_product_image_render_includes_product_link_by_default() {
		$data = $this->create_product_with_image();

		$markup = $this->render_product_image_block( $data['product'] );

		$this->assertStringContainsString( '<a href="' . $data['product']->get_permalink() . '"', $markup );
		$this->assertStringContainsString( 'data-wp-on--click="woocommerce/product-collection::actions.viewProduct"', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block does not render a disabled link when product links are hidden.
	 */
	public function test_product_image_render_omits_anchor_when_product_link_is_hidden() {
		$data = $this->create_product_with_image();

		$markup = $this->render_product_image_block( $data['product'], '{"showProductLink":false}' );

		$this->assertStringContainsString( 'data-testid="product-image"', $markup );
		$this->assertStringNotContainsString( '<a ', $markup );
		$this->assertStringNotContainsString( 'href="#"', $markup );
		$this->assertStringNotContainsString( 'onclick="return false;"', $markup );
		$this->assertStringNotContainsString( 'data-wp-on--click="woocommerce/product-collection::actions.viewProduct"', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block renders correctly for a variable product with variation images.
	 * This is the main test case: if product is variable product and has some images attached to the variation
	 * (but not in the main gallery) and the imageId of variation image is provided via context,
	 * it still recognises the imageId as its own image.
	 */
	public function test_product_image_render_variable_product_with_variation_images() {
		$data               = $this->create_variable_product_with_images( 2, 1 );
		$variation_image_id = $data['variation_image_ids'][0];

		// Test that the ProductImage block recognizes the variation image when provided via context.
		$markup = $this->render_product_image_block( $data['product'], '{"imageId":' . $variation_image_id . '}' );

		// The block should recognize the variation image as valid and use it.
		$this->assertStringContainsString( 'data-image-id="' . $variation_image_id . '"', $markup );
		$this->assertStringContainsString( 'wc-block-components-product-image', $markup );

		// Test that the block falls back to the main product image when no imageId is provided.
		$markup_no_image_id = $this->render_product_image_block( $data['product'] );
		$this->assertStringContainsString( 'data-image-id="' . $data['main_image_id'] . '"', $markup_no_image_id );

		// Test that the block rejects invalid image IDs.
		$invalid_image_id = 99999;
		$markup_invalid   = $this->render_product_image_block( $data['product'], '{"imageId":' . $invalid_image_id . '}' );
		// Should fall back to main product image when invalid image ID is provided.
		$this->assertStringContainsString( 'data-image-id="' . $data['main_image_id'] . '"', $markup_invalid );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['main_image_id'], true );
		wp_delete_attachment( $variation_image_id, true );
		foreach ( $data['gallery_image_ids'] as $gallery_image_id ) {
			wp_delete_attachment( $gallery_image_id, true );
		}
	}

	/**
	 * Test that the ProductImage block uses store thumbnail cropping aspect ratio.
	 *
	 * @testdox Should honor the store thumbnail cropping aspect ratio when imageSizing is thumbnail.
	 */
	public function test_product_image_render_with_store_aspect_ratio() {
		$data = $this->create_product_with_image();

		update_option( 'woocommerce_thumbnail_cropping', '1:1' );
		$markup_single    = $this->render_product_image_block( $data['product'], '{"imageSizing":"single"}' );
		$markup_thumbnail = $this->render_product_image_block( $data['product'], '{"imageSizing":"thumbnail"}' );
		$this->assertStringNotContainsString( 'aspect-ratio:1/1', $markup_single );
		$this->assertStringNotContainsString( 'wc-block-components-product-image--aspect-ratio-1-1', $markup_single );
		$this->assertStringContainsString( 'aspect-ratio:1/1', $markup_thumbnail );
		$this->assertStringContainsString( 'wc-block-components-product-image--aspect-ratio-1-1', $markup_thumbnail );

		update_option( 'woocommerce_thumbnail_cropping', 'custom' );
		update_option( 'woocommerce_thumbnail_cropping_custom_width', '4' );
		update_option( 'woocommerce_thumbnail_cropping_custom_height', '3' );
		$markup = $this->render_product_image_block( $data['product'], '{"imageSizing":"thumbnail"}' );
		$this->assertStringContainsString( 'aspect-ratio:4/3', $markup );
		$this->assertStringContainsString( 'wc-block-components-product-image--aspect-ratio-4-3', $markup );

		update_option( 'woocommerce_thumbnail_cropping', 'uncropped' );
		$markup = $this->render_product_image_block( $data['product'], '{"imageSizing":"thumbnail"}' );
		$this->assertStringNotContainsString( 'aspect-ratio:', $markup );
		$this->assertStringContainsString( 'wc-block-components-product-image--aspect-ratio-auto', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that block aspect ratio overrides store thumbnail cropping.
	 *
	 * @testdox Should prioritize the block aspect ratio over the store thumbnail cropping aspect ratio.
	 */
	public function test_product_image_render_with_block_aspect_ratio_override() {
		$data = $this->create_product_with_image();

		update_option( 'woocommerce_thumbnail_cropping', '1:1' );
		$markup = $this->render_product_image_block( $data['product'], '{"aspectRatio":"3/5","imageSizing":"thumbnail"}' );
		$this->assertStringContainsString( 'aspect-ratio:3/5', $markup );
		$this->assertStringContainsString( 'wc-block-components-product-image--aspect-ratio-3-5', $markup );
		$this->assertStringNotContainsString( 'aspect-ratio:1/1', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block renders correctly with sale badge.
	 */
	public function test_product_image_render_with_sale_badge() {
		$data = $this->create_product_with_image();
		$data['product']->set_regular_price( 10 );
		$data['product']->set_sale_price( 5 );
		$data['product']->save();

		$markup = $this->render_product_image_block( $data['product'], '{"showSaleBadge":true}' );

		$this->assertStringContainsString( 'wc-block-components-product-image', $markup );
		$this->assertStringContainsString( 'wp-block-woocommerce-product-sale-badge', $markup );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block renders correctly with inner blocks content.
	 */
	public function test_product_image_render_with_inner_blocks() {
		$data = $this->create_product_with_image();

		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":' . $data['product']->get_id() . '} --><!-- wp:woocommerce/product-image {"style":{"spacing":{"padding":{"top":"22px"}}}} --><div class="custom-inner-block">Custom content</div><!-- /wp:woocommerce/product-image --><!-- /wp:woocommerce/single-product -->' );

		$this->assertStringContainsString( 'wc-block-components-product-image', $markup );
		$this->assertStringContainsString( 'wc-block-components-product-image__inner-container" style="padding-top:22px;"', $markup );
		$this->assertStringContainsString( 'custom-inner-block', $markup );
		$this->assertStringContainsString( 'Custom content', $markup );

		$markup_before_inner_container = strstr( $markup, 'wc-block-components-product-image__inner-container', true );

		// Verify padding is not added to the wrapper.
		$this->assertStringNotContainsString( 'padding-top:22px', $markup_before_inner_container );

		// Clean up.
		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block handles products without images correctly.
	 */
	public function test_product_image_render_without_images() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$markup = $this->render_product_image_block( $product );

		$this->assertStringContainsString( 'wc-block-components-product-image', $markup );
		// Should contain placeholder image.
		$this->assertStringContainsString( 'woocommerce-placeholder', $markup );

		// Clean up.
		$product->delete( true );
	}

	/**
	 * @testdox Should reduce srcset width descriptors for wide images in portrait aspect ratios.
	 */
	public function test_product_image_render_adjusts_srcset_for_portrait_aspect_ratio() {
		$data = $this->create_product_with_image();

		wp_update_attachment_metadata(
			$data['image_id'],
			array(
				'width'  => 2000,
				'height' => 1000,
				'file'   => 'wide-image.jpg',
				'sizes'  => array(
					'large' => array(
						'file'      => 'wide-image-1024x512.jpg',
						'width'     => 1024,
						'height'    => 512,
						'mime-type' => 'image/jpeg',
					),
				),
			)
		);
		update_post_meta( $data['image_id'], '_wp_attached_file', 'wide-image.jpg' );

		$default_markup  = $this->render_product_image_block( $data['product'], '{"imageSizing":"single"}' );
		$portrait_markup = $this->render_product_image_block( $data['product'], '{"aspectRatio":"3/4"}' );

		$this->assertStringContainsString( 'wide-image-1024x512.jpg 1024w', $default_markup );
		$this->assertStringContainsString( 'wide-image-1024x512.jpg 384w', $portrait_markup );

		$data['product']->delete( true );
		wp_delete_attachment( $data['image_id'], true );
	}

	/**
	 * Test that the ProductImage block handles invalid product IDs correctly.
	 */
	public function test_product_image_render_with_invalid_product() {
		$markup = do_blocks( '<!-- wp:woocommerce/single-product {"productId":99999} --><!-- wp:woocommerce/product-image /--><!-- /wp:woocommerce/single-product -->' );

		$this->assertEmpty( $markup );
	}

	/**
	 * Test that the ProductImage block handles missing postId context correctly.
	 */
	public function test_product_image_render_without_post_id() {
		$markup = do_blocks( '<!-- wp:woocommerce/product-image --><!-- /wp:woocommerce/product-image -->' );

		$this->assertEmpty( $markup );
	}

	/**
	 * @testdox Should load the first row of a main query Product Collection eagerly, with high priority for the first image.
	 */
	public function test_product_image_loads_first_row_eagerly_in_main_query_collection(): void {
		$this->reset_loading_optimization_state();
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_product_with_sized_image( $i );
		}
		$this->set_product_archive_main_query();

		// The default Product Catalog template uses the responsive grid.
		$images = $this->get_product_image_loading_attributes(
			$this->render_product_collection(
				true,
				array(
					'type'          => 'flex',
					'columns'       => 3,
					'shrinkColumns' => true,
				)
			)
		);

		$this->assertCount( 4, $images, 'All four products should render an image' );
		$this->assertSame( 'eager', $images[0]['loading'], 'First image should load eagerly' );
		$this->assertSame( 'min(100vw, max(320px, calc(100vw / 3)))', $images[0]['sizes'], 'A responsive grid should not claim the full width on phones' );
		$this->assertSame( 'high', $images[0]['fetchpriority'], 'First image should get high fetch priority' );
		$this->assertSame( 'eager', $images[1]['loading'], 'Second image should load eagerly' );
		$this->assertNull( $images[1]['fetchpriority'], 'Only one image should get high fetch priority' );
		$this->assertSame( 'eager', $images[2]['loading'], 'Third image should load eagerly' );
		$this->assertSame( 'lazy', $images[3]['loading'], 'Images after the first row of a 3 column grid should stay lazy' );
	}

	/**
	 * @testdox Should load one eager image per grid column, each with a sizes value that matches the grid.
	 */
	public function test_product_image_eager_count_and_sizes_follow_grid_columns(): void {
		$this->reset_loading_optimization_state();
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->create_product_with_sized_image( $i );
		}
		$this->set_product_archive_main_query();

		$images = $this->get_product_image_loading_attributes(
			$this->render_product_collection(
				true,
				array(
					'type'    => 'flex',
					'columns' => 4,
				)
			)
		);

		$this->assertCount( 5, $images, 'All five products should render an image' );
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertSame( 'eager', $images[ $i ]['loading'], 'Every image in the first row of a 4 column grid should load eagerly' );
			$this->assertSame( '(max-width: 599px) 100vw, calc(100vw / 4)', $images[ $i ]['sizes'], 'Eager image sizes should match a 4 column grid' );
		}
		$this->assertSame( 'lazy', $images[4]['loading'], 'Images after the first row should stay lazy' );
		$this->assertStringStartsWith( 'auto', (string) $images[4]['sizes'], 'Lazy images should keep core auto sizes' );
	}

	/**
	 * @testdox Should use core's eager image threshold for a main query Product Collection that is not a grid.
	 */
	public function test_product_image_uses_core_threshold_for_list_layout(): void {
		$this->reset_loading_optimization_state();
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->create_product_with_sized_image( $i );
		}
		$this->set_product_archive_main_query();

		$images = $this->get_product_image_loading_attributes(
			$this->render_product_collection( true, array( 'type' => 'list' ) )
		);

		$this->assertCount( 4, $images, 'All four products should render an image' );
		$this->assertSame( array( 'eager', 'eager', 'eager', 'lazy' ), array_column( $images, 'loading' ), 'A list should load as many images eagerly as core\'s threshold allows' );
		$this->assertStringNotContainsString( 'calc(', (string) $images[0]['sizes'], 'A list should not get grid sizes' );
	}

	/**
	 * @testdox Should keep every image lazy in a Product Collection that does not use the main query.
	 */
	public function test_product_image_stays_lazy_outside_main_query_collection(): void {
		$this->reset_loading_optimization_state();
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->create_product_with_sized_image( $i );
		}

		$images = $this->get_product_image_loading_attributes( $this->render_product_collection( false ) );

		$this->assertCount( 3, $images, 'All three products should render an image' );
		foreach ( $images as $image ) {
			$this->assertSame( 'lazy', $image['loading'], 'Images outside the main query collection should stay lazy' );
			$this->assertNull( $image['fetchpriority'], 'Lazy images should not get high fetch priority' );
		}
	}

	/**
	 * @testdox Should let the loading attribute filter override the eager default.
	 */
	public function test_product_image_loading_filter_overrides_main_query_default(): void {
		$this->reset_loading_optimization_state();
		$this->create_product_with_sized_image( 1 );
		$this->set_product_archive_main_query();
		add_filter(
			'woocommerce_product_image_loading_attr',
			function () {
				return 'lazy';
			}
		);

		$images = $this->get_product_image_loading_attributes( $this->render_product_collection( true ) );

		$this->assertSame( 'lazy', $images[0]['loading'], 'The filter should be able to keep the first image lazy' );
		$this->assertNull( $images[0]['fetchpriority'], 'A lazy image should not get high fetch priority' );
	}
}
