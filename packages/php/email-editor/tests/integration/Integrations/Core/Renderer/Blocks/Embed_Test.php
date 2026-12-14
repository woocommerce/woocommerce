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
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Embed;

/**
 * Integration test for Embed class
 */
class Embed_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Host used for mocked oEmbed thumbnail URLs.
	 * An IP address skips the DNS lookup in wp_http_validate_url().
	 * WordPress blocks TEST-NET-3, so setUp() allows it with the http_request_host_is_external filter.
	 */
	private const MOCK_THUMBNAIL_HOST = 'https://203.0.113.10';

	/**
	 * Embed renderer instance
	 *
	 * @var Embed
	 */
	private $embed_renderer;

	/**
	 * Spotify embed block configuration
	 *
	 * @var array
	 */
	private $parsed_spotify_embed = array(
		'blockName' => 'core/embed',
		'attrs'     => array(
			'url'              => 'https://open.spotify.com/playlist/6nJ2YD6eYJvsjqOBvDjWwB?si=a5c73423d57e43de',
			'type'             => 'rich',
			'providerNameSlug' => 'spotify',
			'responsive'       => true,
			'className'        => 'wp-embed-aspect-21-9 wp-has-aspect-ratio',
		),
		'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-spotify wp-block-embed-spotify wp-embed-aspect-21-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">https://open.spotify.com/playlist/6nJ2YD6eYJvsjqOBvDjWwB?si=a5c73423d57e43de</div></figure>',
	);

	/**
	 * SoundCloud embed block configuration
	 *
	 * @var array
	 */
	private $parsed_soundcloud_embed = array(
		'blockName' => 'core/embed',
		'attrs'     => array(
			'url'              => 'https://soundcloud.com/trending-music-us/sets/electronic-1',
			'type'             => 'rich',
			'providerNameSlug' => 'soundcloud',
			'responsive'       => true,
			'className'        => 'wp-embed-aspect-4-3 wp-has-aspect-ratio',
		),
		'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-soundcloud wp-block-embed-soundcloud wp-embed-aspect-4-3 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper">https://soundcloud.com/trending-music-us/sets/electronic-1</div></figure>',
	);

	/**
	 * Pocket Casts embed block configuration
	 *
	 * @var array
	 */
	private $parsed_pocket_casts_embed = array(
		'blockName' => 'core/embed',
		'attrs'     => array(
			'url'              => 'https://pca.st/episode/1a84a361-a387-42e5-b65e-70adacc563ea',
			'type'             => 'rich',
			'providerNameSlug' => 'pocket-casts',
			'responsive'       => true,
		),
		'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-pocket-casts wp-block-embed-pocket-casts"><div class="wp-block-embed__wrapper">https://pca.st/episode/1a84a361-a387-42e5-b65e-70adacc563ea</div></figure>',
	);

	/**
	 * YouTube embed block configuration (non-audio provider for link fallback testing)
	 *
	 * @var array
	 */
	private $parsed_youtube_embed = array(
		'blockName' => 'core/embed',
		'attrs'     => array(
			'url'              => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
			'type'             => 'video',
			'providerNameSlug' => 'youtube',
			'responsive'       => true,
		),
		'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=dQw4w9WgXcQ</div></figure>',
	);


	/**
	 * Rendering context instance.
	 *
	 * @var Rendering_Context
	 */
	private $rendering_context;

	/**
	 * Set up the test
	 */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'http_request_host_is_external', fn( $external, $host ) => '203.0.113.10' === $host ? true : $external, 10, 2 );
		// Keep YouTube renders offline: answer the maxresdefault.jpg check as YouTube does for a video without one.
		add_filter( 'pre_http_request', array( $this, 'mock_missing_youtube_maxres_thumbnail' ), 20, 3 );
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->embed_renderer    = new Embed();
		$theme_controller        = $this->di_container->get( Theme_Controller::class );
		$this->rendering_context = new Rendering_Context( $theme_controller->get_theme() );
	}

	/**
	 * Answer YouTube maxresdefault.jpg requests with a 404.
	 *
	 * @param false|array|\WP_Error $preempt Response to short-circuit with.
	 * @param array                 $args    Request arguments.
	 * @param string                $url     Request URL.
	 * @return false|array|\WP_Error
	 */
	public function mock_missing_youtube_maxres_thumbnail( $preempt, $args, $url ) {
		if ( false === $preempt && str_ends_with( $url, '/maxresdefault.jpg' ) ) {
			return array(
				'response' => array( 'code' => 404 ),
				'body'     => '',
			);
		}
		return $preempt;
	}

	/**
	 * Test that Spotify embed renders as audio player
	 */
	public function test_renders_spotify_embed_as_audio_player(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $this->parsed_spotify_embed, $this->rendering_context );

		// Check that the rendered content contains Spotify player elements.
		$this->assertStringContainsString( 'Listen on Spotify', $rendered );
		$this->assertStringContainsString( 'audio-play.png', $rendered );
		$this->assertStringContainsString( 'https://open.spotify.com/playlist/6nJ2YD6eYJvsjqOBvDjWwB', $rendered );
		$this->assertStringContainsString( 'border-radius: 9999px', $rendered );
		$this->assertStringContainsString( 'background-color: #f6f7f7', $rendered );
	}


	/**
	 * Test that embed block uses custom label when provided
	 */
	public function test_uses_custom_label_when_provided(): void {
		$parsed_spotify_custom_label                   = $this->parsed_spotify_embed;
		$parsed_spotify_custom_label['attrs']['label'] = 'Play this playlist';

		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $parsed_spotify_custom_label, $this->rendering_context );

		$this->assertStringContainsString( 'Play this playlist', $rendered );
		$this->assertStringNotContainsString( 'Listen on Spotify', $rendered );
	}

	/**
	 * Test that embed block handles email attributes for spacing
	 */
	public function test_handles_email_attributes_for_spacing(): void {
		$parsed_spotify_with_spacing                = $this->parsed_spotify_embed;
		$parsed_spotify_with_spacing['email_attrs'] = array(
			'margin' => '20px 0',
		);

		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $parsed_spotify_with_spacing, $this->rendering_context );

		$this->assertStringContainsString( 'margin:20px 0', $rendered );
	}

	/**
	 * Test that embed block uses default spacing when no email attributes
	 */
	public function test_uses_default_spacing_when_no_email_attributes(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $this->parsed_spotify_embed, $this->rendering_context );

		$this->assertStringContainsString( 'margin: 16px 0', $rendered );
	}

	/**
	 * Test that embed block includes proper security attributes
	 */
	public function test_includes_proper_security_attributes(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $this->parsed_spotify_embed, $this->rendering_context );

		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
	}

	/**
	 * Test that embed block includes proper accessibility attributes
	 */
	public function test_includes_proper_accessibility_attributes(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $this->parsed_spotify_embed, $this->rendering_context );

		$this->assertStringContainsString( 'alt="', $rendered );
		$this->assertStringContainsString( 'Audio icon', $rendered );
	}

	/**
	 * Test that embed block detects Spotify by providerNameSlug
	 */
	public function test_detects_spotify_by_provider_name_slug(): void {
		$parsed_spotify_by_slug = $this->parsed_spotify_embed;
		unset( $parsed_spotify_by_slug['attrs']['url'] );
		$parsed_spotify_by_slug['innerHTML'] = '<figure class="wp-block-embed is-type-rich is-provider-spotify"><div class="wp-block-embed__wrapper">Some content</div></figure>';

		$rendered = $this->embed_renderer->render( $parsed_spotify_by_slug['innerHTML'], $parsed_spotify_by_slug, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available.
		$this->assertStringContainsString( '<a href="https://open.spotify.com/"', $rendered );
		$this->assertStringContainsString( 'Listen on Spotify', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that embed block detects Spotify by URL in attributes
	 */
	public function test_detects_spotify_by_url_in_attributes(): void {
		$parsed_spotify_by_url = $this->parsed_spotify_embed;
		unset( $parsed_spotify_by_url['attrs']['providerNameSlug'] );

		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $parsed_spotify_by_url, $this->rendering_context );

		$this->assertStringContainsString( 'Listen on Spotify', $rendered );
		$this->assertStringContainsString( 'https://open.spotify.com/playlist/6nJ2YD6eYJvsjqOBvDjWwB', $rendered );
	}

	/**
	 * Test that embed block detects Spotify by URL in content
	 */
	public function test_detects_spotify_by_url_in_content(): void {
		$parsed_spotify_by_content = $this->parsed_spotify_embed;
		unset( $parsed_spotify_by_content['attrs']['providerNameSlug'] );
		unset( $parsed_spotify_by_content['attrs']['url'] );

		$rendered = $this->embed_renderer->render( $this->parsed_spotify_embed['innerHTML'], $parsed_spotify_by_content, $this->rendering_context );

		$this->assertStringContainsString( 'Listen on Spotify', $rendered );
		$this->assertStringContainsString( 'https://open.spotify.com/playlist/6nJ2YD6eYJvsjqOBvDjWwB', $rendered );
	}

	/**
	 * Test that SoundCloud embed renders as audio player
	 */
	public function test_renders_soundcloud_embed_as_audio_player(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_soundcloud_embed['innerHTML'], $this->parsed_soundcloud_embed, $this->rendering_context );

		// Check that the rendered content contains SoundCloud player elements.
		$this->assertStringContainsString( 'Listen on SoundCloud', $rendered );
		$this->assertStringContainsString( 'audio-play.png', $rendered );
		$this->assertStringContainsString( 'https://soundcloud.com/trending-music-us/sets/electronic-1', $rendered );
		$this->assertStringContainsString( 'border-radius: 9999px', $rendered );
		$this->assertStringContainsString( 'background-color: #f6f7f7', $rendered );
	}

	/**
	 * Test that Pocket Casts embed renders as audio player
	 */
	public function test_renders_pocket_casts_embed_as_audio_player(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_pocket_casts_embed['innerHTML'], $this->parsed_pocket_casts_embed, $this->rendering_context );

		// Check that the rendered content contains Pocket Casts player elements.
		$this->assertStringContainsString( 'Listen on Pocket Casts', $rendered );
		$this->assertStringContainsString( 'audio-play.png', $rendered );
		$this->assertStringContainsString( 'https://pca.st/episode/1a84a361-a387-42e5-b65e-70adacc563ea', $rendered );
		$this->assertStringContainsString( 'border-radius: 9999px', $rendered );
		$this->assertStringContainsString( 'background-color: #f6f7f7', $rendered );
	}

	/**
	 * Test that embed block detects SoundCloud by providerNameSlug
	 */
	public function test_detects_soundcloud_by_provider_name_slug(): void {
		$parsed_soundcloud_by_slug = $this->parsed_soundcloud_embed;
		unset( $parsed_soundcloud_by_slug['attrs']['url'] );
		$parsed_soundcloud_by_slug['innerHTML'] = '<figure class="wp-block-embed is-type-rich is-provider-soundcloud"><div class="wp-block-embed__wrapper">Some content</div></figure>';

		$rendered = $this->embed_renderer->render( $parsed_soundcloud_by_slug['innerHTML'], $parsed_soundcloud_by_slug, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available.
		$this->assertStringContainsString( '<a href="https://soundcloud.com/"', $rendered );
		$this->assertStringContainsString( 'Listen on SoundCloud', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that embed block detects Pocket Casts by providerNameSlug
	 */
	public function test_detects_pocket_casts_by_provider_name_slug(): void {
		$parsed_pocket_casts_by_slug = $this->parsed_pocket_casts_embed;
		unset( $parsed_pocket_casts_by_slug['attrs']['url'] );
		$parsed_pocket_casts_by_slug['innerHTML'] = '<figure class="wp-block-embed is-type-rich is-provider-pocket-casts"><div class="wp-block-embed__wrapper">Some content</div></figure>';

		$rendered = $this->embed_renderer->render( $parsed_pocket_casts_by_slug['innerHTML'], $parsed_pocket_casts_by_slug, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available.
		$this->assertStringContainsString( '<a href="https://pca.st/"', $rendered );
		$this->assertStringContainsString( 'Listen on Pocket Casts', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that non-audio embeds render as link fallback
	 */
	public function test_renders_non_audio_embeds_as_link_fallback(): void {
		// Use a non-supported embed provider for this test.
		$parsed_unsupported_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/embed',
				'type'             => 'rich',
				'providerNameSlug' => 'example',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-example"><div class="wp-block-embed__wrapper">https://example.com/embed</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_unsupported_embed['innerHTML'], $parsed_unsupported_embed, $this->rendering_context );

		// Check that the rendered content contains a link.
		$this->assertStringContainsString( '<a href="https://example.com/embed"', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
		$this->assertStringContainsString( 'https://example.com/embed', $rendered );
	}

	/**
	 * Test that link fallback uses custom label when provided
	 */
	public function test_link_fallback_uses_custom_label(): void {
		$parsed_unsupported_with_label = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/embed',
				'type'             => 'rich',
				'providerNameSlug' => 'example',
				'responsive'       => true,
				'label'            => 'Watch this video',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-example"><div class="wp-block-embed__wrapper">https://example.com/embed</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_unsupported_with_label['innerHTML'], $parsed_unsupported_with_label, $this->rendering_context );

		$this->assertStringContainsString( 'Watch this video', $rendered );
		$this->assertStringContainsString( '<a href="https://example.com/embed"', $rendered );
		// The link text should be the custom label, not the URL.
		$this->assertStringContainsString( '>Watch this video</a>', $rendered );
	}

	/**
	 * Test that link fallback extracts URL from content when not in attributes
	 */
	public function test_link_fallback_extracts_url_from_content(): void {
		$parsed_unsupported_no_url_attr = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'type'             => 'rich',
				'providerNameSlug' => 'example',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-example"><div class="wp-block-embed__wrapper">https://example.com/embed</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_unsupported_no_url_attr['innerHTML'], $parsed_unsupported_no_url_attr, $this->rendering_context );

		$this->assertStringContainsString( '<a href="https://example.com/embed"', $rendered );
		$this->assertStringContainsString( 'https://example.com/embed', $rendered );
	}

	/**
	 * Test that link fallback returns base URL when no valid URL is found but provider is known
	 */
	public function test_link_fallback_returns_base_url_when_no_valid_url(): void {
		$parsed_embed_no_url = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'providerNameSlug' => 'youtube',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">Some content without URL</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_embed_no_url['innerHTML'], $parsed_embed_no_url, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available.
		$this->assertStringContainsString( '<a href="https://www.youtube.com/"', $rendered );
		$this->assertStringContainsString( 'Watch on YouTube', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that Mixcloud embed renders correctly
	 */
	public function test_mixcloud_embed_renders_correctly(): void {
		$parsed_mixcloud_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://mixcloud.com/user/example-track/',
				'type'             => 'rich',
				'providerNameSlug' => 'mixcloud',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-mixcloud wp-block-embed-mixcloud"><div class="wp-block-embed__wrapper">https://mixcloud.com/user/example-track/</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_mixcloud_embed['innerHTML'], $parsed_mixcloud_embed, $this->rendering_context );

		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'Listen on Mixcloud', $rendered );
		$this->assertStringContainsString( 'https://mixcloud.com/user/example-track/', $rendered );
	}

	/**
	 * Test that ReverbNation embed renders correctly
	 */
	public function test_reverbnation_embed_renders_correctly(): void {
		$parsed_reverbnation_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://reverbnation.com/artist/example-song',
				'type'             => 'rich',
				'providerNameSlug' => 'reverbnation',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-rich is-provider-reverbnation wp-block-embed-reverbnation"><div class="wp-block-embed__wrapper">https://reverbnation.com/artist/example-song</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_reverbnation_embed['innerHTML'], $parsed_reverbnation_embed, $this->rendering_context );

		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'Listen on ReverbNation', $rendered );
		$this->assertStringContainsString( 'https://reverbnation.com/artist/example-song', $rendered );
	}

	/**
	 * Test that YouTube embed renders as video player
	 */
	public function test_renders_youtube_embed_as_video_player(): void {
		$rendered = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $this->parsed_youtube_embed, $this->rendering_context );

		// Check that the rendered content contains YouTube video elements.
		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
		$this->assertStringContainsString( 'background-image:url(&quot;https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg&quot;)', $rendered );
		$this->assertStringContainsString( 'background-size:cover', $rendered );
		// A 16:9 box at the 612px layout width.
		$this->assertStringContainsString( 'style="width:612px;height:344px;"', $rendered );
	}

	/**
	 * Test that a YouTube Short gets a portrait box, narrowed to the 612px layout width tall, so its thumbnail shows
	 * the vertical video instead of the bars around it, and that only the URL path marks a Short.
	 *
	 * @dataProvider provide_youtube_box_shapes
	 *
	 * @param string $url           YouTube URL.
	 * @param string $expected_size Expected Outlook box size.
	 */
	public function test_youtube_short_gets_a_portrait_box( string $url, string $expected_size ): void {
		$youtube                 = $this->parsed_youtube_embed;
		$youtube['attrs']['url'] = $url;
		$youtube['innerHTML']    = '<figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">' . esc_url( $url ) . '</div></figure>';

		$rendered = $this->embed_renderer->render( $youtube['innerHTML'], $youtube, $this->rendering_context );

		$this->assertStringContainsString( 'style="' . $expected_size . ';"', $rendered );
	}

	/**
	 * YouTube URLs and the box size each needs.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function provide_youtube_box_shapes(): array {
		return array(
			'Short'                                => array( 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'width:344px;height:612px' ),
			'video with a Shorts URL in its query' => array( 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&ref=https://youtube.com/shorts/', 'width:612px;height:344px' ),
		);
	}

	/**
	 * Test that a YouTube embed uses the 1280px maxresdefault.jpg when YouTube has one, and checks for it only once.
	 */
	public function test_youtube_embed_uses_maxres_thumbnail_when_available(): void {
		$request_count   = 0;
		$filter_callback = function ( $preempt, $args, $url ) use ( &$request_count ) {
			if ( 'https://img.youtube.com/vi/dQw4w9WgXcQ/maxresdefault.jpg' === $url && 'HEAD' === $args['method'] ) {
				++$request_count;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		try {
			$first  = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $this->parsed_youtube_embed, $this->rendering_context );
			$second = ( new Embed() )->render( $this->parsed_youtube_embed['innerHTML'], $this->parsed_youtube_embed, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertStringContainsString( 'background-image:url(&quot;https://img.youtube.com/vi/dQw4w9WgXcQ/maxresdefault.jpg&quot;)', $first );
		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/maxresdefault.jpg', $second );
		$this->assertSame( 1, $request_count, 'The maxres check should be cached across renders' );
	}

	/**
	 * Test that an oEmbed thumbnail is requested at twice the 612px layout width and the box takes the video's shape:
	 * the player size, which wins over a letterboxed thumbnail, else the thumbnail size.
	 *
	 * @dataProvider provide_oembed_video_shapes
	 *
	 * @param string $provider      Provider slug.
	 * @param string $url           Video URL.
	 * @param string $endpoint      Part of the provider's oEmbed endpoint URL.
	 * @param array  $response      oEmbed response fields besides the type.
	 * @param string $expected_size Expected Outlook box size.
	 */
	public function test_oembed_thumbnail_is_requested_at_2x_and_box_matches_video_shape( string $provider, string $url, string $endpoint, array $response, string $expected_size ): void {
		$requested_url   = '';
		$filter_callback = function ( $preempt, $args, $request_url ) use ( &$requested_url, $endpoint, $response ) {
			if ( strpos( $request_url, $endpoint ) !== false ) {
				$requested_url = $request_url;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array_merge( array( 'type' => 'video' ), $response ) ),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$parsed_block = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'providerNameSlug' => $provider,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertStringContainsString( 'maxwidth=1224', $requested_url );
		$this->assertStringContainsString( $response['thumbnail_url'], $rendered );
		$this->assertStringContainsString( 'style="' . $expected_size . ';"', $rendered );
	}

	/**
	 * Provider oEmbed responses and the box size each needs.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: array, 4: string}>
	 */
	public static function provide_oembed_video_shapes(): array {
		return array(
			'4:3 player wins over a letterboxed 16:9 thumbnail' => array(
				'vimeo',
				'https://vimeo.com/987654321',
				'vimeo.com/api/oembed',
				array(
					'width'            => 1224,
					'height'           => 918,
					'thumbnail_url'    => self::MOCK_THUMBNAIL_HOST . '/video/987654321-d_1280x720.jpg',
					'thumbnail_width'  => 1280,
					'thumbnail_height' => 720,
				),
				'width:612px;height:459px',
			),
			'portrait thumbnail size without a player size'    => array(
				'tiktok',
				'https://www.tiktok.com/@creator/video/7000000000000000000',
				'tiktok.com/oembed',
				array(
					'thumbnail_url'    => self::MOCK_THUMBNAIL_HOST . '/tiktok/portrait.jpg',
					'thumbnail_width'  => 576,
					'thumbnail_height' => 1024,
				),
				'width:344px;height:612px',
			),
		);
	}

	/**
	 * Test that YouTube embed uses custom label when provided
	 */
	public function test_youtube_embed_uses_custom_label_when_provided(): void {
		$parsed_youtube_custom_label                   = $this->parsed_youtube_embed;
		$parsed_youtube_custom_label['attrs']['label'] = 'Watch this video';

		$rendered = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $parsed_youtube_custom_label, $this->rendering_context );

		// Custom labels are not used in video rendering - the play button is always "Play".
		$this->assertStringContainsString( 'alt="Play"', $rendered );
	}

	/**
	 * Test that YouTube embed detects YouTube by providerNameSlug
	 */
	public function test_youtube_embed_detects_youtube_by_provider_name_slug(): void {
		$parsed_youtube_by_slug = $this->parsed_youtube_embed;
		unset( $parsed_youtube_by_slug['attrs']['url'] );
		$parsed_youtube_by_slug['innerHTML'] = '<figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">Some content</div></figure>';

		$rendered = $this->embed_renderer->render( $parsed_youtube_by_slug['innerHTML'], $parsed_youtube_by_slug, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available for thumbnail extraction.
		$this->assertStringContainsString( '<a href="https://www.youtube.com/"', $rendered );
		$this->assertStringContainsString( 'Watch on YouTube', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that YouTube embed detects YouTube by URL in attributes
	 */
	public function test_youtube_embed_detects_youtube_by_url_in_attributes(): void {
		$parsed_youtube_by_url = $this->parsed_youtube_embed;
		unset( $parsed_youtube_by_url['attrs']['providerNameSlug'] );

		$rendered = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $parsed_youtube_by_url, $this->rendering_context );

		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test that YouTube embed detects YouTube by URL in content
	 */
	public function test_youtube_embed_detects_youtube_by_url_in_content(): void {
		$parsed_youtube_by_content = $this->parsed_youtube_embed;
		unset( $parsed_youtube_by_content['attrs']['providerNameSlug'] );
		unset( $parsed_youtube_by_content['attrs']['url'] );

		$rendered = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $parsed_youtube_by_content, $this->rendering_context );

		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test that YouTube embed handles youtu.be URLs
	 */
	public function test_youtube_embed_handles_youtu_be_urls(): void {
		$parsed_youtube_short_url = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://youtu.be/dQw4w9WgXcQ',
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://youtu.be/dQw4w9WgXcQ</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_youtube_short_url['innerHTML'], $parsed_youtube_short_url, $this->rendering_context );

		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test that YouTube embed falls back to link when thumbnail extraction fails
	 */
	public function test_youtube_embed_falls_back_to_link_when_thumbnail_fails(): void {
		$parsed_youtube_invalid = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://www.youtube.com/watch?v=invalid',
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=invalid</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_youtube_invalid['innerHTML'], $parsed_youtube_invalid, $this->rendering_context );

		// Should still render as video block even with invalid video ID (the thumbnail URL will be generated).
		$this->assertStringContainsString( 'https://img.youtube.com/vi/invalid/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test that YouTube embed handles Shorts and live URLs
	 */
	public function test_youtube_embed_handles_shorts_and_live_urls(): void {
		foreach ( array( 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'https://www.youtube.com/live/dQw4w9WgXcQ', 'https://YouTube.com/watch?v=dQw4w9WgXcQ' ) as $url ) {
			$parsed_youtube_embed = array(
				'blockName' => 'core/embed',
				'attrs'     => array(
					'url'              => $url,
					'type'             => 'video',
					'providerNameSlug' => 'youtube',
					'responsive'       => true,
				),
				'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
			);

			$rendered = $this->embed_renderer->render( $parsed_youtube_embed['innerHTML'], $parsed_youtube_embed, $this->rendering_context );

			$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered, "Thumbnail missing for {$url}" );
			$this->assertStringContainsString( 'play2x.png', $rendered, "Play button missing for {$url}" );
		}
	}

	/**
	 * Test that YouTube URLs without an extractable video ID fall back to the oEmbed thumbnail lookup
	 */
	public function test_youtube_embed_falls_back_to_oembed_thumbnail_for_playlists(): void {
		$mock_thumbnail_url   = self::MOCK_THUMBNAIL_HOST . '/vi/abc/hqdefault.jpg';
		$mock_oembed_response = wp_json_encode(
			array(
				'type'          => 'video',
				'thumbnail_url' => $mock_thumbnail_url,
				'title'         => 'Test Playlist',
			)
		);

		// Use pre_http_request filter to intercept oEmbed HTTP calls.
		$filter_callback = function ( $preempt, $args, $url ) use ( $mock_oembed_response ) {
			if ( strpos( $url, 'youtube.com/oembed' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $mock_oembed_response,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$playlist_url         = 'https://www.youtube.com/playlist?list=PL590L5WQmH8dpP0RyH5pCfIaDEdt9nk7r';
		$parsed_youtube_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $playlist_url,
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . $playlist_url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_youtube_embed['innerHTML'], $parsed_youtube_embed, $this->rendering_context );

			$this->assertStringContainsString( $mock_thumbnail_url, $rendered );
			$this->assertStringContainsString( 'play2x.png', $rendered );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}
	}

	/**
	 * Test that a /embed/videoseries playlist URL does not build a broken thumbnail
	 *
	 * The "videoseries" token would otherwise be captured as a video ID, producing a
	 * broken img.youtube.com/vi/videoseries thumbnail. It is excluded so the URL falls
	 * through to the oEmbed lookup; WP core has no provider pattern for this form, so
	 * it degrades to a graceful link fallback.
	 */
	public function test_youtube_playlist_embed_url_does_not_build_broken_thumbnail(): void {
		// Block the outbound oEmbed discovery request so the test stays offline-deterministic.
		$filter_callback = function ( $preempt, $args, $url ) {
			if ( strpos( $url, 'youtube.com' ) !== false ) {
				return new \WP_Error( 'blocked', 'Blocked in test.' );
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$playlist_embed_url   = 'https://www.youtube.com/embed/videoseries?list=PL590L5WQmH8dpP0RyH5pCfIaDEdt9nk7r';
		$parsed_youtube_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $playlist_embed_url,
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">' . $playlist_embed_url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_youtube_embed['innerHTML'], $parsed_youtube_embed, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		// No broken thumbnail, and the URL degrades to a link instead.
		$this->assertStringNotContainsString( 'img.youtube.com/vi/videoseries', $rendered );
		$this->assertStringContainsString( '<a href="' . $playlist_embed_url . '"', $rendered );
	}

	/**
	 * Test that embed captions are rendered below the embed output
	 */
	public function test_renders_caption_below_embed(): void {
		$parsed_youtube_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=dQw4w9WgXcQ</div><figcaption class="wp-element-caption">My <strong>video</strong> caption</figcaption></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_youtube_embed['innerHTML'], $parsed_youtube_embed, $this->rendering_context );

		// A caption without its own alignment takes the email's default text alignment, like image captions.
		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: left; margin-top: 8px;">My <strong>video</strong> caption</div>', $rendered );
		// The caption is appended after the embed output.
		$thumbnail_pos = strpos( $rendered, 'img.youtube.com' );
		$caption_pos   = strpos( $rendered, 'My <strong>video</strong> caption' );
		$this->assertNotFalse( $thumbnail_pos, 'Expected the YouTube thumbnail in the output.' );
		$this->assertNotFalse( $caption_pos, 'Expected the caption in the output.' );
		$this->assertGreaterThan( $thumbnail_pos, $caption_pos );
	}

	/**
	 * Test that an embed caption keeps the text alignment it sets itself.
	 *
	 * @testWith ["class=\"wp-element-caption\" style=\"text-align:center\"", "center"]
	 *           ["class=\"wp-element-caption has-text-align-center\"", "center"]
	 *           ["class=\"wp-element-caption has-text-align-right\"", "right"]
	 *
	 * @param string $figcaption_attrs Attributes on the figcaption tag.
	 * @param string $expected_align Expected text alignment of the rendered caption.
	 */
	public function test_caption_keeps_its_own_text_alignment( string $figcaption_attrs, string $expected_align ): void {
		$parsed_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/some-content',
				'providerNameSlug' => 'unsupported',
			),
			'innerHTML' => '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/some-content</div><figcaption ' . $figcaption_attrs . '>Aligned caption</figcaption></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_embed['innerHTML'], $parsed_embed, $this->rendering_context );

		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: ' . $expected_align . '; margin-top: 8px;">Aligned caption</div>', $rendered );
	}

	/**
	 * Test that an embed caption without its own alignment follows the RTL default, like image captions.
	 */
	public function test_caption_without_own_alignment_follows_rtl_default(): void {
		$parsed_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/some-content',
				'providerNameSlug' => 'unsupported',
			),
			'innerHTML' => '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/some-content</div><figcaption class="wp-element-caption">RTL caption</figcaption></figure>',
		);
		$rtl_context  = new Rendering_Context( $this->rendering_context->get_theme_json(), array( 'is_rtl' => true ) );

		$rendered = $this->embed_renderer->render( $parsed_embed['innerHTML'], $parsed_embed, $rtl_context );

		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: right; margin-top: 8px;">RTL caption</div>', $rendered );
	}

	/**
	 * Test that captions are rendered for link fallbacks and sanitized
	 */
	public function test_renders_sanitized_caption_with_link_fallback(): void {
		$parsed_unsupported_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/some-content',
				'providerNameSlug' => 'unsupported',
			),
			'innerHTML' => '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/some-content</div><figcaption class="wp-element-caption">Caption<script>alert(1)</script></figcaption></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_unsupported_embed['innerHTML'], $parsed_unsupported_embed, $this->rendering_context );

		// Link fallback with the caption appended, dangerous markup removed.
		$this->assertStringContainsString( 'https://example.com/some-content', $rendered );
		$this->assertStringContainsString( 'Caption', $rendered );
		$this->assertStringNotContainsString( '<script>', $rendered );
	}

	/**
	 * Test that a malformed caption cannot be completed by the wrapper markup.
	 *
	 * The renderer appends "</div>" after the sanitized caption, which a browser
	 * consumes as part of any tag the caption leaves open. The sanitized caption
	 * therefore has to be complete markup on its own, so that the wrapper cannot
	 * turn a fragment into a live element in the browser-rendered editor preview.
	 */
	public function test_malformed_caption_does_not_survive_into_output(): void {
		$parsed_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://example.com/some-content',
				'providerNameSlug' => 'unsupported',
			),
			'innerHTML' => '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/some-content</div><figcaption class="wp-element-caption">caption<img src=x onerror="alert(1)"</figcaption></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_embed['innerHTML'], $parsed_embed, $this->rendering_context );

		// The caption text is wrapped and appended, and the <img> is gone however
		// the sanitizer disposed of it, so the trailing "</div>" completes nothing.
		$this->assertStringContainsString( '<div class="wp-element-caption" style="text-align: left; margin-top: 8px;">caption', $rendered );
		$this->assertStringNotContainsString( '<img', $rendered );
	}

	/**
	 * Test that VideoPress embed is detected and renders as video player, including handling URLs with query parameters.
	 */
	public function test_renders_videopress_embed(): void {
		// Mock the oEmbed HTTP response to avoid external calls in CI.
		// Return a thumbnail URL with query parameters to test the URL encoding fix.
		$mock_thumbnail_url   = self::MOCK_THUMBNAIL_HOST . '/BZHMfMfN/thumbnail.jpg?w=500&h=281';
		$mock_oembed_response = wp_json_encode(
			array(
				'type'          => 'video',
				'thumbnail_url' => $mock_thumbnail_url,
				'title'         => 'Test Video',
			)
		);

		// Use pre_http_request filter to intercept oEmbed HTTP calls.
		$filter_callback = function ( $preempt, $args, $url ) use ( $mock_oembed_response ) {
			// Intercept VideoPress oEmbed requests.
			if ( strpos( $url, 'public-api.wordpress.com/oembed' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $mock_oembed_response,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$parsed_videopress_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://videopress.com/v/BZHMfMfN?w=500&h=281',
				'type'             => 'video',
				'providerNameSlug' => 'videopress',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-videopress wp-block-embed-videopress"><div class="wp-block-embed__wrapper">https://videopress.com/v/BZHMfMfN?w=500&h=281</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_videopress_embed['innerHTML'], $parsed_videopress_embed, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		// Should detect VideoPress and render as video with thumbnail.
		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered, 'VideoPress embed should render with play button' );
		// Verify background-image is present (our fix ensures it's not stripped).
		$this->assertStringContainsString( 'background-image', $rendered, 'Background image should be present in CSS' );
		// Verify query parameters are present (as &amp; in HTML, which is correct).
		$this->assertStringContainsString( 'w=500', $rendered, 'Query parameters should be present' );
		$this->assertStringContainsString( 'h=281', $rendered, 'Query parameters should be present' );
	}

	/**
	 * Test that YouTube embed correctly handles URLs with underscores in the video ID
	 */
	public function test_youtube_embed_handles_urls_with_underscores(): void {
		$parsed_youtube_underscore = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => 'https://www.youtube.com/watch?v=dQw4w9_WgXcQ',
				'type'             => 'video',
				'providerNameSlug' => 'youtube',
				'responsive'       => true,
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube"><div class="wp-block-embed__wrapper">https://www.youtube.com/watch?v=dQw4w9_WgXcQ</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_youtube_underscore['innerHTML'], $parsed_youtube_underscore, $this->rendering_context );

		// Should extract full video ID including underscore.
		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9_WgXcQ/hqdefault.jpg', $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered );
	}

	/**
	 * Test that VideoPress embed detects VideoPress by providerNameSlug
	 */
	public function test_videopress_embed_detects_videopress_by_provider_name_slug(): void {
		$parsed_videopress_by_slug = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'providerNameSlug' => 'videopress',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-videopress"><div class="wp-block-embed__wrapper">Some content</div></figure>',
		);

		$rendered = $this->embed_renderer->render( $parsed_videopress_by_slug['innerHTML'], $parsed_videopress_by_slug, $this->rendering_context );

		// Should return graceful fallback link since provider is detected but no URL is available for thumbnail extraction.
		$this->assertStringContainsString( '<a href="https://videopress.com/"', $rendered );
		$this->assertStringContainsString( 'Watch on VideoPress', $rendered );
		$this->assertStringContainsString( 'target="_blank"', $rendered );
		$this->assertStringContainsString( 'rel="noopener nofollow"', $rendered );
	}

	/**
	 * Test that VideoPress embed detects VideoPress by URL in attributes
	 */
	public function test_videopress_embed_detects_videopress_by_url_in_attributes(): void {
		// Mock the oEmbed HTTP response to avoid external calls in CI.
		$mock_thumbnail_url   = self::MOCK_THUMBNAIL_HOST . '/BZHMfMfN/thumbnail.jpg';
		$mock_oembed_response = wp_json_encode(
			array(
				'type'          => 'video',
				'thumbnail_url' => $mock_thumbnail_url,
				'title'         => 'Test Video',
			)
		);

		// Use pre_http_request filter to intercept oEmbed HTTP calls.
		$filter_callback = function ( $preempt, $args, $url ) use ( $mock_oembed_response ) {
			if ( strpos( $url, 'public-api.wordpress.com/oembed' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $mock_oembed_response,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$parsed_videopress_by_url = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url' => 'https://videopress.com/v/BZHMfMfN',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video is-provider-videopress"><div class="wp-block-embed__wrapper">https://videopress.com/v/BZHMfMfN</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_videopress_by_url['innerHTML'], $parsed_videopress_by_url, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		// Should detect VideoPress by URL domain and render with thumbnail.
		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'background-image', $rendered, 'VideoPress embed should have background image' );
	}

	/**
	 * Test that VideoPress embed detects video.wordpress.com domain
	 */
	public function test_videopress_embed_detects_video_wordpress_com_domain(): void {
		// Mock the oEmbed HTTP response to avoid external calls in CI.
		$mock_thumbnail_url   = self::MOCK_THUMBNAIL_HOST . '/BZHMfMfN/thumbnail.jpg';
		$mock_oembed_response = wp_json_encode(
			array(
				'type'          => 'video',
				'thumbnail_url' => $mock_thumbnail_url,
				'title'         => 'Test Video',
			)
		);

		// Use pre_http_request filter to intercept oEmbed HTTP calls.
		$filter_callback = function ( $preempt, $args, $url ) use ( $mock_oembed_response ) {
			if ( strpos( $url, 'public-api.wordpress.com/oembed' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $mock_oembed_response,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		$parsed_videopress_wordpress_com = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url' => 'https://video.wordpress.com/v/BZHMfMfN',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">https://video.wordpress.com/v/BZHMfMfN</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_videopress_wordpress_com['innerHTML'], $parsed_videopress_wordpress_com, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		// Should detect VideoPress by video.wordpress.com domain and render with thumbnail.
		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'background-image', $rendered, 'VideoPress embed should have background image' );
	}

	/**
	 * Helper to mock the oEmbed HTTP response for video thumbnail lookups.
	 *
	 * @param string $endpoint_fragment Substring identifying the provider's oEmbed endpoint URL.
	 * @param string $thumbnail_url Thumbnail URL to return in the mocked response.
	 * @return callable The HTTP filter callback (for removal in cleanup).
	 */
	private function mock_oembed_thumbnail_response( string $endpoint_fragment, string $thumbnail_url ): callable {
		$mock_oembed_response = wp_json_encode(
			array(
				'type'          => 'video',
				'thumbnail_url' => $thumbnail_url,
				'title'         => 'Test Video',
			)
		);

		// Use pre_http_request filter to intercept oEmbed HTTP calls.
		$filter_callback = function ( $preempt, $args, $url ) use ( $endpoint_fragment, $mock_oembed_response ) {
			if ( strpos( $url, $endpoint_fragment ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $mock_oembed_response,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		return $filter_callback;
	}

	/**
	 * Data provider for video provider oEmbed thumbnail rendering tests.
	 *
	 * @return array<string, array{array, string, string, array<string>}>
	 */
	public function video_embed_provider(): array {
		return array(
			// Vimeo URLs carry query parameters to verify they survive rendering (as &amp; in HTML).
			'vimeo'              => array(
				array(
					'url'              => 'https://vimeo.com/123456789?w=500&h=281',
					'providerNameSlug' => 'vimeo',
				),
				'vimeo.com/api/oembed',
				self::MOCK_THUMBNAIL_HOST . '/video/123456789.jpg?w=500&h=281',
				array( 'w=500', 'h=281' ),
			),
			'tiktok'             => array(
				array(
					'url'              => 'https://www.tiktok.com/@wordpress/video/7228005059881544986',
					'providerNameSlug' => 'tiktok',
				),
				'tiktok.com/oembed',
				self::MOCK_THUMBNAIL_HOST . '/obj/tos-useast5-p-0068-tx/thumbnail.jpg',
				array(),
			),
			// No providerNameSlug, so the dai.ly short URL exercises domain-based detection.
			'dailymotion dai.ly' => array(
				array( 'url' => 'https://dai.ly/x8x9abc' ),
				'dailymotion.com/services/oembed',
				self::MOCK_THUMBNAIL_HOST . '/v/X8x9abc/x720-thumbnail.jpg',
				array(),
			),
		);
	}

	/**
	 * Test that supported video provider embeds render as a video thumbnail with play button via the oEmbed API.
	 *
	 * @dataProvider video_embed_provider
	 * @param array         $attrs Block attributes.
	 * @param string        $endpoint_fragment Substring identifying the provider's oEmbed endpoint URL.
	 * @param string        $thumbnail_url Thumbnail URL returned by the mocked oEmbed response.
	 * @param array<string> $extra_expected_strings Additional strings expected in the rendered output.
	 */
	public function test_renders_video_provider_embed_via_oembed( array $attrs, string $endpoint_fragment, string $thumbnail_url, array $extra_expected_strings ): void {
		// Mock the oEmbed HTTP response to avoid external calls in CI.
		$filter_callback = $this->mock_oembed_thumbnail_response( $endpoint_fragment, $thumbnail_url );

		$parsed_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => $attrs,
			'innerHTML' => '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">' . $attrs['url'] . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_embed['innerHTML'], $parsed_embed, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		// Should detect the provider and render as video with play button and thumbnail.
		$this->assertNotEmpty( $rendered );
		$this->assertStringContainsString( 'play2x.png', $rendered, 'Embed should render with play button' );
		// Verify background-image is present (not stripped by WP_Style_Engine).
		$this->assertStringContainsString( 'background-image', $rendered, 'Background image should be present in CSS' );
		foreach ( $extra_expected_strings as $expected_string ) {
			$this->assertStringContainsString( $expected_string, $rendered, 'Expected string missing from rendered embed' );
		}
	}

	/**
	 * Test that oEmbed thumbnail lookups count toward the per-render HTTP fetch cap.
	 */
	public function test_caps_oembed_thumbnail_fetches_at_five_per_render(): void {
		$request_count   = 0;
		$filter_callback = function ( $preempt, $args, $url ) use ( &$request_count ) {
			if ( strpos( $url, 'vimeo.com/api/oembed' ) !== false ) {
				++$request_count;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'type'          => 'video',
							'thumbnail_url' => self::MOCK_THUMBNAIL_HOST . '/video/123456789.jpg',
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		try {
			for ( $i = 1; $i <= 6; $i++ ) {
				$url = 'https://vimeo.com/10000000' . $i;

				$parsed_block = array(
					'blockName' => 'core/embed',
					'attrs'     => array(
						'url'              => $url,
						'providerNameSlug' => 'vimeo',
					),
					'innerHTML' => '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
				);

				$rendered = $this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );

				if ( $i <= 5 ) {
					$this->assertStringContainsString( 'background-image', $rendered, "Embed #{$i} should render with a thumbnail" );
				} else {
					$this->assertStringNotContainsString( 'background-image', $rendered, 'Embed #6 should NOT render with a thumbnail' );
					$this->assertStringContainsString( '<a href="https://vimeo.com/100000006"', $rendered, 'Embed #6 should render as a link fallback' );
				}
			}
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertSame( 5, $request_count, 'Only five oEmbed thumbnail fetches should be made per render' );
	}

	/**
	 * Test that YouTube maxres checks stop at five per render, and later embeds use hqdefault.jpg without a request.
	 */
	public function test_youtube_maxres_checks_stop_at_five_per_render(): void {
		$request_count   = 0;
		$filter_callback = function ( $preempt, $args, $url ) use ( &$request_count ) {
			if ( str_ends_with( $url, '/maxresdefault.jpg' ) ) {
				++$request_count;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		try {
			for ( $i = 1; $i <= 6; $i++ ) {
				$youtube                 = $this->parsed_youtube_embed;
				$youtube['attrs']['url'] = 'https://www.youtube.com/watch?v=capped' . $i;
				$youtube['innerHTML']    = '<figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">' . $youtube['attrs']['url'] . '</div></figure>';
				$rendered                = $this->embed_renderer->render( $youtube['innerHTML'], $youtube, $this->rendering_context );
			}
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertSame( 5, $request_count );
		$this->assertStringContainsString( 'https://img.youtube.com/vi/capped6/hqdefault.jpg', $rendered );
		$this->assertFalse( get_transient( 'wc_email_yt_maxres_' . md5( 'https://img.youtube.com/vi/capped6/maxresdefault.jpg' ) ), 'A skipped check is not cached' );
	}

	/**
	 * Test that a failed maxres request is retried after an hour, not trusted as "no maxres thumbnail" for a day.
	 */
	public function test_failed_youtube_maxres_check_is_cached_for_an_hour(): void {
		$filter_callback = fn( $preempt, $args, $url ) => str_ends_with( $url, '/maxresdefault.jpg' ) ? new \WP_Error( 'http_request_failed', 'Operation timed out' ) : $preempt;
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		try {
			$rendered = $this->embed_renderer->render( $this->parsed_youtube_embed['innerHTML'], $this->parsed_youtube_embed, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertStringContainsString( 'https://img.youtube.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $rendered );
		$expires = get_option( '_transient_timeout_wc_email_yt_maxres_' . md5( 'https://img.youtube.com/vi/dQw4w9WgXcQ/maxresdefault.jpg' ) );
		$this->assertIsNumeric( $expires );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, (int) $expires, 60 );
	}

	/**
	 * Test that YouTube maxres checks don't use up the fetch cap other embeds need for their thumbnails.
	 */
	public function test_youtube_maxres_checks_do_not_use_the_oembed_fetch_cap(): void {
		$filter_callback = function ( $preempt, $args, $url ) {
			if ( strpos( $url, 'vimeo.com/api/oembed' ) !== false ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode(
						array(
							'type'          => 'video',
							'thumbnail_url' => self::MOCK_THUMBNAIL_HOST . '/video/555.jpg',
						)
					),
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter_callback, 10, 3 );

		try {
			for ( $i = 1; $i <= 5; $i++ ) {
				$youtube                 = $this->parsed_youtube_embed;
				$youtube['attrs']['url'] = 'https://www.youtube.com/watch?v=video' . $i;
				$youtube['innerHTML']    = '<figure class="wp-block-embed is-type-video is-provider-youtube"><div class="wp-block-embed__wrapper">' . $youtube['attrs']['url'] . '</div></figure>';
				$this->embed_renderer->render( $youtube['innerHTML'], $youtube, $this->rendering_context );
			}

			$url      = 'https://vimeo.com/555';
			$vimeo    = array(
				'blockName' => 'core/embed',
				'attrs'     => array(
					'url'              => $url,
					'providerNameSlug' => 'vimeo',
				),
				'innerHTML' => '<figure class="wp-block-embed is-type-video"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
			);
			$rendered = $this->embed_renderer->render( $vimeo['innerHTML'], $vimeo, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
		}

		$this->assertStringContainsString( self::MOCK_THUMBNAIL_HOST . '/video/555.jpg', $rendered, 'The Vimeo embed after five YouTube embeds should still get its thumbnail' );
	}

	/**
	 * Helper to mock the embed page HTTP response for example.com URLs.
	 *
	 * @param string $embed_page_html HTML for the embed page response.
	 * @return callable The HTTP filter callback (for removal in cleanup).
	 */
	private function mock_embed_page_for_example_com( string $embed_page_html ): callable {
		$filter_callback = function ( $preempt, $args, $url ) use ( $embed_page_html ) {
			// Intercept embed page requests (URLs ending with /embed/).
			if ( preg_match( '#example\.com/.*/embed/?$#', $url ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $embed_page_html,
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $filter_callback, 10, 3 );
		return $filter_callback;
	}

	/**
	 * Helper to clean up embed page mocks.
	 *
	 * @param callable $filter_callback The HTTP filter callback to remove.
	 * @param string   $url The URL whose transient should be deleted.
	 */
	private function cleanup_embed_mock( callable $filter_callback, string $url ): void {
		remove_filter( 'pre_http_request', $filter_callback, 10 );
		delete_transient( 'wc_email_embed_pg_' . md5( $url ) );
	}

	/**
	 * Test that wp-embed link renders as rich card from embed page data
	 */
	public function test_renders_wp_embed_as_rich_card(): void {
		$url             = 'https://example.com/my-blog-post';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">My Blog Post Title</a></p>'
			. '<div class="wp-embed-excerpt"><p>A short excerpt about garlic roasted potatoes and other delicious things.</p></div>'
			. '<div class="wp-embed-featured-image square"><a href="' . $url . '" target="_top"><img src="https://example.com/image.jpg" alt="" /></a></div>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<img src="https://example.com/icon-32.png" width="32" height="32" alt="" class="wp-embed-site-icon" />'
			. '<span>Example Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'my-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed is-provider-my-blog"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'My Blog Post Title', $rendered, 'Card should contain the title' );
		$this->assertStringContainsString( 'https://example.com/image.jpg', $rendered, 'Card should contain the thumbnail image' );
		$this->assertStringContainsString( 'garlic roasted potatoes', $rendered, 'Card should contain the excerpt from embed page' );
		$this->assertStringContainsString( 'Continue reading', $rendered, 'Card should contain a Continue reading link' );
		$this->assertStringContainsString( 'https://example.com/icon-32.png', $rendered, 'Card should contain the site icon' );
		$this->assertStringContainsString( 'width="16" height="16"', $rendered, 'Site icon should be scaled to 16px' );
		$this->assertStringContainsString( '<a href="https://example.com"', $rendered, 'Provider name should be linked' );
		$this->assertStringContainsString( 'Example Blog', $rendered, 'Card should contain the provider name' );
		$this->assertStringContainsString( '<table', $rendered, 'Card should use table-based layout' );
		$this->assertStringContainsString( 'border: 1px solid #ddd', $rendered, 'Card should have a border' );
	}

	/**
	 * Test that card renders without thumbnail when embed page has no featured image
	 */
	public function test_renders_card_without_thumbnail(): void {
		$url             = 'https://example.com/no-image-post';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">A Post Without Image</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>No Image Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'no-image-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'A Post Without Image', $rendered, 'Card should contain the title' );
		$this->assertStringContainsString( 'No Image Blog', $rendered, 'Card should contain the provider name' );
		$this->assertStringNotContainsString( '<img', $rendered, 'Card should not contain an image tag' );
	}

	/**
	 * Test that card uses domain as provider name when embed page has no site title
	 */
	public function test_renders_card_with_domain_fallback_for_provider(): void {
		$url             = 'https://example.com/domain-fallback';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">Domain Fallback Post</a></p>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'example-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Domain Fallback Post', $rendered, 'Card should contain the title' );
		$this->assertStringContainsString( 'example.com', $rendered, 'Card should fall back to domain as provider' );
	}

	/**
	 * Test that embed falls back to compact link card when embed page HTTP request fails
	 */
	public function test_falls_back_to_compact_card_when_embed_page_fails(): void {
		$url = 'https://example.com/failing-post';

		// No mock registered — wp_safe_remote_get will fail in the test environment.
		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'failing-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			delete_transient( 'wc_email_embed_pg_' . md5( $url ) );
		}

		$this->assertStringContainsString( '<a href="https://example.com/failing-post"', $rendered, 'Should contain link to URL' );
		$this->assertStringContainsString( 'border: 1px solid #ddd', $rendered, 'Should render as compact link card' );
		$this->assertStringContainsString( 'example.com/failing-post', $rendered, 'Should display URL without scheme' );
	}

	/**
	 * Test that embed falls back to compact link card when embed page has no title
	 */
	public function test_falls_back_to_compact_card_when_embed_page_has_no_title(): void {
		$url             = 'https://example.com/no-title';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Example</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'no-title-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( '<a href="https://example.com/no-title"', $rendered, 'Should contain link to URL' );
		$this->assertStringContainsString( 'border: 1px solid #ddd', $rendered, 'Should render as compact link card' );
		$this->assertStringContainsString( 'example.com/no-title', $rendered, 'Should display URL without scheme' );
	}

	/**
	 * Test that card renders without thumbnail when featured image URL is invalid
	 */
	public function test_renders_card_without_thumbnail_when_thumbnail_url_invalid(): void {
		$url             = 'https://example.com/bad-thumbnail';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">Post With Bad Thumbnail</a></p>'
			. '<div class="wp-embed-featured-image square"><a href="' . $url . '" target="_top"><img src="javascript:alert(1)" alt="" /></a></div>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Sketchy Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'sketchy-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Post With Bad Thumbnail', $rendered, 'Card should still render with title' );
		$this->assertStringNotContainsString( '<img', $rendered, 'Card should not contain an image tag' );
		$this->assertStringNotContainsString( 'javascript:', $rendered, 'Card should not contain javascript URL' );
	}

	/**
	 * Test that embed page response is cached and reused on subsequent renders
	 */
	public function test_embed_page_response_is_cached(): void {
		$url             = 'https://example.com/cached-post';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">Cached Post</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Cache Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'cache-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$first_render = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );

			remove_filter( 'pre_http_request', $filter_callback, 10 );

			$second_render = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Cached Post', $first_render, 'First render should contain the title' );
		$this->assertStringContainsString( 'Cached Post', $second_render, 'Second render should also contain the title from cache' );
	}

	/**
	 * Test that link embed card respects email_attrs spacing
	 */
	public function test_link_embed_card_respects_email_attrs_spacing(): void {
		$url             = 'https://example.com/spaced-post';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">Spaced Post</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Space Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName'   => 'core/embed',
			'attrs'       => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'space-blog',
			),
			'innerHTML'   => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
			'email_attrs' => array(
				'margin-top' => '30px',
			),
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Spaced Post', $rendered, 'Card should render' );
		$this->assertStringContainsString( 'margin-top:30px', $rendered, 'Card should respect email_attrs spacing' );
	}

	/**
	 * Test that card shows thumbnail when embed page has a featured image
	 */
	public function test_renders_card_with_thumbnail(): void {
		$url             = 'https://example.com/thumb-post';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '" target="_top">Post With Thumbnail</a></p>'
			. '<div class="wp-embed-featured-image square"><a href="' . $url . '" target="_top"><img src="https://example.com/featured.jpg" alt="" /></a></div>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Image Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'image-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Post With Thumbnail', $rendered, 'Card should render with title' );
		$this->assertStringContainsString( 'https://example.com/featured.jpg', $rendered, 'Card should show featured image as thumbnail' );
		$this->assertStringContainsString( 'Image Blog', $rendered, 'Card should contain provider name' );
	}

	/**
	 * Test that card renders without excerpt when embed page has no wp-embed-excerpt element
	 */
	public function test_renders_card_without_excerpt_when_no_excerpt_element(): void {
		$url             = 'https://example.com/no-excerpt-element';
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="' . $url . '">Post Title</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Example Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$parsed_wp_embed = array(
			'blockName' => 'core/embed',
			'attrs'     => array(
				'url'              => $url,
				'type'             => 'wp-embed',
				'providerNameSlug' => 'example-blog',
			),
			'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
		);

		try {
			$rendered = $this->embed_renderer->render( $parsed_wp_embed['innerHTML'], $parsed_wp_embed, $this->rendering_context );
		} finally {
			$this->cleanup_embed_mock( $filter_callback, $url );
		}

		$this->assertStringContainsString( 'Post Title', $rendered, 'Card should still render title' );
		$this->assertStringContainsString( 'Example Blog', $rendered, 'Card should contain provider name' );
		$this->assertStringNotContainsString( 'line-height: 1.4;', $rendered, 'Card should not contain excerpt styling' );
	}

	/**
	 * Test that rich cards are capped at five per render instance
	 */
	public function test_caps_rich_cards_at_five_per_render(): void {
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="https://example.com/post" target="_top">Rich Card Title</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Example Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$urls = array();
		try {
			for ( $i = 1; $i <= 6; $i++ ) {
				$url    = 'https://example.com/post-' . $i;
				$urls[] = $url;

				$parsed_block = array(
					'blockName' => 'core/embed',
					'attrs'     => array(
						'url'              => $url,
						'type'             => 'wp-embed',
						'providerNameSlug' => 'example-blog',
					),
					'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
				);

				$rendered = $this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );

				if ( $i <= 5 ) {
					$this->assertStringContainsString( 'Rich Card Title', $rendered, "Embed #{$i} should render as a rich card" );
				} else {
					$this->assertStringNotContainsString( 'Rich Card Title', $rendered, 'Embed #6 should NOT render as a rich card' );
					$this->assertStringContainsString( 'border: 1px solid #ddd', $rendered, 'Embed #6 should render as a compact link card' );
					$this->assertStringContainsString( 'example.com/post-6', $rendered, 'Compact card should display the URL' );
				}
			}
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
			foreach ( $urls as $url ) {
				delete_transient( 'wc_email_embed_pg_' . md5( $url ) );
			}
		}
	}

	/**
	 * Test that cached rich cards render even after the per-render fetch cap is exhausted.
	 */
	public function test_renders_cached_rich_card_after_fetch_cap_exhausted(): void {
		// Pre-warm the embed page cache for one URL to simulate a previous render.
		$cached_url = 'https://example.com/cached-post';
		set_transient(
			'wc_email_embed_pg_' . md5( $cached_url ),
			array(
				'title'         => 'Cached Card Title',
				'thumbnail_url' => '',
				'provider_name' => 'Example Blog',
				'provider_url'  => 'https://example.com',
				'excerpt'       => '',
				'site_icon_url' => '',
			),
			DAY_IN_SECONDS
		);

		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="https://example.com/post" target="_top">Fetched Card Title</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Example Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$urls = array();
		try {
			// Exhaust the five fetch slots with uncached embeds.
			for ( $i = 1; $i <= 5; $i++ ) {
				$url    = 'https://example.com/uncached-' . $i;
				$urls[] = $url;

				$parsed_block = array(
					'blockName' => 'core/embed',
					'attrs'     => array(
						'url'              => $url,
						'type'             => 'wp-embed',
						'providerNameSlug' => 'example-blog',
					),
					'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
				);
				$this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );
			}

			// The cached embed should still render as a rich card without an HTTP fetch.
			$parsed_cached_block = array(
				'blockName' => 'core/embed',
				'attrs'     => array(
					'url'              => $cached_url,
					'type'             => 'wp-embed',
					'providerNameSlug' => 'example-blog',
				),
				'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $cached_url . '</div></figure>',
			);
			$rendered            = $this->embed_renderer->render( $parsed_cached_block['innerHTML'], $parsed_cached_block, $this->rendering_context );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
			delete_transient( 'wc_email_embed_pg_' . md5( $cached_url ) );
			foreach ( $urls as $url ) {
				delete_transient( 'wc_email_embed_pg_' . md5( $url ) );
			}
		}

		$this->assertStringContainsString( 'Cached Card Title', $rendered, 'Cached embed should render as a rich card after the fetch cap is exhausted' );
	}

	/**
	 * Test that compact link card shows URL in a styled card with theme link color
	 */
	public function test_compact_link_card_shows_url_in_card(): void {
		$embed_page_html = '<html><body><div class="wp-embed">'
			. '<p class="wp-embed-heading"><a href="https://example.com/post" target="_top">Title</a></p>'
			. '<div class="wp-embed-site-title"><a href="https://example.com" target="_top">'
			. '<span>Blog</span></a></div>'
			. '</div></body></html>';
		$filter_callback = $this->mock_embed_page_for_example_com( $embed_page_html );

		$urls = array();
		try {
			// Exhaust the 5 rich card slots.
			for ( $i = 1; $i <= 5; $i++ ) {
				$url    = 'https://example.com/filler-' . $i;
				$urls[] = $url;

				$parsed_block = array(
					'blockName' => 'core/embed',
					'attrs'     => array(
						'url'              => $url,
						'type'             => 'wp-embed',
						'providerNameSlug' => 'example-blog',
					),
					'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $url . '</div></figure>',
				);
				$this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );
			}

			// The 6th should be a compact link card.
			$target_url   = 'https://example.com/the-target-post';
			$urls[]       = $target_url;
			$parsed_block = array(
				'blockName' => 'core/embed',
				'attrs'     => array(
					'url'              => $target_url,
					'type'             => 'wp-embed',
					'providerNameSlug' => 'example-blog',
				),
				'innerHTML' => '<figure class="wp-block-embed is-type-wp-embed"><div class="wp-block-embed__wrapper">' . $target_url . '</div></figure>',
			);
			$rendered     = $this->embed_renderer->render( $parsed_block['innerHTML'], $parsed_block, $this->rendering_context );

			$this->assertStringContainsString( 'border: 1px solid #ddd', $rendered, 'Compact card should have a card border' );
			$this->assertStringContainsString( 'border-radius: 4px', $rendered, 'Compact card should have rounded corners' );
			$this->assertStringContainsString( 'example.com/the-target-post', $rendered, 'Compact card should display the URL without scheme' );
			$this->assertStringContainsString( 'href="https://example.com/the-target-post"', $rendered, 'Compact card URL should link to the original URL' );
			// Verify the link uses theme link color (default for test context).
			$this->assertStringContainsString( 'text-decoration: none', $rendered, 'Compact card link should have no underline' );
		} finally {
			remove_filter( 'pre_http_request', $filter_callback, 10 );
			foreach ( $urls as $url ) {
				delete_transient( 'wc_email_embed_pg_' . md5( $url ) );
			}
		}
	}
}
