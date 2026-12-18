<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare( strict_types = 1 );
namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Integrations\Core\Renderer\Blocks;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer\Rendering_Context;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Gallery;

/**
 * Integration test for Gallery class
 */
class Gallery_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Gallery renderer instance
	 *
	 * @var Gallery
	 */
	private $gallery_renderer;

	/**
	 * Gallery block configuration
	 *
	 * @var array
	 */
	private $parsed_gallery = array(
		'blockName'   => 'core/gallery',
		'attrs'       => array(
			'columns'     => 2,
			'randomOrder' => true,
			'linkTo'      => 'none',
		),
		'innerHTML'   => '<figure class="wp-block-gallery has-nested-images columns-2 is-cropped"></figure>',
		'innerBlocks' => array(
			0 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1"/><figcaption class="wp-element-caption">Caption 1</figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1"/><figcaption class="wp-element-caption">Caption 1</figcaption></figure>',
				),
			),
			1 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 2,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image2.jpg" alt="Image 2" class="wp-image-2"/><figcaption class="wp-element-caption">Caption 2</figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image2.jpg" alt="Image 2" class="wp-image-2"/><figcaption class="wp-element-caption">Caption 2</figcaption></figure>',
				),
			),
			2 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 3,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image3.jpg" alt="Image 3" class="wp-image-3"/><figcaption class="wp-element-caption">Caption 3</figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image3.jpg" alt="Image 3" class="wp-image-3"/><figcaption class="wp-element-caption">Caption 3</figcaption></figure>',
				),
			),
		),
	);

	/**
	 * Rendering context instance.
	 *
	 * @var Rendering_Context
	 */
	private $rendering_context;

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->gallery_renderer  = new Gallery();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Test it renders gallery content
	 */
	public function testItRendersGalleryContent(): void {
		$rendered = $this->gallery_renderer->render( '', $this->parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered );
		$this->assertStringContainsString( 'image2.jpg', $rendered );
		$this->assertStringContainsString( 'image3.jpg', $rendered );
	}

	/**
	 * The gallery wrapper table must not carry an `align="left"`/`align="right"` attribute: those
	 * render as `float` in email clients, pulling the gallery out of normal flow so the following
	 * block (e.g. a heading) fails to clear it and loses its vertical gap. Horizontal alignment must
	 * instead come from the `text-align` CSS declaration, which keeps the gallery in normal flow.
	 */
	public function testItDoesNotFloatWrapperTableWithAlignAttribute(): void {
		$rendered = $this->gallery_renderer->render( '', $this->parsed_gallery, $this->rendering_context );

		// Locate the gallery wrapper table by its class. Parsing the tag with WP_HTML_Tag_Processor is
		// more robust than matching the raw HTML string, and matches the convention used elsewhere here.
		$processor = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue(
			$processor->next_tag(
				array(
					'tag_name'   => 'table',
					'class_name' => 'email-block-gallery',
				)
			),
			'Expected a gallery wrapper table with the email-block-gallery class.'
		);

		// No float-triggering align attribute on the wrapper table ( get_attribute() is null when absent ).
		$this->assertNull( $processor->get_attribute( 'align' ) );

		// Alignment is preserved via the text-align CSS declaration instead, keeping the block in normal flow.
		$style = $processor->get_attribute( 'style' );
		$this->assertIsString( $style );
		$this->assertStringContainsString( 'text-align', $style );
	}

	/**
	 * Test it handles different column counts
	 */
	public function testItHandlesDifferentColumnCounts(): void {
		// Test 1 column.
		$parsed_gallery_1_col                     = $this->parsed_gallery;
		$parsed_gallery_1_col['attrs']['columns'] = 1;

		$rendered_1_col = $this->gallery_renderer->render( '', $parsed_gallery_1_col, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered_1_col );

		// Test 3 columns.
		$parsed_gallery_3_col                     = $this->parsed_gallery;
		$parsed_gallery_3_col['attrs']['columns'] = 3;

		$rendered_3_col = $this->gallery_renderer->render( '', $parsed_gallery_3_col, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered_3_col );

		// Test 5 columns (maximum).
		$parsed_gallery_5_col                     = $this->parsed_gallery;
		$parsed_gallery_5_col['attrs']['columns'] = 5;

		$rendered_5_col = $this->gallery_renderer->render( '', $parsed_gallery_5_col, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered_5_col );
	}

	/**
	 * Test it handles invalid column counts
	 */
	public function testItHandlesInvalidColumnCounts(): void {
		// Test 0 columns (should default to 3).
		$parsed_gallery_0_col                     = $this->parsed_gallery;
		$parsed_gallery_0_col['attrs']['columns'] = 0;

		$rendered_0_col = $this->gallery_renderer->render( '', $parsed_gallery_0_col, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered_0_col );

		// Test 10 columns (should be limited to 8).
		$parsed_gallery_10_col                     = $this->parsed_gallery;
		$parsed_gallery_10_col['attrs']['columns'] = 10;

		$rendered_10_col = $this->gallery_renderer->render( '', $parsed_gallery_10_col, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered_10_col );
	}

	/**
	 * Test it handles custom styling
	 */
	public function testItHandlesCustomStyling(): void {
		$parsed_gallery                   = $this->parsed_gallery;
		$parsed_gallery['attrs']['style'] = array(
			'border'  => array(
				'color'  => '#123456',
				'radius' => '10px',
				'width'  => '2px',
				'style'  => 'solid',
			),
			'color'   => array(
				'background' => '#abcdef',
			),
			'spacing' => array(
				'padding' => array(
					'bottom' => '5px',
					'left'   => '15px',
					'right'  => '20px',
					'top'    => '10px',
				),
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'background-color:#abcdef;', $rendered );
		$this->assertStringContainsString( 'border-color:#123456;', $rendered );
		$this->assertStringContainsString( 'border-radius:10px;', $rendered );
		$this->assertStringContainsString( 'border-width:2px;', $rendered );
		$this->assertStringContainsString( 'border-style:solid;', $rendered );
		$this->assertStringContainsString( 'padding-bottom:5px;', $rendered );
		$this->assertStringContainsString( 'padding-left:15px;', $rendered );
		$this->assertStringContainsString( 'padding-right:20px;', $rendered );
		$this->assertStringContainsString( 'padding-top:10px;', $rendered );
	}

	/**
	 * Test it handles custom color and background
	 */
	public function testItHandlesCustomColorAndBackground(): void {
		$parsed_gallery                                    = $this->parsed_gallery;
		$parsed_gallery['attrs']['style']['color']['text'] = '#123456';
		$parsed_gallery['attrs']['style']['color']['background'] = '#654321';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'color:#123456;', $rendered );
		$this->assertStringContainsString( 'background-color:#654321;', $rendered );
	}

	/**
	 * Test it preserves classes set by editor
	 */
	public function testItPreservesClassesSetByEditor(): void {
		$parsed_gallery = $this->parsed_gallery;
		$content        = '<figure class="wp-block-gallery has-nested-images columns-2 is-cropped editor-class-1 another-class"></figure>';

		$rendered = $this->gallery_renderer->render( $content, $parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'wp-block-gallery has-nested-images columns-2 is-cropped editor-class-1 another-class', $rendered );
	}


	/**
	 * Test it correctly extracts images and removes figure wrappers
	 */
	public function testItCorrectlyExtractsImagesAndRemovesFigureWrappers(): void {
		$parsed_gallery = $this->parsed_gallery;
		// Update innerBlocks with test image.
		$parsed_gallery['innerBlocks'] = array(
			0 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="test-image.jpg" alt="Test Image" class="wp-image-1"/><figcaption class="wp-element-caption">Test Caption</figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="test-image.jpg" alt="Test Image" class="wp-image-1"/><figcaption class="wp-element-caption">Test Caption</figcaption></figure>',
				),
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'test-image.jpg', $rendered );
		$this->assertStringContainsString( 'Test Caption', $rendered );
		// Should not contain the figure wrapper.
		$this->assertStringNotContainsString( '<figure class="wp-block-image', $rendered );
	}

	/**
	 * Test it handles gallery with captions
	 */
	public function testItHandlesGalleryWithCaptions(): void {
		$parsed_gallery = $this->parsed_gallery;
		// Update innerBlocks with test images with captions.
		$parsed_gallery['innerBlocks'] = array(
			0 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1"/><figcaption class="wp-element-caption">Photo by <a href="https://example.com">Photographer</a></figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1"/><figcaption class="wp-element-caption">Photo by <a href="https://example.com">Photographer</a></figcaption></figure>',
				),
			),
			1 => array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => 2,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image2.jpg" alt="Image 2" class="wp-image-2"/><figcaption class="wp-element-caption">Another photo</figcaption></figure>',
				'innerContent' => array(
					0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image2.jpg" alt="Image 2" class="wp-image-2"/><figcaption class="wp-element-caption">Another photo</figcaption></figure>',
				),
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		$this->assertStringContainsString( 'image1.jpg', $rendered );
		$this->assertStringContainsString( 'image2.jpg', $rendered );
		$this->assertStringContainsString( 'Photo by', $rendered );
		$this->assertStringContainsString( 'Another photo', $rendered );
		$this->assertStringContainsString( 'href="https://example.com"', $rendered );
	}

	/**
	 * Test it handles image links when present in innerHTML.
	 */
	public function testItHandlesImageLinks(): void {
		// Test with linked images in innerHTML.
		$parsed_gallery_with_links = $this->parsed_gallery;

		// Update first image to have a link in innerHTML.
		$parsed_gallery_with_links['innerBlocks'][0]['innerHTML'] = '<figure class="wp-block-image size-large"><a href="https://example.com/image1.jpg"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1"/></a><figcaption class="wp-element-caption">Caption 1</figcaption></figure>';

		// Update second image to have a different link in innerHTML.
		$parsed_gallery_with_links['innerBlocks'][1]['innerHTML'] = '<figure class="wp-block-image size-large"><a href="https://example.com/?attachment_id=2"><img src="https://example.com/image2.jpg" alt="Image 2" class="wp-image-2"/></a><figcaption class="wp-element-caption">Caption 2</figcaption></figure>';

		// Third image has no link.
		$parsed_gallery_with_links['innerBlocks'][2]['innerHTML'] = '<figure class="wp-block-image size-large"><img src="https://example.com/image3.jpg" alt="Image 3" class="wp-image-3"/><figcaption class="wp-element-caption">Caption 3</figcaption></figure>';

		$rendered_with_links = $this->gallery_renderer->render( '', $parsed_gallery_with_links, $this->rendering_context );

		// Verify that links are preserved when present in innerHTML.
		$this->assertStringContainsString( '<a href="https://example.com/image1.jpg">', $rendered_with_links );
		$this->assertStringContainsString( '<a href="https://example.com/?attachment_id=2">', $rendered_with_links );

		// Verify that images without links don't get wrapped in anchor tags.
		$this->assertStringContainsString( '<img width="596" src="https://example.com/image3.jpg"', $rendered_with_links );
		$this->assertStringNotContainsString( '<a href="https://example.com/image3.jpg">', $rendered_with_links );
	}

	/**
	 * Test gallery caption support.
	 */
	public function testItHandlesGalleryCaption(): void {
		// Create a gallery with caption.
		$gallery_with_caption = '<!-- wp:gallery {"columns":2} -->
<figure class="wp-block-gallery has-nested-images columns-2 is-cropped">
<!-- wp:image {"id":1,"sizeSlug":"large","linkDestination":"none"} -->
<figure class="wp-block-image size-large"><img src="image1.jpg" alt=""/></figure>
<!-- /wp:image -->
<!-- wp:image {"id":2,"sizeSlug":"large","linkDestination":"none"} -->
<figure class="wp-block-image size-large"><img src="image2.jpg" alt=""/></figure>
<!-- /wp:image -->
<figcaption class="blocks-gallery-caption wp-element-caption">Gallery caption</figcaption>
</figure>
<!-- /wp:gallery -->';

		$parsed_gallery                = parse_blocks( $gallery_with_caption )[0];
		$parsed_gallery['innerBlocks'] = array(
			array(
				'blockName' => 'core/image',
				'attrs'     => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerHTML' => '<figure class="wp-block-image size-large"><img src="image1.jpg" alt=""/></figure>',
			),
			array(
				'blockName' => 'core/image',
				'attrs'     => array(
					'id'              => 2,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerHTML' => '<figure class="wp-block-image size-large"><img src="image2.jpg" alt=""/></figure>',
			),
		);

		$rendered = $this->gallery_renderer->render( $gallery_with_caption, $parsed_gallery, $this->rendering_context );

		// Check that gallery caption is rendered and centered.
		$this->assertStringContainsString( 'Gallery caption', $rendered );
		$this->assertStringContainsString( 'blocks-gallery-caption', $rendered );
		$this->assertStringContainsString( 'text-align: center', $rendered );
	}

	/**
	 * Test it applies a gallery-level aspect ratio crop to every image.
	 */
	public function testItAppliesGalleryLevelAspectRatioCrop(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// Every image should be cropped square via inline CSS the sanitizer would otherwise strip.
		$this->assertSame( 3, substr_count( $rendered, 'object-fit: cover' ), 'Each image should get object-fit: cover.' );
		$this->assertSame( 3, substr_count( $rendered, 'aspect-ratio: 1' ), 'Each image should get the gallery aspect ratio.' );
	}

	/**
	 * Test a per-image aspect ratio overrides the gallery-level one.
	 */
	public function testItLetsPerImageAspectRatioOverrideGalleryLevel(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		$parsed_gallery['innerBlocks'][0]['attrs']['aspectRatio'] = '4/3';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// The overriding image uses its own ratio, the others fall back to the gallery ratio.
		$this->assertStringContainsString( 'aspect-ratio: 4/3', $rendered );
		$this->assertSame( 2, substr_count( $rendered, 'aspect-ratio: 1;' ), 'The two non-overridden images keep the gallery ratio.' );
		$this->assertSame( 3, substr_count( $rendered, 'object-fit: cover' ), 'All three images are still cropped.' );
	}

	/**
	 * Test an invalid per-image aspect ratio falls back to the gallery ratio rather than
	 * disabling the crop for that image.
	 */
	public function testItFallsBackToGalleryRatioWhenPerImageOverrideIsInvalid(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		$parsed_gallery['innerBlocks'][0]['attrs']['aspectRatio'] = 'not-a-ratio';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// All three images (including the one with the malformed override) use the gallery ratio.
		$this->assertSame( 3, substr_count( $rendered, 'aspect-ratio: 1;' ), 'The malformed override falls back to the gallery ratio.' );
		$this->assertSame( 3, substr_count( $rendered, 'object-fit: cover' ), 'Every image is still cropped.' );
		$this->assertStringNotContainsString( 'not-a-ratio', $rendered, 'The invalid value is never emitted into the markup.' );
	}

	/**
	 * Test galleries without known image dimensions are left uncropped.
	 */
	public function testItDoesNotCropWhenImageDimensionsAreUnknown(): void {
		$rendered = $this->gallery_renderer->render( '', $this->parsed_gallery, $this->rendering_context );

		$this->assertStringNotContainsString( 'object-fit', $rendered );
		$this->assertStringNotContainsString( 'aspect-ratio', $rendered );
	}

	/**
	 * Test automatic cropping with the existing crop URL filter.
	 *
	 * @testdox Crops mixed rows and respects explicit ratios and crop opt-outs.
	 *
	 * @param array       $attrs Additional gallery attributes.
	 * @param array       $sizes Image dimensions or markup for a rejected image.
	 * @param array       $expected Ratios passed to the server crop filter, in render order.
	 * @param int         $caption_count Number of captions expected in the rendered gallery.
	 * @param string|null $first_image_ratio Explicit ratio for the first image, if any.
	 * @phpstan-param list<array{int, int}|string> $sizes
	 * @testWith [{}, [[900,600],[600,900],[900,600]], ["600/900","600/900"]]
	 *           [{"imageCrop":true,"aspectRatio":"auto"}, [[900,600],"<img alt='No source'>",[600,900],[900,600]], ["600/900","600/900"]]
	 *           [{"columns":3}, [[900,600],"<img alt='No source'><figcaption>Caption</figcaption>",[600,900]], ["600/900","600/900"], 1]
	 *           [{"imageCrop":false}, [[900,600],[600,900],[900,600]], []]
	 *           [{}, [[900,600],[600,400],[900,600]], []]
	 *           [{}, [[900,600],[900,600]], ["1","1"], 0, "1"]
	 */
	public function testItCropsMixedGalleryRowsToFit( array $attrs, array $sizes, array $expected, int $caption_count = 0, ?string $first_image_ratio = null ): void {
		$gallery          = $this->build_gallery_with_images( count( $sizes ), 2 );
		$gallery['attrs'] = array_merge( $gallery['attrs'], $attrs );
		$sources          = array();
		foreach ( $sizes as $index => $size ) {
			$gallery['innerBlocks'][ $index ]['attrs'] = array();
			if ( is_array( $size ) ) {
				$src       = "https://example.com/image$index.jpg";
				$sources[] = $src;
				$gallery['innerBlocks'][ $index ]['innerHTML'] = sprintf( '<img src="%s" width="%d" height="%d">', $src, $size[0], $size[1] );
			} else {
				$gallery['innerBlocks'][ $index ]['innerHTML'] = $size;
			}
		}
		if ( null !== $first_image_ratio ) {
			$gallery['innerBlocks'][0]['attrs']['aspectRatio'] = $first_image_ratio;
		}

		$ratios = array();
		$filter = function ( $url, $ratio ) use ( &$ratios ) {
			$ratios[ $url ] = $ratio;
			return add_query_arg( 'crop', '1', $url );
		};
		add_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10, 2 );
		try {
			$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );
		} finally {
			remove_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10 );
		}

		$expected_crops = array_combine( array_slice( $sources, 0, count( $expected ) ), $expected );
		$this->assertSame( $expected_crops, $ratios );
		$html = new \WP_HTML_Tag_Processor( $rendered );
		foreach ( $sources as $src ) {
			$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ) );
			$expected_src = isset( $expected_crops[ $src ] ) ? add_query_arg( 'crop', '1', $src ) : $src;
			$this->assertSame( $expected_src, $html->get_attribute( 'src' ) );
		}
		$this->assertFalse( $html->next_tag( array( 'tag_name' => 'img' ) ) );
		$this->assertSame( $caption_count, substr_count( $rendered, '>Caption</div>' ) );
	}

	/**
	 * Test fallback when the attachment lacks dimension metadata.
	 *
	 * @testdox Uses saved dimensions when a resize service supplies defaults for missing metadata.
	 * @param string $dimensions Saved image dimensions in the HTML.
	 * @param int    $crop_count Expected instances of the crop ratio.
	 * @param bool   $generated_size Whether a metadata filter supplies an intermediate size.
	 * @testWith ["", 0, false]
	 *           [" width=\"600\" height=\"900\"", 2, false]
	 *           ["", 0, true]
	 *           [" width=\"600\" height=\"900\"", 2, true]
	 */
	public function testItDoesNotUseResizeDefaultsForAutomaticCropping( string $dimensions, int $crop_count, bool $generated_size ): void {
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertIsInt( $attachment_id );

		$gallery                                = $this->build_gallery_with_images( 2, 2 );
		$gallery['innerBlocks'][0]['attrs']     = array(
			'id'       => $attachment_id,
			'sizeSlug' => 'large',
		);
		$gallery['innerBlocks'][0]['innerHTML'] = '<img src="https://example.com/portrait.jpg"' . $dimensions . '>';
		$gallery['innerBlocks'][1]['attrs']     = array();
		$gallery['innerBlocks'][1]['innerHTML'] = '<img src="https://example.com/landscape.jpg" width="900" height="600">';
		add_filter(
			'image_downsize',
			static function ( $size, $id ) use ( $attachment_id ) {
				return $attachment_id === $id ? array( 'https://example.com/portrait.jpg', 1024, 1024, false ) : $size;
			},
			10,
			2
		);
		if ( $generated_size ) {
			wp_update_attachment_metadata( $attachment_id, array( 'file' => 'portrait.jpg' ) );
			add_filter(
				'wp_get_attachment_metadata',
				static function ( $metadata, $id ) use ( $attachment_id ) {
					if ( $attachment_id === $id ) {
						$metadata['sizes']['large'] = array(
							'width'  => 1024,
							'height' => 1024,
						);
					}
					return $metadata;
				},
				10,
				2
			);
		}

		$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );

		$this->assertSame( $crop_count, substr_count( $rendered, 'aspect-ratio:' ) );
		$this->assertSame( $crop_count, substr_count( $rendered, 'aspect-ratio: 600/900;' ) );
	}

	/**
	 * Test attachment dimensions with current, stale, and malformed source data.
	 *
	 * @testdox Uses the attachment dimensions when they match the saved gallery image.
	 *
	 * @param string      $source Image filename saved in the gallery.
	 * @param string|null $variant A change to the thumbnail metadata or filtered source.
	 * @param string      $ratio Expected ratio for the row.
	 * @testWith ["portrait-150x150.jpg", null, "150/150"]
	 *           ["portrait-600x900.jpg", null, "600/900"]
	 *           ["portrait-150x150.jpg", "invalid-height", "600/900"]
	 *           ["portrait-150x150.jpg", "missing-file", "600/900"]
	 *           ["portrait-150x150.jpg", "cdn", "150/200"]
	 *           ["portrait-150x150.jpg", "cdn-without-file", "150/150"]
	 *           ["portrait-150x150.jpg", "missing-full-height", "150/150"]
	 */
	public function testItUsesTheSelectedAttachmentSizeForAutomaticCropping( string $source, ?string $variant, string $ratio ): void {
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertIsInt( $attachment_id );
		update_attached_file( $attachment_id, 'portrait.jpg' );

		$thumbnail = array(
			'width'  => 150,
			'height' => 150,
		);
		if ( ! in_array( $variant, array( 'missing-file', 'cdn-without-file' ), true ) ) {
			$thumbnail['file'] = 'portrait-150x150.jpg';
		}
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'file'   => 'portrait.jpg',
				'width'  => 900,
				'height' => 'missing-full-height' === $variant ? null : 600,
				'sizes'  => array( 'thumbnail' => $thumbnail ),
			)
		);
		$attachment_url = wp_get_attachment_url( $attachment_id );
		$this->assertIsString( $attachment_url );

		$url = trailingslashit( dirname( $attachment_url ) ) . $source;
		if ( 'invalid-height' === $variant || 'cdn' === $variant ) {
			$url = 'https://cdn.example.com/' . $source;
			add_filter(
				'wp_get_attachment_image_src',
				static function ( $size, $id ) use ( $attachment_id, $variant, $url ) {
					if ( $attachment_id === $id ) {
						return array( $url, 150, 'cdn' === $variant ? 200 : 'unknown', true );
					}
					return $size;
				},
				10,
				2
			);
		}

		if ( 'cdn-without-file' === $variant ) {
			$url = 'https://cdn.example.com/' . $source;
			add_filter(
				'image_downsize',
				static function ( $size, $id ) use ( $attachment_id, $url ) {
					return $attachment_id === $id ? array( $url, 150, 150, true ) : $size;
				},
				10,
				2
			);
		}

		if ( 'missing-full-height' === $variant ) {
			add_filter(
				'image_downsize',
				function ( $size, $id ) use ( $attachment_id ) {
					$this->assertNotSame( $attachment_id, $id, 'The resize service requires both original dimensions.' );
					return $size;
				},
				10,
				2
			);
		}

		$dimensions                             = in_array( $variant, array( 'cdn', 'cdn-without-file' ), true ) ? '' : ' width="600" height="900"';
		$gallery                                = $this->build_gallery_with_images( 2, 2 );
		$gallery['innerBlocks'][0]['attrs']     = array(
			'id'       => $attachment_id,
			'sizeSlug' => 'thumbnail',
		);
		$gallery['innerBlocks'][0]['innerHTML'] = '<img src="' . esc_url( $url ) . '"' . $dimensions . '>';
		$gallery['innerBlocks'][1]['attrs']     = array();
		$gallery['innerBlocks'][1]['innerHTML'] = '<img src="https://example.com/landscape.jpg" width="900" height="600">';

		$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );

		$this->assertSame( 2, substr_count( $rendered, 'aspect-ratio: ' . $ratio . ';' ) );
	}

	/**
	 * Test layout rounding does not turn two equal image shapes into a crop.
	 *
	 * @testdox Uses file dimensions when WordPress returns rounded display dimensions.
	 * @param bool $intermediate Whether a stored intermediate file matches the saved source.
	 * @testWith [false]
	 *           [true]
	 */
	public function testItDoesNotCropEqualImageShapesWhenDisplayDimensionsAreRounded( bool $intermediate ): void {
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertIsInt( $attachment_id );
		update_attached_file( $attachment_id, 'banner.jpg' );
		$metadata = array(
			'file'   => 'banner.jpg',
			'width'  => $intermediate ? 2400 : 4800,
			'height' => $intermediate ? 600 : 200,
		);
		if ( $intermediate ) {
			$metadata['sizes']['medium'] = array(
				'file'   => 'banner-2400x100.jpg',
				'width'  => 2400,
				'height' => 100,
			);
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );
		update_option( 'medium_size_w', 300 );
		update_option( 'medium_size_h', 300 );
		$attachment_url = wp_get_attachment_url( $attachment_id );
		$this->assertIsString( $attachment_url );
		$url = $intermediate ? path_join( dirname( $attachment_url ), 'banner-2400x100.jpg' ) : $attachment_url;
		$this->assertSame( array( $url, 300, 13, $intermediate ), wp_get_attachment_image_src( $attachment_id, 'medium' ) );

		$gallery                                = $this->build_gallery_with_images( 2, 2 );
		$gallery['innerBlocks'][0]['attrs']     = array(
			'id'       => $attachment_id,
			'sizeSlug' => 'medium',
		);
		$gallery['innerBlocks'][0]['innerHTML'] = '<img src="' . esc_url( $url ) . '">';
		$gallery['innerBlocks'][1]['attrs']     = array();
		$gallery['innerBlocks'][1]['innerHTML'] = '<img src="https://example.com/banner.jpg" width="2400" height="100">';

		$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );

		$this->assertStringNotContainsString( 'aspect-ratio:', $rendered );
	}

	/**
	 * Test matching the original file with width-only queries and malformed intermediate metadata.
	 *
	 * @testdox Preserves automatic cropping when the same file was saved at a different width.
	 * @param string $query Query saved on the image URL.
	 * @param int    $crop_count Number of images expected to crop.
	 * @param array  $malformed_sizes Optional malformed intermediate metadata.
	 * @testWith ["?w=190", 2]
	 *           ["?w=190&h=190&crop=1", 0]
	 *           ["?w=0190", 0]
	 *           ["?w=190#image", 0]
	 *           ["", 2, {"large":"invalid"}]
	 *           ["?w=190&crop=1", 0, {"large":{"file":["invalid"],"width":150,"height":150}}]
	 */
	public function testItUsesOriginalDimensionsForMatchingImageUrls( string $query, int $crop_count, array $malformed_sizes = array() ): void {
		$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'image/jpeg' ) );
		$this->assertIsInt( $attachment_id );
		update_attached_file( $attachment_id, 'portrait.jpg' );
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'file'   => 'portrait.jpg',
				'width'  => 600,
				'height' => 900,
				'sizes'  => $malformed_sizes,
			)
		);
		$attachment_url = wp_get_attachment_url( $attachment_id );
		$this->assertIsString( $attachment_url );

		add_filter(
			'image_downsize',
			function ( $size, $id ) use ( $attachment_id, $attachment_url, $malformed_sizes ) {
				if ( $attachment_id === $id ) {
					$this->assertEmpty( $malformed_sizes, 'The resize provider should only read valid size metadata.' );
					return array( $attachment_url . '?w=600', 600, 900, false );
				}
				return $size;
			},
			10,
			2
		);
		$gallery                                = $this->build_gallery_with_images( 2, 2 );
		$gallery['innerBlocks'][0]['attrs']     = array(
			'id'       => $attachment_id,
			'sizeSlug' => 'large',
		);
		$gallery['innerBlocks'][0]['innerHTML'] = '<img src="' . esc_url( $attachment_url . $query ) . '">';
		$gallery['innerBlocks'][1]['attrs']     = array();
		$gallery['innerBlocks'][1]['innerHTML'] = '<img src="https://example.com/landscape.jpg" width="900" height="600">';

		$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );

		$this->assertSame( $crop_count, substr_count( $rendered, 'aspect-ratio:' ) );
		$this->assertSame( $crop_count, substr_count( $rendered, 'aspect-ratio: 600/900;' ) );
	}

	/**
	 * Test an invalid aspect ratio value is ignored rather than injected into the markup.
	 */
	public function testItIgnoresInvalidAspectRatioValues(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = 'cover; background:url(javascript:alert(1))';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringNotContainsString( 'object-fit', $rendered );
		$this->assertStringNotContainsString( 'aspect-ratio', $rendered );
		$this->assertStringNotContainsString( 'javascript:', $rendered );
	}

	/**
	 * Test the crop filter receives the image URL, ratio and target dimensions.
	 */
	public function testItPassesCropContextToTheImageUrlFilter(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		$parsed_gallery['attrs']['columns']     = 3;

		$received = array();
		$filter   = function ( $url, $aspect_ratio, $width, $height, $attrs ) use ( &$received ) {
			$received[] = array(
				'url'          => $url,
				'aspect_ratio' => $aspect_ratio,
				'width'        => $width,
				'height'       => $height,
				'attrs'        => $attrs,
			);
			return $url;
		};
		add_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10, 5 );
		$this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		remove_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10 );

		$this->assertCount( 3, $received, 'The filter runs once per gallery image.' );
		$this->assertSame( 'https://example.com/image1.jpg', $received[0]['url'] );
		$this->assertSame( '1', $received[0]['aspect_ratio'] );
		// Square crop: derived height equals the target width.
		$this->assertSame( $received[0]['width'], $received[0]['height'] );
		$this->assertGreaterThan( 0, $received[0]['width'], 'A concrete cell width is passed for CDN sizing.' );
		$this->assertSame( 1, $received[0]['attrs']['id'], 'The image block attributes are forwarded.' );
	}

	/**
	 * Test a server-cropped URL is used with concrete width/height dimensions.
	 */
	public function testItUsesServerCroppedUrlWithConcreteDimensions(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';

		$filter = function ( $url, $aspect_ratio, $width, $height ) {
			return $url . '?resize=' . $width . ',' . $height . '&crop=1';
		};
		add_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10, 4 );
		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		remove_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10 );

		// The rewritten (cropped) URL is used.
		$this->assertStringContainsString( 'crop=1', $rendered );
		$this->assertSame( 3, substr_count( $rendered, 'crop=1' ), 'Every image URL is rewritten.' );

		// Every image (not just the first) gets equal, positive, concrete width/height attributes so
		// a square crop renders everywhere.
		$image_count = 0;
		$html        = new \WP_HTML_Tag_Processor( $rendered );
		while ( $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
			++$image_count;
			$width  = $html->get_attribute( 'width' );
			$height = $html->get_attribute( 'height' );
			$this->assertIsString( $width, 'Each server-cropped image has a concrete width.' );
			$this->assertIsString( $height, 'Each server-cropped image has a concrete height.' );
			$this->assertGreaterThan( 0, (int) $width, 'The width is positive.' );
			$this->assertSame( (int) $width, (int) $height, 'A square crop has equal width and height.' );
		}
		$this->assertSame( 3, $image_count, 'All three images are present.' );
	}

	/**
	 * Test an unchanged URL from the filter falls back to CSS-only cropping (no dimensions).
	 */
	public function testItFallsBackToCssCropWhenFilterLeavesUrlUnchanged(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// Without a cropping integration, images keep CSS cropping and are not given fixed dimensions.
		$this->assertStringContainsString( 'object-fit: cover', $rendered );

		$image_count = 0;
		$html        = new \WP_HTML_Tag_Processor( $rendered );
		while ( $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
			++$image_count;
			$this->assertNull( $html->get_attribute( 'height' ), 'Uncropped images must not get a fixed height that would distort them.' );
		}
		$this->assertSame( 3, $image_count, 'All three images are present.' );
	}

	/**
	 * Test an image whose src has a multi-param query string (e.g. a CDN URL with "&") is not
	 * misclassified as server-cropped when no integration rewrites it.
	 *
	 * Regression: get_attribute() returns the entity-decoded src while esc_url() re-encodes "&" to
	 * "&#038;", so comparing an escaped URL against the decoded original wrongly flagged any "&"-in-src
	 * image as cropped and stamped it with distorting fixed dimensions.
	 */
	public function testItDoesNotMisclassifyAmpersandSrcAsServerCropped(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		// A CDN-style src with more than one query parameter, so the URL contains an ampersand.
		$parsed_gallery['innerBlocks'][0]['innerHTML'] = '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg?w=600&h=600" alt="Image 1" class="wp-image-1"/></figure>';

		// No filter is attached, so nothing is server-cropped.
		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// The ampersand image keeps CSS-only cropping: only the cell width, with no crop height that would distort it.
		$widths = array();
		$html   = new \WP_HTML_Tag_Processor( $rendered );
		while ( $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$widths[] = $html->get_attribute( 'width' );
			$this->assertNull( $html->get_attribute( 'height' ), 'An uncropped ampersand-src image must not get a fixed height.' );
		}
		$this->assertSame( array( '290', '290', '596' ), $widths, 'Each image gets its cell width, for Outlook.' );
		$this->assertStringContainsString( 'object-fit: cover', $rendered, 'Images still get CSS cropping.' );
	}

	/**
	 * Test the crop is sized to the actual rendered cell width, so an incomplete final row
	 * (e.g. a lone trailing image spanning the full width) is not served an undersized file.
	 */
	public function testItSizesCropToTheRenderedRowWidthForIncompleteRows(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		$parsed_gallery['attrs']['columns']     = 3;
		// Add a fourth image so the final row holds a single, full-width image.
		$parsed_gallery['innerBlocks'][3] = array(
			'blockName'    => 'core/image',
			'attrs'        => array(
				'id'              => 4,
				'sizeSlug'        => 'large',
				'linkDestination' => 'none',
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '<figure class="wp-block-image size-large"><img src="https://example.com/image4.jpg" alt="Image 4" class="wp-image-4"/></figure>',
			'innerContent' => array(
				0 => '<figure class="wp-block-image size-large"><img src="https://example.com/image4.jpg" alt="Image 4" class="wp-image-4"/></figure>',
			),
		);

		$widths = array();
		$filter = function ( $url, $aspect_ratio, $width ) use ( &$widths ) {
			$widths[] = $width;
			return $url;
		};
		add_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10, 3 );
		$this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );
		remove_filter( 'woocommerce_email_editor_gallery_cropped_image_url', $filter, 10 );

		$this->assertCount( 4, $widths, 'The filter runs once per gallery image.' );
		// The first three images share a full row (one-third width each); the fourth is alone in the
		// final row and spans the full width.
		$this->assertSame( $widths[0], $widths[1], 'Images in the same full row share a width.' );
		$this->assertSame( $widths[1], $widths[2], 'Images in the same full row share a width.' );
		$this->assertGreaterThan( $widths[0], $widths[3], 'A lone trailing image is sized to the full row width.' );
		$this->assertGreaterThanOrEqual( 2 * $widths[0], $widths[3], 'The full-width cell is substantially wider than a one-third cell.' );
	}

	/**
	 * Build a parsed gallery block with a given number of images and a columns attribute.
	 *
	 * @param int $image_count Number of core/image inner blocks to generate.
	 * @param int $columns     Value for the gallery's columns attribute.
	 * @return array Parsed gallery block.
	 */
	private function build_gallery_with_images( int $image_count, int $columns ): array {
		$inner_blocks = array();
		for ( $i = 1; $i <= $image_count; $i++ ) {
			$image_html     = sprintf(
				'<figure class="wp-block-image size-large"><img src="https://example.com/image%1$d.jpg" alt="Image %1$d" class="wp-image-%1$d"/></figure>',
				$i
			);
			$inner_blocks[] = array(
				'blockName'    => 'core/image',
				'attrs'        => array(
					'id'              => $i,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks'  => array(),
				'innerHTML'    => $image_html,
				'innerContent' => array( 0 => $image_html ),
			);
		}

		return array(
			'blockName'   => 'core/gallery',
			'attrs'       => array(
				'columns' => $columns,
				'linkTo'  => 'none',
			),
			'innerHTML'   => sprintf( '<figure class="wp-block-gallery has-nested-images columns-%d is-cropped"></figure>', $columns ),
			'innerBlocks' => $inner_blocks,
		);
	}

	/**
	 * A 6-column gallery must render 6 images per row, not silently clamp to 5.
	 *
	 * Regression test: clamping 6 columns down to 5 chunked a 12-image gallery into 5 + 5 + 2 rows,
	 * and the trailing pair then ballooned to 50% each (100 / images-in-row). Honoring 6 columns
	 * renders two even rows of six (100 / 6 = 16.67% per cell) with no widened partial row.
	 */
	public function testItRendersSixColumnsWithoutClampingToFive(): void {
		$parsed_gallery = $this->build_gallery_with_images( 12, 6 );

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringContainsString( 'width: 16.67%', $rendered, 'Six-column cells are one-sixth wide.' );
		$this->assertStringNotContainsString( 'width: 20.00%', $rendered, 'Columns must not be clamped to five.' );
		$this->assertStringNotContainsString( 'width: 50.00%', $rendered, 'There is no partial row to balloon.' );
		$this->assertStringContainsString( 'image12.jpg', $rendered, 'All twelve images are rendered.' );
	}

	/**
	 * The renderer supports up to 8 columns, matching the core gallery block's maximum.
	 */
	public function testItSupportsUpToEightColumns(): void {
		$parsed_gallery = $this->build_gallery_with_images( 8, 8 );

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringContainsString( 'width: 12.50%', $rendered, 'Eight-column cells are one-eighth wide.' );
		$this->assertStringContainsString( 'image8.jpg', $rendered, 'All eight images are rendered.' );
	}

	/**
	 * Columns beyond 8 are clamped to 8 (the block's own maximum), not rendered at a smaller width.
	 */
	public function testItClampsColumnsToEight(): void {
		$parsed_gallery = $this->build_gallery_with_images( 16, 10 );

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringContainsString( 'width: 12.50%', $rendered, 'Cells are sized for eight columns.' );
		$this->assertStringNotContainsString( 'width: 10.00%', $rendered, 'Columns must be clamped to eight, not ten.' );
		$this->assertStringContainsString( 'image16.jpg', $rendered, 'All sixteen images are rendered.' );
	}

	/**
	 * A genuine partial last row stretches its images to fill the width, matching the core gallery
	 * block (whose flex items grow to fill the final row). Ten images in an 8-column gallery render
	 * as a full row of eight (12.50% each) plus a trailing pair that stretches to 50% each.
	 */
	public function testItStretchesPartialLastRowLikeTheBlock(): void {
		$parsed_gallery = $this->build_gallery_with_images( 10, 8 );

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringContainsString( 'width: 12.50%', $rendered, 'The full row uses the column width.' );
		$this->assertStringContainsString( 'width: 50.00%', $rendered, 'The trailing pair stretches to fill the row, as in the block.' );
	}

	/**
	 * An oversized raw image width (the intrinsic size the editor stores, e.g. width="2560") is
	 * clamped down to the cell it renders in, so Outlook — which honors the width attribute literally
	 * — doesn't blow the layout open. The height scales with it to preserve the aspect ratio.
	 */
	public function testItClampsAnOversizedRawImageWidthToTheCell(): void {
		$parsed_gallery                     = $this->parsed_gallery;
		$parsed_gallery['attrs']['columns'] = 1;
		$parsed_gallery['innerBlocks']      = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks' => array(),
				'innerHTML'   => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" width="2560" height="1440"/></figure>',
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// The raw, oversized width must not survive as an attribute.
		$this->assertStringNotContainsString( 'width="2560"', $rendered, 'The oversized raw width is not emitted.' );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ), 'The gallery image is rendered.' );
		$img_width  = (int) $html->get_attribute( 'width' );
		$img_height = (int) $html->get_attribute( 'height' );
		$this->assertGreaterThan( 0, $img_width, 'The image keeps a concrete width.' );
		$this->assertLessThan( 2560, $img_width, 'The width is clamped below the original.' );
		$this->assertGreaterThan( 0, $img_height, 'The height is kept.' );
		// The 16:9 aspect ratio of the original is preserved after clamping.
		$this->assertEqualsWithDelta( 2560 / 1440, $img_width / $img_height, 0.05, 'Clamping preserves the aspect ratio.' );
	}

	/**
	 * A width that already fits its cell is left untouched — clamping only shrinks oversized images,
	 * it never rewrites images that are already correctly sized.
	 */
	public function testItLeavesAWidthThatFitsTheCellUnchanged(): void {
		$parsed_gallery                     = $this->parsed_gallery;
		$parsed_gallery['attrs']['columns'] = 1;
		$parsed_gallery['innerBlocks']      = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks' => array(),
				'innerHTML'   => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" width="100" height="50"/></figure>',
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringContainsString( 'width="100"', $rendered, 'A small width is preserved.' );
		$this->assertStringContainsString( 'height="50"', $rendered, 'Its height is preserved too.' );
	}

	/**
	 * The rendered gallery image carries none of the web-only <img> attributes core emits for the
	 * front end: srcset/sizes/loading/decoding are dropped by the sanitizer's allowlist, and the
	 * class is removed by the renderer (matching core/image). This guards the combined output
	 * contract regardless of where each attribute is stripped.
	 */
	public function testItStripsWebOnlyImageAttributes(): void {
		$parsed_gallery                                = $this->parsed_gallery;
		$parsed_gallery['innerBlocks'][0]['innerHTML'] = '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1" srcset="https://example.com/image1-300.jpg 300w, https://example.com/image1-1024.jpg 1024w" sizes="(max-width: 660px) 100vw, 660px" loading="lazy" decoding="async"/></figure>';

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringNotContainsString( 'srcset', $rendered, 'srcset is stripped.' );
		$this->assertStringNotContainsString( 'sizes=', $rendered, 'sizes is stripped.' );
		$this->assertStringNotContainsString( 'loading=', $rendered, 'loading is stripped.' );
		$this->assertStringNotContainsString( 'decoding', $rendered, 'decoding is stripped.' );
		$this->assertStringNotContainsString( 'wp-image-1', $rendered, 'The web-only class is stripped.' );
		// The image itself still renders.
		$this->assertStringContainsString( 'image1.jpg', $rendered, 'The image is still rendered.' );
	}

	/**
	 * Real editor markup carries a class and an oversized intrinsic width on the same <img>. Removing
	 * the class and clamping the width happen on one WP_HTML_Tag_Processor pass, so this verifies the
	 * two edits don't interfere: the class is gone, the width is clamped, and the height still scales.
	 */
	public function testItStripsClassAndClampsWidthOnTheSameImage(): void {
		$parsed_gallery                     = $this->parsed_gallery;
		$parsed_gallery['attrs']['columns'] = 1;
		$parsed_gallery['innerBlocks']      = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks' => array(),
				'innerHTML'   => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" class="wp-image-1" width="2560" height="1440"/></figure>',
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		$this->assertStringNotContainsString( 'wp-image-1', $rendered, 'The class is stripped.' );
		$this->assertStringNotContainsString( 'width="2560"', $rendered, 'The oversized width is clamped.' );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ), 'The gallery image is rendered.' );
		$this->assertNull( $html->get_attribute( 'class' ), 'The image has no class attribute.' );
		$img_width  = (int) $html->get_attribute( 'width' );
		$img_height = (int) $html->get_attribute( 'height' );
		$this->assertGreaterThan( 0, $img_width, 'The image keeps a concrete width.' );
		$this->assertLessThan( 2560, $img_width, 'The width is clamped below the original.' );
		$this->assertGreaterThan( 0, $img_height, 'The height is kept.' );
		// The 16:9 aspect ratio of the original survives the combined edits.
		$this->assertEqualsWithDelta( 2560 / 1440, $img_width / $img_height, 0.05, 'The aspect ratio is preserved.' );
	}

	/**
	 * Clamping an oversized width must not corrupt a multi-parameter src (one containing an
	 * ampersand, common with image CDNs). The width attribute is reined in while the src is untouched.
	 */
	public function testItClampsOversizedWidthWithoutCorruptingAMultiParamSrc(): void {
		$parsed_gallery                     = $this->parsed_gallery;
		$parsed_gallery['attrs']['columns'] = 1;
		$parsed_gallery['innerBlocks']      = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks' => array(),
				'innerHTML'   => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg?w=2560&h=1440" alt="Image 1" width="2560" height="1440"/></figure>',
			),
		);

		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// The oversized width attribute is clamped...
		$this->assertStringNotContainsString( 'width="2560"', $rendered, 'The oversized width attribute is clamped.' );
		// ...but the multi-parameter src (with its ampersand) is left intact.
		$this->assertStringContainsString( 'w=2560', $rendered, 'The src width query parameter survives.' );
		$this->assertStringContainsString( 'h=1440', $rendered, 'The src height query parameter survives.' );
	}

	/**
	 * The clamp applies even when an aspect-ratio crop is in play: a CSS-cropped image still carries
	 * its oversized raw width attribute, which must be reined in for Outlook without disturbing the
	 * crop styling for clients that support it.
	 */
	public function testItClampsOversizedWidthEvenWhenCropped(): void {
		$parsed_gallery                         = $this->parsed_gallery;
		$parsed_gallery['attrs']['columns']     = 1;
		$parsed_gallery['attrs']['aspectRatio'] = '1';
		$parsed_gallery['innerBlocks']          = array(
			array(
				'blockName'   => 'core/image',
				'attrs'       => array(
					'id'              => 1,
					'sizeSlug'        => 'large',
					'linkDestination' => 'none',
				),
				'innerBlocks' => array(),
				'innerHTML'   => '<figure class="wp-block-image size-large"><img src="https://example.com/image1.jpg" alt="Image 1" width="2560" height="1440"/></figure>',
			),
		);

		// No server-crop integration is attached, so the image falls back to CSS cropping.
		$rendered = $this->gallery_renderer->render( '', $parsed_gallery, $this->rendering_context );

		// CSS crop is still applied for capable clients...
		$this->assertStringContainsString( 'object-fit: cover', $rendered, 'The CSS crop is preserved.' );
		// ...and the oversized raw width no longer blows out Outlook.
		$this->assertStringNotContainsString( 'width="2560"', $rendered, 'The oversized raw width is clamped even when cropped.' );
	}

	/**
	 * An attachment image saved without a width gets its file's width when that's narrower than the cell,
	 * so a small image isn't stretched to fill it.
	 */
	public function testItKeepsASmallAttachmentAtItsOwnWidth(): void {
		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => '2026/12/small.jpg',
				'post_mime_type' => 'image/jpeg',
			)
		);
		$this->assertIsInt( $attachment_id );
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'file'   => '2026/12/small.jpg',
				'width'  => 1200,
				'height' => 800,
				'sizes'  => array(
					'thumbnail' => array(
						'file'      => 'small-150x150.jpg',
						'width'     => 150,
						'height'    => 150,
						'mime-type' => 'image/jpeg',
					),
				),
			)
		);
		$attachment_url = wp_get_attachment_url( $attachment_id );
		$this->assertIsString( $attachment_url );
		$gallery                                = $this->build_gallery_with_images( 1, 1 );
		$gallery['innerBlocks'][0]['attrs']     = array(
			'id'       => $attachment_id,
			'sizeSlug' => 'thumbnail',
		);
		$gallery['innerBlocks'][0]['innerHTML'] = '<img src="' . esc_url( path_join( dirname( $attachment_url ), 'small-150x150.jpg' ) ) . '">';

		$rendered = $this->gallery_renderer->render( '', $gallery, $this->rendering_context );

		$html = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ) );
		$this->assertSame( '150', $html->get_attribute( 'width' ) );
	}
}
