<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;

require_once __DIR__ . '/Wires_Core_Block_Renderers.php';

/**
 * Checks the widths blocks get in a whole rendered email.
 */
class Renderer_Width_Test extends \Email_Editor_Integration_Test_Case {
	use Wires_Core_Block_Renderers;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->wire_core_block_renderers();
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		$this->unwire_core_block_renderers();
		parent::tearDown();
	}

	/**
	 * Images inside a Group with percentage side padding fit the Group's content area.
	 *
	 * The Group is 612px wide (660px layout minus 24px root padding per side). 5% of 612px is 30.6px,
	 * rounded up per side, which leaves 550px. Reading `5%` as `5px` sizes the images to 602px. A gallery
	 * image also gives up the 8px padding on each side of its cell.
	 */
	public function testItSizesImagesToAGroupWithPercentagePadding(): void {
		$featured_page_id = $this->factory->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$this->assertIsInt( $featured_page_id );
		$attachment_id = $this->factory->attachment->create_object(
			array(
				'file'           => '2026/12/featured.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_parent'    => $featured_page_id,
			)
		);
		$this->assertIsInt( $attachment_id );
		wp_update_attachment_metadata(
			$attachment_id,
			array(
				'width'  => 1024,
				'height' => 683,
				'file'   => '2026/12/featured.jpg',
			)
		);
		set_post_thumbnail( $featured_page_id, $attachment_id );

		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:group {"style":{"spacing":{"padding":{"left":"5%","right":"5%"}}}} -->
<div class="wp-block-group" style="padding-right:5%;padding-left:5%"><!-- wp:image -->
<figure class="wp-block-image"><img src="https://example.com/image.jpg?w=1024" alt="Image"/></figure>
<!-- /wp:image -->

<!-- wp:gallery {"columns":1,"linkTo":"none"} -->
<figure class="wp-block-gallery has-nested-images columns-1 is-cropped"><!-- wp:image -->
<figure class="wp-block-image"><img src="https://example.com/gallery.jpg" width="1024" height="683" alt="Gallery"/></figure>
<!-- /wp:image --></figure>
<!-- /wp:gallery -->

<!-- wp:query {"queryId":1,"query":{"perPage":1,"postType":"page","inherit":false}} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-featured-image {"sizeSlug":"full"} /-->
<!-- /wp:post-template --></div>
<!-- /wp:query --></div>
<!-- /wp:group -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$rendered = $this->di_container->get( Renderer::class )->render( $email_post, 'Subject', 'Preheader', 'en_US' );

		$image_widths = array();
		$html         = new \WP_HTML_Tag_Processor( $rendered['html'] );
		while ( $html->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$image_widths[ (string) $html->get_attribute( 'alt' ) ] = $html->get_attribute( 'width' );
		}
		$this->assertSame(
			array(
				'Image'   => '550',
				'Gallery' => '534',
				''        => '550',
			),
			$image_widths
		);
	}

	/**
	 * When percentage padding uses up a Group's width (50% on each side), an Image is sized to the
	 * Group's 612px width rather than to 0px, which would hide it.
	 */
	public function testItKeepsAnImageSizedWhenPaddingUsesUpTheWidth(): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:group {"style":{"spacing":{"padding":{"left":"50%","right":"50%"}}}} -->
<div class="wp-block-group" style="padding-right:50%;padding-left:50%"><!-- wp:image -->
<figure class="wp-block-image"><img src="https://example.com/image.jpg?w=1024" alt=""/></figure>
<!-- /wp:image --></div>
<!-- /wp:group -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$rendered = $this->di_container->get( Renderer::class )->render( $email_post, 'Subject', 'Preheader', 'en_US' );

		$html = new \WP_HTML_Tag_Processor( $rendered['html'] );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ) );
		$this->assertSame( '612', $html->get_attribute( 'width' ) );
	}

	/**
	 * When percentage padding uses up a Columns block's width, its unsized columns split the block's
	 * 612px width rather than getting 0px each, which would hide the Image inside.
	 */
	public function testItKeepsColumnsSizedWhenPaddingUsesUpTheWidth(): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:columns {"style":{"spacing":{"padding":{"left":"50%","right":"50%"}}}} -->
<div class="wp-block-columns" style="padding-right:50%;padding-left:50%"><!-- wp:column -->
<div class="wp-block-column"><!-- wp:image -->
<figure class="wp-block-image"><img src="https://example.com/image.jpg?w=1024" alt=""/></figure>
<!-- /wp:image --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$rendered = $this->di_container->get( Renderer::class )->render( $email_post, 'Subject', 'Preheader', 'en_US' );

		$html = new \WP_HTML_Tag_Processor( $rendered['html'] );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ) );
		$this->assertSame( '306', $html->get_attribute( 'width' ) );
	}

	/**
	 * Gallery images saved without a width get one that fits the parent the gallery sits in.
	 *
	 * Outlook lays an image without a width attribute out at the file's size, which widens the whole email.
	 *
	 * @dataProvider provide_gallery_parents
	 * @param string $opening_markup Parent block markup before the gallery.
	 * @param string $closing_markup Parent block markup after the gallery.
	 * @param string $expected_width Expected image width attribute.
	 */
	public function testItSizesGalleryImagesToTheirParent( string $opening_markup, string $closing_markup, string $expected_width ): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => $opening_markup . '<!-- wp:gallery {"columns":1,"linkTo":"none"} -->
<figure class="wp-block-gallery has-nested-images columns-1 is-cropped"><!-- wp:image -->
<figure class="wp-block-image"><img src="https://example.com/gallery.jpg" alt=""/></figure>
<!-- /wp:image --></figure>
<!-- /wp:gallery -->' . $closing_markup,
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$rendered = $this->di_container->get( Renderer::class )->render( $email_post, 'Subject', 'Preheader', 'en_US' );

		$html = new \WP_HTML_Tag_Processor( $rendered['html'] );
		$this->assertTrue( $html->next_tag( array( 'tag_name' => 'img' ) ) );
		$this->assertSame( $expected_width, $html->get_attribute( 'width' ) );
	}

	/**
	 * Parents narrower than the 612px layout width.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function provide_gallery_parents(): array {
		return array(
			// 612 - 2 * 20px padding - 2 * 8px cell padding.
			'group with px padding'           => array(
				'<!-- wp:group {"style":{"spacing":{"padding":{"left":"20px","right":"20px"}}}} -->
<div class="wp-block-group" style="padding-right:20px;padding-left:20px">',
				'</div>
<!-- /wp:group -->',
				'556',
			),
			// Padding leaves no width, so the 612px layout width is used rather than shrinking images to 1px.
			'group padding filling the width' => array(
				'<!-- wp:group {"style":{"spacing":{"padding":{"left":"50%","right":"50%"}}}} -->
<div class="wp-block-group" style="padding-right:50%;padding-left:50%">',
				'</div>
<!-- /wp:group -->',
				'596',
			),
			// Half of 612px - 2 * 8px cell padding.
			'half-width column'               => array(
				'<!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column {"width":"50%"} -->
<div class="wp-block-column" style="flex-basis:50%">',
				'</div>
<!-- /wp:column -->

<!-- wp:column {"width":"50%"} -->
<div class="wp-block-column" style="flex-basis:50%"></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->',
				'290',
			),
		);
	}
}
