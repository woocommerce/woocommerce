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
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Video;

/**
 * Integration test for Video class
 */
class Video_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Video renderer instance
	 *
	 * @var Video
	 */
	private $video_renderer;

	/**
	 * Basic video block configuration
	 *
	 * @var array
	 */
	private $parsed_video = array(
		'blockName' => 'core/video',
		'attrs'     => array(
			'poster' => 'https://example.com/poster.jpg',
			'title'  => 'Sample Video',
		),
		'innerHTML' => '<figure class="wp-block-video"><video controls poster="https://example.com/poster.jpg"><source src="https://example.com/video.mp4" type="video/mp4" /></video></figure>',
	);

	/**
	 * Video block with different poster URL for variety
	 *
	 * @var array
	 */
	private $parsed_video_alt = array(
		'blockName' => 'core/video',
		'attrs'     => array(
			'poster' => 'https://example.com/another-poster.jpg',
			'title'  => 'Another Video',
		),
		'innerHTML' => '<figure class="wp-block-video"><video controls poster="https://example.com/another-poster.jpg"><source src="https://example.com/video2.mp4" type="video/mp4" /></video></figure>',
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
		$this->video_renderer    = new Video();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Test it renders video content with poster and play button
	 */
	public function testItRendersVideoContentWithPosterAndPlayButton(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );

		// Should contain the video block wrapper.
		$this->assertStringContainsString( 'email-block-video', $rendered );

		// Should contain the poster image as background.
		$this->assertStringContainsString( 'background-image:url(&quot;https://example.com/poster.jpg&quot;)', $rendered );

		// Should contain play button.
		$this->assertStringContainsString( 'play2x.png', $rendered );
		$this->assertStringContainsString( 'alt="Play"', $rendered );
	}

	/**
	 * Test it extracts poster URL from attributes
	 */
	public function testItExtractsPosterUrlFromAttributes(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );
		$this->assertStringContainsString( 'background-image:url(&quot;https://example.com/poster.jpg&quot;)', $rendered );
	}

	/**
	 * Test it works with different poster URLs
	 */
	public function testItWorksWithDifferentPosterUrls(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video_alt, $this->rendering_context );
		$this->assertStringContainsString( 'background-image:url(&quot;https://example.com/another-poster.jpg&quot;)', $rendered );
		$this->assertStringContainsString( 'email-block-video', $rendered );
	}

	/**
	 * Test it extracts video title from attributes
	 */
	public function testItExtractsVideoTitleFromAttributes(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );

		// The title should be used as alt text for the background image.
		// Check for the table structure.
		$this->assertStringContainsString( 'email-block-video', $rendered );
	}

	/**
	 * Test it handles video without poster or link target (returns empty)
	 */
	public function testItHandlesVideoWithoutPoster(): void {
		$parsed_video              = $this->parsed_video;
		$parsed_video['attrs']     = array();
		$parsed_video['innerHTML'] = '<figure class="wp-block-video"><video controls><source src="https://example.com/video.mp4" type="video/mp4" /></video></figure>';

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		// Should return empty content when no poster is available.
		$this->assertStringNotContainsString( 'email-block-video', $rendered );
	}

	/**
	 * Test the poster comes from the `<video poster>` attribute when the block attributes have none, as core/video saves it,
	 * and that a poster in the block attributes wins.
	 *
	 * @dataProvider provide_poster_sources
	 *
	 * @param array  $attrs           Block attributes.
	 * @param string $expected_poster Poster URL expected in the box background.
	 */
	public function test_poster_comes_from_attributes_or_the_video_tag( array $attrs, string $expected_poster ): void {
		$parsed_video = array(
			'blockName' => 'core/video',
			'attrs'     => $attrs,
			'innerHTML' => '<figure class="wp-block-video"><video controls poster="https://example.com/saved-poster.jpg?w=1200&amp;h=675" src="https://example.com/video.mp4"></video></figure>',
		);

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		$this->assertStringContainsString( 'background-image:url(&quot;' . $expected_poster . '&quot;)', $rendered );
	}

	/**
	 * Where the poster is set, and the URL expected in the box.
	 *
	 * @return array<string, array{0: array, 1: string}>
	 */
	public static function provide_poster_sources(): array {
		return array(
			'only on the video tag'                  => array( array( 'id' => 123 ), 'https://example.com/saved-poster.jpg?w=1200&amp;h=675' ),
			'in the attributes and on the video tag' => array( array( 'poster' => 'https://example.com/attr-poster.jpg' ), 'https://example.com/attr-poster.jpg' ),
		);
	}

	/**
	 * Test a video without a poster still shows a box of its shape with a linked play button on a plain background,
	 * in Outlook's VML too, instead of disappearing.
	 */
	public function test_video_without_poster_renders_a_plain_box_linked_to_the_post(): void {
		$post_id = self::factory()->post->create();
		$this->assertIsInt( $post_id );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The renderer links to the current post.

		$parsed_video = array(
			'blockName' => 'core/video',
			'attrs'     => array( 'aspectRatio' => '4/3' ),
			'innerHTML' => '<figure class="wp-block-video"><video controls src="https://example.com/video.mp4"></video></figure>',
		);

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		$this->assertStringNotContainsString( 'background-image', $rendered );
		$this->assertStringContainsString( 'bgcolor="#1e1e1e" style="background-color:#1e1e1e;', $rendered );
		$this->assertStringContainsString( '<v:rect xmlns:v="urn:schemas-microsoft-com:vml" fill="true" fillcolor="#1e1e1e" stroke="false" style="width:612px;height:459px;">', $rendered );
		$this->assertStringContainsString( '<a href="' . get_permalink( $post_id ) . '"', $rendered );
		$this->assertStringContainsString( 'alt="Play"', $rendered );
	}

	/**
	 * Test it provides default title when none specified
	 */
	public function testItProvidesDefaultTitleWhenNoneSpecified(): void {
		$parsed_video          = $this->parsed_video;
		$parsed_video['attrs'] = array(
			'poster' => 'https://example.com/poster.jpg',
		);

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		// Should still render successfully with default title.
		$this->assertStringContainsString( 'email-block-video', $rendered );
		$this->assertStringContainsString( 'background-image', $rendered );
	}

	/**
	 * Test it creates play button with correct styling
	 */
	public function testItCreatesPlayButtonWithCorrectStyling(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );

		// Should contain play button with proper styling.
		$this->assertStringContainsString( 'style="display:inline-block;width:48px;height:48px;border:0;vertical-align:middle;"', $rendered );
		$this->assertStringContainsString( 'text-align:center', $rendered );
	}

	/**
	 * Test the play icon shrinks in a box too short for 48px, so it can't stretch the box taller than the video's shape.
	 * A 4:1 video in a 160px column has a 40px-tall box.
	 */
	public function test_play_icon_shrinks_in_a_short_box(): void {
		$parsed_video                = $this->parsed_video;
		$parsed_video['attrs']       = array_merge( $parsed_video['attrs'], array( 'aspectRatio' => '4/1' ) );
		$parsed_video['email_attrs'] = array( 'width' => '160px' );

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		$this->assertStringContainsString( 'width="24" height="24" alt="Play" style="display:inline-block;width:24px;height:24px;', $rendered );
		$this->assertStringNotContainsString( 'width:48px', $rendered );
	}

	/**
	 * Test it handles different video formats correctly
	 */
	public function testItHandlesDifferentVideoFormatsCorrectly(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video_alt, $this->rendering_context );

		// Should render properly for any video with poster.
		$this->assertStringContainsString( 'email-block-video', $rendered );
		$this->assertStringContainsString( 'background-image', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test it renders with custom video HTML structure
	 */
	public function testItRendersWithCustomVideoHtmlStructure(): void {
		$parsed_video              = $this->parsed_video;
		$parsed_video['innerHTML'] = '<figure class="wp-block-video custom-class another-class"><video controls poster="https://example.com/poster.jpg"></video></figure>';

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		// Should render successfully regardless of HTML structure (classes don't matter in email).
		$this->assertStringContainsString( 'email-block-video', $rendered );
		$this->assertStringContainsString( 'background-image', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test it creates email-compatible table structure
	 */
	public function testItCreatesEmailCompatibleTableStructure(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );

		// Should use table-based layout for email compatibility.
		$this->assertStringContainsString( '<table', $rendered );
		$this->assertStringContainsString( 'width="100%"', $rendered );
		$this->assertStringContainsString( 'border-collapse', $rendered );
	}

	/**
	 * Test it returns empty when no poster or link target is available
	 */
	public function testItReturnsEmptyWhenNoPosterAvailable(): void {
		$parsed_video              = $this->parsed_video;
		$parsed_video['attrs']     = array(); // Remove poster from attrs.
		$parsed_video['innerHTML'] = '<figure class="wp-block-video"><video controls><source src="https://example.com/video.mp4" type="video/mp4" /></video></figure>';

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		// Should return empty content when no poster is available.
		$this->assertStringNotContainsString( 'email-block-video', $rendered );
		$this->assertStringNotContainsString( 'background-image', $rendered );
	}

	/**
	 * Test it shows the poster as a cell background that fits the cell
	 */
	public function testItShowsPosterAsCellBackground(): void {
		$rendered = $this->video_renderer->render( '', $this->parsed_video, $this->rendering_context );

		// The poster covers the cell, whose shape matches the poster's.
		$this->assertStringContainsString( 'email-block-video', $rendered );
		$this->assertStringContainsString( 'background-size:cover', $rendered );
		$this->assertStringContainsString( 'background-position:center', $rendered );
		$this->assertStringContainsString( 'background-repeat:no-repeat', $rendered );
	}

	/**
	 * Test the poster box takes the video's shape at any width, so the whole poster shows.
	 * The spacer width (a percentage of the box) sets the box height in most clients;
	 * the VML size sets it in Outlook for Windows. The layout width is 612px.
	 *
	 * @dataProvider provide_video_shapes
	 *
	 * @param array       $attrs               Extra block attributes.
	 * @param array|null  $attachment_metadata Metadata for a video attachment the block points to, or null for none.
	 * @param string|null $email_width         The block's width in the email, or null for the layout width.
	 * @param string      $box_width           Expected box width, as a share of the block width.
	 * @param string      $spacer_width        Expected spacer width, as a share of the box width.
	 * @param string      $outlook_size        Expected Outlook box size.
	 */
	public function test_poster_box_follows_video_aspect_ratio( array $attrs, ?array $attachment_metadata, ?string $email_width, string $box_width, string $spacer_width, string $outlook_size ): void {
		$parsed_video          = $this->parsed_video;
		$parsed_video['attrs'] = array_merge( $parsed_video['attrs'], $attrs );
		if ( null !== $attachment_metadata ) {
			$attachment_id = self::factory()->attachment->create( array( 'post_mime_type' => 'video/mp4' ) );
			$this->assertIsInt( $attachment_id );
			wp_update_attachment_metadata( $attachment_id, $attachment_metadata );
			$parsed_video['attrs']['id'] = $attachment_id;
		}
		if ( null !== $email_width ) {
			$parsed_video['email_attrs'] = array( 'width' => $email_width );
		}

		$rendered = $this->video_renderer->render( '', $parsed_video, $this->rendering_context );

		$this->assertStringContainsString( 'style="width:' . $box_width . ';border-collapse:collapse;margin:0 auto;"', $rendered );
		$this->assertSame( 2, substr_count( $rendered, 'style="display:inline-block;width:' . $spacer_width . ';height:auto;' ), 'Two spacers set the box height' );
		$this->assertStringContainsString( '<v:rect xmlns:v="urn:schemas-microsoft-com:vml" fill="true" stroke="false" style="' . $outlook_size . ';">', $rendered );
	}

	/**
	 * Video shapes and the box sizes they need.
	 *
	 * @return array<string, array{0: array, 1: array|null, 2: string|null, 3: string, 4: string, 5: string}>
	 */
	public static function provide_video_shapes(): array {
		return array(
			'unknown ratio falls back to 16:9'            => array( array(), null, null, '100%', '1.7578%', 'width:612px;height:344px' ),
			'4:3 from the aspectRatio attribute'          => array( array( 'aspectRatio' => '4/3' ), null, null, '100%', '2.3438%', 'width:612px;height:459px' ),
			'portrait from attachment metadata, narrowed' => array(
				array(),
				array(
					'width'  => 1080,
					'height' => 1920,
				),
				null,
				'56.25%',
				'5.5556%',
				'width:344px;height:612px',
			),
			'16:9 inside preset (24px) and 20px side padding' => array(
				array(
					'style' => array(
						'spacing' => array(
							'padding' => array(
								'left'  => 'var:preset|spacing|20',
								'right' => '20px',
							),
						),
					),
				),
				null,
				null,
				'100%',
				'1.7578%',
				'width:568px;height:320px',
			),
			'16:9 in a 300px column'                      => array( array( 'aspectRatio' => 16 / 9 ), null, '300px', '100%', '1.7578%', 'width:300px;height:169px' ),
			'extremely tall ratio is clamped to 1:2, narrowed' => array( array( 'aspectRatio' => '1/100' ), null, null, '50%', '6.25%', 'width:306px;height:612px' ),
			'tiny numeric ratio is clamped to 1:2, narrowed' => array( array( 'aspectRatio' => 0.0000001 ), null, null, '50%', '6.25%', 'width:306px;height:612px' ),
			'invalid value falls back to 16:9'            => array( array( 'aspectRatio' => 'abc' ), null, null, '100%', '1.7578%', 'width:612px;height:344px' ),
			'very wide ratio is clamped to 4:1'           => array( array( 'aspectRatio' => '8/1' ), null, null, '100%', '0.7813%', 'width:612px;height:153px' ),
			'aspectRatio attribute wins over attachment metadata' => array(
				array( 'aspectRatio' => '4/3' ),
				array(
					'width'  => 1080,
					'height' => 1920,
				),
				null,
				'100%',
				'2.3438%',
				'width:612px;height:459px',
			),
		);
	}

	/**
	 * Test that video URLs with underscores are not truncated
	 */
	public function test_video_urls_with_underscores_are_not_truncated(): void {
		$parsed_video_underscore = array(
			'blockName' => 'core/video',
			'attrs'     => array(
				'poster' => 'https://example.com/poster.jpg',
			),
			'innerHTML' => '<figure class="wp-block-video wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=dQw4w9_WgXcQ</div></figure>',
		);

		$rendered = $this->video_renderer->render( '', $parsed_video_underscore, $this->rendering_context );

		// The play button link should contain the full YouTube URL with the underscore intact.
		$this->assertStringContainsString( 'dQw4w9_WgXcQ', $rendered, 'URL should not be truncated at underscore' );
	}

	/**
	 * Test that poster URLs with query parameters work correctly
	 */
	public function test_poster_urls_with_query_parameters_work_correctly(): void {
		$parsed_video_with_query = array(
			'blockName' => 'core/video',
			'attrs'     => array(
				'poster' => 'https://example.com/poster.jpg?w=500&h=281',
				'title'  => 'Sample Video',
			),
			'innerHTML' => '<figure class="wp-block-video"><video controls poster="https://example.com/poster.jpg?w=500&h=281"><source src="https://example.com/video.mp4" type="video/mp4" /></video></figure>',
		);

		$rendered = $this->video_renderer->render( '', $parsed_video_with_query, $this->rendering_context );

		// Should contain background-image with query parameters.
		// The key test is that background-image is present (not stripped by WP_Style_Engine).
		$this->assertStringContainsString( 'background-image', $rendered, 'Background image should be present in CSS' );
		// Verify query parameters are present.
		$this->assertStringContainsString( 'w=500', $rendered, 'Query parameters should be present' );
		$this->assertStringContainsString( 'h=281', $rendered, 'Query parameters should be present' );
	}
}
