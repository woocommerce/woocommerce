<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\Utils;

use Automattic\WooCommerce\Blocks\Utils\ProductGalleryUtils;
use Automattic\WooCommerce\Internal\ProductGallery\ProductMediaGallery;
use WP_UnitTestCase;

/**
 * Tests for the ProductGalleryUtils class.
 */
class ProductGalleryUtilsTest extends \WP_UnitTestCase {
	/**
	 * Reset feature-flag options leaked by individual tests.
	 */
	public function tearDown(): void {
		delete_option( ProductMediaGallery::ENABLE_OPTION_NAME );
		parent::tearDown();
	}

	/**
	 * Test get_product_gallery_image_data method.
	 */
	public function test_get_product_gallery_image_data() {
		// Create the variable product.
		$variable_product = \WC_Helper_Product::create_variation_product();

		// Create and set the main product image.
		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Test Image',
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$variable_product->set_image_id( $image_id );
		update_post_meta( $image_id, '_wp_attached_file', 'product-featured.jpg' );

		// Create a variation image but don't add it to the gallery.
		$variation_image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Variation Image',
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);
		update_post_meta( $variation_image_id, '_wp_attached_file', 'variation-featured.jpg' );

		// Get the variations.
		$variations = $variable_product->get_children();
		if ( ! empty( $variations ) ) {
			$variation = wc_get_product( $variations[0] );
			$variation->set_image_id( $variation_image_id );
			$variation->save();
		}

		// Create and set gallery images (separate from the variation image).
		$gallery_image_ids = array(
			wp_insert_attachment(
				array(
					'post_title'     => 'Gallery Image 1',
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			),
			wp_insert_attachment(
				array(
					'post_title'     => 'Gallery Image 2',
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			),
		);
		$variable_product->set_gallery_image_ids( $gallery_image_ids );
		$variable_product->save();
		foreach ( $gallery_image_ids as $i => $gallery_image_id ) {
			update_post_meta( $gallery_image_id, '_wp_attached_file', 'product-gallery-' . ( $i + 1 ) . '.jpg' );
		}

		$variation_gallery_image_ids = array(
			wp_insert_attachment(
				array(
					'post_title'     => 'Variation Gallery Image 1',
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			),
			wp_insert_attachment(
				array(
					'post_title'     => 'Variation Gallery Image 2',
					'post_type'      => 'attachment',
					'post_mime_type' => 'image/jpeg',
				)
			),
		);
		foreach ( $variation_gallery_image_ids as $i => $variation_gallery_image_id ) {
			update_post_meta( $variation_gallery_image_id, '_wp_attached_file', 'variation-gallery-' . ( $i + 1 ) . '.jpg' );
		}

		if ( isset( $variation ) ) {
			$variation->set_gallery_image_ids( $variation_gallery_image_ids );
			$variation->save();
		}

		$image_data = ProductGalleryUtils::get_product_gallery_image_data( $variable_product, 'woocommerce_thumbnail' );

		// Assert that $image_data is a non-empty array.
		$this->assertIsArray( $image_data );
		$this->assertNotEmpty( $image_data );

		// Assert that each item in $image_data has required keys and correct types.
		foreach ( $image_data as $image ) {
			$this->assertIsArray( $image );
			$this->assertArrayHasKey( 'id', $image );
			$this->assertArrayHasKey( 'sizes', $image );
			$this->assertArrayHasKey( 'srcset', $image );
			$this->assertArrayHasKey( 'src', $image );
		}

		// Assert that the child product image is included in the image data array.
		$ids = array_column( $image_data, 'id' );
		$this->assertContains( $variation_image_id, $ids );
		foreach ( $variation_gallery_image_ids as $variation_gallery_image_id ) {
			$this->assertContains( $variation_gallery_image_id, $ids );
		}

		// Clean up.
		$variable_product->delete( true );
		wp_delete_attachment( $image_id, true );
		wp_delete_attachment( $variation_image_id, true );
		foreach ( $gallery_image_ids as $gallery_image_id ) {
			wp_delete_attachment( $gallery_image_id, true );
		}
		foreach ( $variation_gallery_image_ids as $variation_gallery_image_id ) {
			wp_delete_attachment( $variation_gallery_image_id, true );
		}
	}

	/**
	 * Test that variation gallery data falls back to the variation's own gallery when the variation featured image is stale.
	 */
	public function test_get_product_variation_gallery_data_falls_back_to_variation_gallery_when_featured_is_stale() {
		$variable_product     = \WC_Helper_Product::create_variation_product();
		$parent_featured_id   = $this->create_image_attachment( 'Parent Featured Image', 'parent-featured.jpg' );
		$stale_featured_id    = $this->create_image_attachment( 'Stale Variation Image', 'stale-featured.jpg' );
		$variation_gallery_id = $this->create_image_attachment( 'Variation Gallery Image', 'variation-gallery.jpg' );

		$variable_product->set_image_id( $parent_featured_id );
		$variable_product->save();

		$variation = wc_get_product( $variable_product->get_children()[0] );

		// Delete-then-assign: leaves the variation referencing a deleted
		// attachment (the bug we're testing). Reversing the order would let
		// wp_delete_attachment clear _thumbnail_id automatically.
		wp_delete_attachment( $stale_featured_id, true );

		$variation->set_image_id( $stale_featured_id );
		$variation->set_gallery_image_ids( array( $variation_gallery_id ) );
		$variation->save();

		$variation_gallery_data = ProductGalleryUtils::get_product_variation_gallery_data( $variable_product );

		$this->assertSame( $variation_gallery_id, $variation_gallery_data[ $variation->get_id() ]['image_id'] );
		$this->assertSame(
			array( $variation_gallery_id ),
			$variation_gallery_data[ $variation->get_id() ]['image_ids']
		);
	}

	/**
	 * Variation has only its own featured image (no gallery) → the
	 * variation featured replaces the parent's hero, parent gallery extras
	 * stay.
	 */
	public function test_get_product_variation_gallery_data_case_3_single_image_appends_parent_gallery_extras() {
		$parent_featured_id     = $this->create_image_attachment( 'Parent Featured', 'parent-featured.jpg' );
		$parent_gallery_extra_a = $this->create_image_attachment( 'Parent Gallery A', 'parent-gallery-a.jpg' );
		$parent_gallery_extra_b = $this->create_image_attachment( 'Parent Gallery B', 'parent-gallery-b.jpg' );
		$variation_featured_id  = $this->create_image_attachment( 'Variation Featured', 'variation-featured.jpg' );

		$entry = $this->create_variation_gallery_entry(
			$parent_featured_id,
			array( $parent_gallery_extra_a, $parent_gallery_extra_b ),
			$variation_featured_id
		);

		$this->assertSame( $variation_featured_id, $entry['image_id'] );
		$this->assertSame(
			array( $variation_featured_id, $parent_gallery_extra_a, $parent_gallery_extra_b ),
			$entry['image_ids']
		);
	}

	/**
	 * Variation has its own featured plus gallery images, so the variation's
	 * images replace the parent's entirely.
	 */
	public function test_get_product_variation_gallery_data_case_4_multiple_images_replaces_parent_set() {
		$parent_featured_id     = $this->create_image_attachment( 'Parent Featured', 'parent-featured.jpg' );
		$parent_gallery_extra   = $this->create_image_attachment( 'Parent Gallery', 'parent-gallery.jpg' );
		$variation_featured_id  = $this->create_image_attachment( 'Variation Featured', 'variation-featured.jpg' );
		$variation_gallery_id_a = $this->create_image_attachment( 'Variation Gallery A', 'variation-gallery-a.jpg' );
		$variation_gallery_id_b = $this->create_image_attachment( 'Variation Gallery B', 'variation-gallery-b.jpg' );

		$entry = $this->create_variation_gallery_entry(
			$parent_featured_id,
			array( $parent_gallery_extra ),
			$variation_featured_id,
			array( $variation_gallery_id_a, $variation_gallery_id_b )
		);

		$this->assertSame( $variation_featured_id, $entry['image_id'] );
		$this->assertSame(
			array( $variation_featured_id, $variation_gallery_id_a, $variation_gallery_id_b ),
			$entry['image_ids']
		);
	}

	/**
	 * (Edge case - legacy AVI shape): variation has gallery images but no own featured →
	 * parent featured anchors the set, variation gallery follows. No parent
	 * gallery extras appear — the variation owns the rest of the lineup.
	 */
	public function test_get_product_variation_gallery_data_case_5_avi_shape_uses_parent_featured_plus_variation_gallery() {
		$parent_featured_id     = $this->create_image_attachment( 'Parent Featured', 'parent-featured.jpg' );
		$parent_gallery_extra   = $this->create_image_attachment( 'Parent Gallery Extra', 'parent-gallery-extra.jpg' );
		$variation_gallery_id_a = $this->create_image_attachment( 'Variation Gallery A', 'variation-gallery-a.jpg' );
		$variation_gallery_id_b = $this->create_image_attachment( 'Variation Gallery B', 'variation-gallery-b.jpg' );

		$entry = $this->create_variation_gallery_entry(
			$parent_featured_id,
			array( $parent_gallery_extra ),
			0,
			array( $variation_gallery_id_a, $variation_gallery_id_b )
		);

		$this->assertSame( $parent_featured_id, $entry['image_id'] );
		$this->assertSame(
			array( $parent_featured_id, $variation_gallery_id_a, $variation_gallery_id_b ),
			$entry['image_ids']
		);
	}

	/**
	 * Variation has no images of its own → full parent gallery
	 * (featured + extras) is used as a fallback.
	 */
	public function test_get_product_variation_gallery_data_case_2_no_variation_images_uses_full_parent_gallery() {
		$parent_featured_id   = $this->create_image_attachment( 'Parent Featured', 'parent-featured.jpg' );
		$parent_gallery_extra = $this->create_image_attachment( 'Parent Gallery Extra', 'parent-gallery-extra.jpg' );

		$entry = $this->create_variation_gallery_entry(
			$parent_featured_id,
			array( $parent_gallery_extra )
		);

		$this->assertSame( $parent_featured_id, $entry['image_id'] );
		$this->assertSame(
			array( $parent_featured_id, $parent_gallery_extra ),
			$entry['image_ids']
		);
	}

	/**
	 * The variation featured is also present in the parent gallery — output
	 * must dedup so the image doesn't render twice in a row.
	 */
	public function test_get_product_variation_gallery_data_dedups_variation_featured_overlapping_parent_gallery() {
		$parent_featured_id   = $this->create_image_attachment( 'Parent Featured', 'parent-featured.jpg' );
		$shared_id            = $this->create_image_attachment( 'Shared Image', 'shared.jpg' );
		$parent_gallery_extra = $this->create_image_attachment( 'Parent Gallery Extra', 'parent-gallery-extra.jpg' );

		$entry = $this->create_variation_gallery_entry(
			$parent_featured_id,
			array( $shared_id, $parent_gallery_extra ),
			$shared_id
		);

		$this->assertSame( $shared_id, $entry['image_id'] );
		$this->assertSame(
			array( $shared_id, $parent_gallery_extra ),
			$entry['image_ids']
		);
	}

	/**
	 * Create a variation gallery fixture and return the selected variation entry.
	 *
	 * @param int   $parent_featured_id    Parent product featured image ID.
	 * @param int[] $parent_gallery_ids    Parent product gallery image IDs.
	 * @param int   $variation_featured_id Variation featured image ID.
	 * @param int[] $variation_gallery_ids Variation gallery image IDs.
	 * @return array<string, mixed>
	 */
	private function create_variation_gallery_entry(
		int $parent_featured_id,
		array $parent_gallery_ids = array(),
		int $variation_featured_id = 0,
		array $variation_gallery_ids = array()
	): array {
		$variable_product = \WC_Helper_Product::create_variation_product();
		$variable_product->set_image_id( $parent_featured_id );
		$variable_product->set_gallery_image_ids( $parent_gallery_ids );
		$variable_product->save();

		$variation = wc_get_product( $variable_product->get_children()[0] );
		$variation->set_image_id( $variation_featured_id );
		$variation->set_gallery_image_ids( $variation_gallery_ids );
		$variation->save();

		return ProductGalleryUtils::get_product_variation_gallery_data( $variable_product )[ $variation->get_id() ];
	}

	/**
	 * Create a real image attachment that passes `wp_attachment_is_image()`.
	 *
	 * @param string $title         Post title.
	 * @param string $attached_file Synthetic file path.
	 * @return int
	 */
	private function create_image_attachment( string $title, string $attached_file ): int {
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => $title,
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
			)
		);

		update_post_meta( $attachment_id, '_wp_attached_file', $attached_file );

		return $attachment_id;
	}

	/**
	 * Test get_product_gallery_media_data method with legacy gallery images and no featured image.
	 *
	 * @testdox Should preserve legacy gallery images when no featured image is set.
	 */
	public function test_get_product_gallery_media_data_preserves_legacy_gallery_without_featured_image() {
		$product  = \WC_Helper_Product::create_simple_product();
		$image_id = $this->create_image_attachment( 'Gallery Image', 'gallery.jpg' );

		$product->set_image_id( 0 );
		$product->set_gallery_image_ids( array( $image_id ) );
		$product->save();

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_thumbnail' );

		$this->assertCount( 1, $media_data );
		$this->assertSame( $image_id, $media_data[0]['id'] );
		$this->assertSame( 'image', $media_data[0]['media_type'] );

		$product->delete( true );
		wp_delete_attachment( $image_id, true );
	}

	/**
	 * Deleted gallery images must not leave empty slides that hide the selected variation image.
	 */
	public function test_get_product_gallery_media_data_ignores_deleted_gallery_images(): void {
		$product            = \WC_Helper_Product::create_variation_product();
		$featured_id        = $this->create_image_attachment( 'Featured Image', 'featured.jpg' );
		$gallery_id         = $this->create_image_attachment( 'Gallery Image', 'gallery.jpg' );
		$deleted_id         = $this->create_image_attachment( 'Deleted Image', 'deleted.jpg' );
		$another_deleted_id = $this->create_image_attachment( 'Another Deleted Image', 'another-deleted.jpg' );
		$variation_image_id = $this->create_image_attachment( 'Variation Image', 'variation.jpg' );

		$product->set_image_id( $featured_id );
		$product->set_gallery_image_ids( array( $gallery_id, $deleted_id, $another_deleted_id ) );
		$product->save();

		$variation = wc_get_product( $product->get_children()[0] );
		$variation->set_image_id( $variation_image_id );
		$variation->save();

		wp_delete_attachment( $deleted_id, true );
		wp_delete_attachment( $another_deleted_id, true );
		$product = wc_get_product( $product->get_id() );

		$this->assertSame(
			array( $gallery_id, $deleted_id, $another_deleted_id ),
			$product->get_gallery_image_ids(),
			'The gallery retains deleted attachment IDs until the product is edited.'
		);
		$this->assertSame(
			array( $featured_id, $gallery_id ),
			ProductGalleryUtils::get_media_ids( ProductMediaGallery::get_product_media_gallery_items_for_display( $product ) )
		);

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_single' );
		$this->assertSame( array( $featured_id, $gallery_id, $variation_image_id ), array_column( $media_data, 'id' ) );
		$this->assertNotContains( '', array_column( $media_data, 'src' ) );
		$this->assertSame( 3, ProductGalleryUtils::get_product_gallery_media_count( $product ) );

		$variations = ProductGalleryUtils::get_product_variation_gallery_data( $product );
		$this->assertSame( array( $variation_image_id, $gallery_id ), $variations[ $variation->get_id() ]['image_ids'] );
	}

	/**
	 * A product with only deleted gallery images should still render its placeholder.
	 */
	public function test_get_product_gallery_media_data_falls_back_to_placeholder_after_deletion(): void {
		$product    = \WC_Helper_Product::create_simple_product();
		$deleted_id = $this->create_image_attachment( 'Deleted Image', 'deleted.jpg' );

		$product->set_image_id( 0 );
		$product->set_gallery_image_ids( array( $deleted_id ) );
		$product->save();
		wp_delete_attachment( $deleted_id, true );
		$product = wc_get_product( $product->get_id() );

		$this->assertSame( array( 0 ), ProductGalleryUtils::get_media_ids( ProductMediaGallery::get_product_media_gallery_items_for_display( $product ) ) );
		$this->assertSame( array( '0' ), ProductGalleryUtils::get_product_gallery_image_ids( $product ) );

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_single' );
		$this->assertCount( 1, $media_data );
		$this->assertSame( 0, $media_data[0]['id'] );
		$this->assertNotEmpty( $media_data[0]['src'] );
	}

	/**
	 * Test get_product_gallery_media_data method with composed image and video items.
	 *
	 * @testdox Should include positioned video items in product gallery media data.
	 */
	public function test_get_product_gallery_media_data_supports_videos() {
		update_option( ProductMediaGallery::ENABLE_OPTION_NAME, 'yes' );

		$product = \WC_Helper_Product::create_simple_product();

		$image_id  = $this->create_image_attachment( 'Gallery Image', 'gallery.jpg' );
		$poster_id = $this->create_image_attachment( 'Video Poster', 'poster.jpg' );
		$video_id  = wp_insert_attachment(
			array(
				'post_title'     => 'Product Video',
				'post_type'      => 'attachment',
				'post_mime_type' => 'video/mp4',
				'guid'           => 'https://example.com/product-video.mp4',
			)
		);

		update_post_meta( $video_id, '_thumbnail_id', $poster_id );

		$product->set_gallery_image_ids( array( $image_id ) );
		$product->save();

		ProductMediaGallery::set_stored_video_gallery_items(
			$product,
			array(
				array(
					'source_type' => 'attachment',
					'id'          => $video_id,
					'position'    => 0,
				),
			)
		);

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_thumbnail' );

		$this->assertCount( 2, $media_data );
		$this->assertSame( $video_id, $media_data[0]['id'] );
		$this->assertSame( 'video', $media_data[0]['media_type'] );
		$this->assertSame( $poster_id, $media_data[0]['poster_id'] );
		$this->assertSame( 'https://example.com/product-video.mp4', $media_data[0]['video_src'] );
		$this->assertSame( array(), $media_data[0]['settings'] );
		$this->assertSame( $image_id, $media_data[1]['id'] );
		$this->assertSame( 'image', $media_data[1]['media_type'] );

		$product->delete( true );
		wp_delete_attachment( $image_id, true );
		wp_delete_attachment( $poster_id, true );
		wp_delete_attachment( $video_id, true );
	}

	/**
	 * Test get_product_gallery_media_data method with stored gallery videos.
	 *
	 * @testdox Should keep the featured image before positioned gallery videos.
	 */
	public function test_get_product_gallery_media_data_prepends_featured_image_to_gallery_only_media() {
		update_option( ProductMediaGallery::ENABLE_OPTION_NAME, 'yes' );

		$product = \WC_Helper_Product::create_simple_product();

		$featured_image_id = $this->create_image_attachment( 'Featured Image', 'featured.jpg' );
		$video_id          = wp_insert_attachment(
			array(
				'post_title'     => 'Product Video',
				'post_type'      => 'attachment',
				'post_mime_type' => 'video/mp4',
				'guid'           => 'https://example.com/product-video.mp4',
			)
		);

		$product->set_image_id( $featured_image_id );
		ProductMediaGallery::set_stored_video_gallery_items(
			$product,
			array(
				array(
					'source_type' => 'attachment',
					'id'          => $video_id,
					'position'    => 0,
					'poster_id'   => $featured_image_id,
				),
			)
		);

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_thumbnail' );

		$this->assertCount( 2, $media_data );
		$this->assertSame( $featured_image_id, $media_data[0]['id'] );
		$this->assertSame( 'image', $media_data[0]['media_type'] );
		$this->assertSame( $video_id, $media_data[1]['id'] );
		$this->assertSame( 'video', $media_data[1]['media_type'] );

		$product->delete( true );
		wp_delete_attachment( $featured_image_id, true );
		wp_delete_attachment( $video_id, true );
	}

	/**
	 * Test get_product_gallery_media_count method with stored videos while the feature is disabled.
	 *
	 * @testdox Should ignore stored video media when product gallery videos are disabled.
	 */
	public function test_get_product_gallery_media_count_ignores_stored_videos_when_feature_disabled() {
		$product = \WC_Helper_Product::create_simple_product();

		$featured_image_id = $this->create_image_attachment( 'Featured Image', 'featured.jpg' );
		$video_id          = wp_insert_attachment(
			array(
				'post_title'     => 'Product Video',
				'post_type'      => 'attachment',
				'post_mime_type' => 'video/mp4',
				'guid'           => 'https://example.com/product-video.mp4',
			)
		);

		$product->set_image_id( $featured_image_id );
		ProductMediaGallery::set_stored_video_gallery_items(
			$product,
			array(
				array(
					'source_type' => 'attachment',
					'id'          => $video_id,
					'position'    => 0,
				),
			)
		);

		$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_thumbnail' );

		$this->assertSame( 1, ProductGalleryUtils::get_product_gallery_media_count( $product ) );
		$this->assertCount( 1, $media_data );
		$this->assertSame( $featured_image_id, $media_data[0]['id'] );
		$this->assertSame( 'image', $media_data[0]['media_type'] );

		$product->delete( true );
		wp_delete_attachment( $featured_image_id, true );
		wp_delete_attachment( $video_id, true );
	}


	/**
	 * Image providers can supply renderable images without a local attached file.
	 */
	public function test_get_product_gallery_media_data_preserves_filter_provided_image(): void {
		$product  = \WC_Helper_Product::create_simple_product();
		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'External Gallery Image',
				'post_mime_type' => 'image/jpeg',
				'guid'           => 'https://example.com/external.jpg',
			)
		);
		$image_url      = 'https://example.com/renderable.jpg';
		$image_downsize = static function ( $downsize, $attachment_id ) use ( $image_id, $image_url ) {
			return $image_id === $attachment_id ? array( $image_url, 100, 100, false ) : $downsize;
		};

		add_filter( 'image_downsize', $image_downsize, 10, 2 );

		try {
			$product->set_gallery_image_ids( array( $image_id ) );
			$product->save();

			$this->assertFalse( wp_attachment_is_image( $image_id ) );
			$this->assertSame( array( (string) $image_id ), ProductGalleryUtils::get_product_gallery_image_ids( $product ) );

			$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_single' );
			$this->assertSame( array( $image_id ), array_column( $media_data, 'id' ) );
			$this->assertSame( $image_url, $media_data[0]['src'] );
		} finally {
			remove_filter( 'image_downsize', $image_downsize, 10 );
			$product->delete( true );
			wp_delete_attachment( $image_id, true );
		}
	}

	/**
	 * An image attachment with no usable source should not add an empty slide.
	 */
	public function test_get_product_gallery_media_data_ignores_unrenderable_guid_only_image(): void {
		$product  = \WC_Helper_Product::create_simple_product();
		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Missing Gallery Image',
				'post_mime_type' => 'image/jpeg',
				'guid'           => 'https://example.com/missing.jpg',
			)
		);

		try {
			$product->set_gallery_image_ids( array( $image_id ) );
			$product->save();

			$this->assertFalse( wp_get_attachment_image_src( $image_id, 'full' ) );
			$this->assertSame( array( '0' ), ProductGalleryUtils::get_product_gallery_image_ids( $product ) );

			$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_single' );
			$this->assertSame( array( 0 ), array_column( $media_data, 'id' ) );
			$this->assertNotEmpty( $media_data[0]['src'] );
		} finally {
			$product->delete( true );
			wp_delete_attachment( $image_id, true );
		}
	}

	/**
	 * WordPress supports renderable image metadata even without an attached file.
	 */
	public function test_get_product_gallery_media_data_preserves_metadata_image(): void {
		$product  = \WC_Helper_Product::create_simple_product();
		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Metadata Gallery Image',
				'post_mime_type' => 'image/jpeg',
				'guid'           => 'https://example.com/original.jpg',
			)
		);

		update_post_meta(
			$image_id,
			'_wp_attachment_metadata',
			array(
				'sizes' => array(
					'full' => array(
						'file'   => 'preview.jpg',
						'width'  => 100,
						'height' => 100,
					),
				),
			)
		);

		try {
			$product->set_gallery_image_ids( array( $image_id ) );
			$product->save();

			$this->assertFalse( wp_attachment_is_image( $image_id ) );
			$this->assertSame( array( (string) $image_id ), ProductGalleryUtils::get_product_gallery_image_ids( $product ) );

			$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, 'woocommerce_single' );
			$this->assertSame( array( $image_id ), array_column( $media_data, 'id' ) );
			$this->assertSame( 'https://example.com/preview.jpg', $media_data[0]['src'] );
		} finally {
			$product->delete( true );
			wp_delete_attachment( $image_id, true );
		}
	}


	/**
	 * Size-specific providers must keep gallery IDs and sources consistent.
	 */
	public function test_get_product_gallery_media_data_preserves_size_specific_image(): void {
		$product  = \WC_Helper_Product::create_simple_product();
		$image_id = wp_insert_attachment(
			array(
				'post_title'     => 'Size-specific Gallery Image',
				'post_mime_type' => 'image/jpeg',
				'guid'           => 'https://example.com/size-specific.jpg',
			)
		);
		$image_url      = 'https://example.com/gallery-single.jpg';
		$thumbnail_url  = 'https://example.com/gallery-thumbnail.jpg';
		$available_size = 'woocommerce_single';
		$image_downsize = static function ( $downsize, $attachment_id, $size ) use ( $image_id, $image_url, $thumbnail_url, &$available_size ) {
			if ( $image_id !== $attachment_id || $available_size !== $size ) {
				return $downsize;
			}

			return array( 'woocommerce_single' === $size ? $image_url : $thumbnail_url, 100, 100, false );
		};

		add_filter( 'image_downsize', $image_downsize, 10, 3 );

		try {
			$product->set_gallery_image_ids( array( $image_id ) );
			$product->save();

			$this->assertFalse( wp_attachment_is_image( $image_id ) );
			$this->assertFalse( wp_get_attachment_image_src( $image_id, 'full' ) );

			foreach ( array( 'woocommerce_single' => $image_url, 'woocommerce_thumbnail' => $thumbnail_url ) as $available_size => $expected_url ) {
				$this->assertSame( array( (string) $image_id ), ProductGalleryUtils::get_product_gallery_image_ids( $product ) );
				$this->assertSame( array( $image_id ), ProductGalleryUtils::get_media_ids( ProductGalleryUtils::get_all_media_items( $product ) ) );
				$this->assertSame( 1, ProductGalleryUtils::get_product_gallery_media_count( $product ) );

				foreach ( array( 'woocommerce_single', 'woocommerce_thumbnail', 'full' ) as $size ) {
					$media_data = ProductGalleryUtils::get_product_gallery_media_data( $product, $size );
					$this->assertSame( array( $image_id ), array_column( $media_data, 'id' ) );
					$this->assertSame( $expected_url, $media_data[0]['src'] );
				}
			}
		} finally {
			remove_filter( 'image_downsize', $image_downsize, 10 );
			$product->delete( true );
			wp_delete_attachment( $image_id, true );
		}
	}
}
