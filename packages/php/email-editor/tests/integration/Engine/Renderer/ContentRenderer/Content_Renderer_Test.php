<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer\ContentRenderer;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\User_Theme;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Initializer as Core_Initializer;
use Automattic\WooCommerce\EmailEditor\Integrations\Core\Renderer\Blocks\Fallback;

require_once __DIR__ . '/Dummy_Block_Renderer.php';

/**
 * Integration test for Content_Renderer
 */
class Content_Renderer_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Instance of the renderer.
	 *
	 * @var Content_Renderer
	 */
	private Content_Renderer $renderer;
	/**
	 * Instance of the email post.
	 *
	 * @var \WP_Post
	 */
	private \WP_Post $email_post;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		$this->renderer = $this->di_container->get( Content_Renderer::class );
		$email_post_id  = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Hello!</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );
		$this->email_post = $email_post;
	}

	/**
	 * Test render() returns an HTML string with inlined styles.
	 */
	public function testItRendersContent(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$content           = $this->renderer->render(
			$this->email_post,
			$template
		);
		$this->assertIsString( $content );
		$this->assertStringContainsString( 'Hello!', $content );
	}

	/**
	 * Test a caption color saved in the email's design reaches the rendered caption.
	 *
	 * The stylesheet holding the rule is not enough. The rule has to survive CSS inlining and land on
	 * the caption element itself.
	 */
	public function testItAppliesASavedCaptionColorToAnImageCaption(): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:image {"id":1,"sizeSlug":"full","linkDestination":"none"} -->
<figure class="wp-block-image size-full"><img src="https://example.com/image.jpg" alt=""/><figcaption class="wp-element-caption">Caption text</figcaption></figure>
<!-- /wp:image -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$user_theme_post = $this->di_container->get( User_Theme::class )->get_user_theme_post();
		wp_update_post(
			array(
				'ID'           => $user_theme_post->ID,
				'post_content' => (string) wp_json_encode(
					array(
						'version'                     => 3,
						'isGlobalStylesUserThemeJSON' => true,
						'styles'                      => array(
							'elements' => array(
								'caption' => array(
									'color' => array( 'text' => '#f78da7' ),
								),
							),
						),
					)
				),
			)
		);
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		// Re-register the core image block with the email renderer the Core integration gives it, the same
		// way Renderer_Test does. Restore the original registration afterwards, since this class's other
		// tests expect the block core registered.
		$core_integration = $this->di_container->get( Core_Initializer::class );
		$core_integration->initialize();
		$registry       = \WP_Block_Type_Registry::get_instance();
		$original_block = $registry->get_registered( 'core/image' );
		$this->assertInstanceOf( \WP_Block_Type::class, $original_block );

		$registry->unregister( 'core/image' );
		register_block_type(
			'core/image',
			$core_integration->update_block_settings(
				array(
					'title'    => $original_block->title,
					'name'     => $original_block->name,
					'category' => $original_block->category,
					'supports' => $original_block->supports ?? array(),
				)
			)
		);

		try {
			$content = $this->renderer->render( $email_post, $template );
		} finally {
			$registry->unregister( 'core/image' );
			$registry->register( $original_block );
		}

		$this->assertStringContainsString( 'Caption text', $content );
		$this->assertSame( 1, preg_match( '/<span[^>]*class="[^"]*wp-element-caption[^"]*"[^>]*>/', $content, $caption_span ) );
		$this->assertStringContainsString( '#f78da7', $caption_span[0] );
	}

	/**
	 * Test render() uses a synthetic post's own content and never leaks other published posts.
	 */
	public function testItRendersSyntheticPostWithoutLeakingOtherPosts(): void {
		// A published decoy: if the synthetic post (ID 0) triggered a real
		// "latest posts" query, this is the content that would leak.
		$decoy_id = $this->factory->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>DECOY_PUBLISHED_POST_MARKER</p><!-- /wp:paragraph -->',
			)
		);
		$this->assertIsInt( $decoy_id );

		$synthetic_post = new \WP_Post(
			(object) array(
				'ID'           => 0,
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_content' => '<!-- wp:paragraph --><p>SYNTHETIC_POST_MARKER</p><!-- /wp:paragraph -->',
			)
		);

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		$content = $this->renderer->render( $synthetic_post, $template );

		$this->assertStringContainsString( 'SYNTHETIC_POST_MARKER', $content );
		$this->assertStringNotContainsString( 'DECOY_PUBLISHED_POST_MARKER', $content );
	}

	/**
	 * Test render() inlines content styles into the HTML.
	 */
	public function testRenderInlinesContentStyles(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$rendered          = $this->renderer->render( $this->email_post, $template );
		$paragraph_styles  = $this->getStylesValueForTag( $rendered, 'p' );
		$this->assertIsString( $paragraph_styles );
		$this->assertStringContainsString( 'margin: 0', $paragraph_styles );
		$this->assertStringContainsString( 'display: block', $paragraph_styles );
	}

	/**
	 * Test block link styles through the complete rendering pipeline.
	 *
	 * @testdox Block link colors from theme.json are inlined and palette presets are resolved.
	 * @testWith ["#123456"]
	 *           ["var:preset|color|author-link"]
	 *
	 * @param string $color Theme.json link color.
	 */
	public function test_render_inlines_block_link_colors( string $color ): void {
		add_filter( 'woocommerce_email_editor_site_style_sync_enabled', '__return_false' );
		add_filter(
			'woocommerce_email_editor_theme_json',
			static function ( $theme ) use ( $color ) {
				$theme->merge(
					new \WP_Theme_JSON(
						array(
							'version'  => 3,
							'settings' => array(
								'color' => array(
									'palette' => array(
										array(
											'slug'  => 'author-link',
											'name'  => 'Author link',
											'color' => '#123456',
										),
									),
								),
							),
							'styles'   => array(
								'elements' => array( 'link' => array( 'color' => array( 'text' => '#654321' ) ) ),
								'blocks'   => array(
									'core/post-author' => array(
										'elements' => array( 'link' => array( 'color' => array( 'text' => $color ) ) ),
									),
								),
							),
						),
						'custom'
					)
				);
				return $theme;
			}
		);
		$author_id = $this->factory->user->create( array( 'display_name' => 'Email author' ) );
		$this->assertIsInt( $author_id );
		wp_update_post(
			array(
				'ID'          => $this->email_post->ID,
				'post_author' => $author_id,
			)
		);
		$email_post = get_post( $this->email_post->ID );
		$this->assertInstanceOf( \WP_Post::class, $email_post );
		$this->email_post  = $email_post;
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-author {"isLink":true,"showAvatar":false} /-->';

		$content = $this->renderer->render( $this->email_post, $template );
		$styles  = $this->getStylesValueForTag( $content, 'a' );

		$this->assertStringContainsString( '<a ', $content, 'The Post Author block should render a link.' );
		$this->assertIsString( $styles, 'The author link should have inline styles.' );
		$this->assertStringContainsString( 'color: #123456', $styles, 'The block link color should be inlined as its palette value.' );
		$this->assertStringNotContainsString( 'var(', $styles, 'The sent link should not depend on CSS custom properties.' );
	}

	/**
	 * Test the existing root and layout selector behavior after normalization.
	 *
	 * @testdox Root and layout selectors keep their exclusions and existing inline colors.
	 * @testWith [":root :where(.selector-test a:where(:not(.alignfull)))"]
	 *           [".selector-test > :where(:not(.alignleft):not(.alignright):not(.alignfull))"]
	 *
	 * @param string $selector WordPress root or layout selector.
	 */
	public function test_render_inlines_root_and_layout_selectors( string $selector ): void {
		add_filter(
			'woocommerce_email_content_renderer_styles',
			static function ( $styles ) use ( $selector ) {
				return $styles . $selector . ' { color: #123456; }';
			}
		);
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:paragraph --><p class="selector-test"><a href="https://example.com">Link</a><a class="alignfull" href="https://example.com">Excluded</a><a style="color:#abcdef" href="https://example.com">Custom color</a></p><!-- /wp:paragraph -->';

		$content = $this->renderer->render( $this->email_post, $template );
		$html    = new \WP_HTML_Tag_Processor( $content );
		$colors  = array();
		while ( $html->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$style    = $html->get_attribute( 'style' );
			$colors[] = is_string( $style ) ? $style : '';
		}

		$this->assertCount( 3, $colors, 'All three links should render.' );
		$this->assertStringContainsString( 'color: #123456', $colors[0], 'The root or layout selector should inline its color.' );
		$this->assertStringNotContainsString( '#123456', $colors[1], 'The alignfull link must stay excluded.' );
		$this->assertStringContainsString( 'color: #abcdef', $colors[2], 'The explicit inline color must retain precedence.' );
	}

	/**
	 * Test render_without_css_inline() returns HTML and collected CSS.
	 */
	public function testRenderWithoutCssInlineReturnsArray(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$result            = $this->renderer->render_without_css_inline( $this->email_post, $template );
		$this->assertArrayHasKey( 'html', $result );
		$this->assertArrayHasKey( 'styles', $result );
		$this->assertStringContainsString( 'Hello!', $result['html'] );
	}

	/**
	 * Test the render start and end actions fire once each, in order, per content render.
	 */
	public function testItFiresRenderStartAndEndActionsOncePerRender(): void {
		$fired = array();
		$track = function () use ( &$fired ) {
			$fired[] = current_action();
		};
		add_action( 'woocommerce_email_editor_render_start', $track );
		add_action( 'woocommerce_email_editor_render_end', $track );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$this->renderer->render_without_css_inline( $this->email_post, $template );

		remove_action( 'woocommerce_email_editor_render_start', $track );
		remove_action( 'woocommerce_email_editor_render_end', $track );

		$this->assertSame(
			array( 'woocommerce_email_editor_render_start', 'woocommerce_email_editor_render_end' ),
			$fired,
			'Each render should fire the start action and then the end action, once each.'
		);
	}

	/**
	 * Test the render end action fires when the render throws, so integrations can restore what they changed.
	 */
	public function testItFiresTheRenderEndActionWhenTheRenderThrows(): void {
		$ended = 0;
		$count = function () use ( &$ended ) {
			++$ended;
		};
		$fail  = function (): void {
			throw new \RuntimeException( 'Rendering failed' );
		};
		add_action( 'woocommerce_email_editor_render_end', $count );
		add_action( 'woocommerce_email_editor_render_start', $fail );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		try {
			$this->renderer->render_without_css_inline( $this->email_post, $template );
			$this->fail( 'The render should have thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Rendering failed', $e->getMessage() );
		} finally {
			remove_action( 'woocommerce_email_editor_render_start', $fail );
			remove_action( 'woocommerce_email_editor_render_end', $count );
		}

		$this->assertSame( 1, $ended, 'The end action should fire even when the render throws.' );
		$this->assertSame( '', safecss_filter_attr( 'color: rgba(0, 0, 0, 0.5)' ), 'The style engine should refuse color functions again.' );
	}

	/**
	 * Test render_without_css_inline applies email context once per content render.
	 */
	public function testRenderWithoutCssInlineAppliesEmailContextOnce(): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:test/context-block /--><!-- wp:test/context-block /-->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$seen_contexts = array();
		register_block_type(
			'test/context-block',
			array(
				'render_email_callback' => function ( $block_content, $parsed_block, Rendering_Context $context ) use ( &$seen_contexts ) {
					$seen_contexts[] = array(
						'direction' => $context->get_text_direction(),
						'custom'    => $context->get( 'custom_key' ),
					);
					return '<p>' . esc_html( $context->get_text_direction() ) . '</p>';
				},
			)
		);
		$filter_calls   = 0;
		$context_filter = function () use ( &$filter_calls ) {
			++$filter_calls;
			return array(
				'is_rtl'     => true,
				'custom_key' => 'preserved',
			);
		};
		add_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter );

		try {
			$template          = new \WP_Block_Template();
			$template->id      = 'template-id';
			$template->content = '<!-- wp:post-content /-->';
			$this->renderer->render_without_css_inline( $email_post, $template );
		} finally {
			remove_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter );
			\WP_Block_Type_Registry::get_instance()->unregister( 'test/context-block' );
		}

		$this->assertSame( 1, $filter_calls );
		$this->assertCount( 2, $seen_contexts );
		$this->assertSame(
			array(
				array(
					'direction' => 'rtl',
					'custom'    => 'preserved',
				),
				array(
					'direction' => 'rtl',
					'custom'    => 'preserved',
				),
			),
			$seen_contexts
		);
	}

	/**
	 * Test render applies email context once per content render.
	 */
	public function testRenderAppliesEmailContextOnce(): void {
		$filter_calls   = 0;
		$context_filter = function () use ( &$filter_calls ) {
			++$filter_calls;
			return array( 'is_rtl' => true );
		};
		add_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter );

		try {
			$template          = new \WP_Block_Template();
			$template->id      = 'template-id';
			$template->content = '<!-- wp:post-content /-->';
			$this->renderer->render( $this->email_post, $template );
		} finally {
			remove_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter );
		}

		$this->assertSame( 1, $filter_calls );
	}

	/**
	 * Test render_without_css_inline passes current post and template to email context filter.
	 */
	public function testRenderWithoutCssInlinePassesPostAndTemplateToContextFilter(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		$filter_calls   = 0;
		$context_filter = function ( array $email_context, ?\WP_Post $post, ?\WP_Block_Template $received_template ) use ( &$filter_calls, $template ): array {
			++$filter_calls;
			$this->assertSame( $this->email_post->ID, $post instanceof \WP_Post ? $post->ID : null );
			$this->assertSame( $template, $received_template );
			return $email_context;
		};
		add_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter, 10, 3 );

		try {
			$this->renderer->render_without_css_inline( $this->email_post, $template );
		} finally {
			remove_filter( 'woocommerce_email_editor_rendering_email_context', $context_filter );
		}

		$this->assertSame( 1, $filter_calls );
	}

	/**
	 * The Gutenberg plugin replaces core's typography callback with its own; that one is removed during rendering too.
	 */
	public function testItRemovesGutenbergTypographySupportWhileRendering(): void {
		require_once __DIR__ . '/gutenberg-typography-support-stub.php';
		add_filter( 'render_block', 'gutenberg_render_typography_support', 10, 2 );
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		try {
			$content = $this->renderer->render( $this->email_post, $template );
			$this->assertStringContainsString( 'Hello!', $content );
			$this->assertStringNotContainsString( 'gutenberg-typography-support', $content );
			$this->assertSame( 10, has_filter( 'render_block', 'gutenberg_render_typography_support' ) );
		} finally {
			remove_filter( 'render_block', 'gutenberg_render_typography_support', 10 );
		}
	}

	/**
	 * Fluid typography would turn font sizes into clamp(), which many email clients can’t read.
	 * The email keeps the static px size.
	 */
	public function testItKeepsStaticFontSizesWhenFluidTypographyIsOn(): void {
		$enable_fluid = static function ( $theme_json ) {
			return $theme_json->update_with(
				array(
					'version'  => 3,
					'settings' => array( 'typography' => array( 'fluid' => true ) ),
				)
			);
		};
		add_filter( 'wp_theme_json_data_theme', $enable_fluid );
		wp_clean_theme_json_cache();

		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:group {"style":{"typography":{"fontSize":"48px"}},"layout":{"type":"constrained"}} --><div class="wp-block-group" style="font-size:48px"><!-- wp:paragraph --><p>Big text</p><!-- /wp:paragraph --></div><!-- /wp:group -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		try {
			$content = $this->renderer->render( $email_post, $template );
		} finally {
			remove_filter( 'wp_theme_json_data_theme', $enable_fluid );
			wp_clean_theme_json_cache();
		}

		$this->assertStringContainsString( 'Big text', $content );
		$this->assertStringNotContainsString( 'clamp(', $content );
		$this->assertNotFalse( has_filter( 'render_block', 'wp_render_typography_support' ) );
	}

	/**
	 * Test it collects content styles without inlining them.
	 */
	public function testItCollectsContentStyles(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$result            = $this->renderer->render_without_css_inline( $this->email_post, $template );
		$this->assertStringContainsString( 'margin: 0', $result['styles'] );
		$this->assertStringContainsString( 'display: block', $result['styles'] );
	}

	/**
	 * Test render_without_css_inline() returns HTML without inlined styles.
	 */
	public function testRenderWithoutCssInlineDoesNotInlineStyles(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$result            = $this->renderer->render_without_css_inline( $this->email_post, $template );
		$paragraph_styles  = $this->getStylesValueForTag( $result['html'], 'p' );
		// Content_Renderer no longer inlines CSS; that happens in Renderer.
		$this->assertNull( $paragraph_styles );
	}

	/**
	 * Test It Renders Block With Fallback Renderer
	 */
	public function testItRendersBlockWithFallbackRenderer(): void {
		$fallback_renderer = $this->createMock( Fallback::class );
		$fallback_renderer->expects( $this->once() )->method( 'render' );
		$renderer = $this->getServiceWithOverrides(
			Content_Renderer::class,
			array(
				'fallback_renderer' => $fallback_renderer,
			)
		);

		$renderer->render_block( 'content', array( 'blockName' => 'block' ) );
	}

	/**
	 * Test It Renders Block and calls render_email_callback
	 */
	public function testItRendersBlockWithBlockRenderer(): void {
		register_block_type(
			'test/block',
			array(
				'render_email_callback' => function () {
					return '<p>rendered block</p>';
				},
			)
		);

		$result = $this->renderer->render_block( 'content', array( 'blockName' => 'test/block' ) );
		$this->assertEquals( '<p>rendered block</p>', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/block' );
	}

	/**
	 * Test render_block applies root horizontal padding from email_attrs
	 */
	public function testItAppliesRootHorizontalPadding(): void {
		register_block_type(
			'test/padded-block',
			array(
				'render_email_callback' => function () {
					return '<p>padded content</p>';
				},
			)
		);

		$result = $this->renderer->render_block(
			'content',
			array(
				'blockName'   => 'test/padded-block',
				'email_attrs' => array(
					'root-padding-left'  => '24px',
					'root-padding-right' => '24px',
				),
			)
		);

		$this->assertStringContainsString( 'padded content', $result );
		$this->assertStringContainsString( 'email-root-padding', $result );
		$this->assertStringContainsString( 'padding-left:24px', $result );
		$this->assertStringContainsString( 'padding-right:24px', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/padded-block' );
	}

	/**
	 * Test render_block skips root padding when no root-padding attrs are set
	 */
	public function testItSkipsRootPaddingWhenNotSet(): void {
		register_block_type(
			'test/no-padding-block',
			array(
				'render_email_callback' => function () {
					return '<p>no padding</p>';
				},
			)
		);

		$result = $this->renderer->render_block(
			'content',
			array(
				'blockName'   => 'test/no-padding-block',
				'email_attrs' => array(
					'margin-top' => '10px',
				),
			)
		);

		$this->assertEquals( '<p>no padding</p>', $result );
		$this->assertStringNotContainsString( 'email-root-padding', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/no-padding-block' );
	}

	/**
	 * A Custom HTML block holding only a `<style>` tag shows nothing, so it must add no wrapper and no gap.
	 *
	 * Catches the regression where each such block left an empty wrapper with the block gap (NL-1209):
	 * three of them opening a post put a blank band above the content. The first visible block gets no
	 * gap, the next one gets a single gap, and the `<style>` itself still reaches the CSS inliner.
	 */
	public function testItLeavesNoWrapperOrGapForHtmlBlocksThatShowNothing(): void {
		// Custom HTML authors can post unfiltered HTML. Without that capability, kses strips the `<style>` tag.
		$author_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$this->assertIsInt( $author_id );
		wp_set_current_user( $author_id );
		$style_block       = '<!-- wp:html --><style>.elementor-hidden { display: none; }</style><!-- /wp:html -->';
		$email_post        = $this->create_email_post(
			$style_block . $style_block . $style_block
			. '<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->'
			. $style_block
			. '<!-- wp:paragraph --><p>Second</p><!-- /wp:paragraph -->'
		);
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		$html = $this->renderer->render_without_css_inline( $email_post, $template )['html'];

		$wrapper_styles = array();
		$processor      = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'class_name' => 'email-block-layout' ) ) ) {
			$wrapper_styles[] = $processor->get_attribute( 'style' );
		}
		// The wrappers are post-content's, then the two paragraphs'.
		$this->assertSame( array( '', '', 'margin-top:16px;' ), $wrapper_styles, $html );

		$padding_wrappers = 0;
		$processor        = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'class_name' => 'email-root-padding' ) ) ) {
			++$padding_wrappers;
		}
		$this->assertSame( 2, $padding_wrappers, 'Only the two paragraphs should get the root padding wrapper. ' . $html );
		$this->assertSame( 4, substr_count( $html, '.elementor-hidden { display: none; }</style>' ), 'Every <style> should still reach the CSS inliner. ' . $html );
	}

	/**
	 * Test preprocess_parsed_blocks treats a group with its own padding wrapping
	 * post-content as a box (WooCommerce template pattern): the box takes the root
	 * inset itself and distributes its own padding to the user blocks as container
	 * padding in the second pass — so root and container padding nest (30 outer +
	 * 20 own) instead of stacking to 50 on every block.
	 */
	public function testItTreatsGroupWithPaddingWrappingPostContentAsBoxAcrossPasses(): void {
		// First pass: template blocks with a group (own padding) wrapping post-content.
		$template_blocks = array(
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(
					'style' => array(
						'spacing' => array(
							'padding' => array(
								'left'  => '20px',
								'right' => '20px',
							),
						),
					),
				),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/post-content',
						'attrs'       => array(),
						'innerBlocks' => array(),
					),
				),
			),
		);

		$first_result = $this->renderer->preprocess_parsed_blocks( $template_blocks );
		$box_group    = $first_result[0];

		// The box suppresses its own padding and takes the root inset itself.
		$this->assertTrue( $box_group['email_attrs']['suppress-horizontal-padding'] );
		$this->assertArrayHasKey( 'root-padding-left', $box_group['email_attrs'] );

		// Because the box is inset, post-content is narrower than contentSize —
		// the signal the second pass uses to drop root padding for user blocks.
		$post_content     = $box_group['innerBlocks'][0];
		$post_content_num = (float) str_replace( 'px', '', $post_content['email_attrs']['width'] );
		$theme_controller = $this->di_container->get( \Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller::class );
		$content_size_num = (float) str_replace( 'px', '', $theme_controller->get_layout_settings()['contentSize'] );
		$this->assertLessThan( $content_size_num, $post_content_num );

		// Second pass: user blocks (simulating post-content rendering) — a normal
		// block and a full-width block.
		$user_blocks   = array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
			array(
				'blockName'   => 'core/group',
				'attrs'       => array( 'align' => 'full' ),
				'innerBlocks' => array(),
			),
		);
		$second_result = $this->renderer->preprocess_parsed_blocks( $user_blocks );

		// Normal block gets only the container padding (not root), so it does not
		// stack on top of the box's root inset.
		$this->assertArrayNotHasKey( 'root-padding-left', $second_result[0]['email_attrs'] );
		$this->assertEquals( '20px', $second_result[0]['email_attrs']['container-padding-left'] );
		$this->assertEquals( '20px', $second_result[0]['email_attrs']['container-padding-right'] );

		// Normal block width is the box content width minus the distributed
		// container padding (20px + 20px), so it fits inside the box's inner padding.
		$normal_width_num = (float) str_replace( 'px', '', $second_result[0]['email_attrs']['width'] );
		$this->assertEqualsWithDelta( $post_content_num - 40, $normal_width_num, 1.0 );

		// Full-width block skips the container padding and spans the full box width,
		// so it breaks out of the box's inner padding (full-width still works).
		$this->assertArrayNotHasKey( 'container-padding-left', $second_result[1]['email_attrs'] );
		$full_width_num = (float) str_replace( 'px', '', $second_result[1]['email_attrs']['width'] );
		$this->assertEqualsWithDelta( $post_content_num, $full_width_num, 1.0 );
	}

	/**
	 * Test preprocess_parsed_blocks keeps root padding in second pass when
	 * the template delegates (MailPoet template pattern).
	 */
	public function testItKeepsRootPaddingInSecondPassWhenDelegated(): void {
		// First pass: template blocks with a group that has NO own padding.
		// The group delegates root padding to children.
		$template_blocks = array(
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(),
				'innerBlocks' => array(
					array(
						'blockName'   => 'core/post-content',
						'attrs'       => array(),
						'innerBlocks' => array(),
					),
				),
			),
		);

		$this->renderer->preprocess_parsed_blocks( $template_blocks );

		// Second pass: user blocks.
		$user_blocks = array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
		);

		$second_result = $this->renderer->preprocess_parsed_blocks( $user_blocks );

		// User blocks SHOULD have root padding (template delegated, not absorbed).
		$this->assertArrayHasKey( 'root-padding-left', $second_result[0]['email_attrs'] );
		$this->assertArrayHasKey( 'root-padding-right', $second_result[0]['email_attrs'] );
	}

	/**
	 * Test render_block applies combined root + container horizontal padding
	 */
	public function testItAppliesCombinedRootAndContainerPadding(): void {
		register_block_type(
			'test/combined-padding-block',
			array(
				'render_email_callback' => function () {
					return '<p>combined padding</p>';
				},
			)
		);

		$result = $this->renderer->render_block(
			'content',
			array(
				'blockName'   => 'test/combined-padding-block',
				'email_attrs' => array(
					'root-padding-left'       => '10px',
					'root-padding-right'      => '10px',
					'container-padding-left'  => '20px',
					'container-padding-right' => '20px',
				),
			)
		);

		$this->assertStringContainsString( 'combined padding', $result );
		$this->assertStringContainsString( 'email-root-padding', $result );
		// Combined: 10 + 20 = 30px each side.
		$this->assertStringContainsString( 'padding-left:30px', $result );
		$this->assertStringContainsString( 'padding-right:30px', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/combined-padding-block' );
	}

	/**
	 * Test render_block skips padding wrapper for alignfull blocks (no padding attrs)
	 */
	public function testItSkipsPaddingForAlignfullBlocks(): void {
		register_block_type(
			'test/alignfull-block',
			array(
				'render_email_callback' => function () {
					return '<p>full width content</p>';
				},
			)
		);

		$result = $this->renderer->render_block(
			'content',
			array(
				'blockName'   => 'test/alignfull-block',
				'email_attrs' => array(),
			)
		);

		$this->assertEquals( '<p>full width content</p>', $result );
		$this->assertStringNotContainsString( 'email-root-padding', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/alignfull-block' );
	}

	/**
	 * Test render_block applies asymmetric combined padding correctly
	 */
	public function testItAppliesAsymmetricCombinedPadding(): void {
		register_block_type(
			'test/asymmetric-padding-block',
			array(
				'render_email_callback' => function () {
					return '<p>asymmetric</p>';
				},
			)
		);

		$result = $this->renderer->render_block(
			'content',
			array(
				'blockName'   => 'test/asymmetric-padding-block',
				'email_attrs' => array(
					'root-padding-left'       => '10px',
					'root-padding-right'      => '15px',
					'container-padding-left'  => '20px',
					'container-padding-right' => '25px',
				),
			)
		);

		// Combined: left = 10 + 20 = 30px, right = 15 + 25 = 40px.
		$this->assertStringContainsString( 'padding-left:30px', $result );
		$this->assertStringContainsString( 'padding-right:40px', $result );
		\WP_Block_Type_Registry::get_instance()->unregister( 'test/asymmetric-padding-block' );
	}

	/**
	 * Test a link color set on a block in the editor, which WordPress prints in the block-supports stylesheet, is inlined.
	 */
	public function testItInlinesALinkColorSetOnABlock(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:paragraph {"style":{"elements":{"link":{"color":{"text":"var:preset|color|vivid-red"}}}}} --><p class="has-link-color">Read <a href="https://example.com">more</a></p><!-- /wp:paragraph -->' );

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			\WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
		}

		$this->assertStringContainsString( 'color: #cf2e2e', (string) $this->getStylesValueForTag( $rendered, 'a' ) );
	}

	/**
	 * Test the content styles filter still receives the layout rule in the `*:not(…)` form released versions passed to it.
	 */
	public function testItPassesTheLayoutRuleToTheContentFilterInItsReleasedForm(): void {
		$selector = '.wp-container-core-columns-is-layout-1 > :where(:not(.alignleft):not(.alignright):not(.alignfull))';
		wp_style_engine_get_stylesheet_from_css_rules(
			array(
				array(
					'rules_group'  => '',
					'selector'     => $selector,
					'declarations' => array( 'max-width' => '321px' ),
				),
			),
			array( 'context' => 'block-supports' )
		);
		$received = '';
		$capture  = static function ( string $styles ) use ( &$received ): string {
			$received = $styles;
			return $styles;
		};
		add_filter( 'woocommerce_email_content_renderer_styles', $capture );
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';

		try {
			$this->renderer->render_without_css_inline( $this->email_post, $template );
		} finally {
			remove_filter( 'woocommerce_email_content_renderer_styles', $capture );
			$store = \WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' );
			if ( $store instanceof \WP_Style_Engine_CSS_Rules_Store ) {
				$store->remove_rule( $selector );
			}
		}

		$this->assertStringContainsString( '.wp-container-core-columns-is-layout-1 > *:not(.alignleft):not(.alignright):not(.alignfull)', $received );
	}

	/**
	 * Test content styles added through the filter are inlined when they use `:where()`.
	 */
	public function testItInlinesFilteredContentStylesWithWhere(): void {
		$add_styles = static function ( string $styles ): string {
			return $styles . '.wp-block-paragraph :where(a){color: #0a0b0c;}';
		};
		add_filter( 'woocommerce_email_content_renderer_styles', $add_styles );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:paragraph --><p class="wp-block-paragraph">Read <a href="https://example.com">more</a></p><!-- /wp:paragraph -->' );

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			remove_filter( 'woocommerce_email_content_renderer_styles', $add_styles );
		}

		$this->assertStringContainsString( 'color: #0a0b0c', (string) $this->getStylesValueForTag( $rendered, 'a' ) );
	}

	/**
	 * Test a link color set on a Paragraph wins over the link color of the Group around it, when both are set in the editor.
	 *
	 * Both rules have the same weight, so the inner block's rule wins because WordPress prints it later.
	 */
	public function testItUsesTheInnerBlockLinkColorInsideAGroupWithALinkColor(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:group {"style":{"elements":{"link":{"color":{"text":"#123456"}}}}} --><div class="wp-block-group has-link-color"><!-- wp:paragraph {"style":{"elements":{"link":{"color":{"text":"#654321"}}}}} --><p class="has-link-color">Read <a href="https://example.com">more</a></p><!-- /wp:paragraph --></div><!-- /wp:group -->' );

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			\WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
		}

		$this->assertStringContainsString( 'color: #654321', (string) $this->getStylesValueForTag( $rendered, 'a' ) );
	}

	/**
	 * Test a Site Title link keeps inheriting its color inside a Group that has a link color, as in the editor.
	 */
	public function testItKeepsTheSiteTitleLinkColorInsideAGroupWithALinkColor(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:group {"style":{"elements":{"link":{"color":{"text":"#123456"}}}}} --><div class="wp-block-group has-link-color"><!-- wp:site-title {"isLink":true} /--></div><!-- /wp:group -->' );

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			\WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
		}

		// The Site Title is the only link in this email.
		$site_title_link_styles = (string) $this->getStylesValueForTag( $rendered, 'a' );
		$this->assertStringContainsString( 'color: inherit', $site_title_link_styles );
		$this->assertStringNotContainsString( '#123456', $site_title_link_styles );
	}

	/**
	 * Test a link color set on the Site Title itself shows, also inside a Group that has a link color.
	 */
	public function testItUsesTheSiteTitleOwnLinkColor(): void {
		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:group {"style":{"elements":{"link":{"color":{"text":"#123456"}}}}} --><div class="wp-block-group has-link-color"><!-- wp:site-title {"isLink":true,"style":{"elements":{"link":{"color":{"text":"#ab1234"}}}}} /--></div><!-- /wp:group -->' );

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			\WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
		}

		// The Site Title is the only link in this email.
		$site_title_link_styles = (string) $this->getStylesValueForTag( $rendered, 'a' );
		$this->assertStringContainsString( 'color: #ab1234', $site_title_link_styles );
		$this->assertStringContainsString( 'text-decoration: none', $site_title_link_styles );
	}

	/**
	 * Test a link color set on a block does not reach the buttons inside it.
	 */
	public function testItKeepsBlockLinkColorsOffButtons(): void {
		$theme_json_filter = static function ( \WP_Theme_JSON $theme ): \WP_Theme_JSON {
			$theme->merge(
				new \WP_Theme_JSON(
					array(
						'version' => 3,
						'styles'  => array(
							'blocks' => array(
								'core/group' => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#123456' ) ) ) ),
							),
						),
					),
					'custom'
				)
			);
			return $theme;
		};
		add_filter( 'woocommerce_email_editor_theme_json', $theme_json_filter );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:group --><div class="wp-block-group"><!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons --></div><!-- /wp:group -->' );

		// Register core/button with its email renderer, as testItAppliesASavedCaptionColorToAnImageCaption does for core/image.
		$core_integration = $this->di_container->get( Core_Initializer::class );
		$core_integration->initialize();
		$registry       = \WP_Block_Type_Registry::get_instance();
		$original_block = $registry->get_registered( 'core/button' );
		$this->assertInstanceOf( \WP_Block_Type::class, $original_block );
		$registry->unregister( 'core/button' );
		register_block_type(
			'core/button',
			$core_integration->update_block_settings(
				array(
					'title'    => $original_block->title,
					'name'     => $original_block->name,
					'category' => $original_block->category,
					'supports' => $original_block->supports ?? array(),
				)
			)
		);

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			$registry->unregister( 'core/button' );
			$registry->register( $original_block );
			remove_filter( 'woocommerce_email_editor_theme_json', $theme_json_filter );
		}

		$button_styles = (string) $this->getStylesValueForTag( $rendered, 'a' );
		$this->assertStringContainsString( 'color: #fff', $button_styles );
		$this->assertStringNotContainsString( '#123456', $button_styles );
	}

	/**
	 * Test a theme button color with transparency reaches the email as solid hex, since Outlook on Windows drops it otherwise.
	 *
	 * @dataProvider transparent_button_color_provider
	 * @param string $background Button background in the theme.
	 * @param string $expected Button background in the email.
	 */
	public function testItRendersTransparentThemeButtonColorAsSolidHex( string $background, string $expected ): void {
		$theme_json_filter = static function ( \WP_Theme_JSON $theme ) use ( $background ): \WP_Theme_JSON {
			$theme->merge(
				new \WP_Theme_JSON(
					array(
						'version'  => 3,
						'settings' => array(
							'color' => array(
								'palette' => array(
									array(
										'slug'  => 'contrast',
										'name'  => 'Contrast',
										'color' => 'rgba(17, 17, 17, 0.85)',
									),
								),
							),
						),
						'styles'   => array(
							'color'    => array( 'background' => '#ffffff' ),
							'elements' => array(
								'button' => array(
									'color' => array(
										'background' => $background,
										'text'       => '#fbfaf3',
									),
								),
							),
						),
					),
					'custom'
				)
			);
			return $theme;
		};
		add_filter( 'woocommerce_email_editor_site_style_sync_enabled', '__return_false' );
		add_filter( 'woocommerce_email_editor_theme_json', $theme_json_filter );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$email_post        = $this->create_email_post( '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons -->' );

		$core_integration = $this->di_container->get( Core_Initializer::class );
		$core_integration->initialize();
		$registry       = \WP_Block_Type_Registry::get_instance();
		$original_block = $registry->get_registered( 'core/button' );
		$this->assertInstanceOf( \WP_Block_Type::class, $original_block );
		$registry->unregister( 'core/button' );
		register_block_type(
			'core/button',
			$core_integration->update_block_settings(
				array(
					'title'    => $original_block->title,
					'name'     => $original_block->name,
					'category' => $original_block->category,
					'supports' => $original_block->supports ?? array(),
				)
			)
		);

		try {
			$rendered = $this->renderer->render( $email_post, $template );
		} finally {
			$registry->unregister( 'core/button' );
			$registry->register( $original_block );
			remove_filter( 'woocommerce_email_editor_theme_json', $theme_json_filter );
			remove_filter( 'woocommerce_email_editor_site_style_sync_enabled', '__return_false' );
		}

		$button_cell = new \WP_HTML_Tag_Processor( $rendered );
		$this->assertTrue(
			$button_cell->next_tag(
				array(
					'tag_name'   => 'td',
					'class_name' => 'wp-block-button',
				)
			)
		);
		$this->assertStringContainsString( 'background-color: ' . $expected, (string) $button_cell->get_attribute( 'style' ) );
		$this->assertStringNotContainsString( 'rgba(', $rendered );
		// The style engine refuses color functions again once the email is rendered.
		$this->assertSame( '', safecss_filter_attr( 'background-color: rgba(17, 17, 17, 0.85)' ) );
	}

	/**
	 * Partly transparent button backgrounds and the same color on the white email background.
	 */
	public function transparent_button_color_provider(): array {
		return array(
			'palette color'   => array( 'var:preset|color|contrast', '#353535' ),
			'rgba()'          => array( 'rgba(17, 17, 17, 0.85)', '#353535' ),
			'hsla()'          => array( 'hsla(0, 0%, 6.7%, 0.85)', '#353535' ),
			'eight-digit hex' => array( '#111111d9', '#353535' ),
		);
	}

	/**
	 * Create an email post with the given content.
	 *
	 * @param string $content Post content.
	 */
	private function create_email_post( string $content ): \WP_Post {
		$email_post_id = $this->factory->post->create( array( 'post_content' => $content ) );
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );
		return $email_post;
	}

	/**
	 * Get the value of the style attribute for a given tag in the HTML.
	 *
	 * @param string $html HTML content.
	 * @param string $tag Tag name.
	 */
	private function getStylesValueForTag( $html, $tag ): ?string {
		$html = new \WP_HTML_Tag_Processor( $html );
		if ( $html->next_tag( $tag ) ) {
			$attribute = $html->get_attribute( 'style' );
			return is_string( $attribute ) ? $attribute : null;
		}
		return null;
	}

	/**
	 * Test bold text gets an explicit weight, so it stays bold when the email's text weight is light.
	 */
	public function testItRendersBoldTextWithExplicitWeight(): void {
		$email_post_id = $this->factory->post->create(
			array(
				'post_content' => '<!-- wp:paragraph --><p>Plain <strong>Bold text</strong></p><!-- /wp:paragraph -->',
			)
		);
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$content           = $this->renderer->render( $email_post, $template );

		$this->assertSame( 1, preg_match( '/<strong[^>]*>Bold text<\/strong>/', $content, $strong ) );
		$this->assertMatchesRegularExpression( '/style="[^"]*font-weight:\s*bold\s*(;|")/', $strong[0] );
	}

	/**
	 * Paragraphs in one chunk of HTML (Classic content, a Custom HTML block) are separated by the
	 * email's block gap, as paragraph blocks are. Classic content saved without <p> tags gets them
	 * on every paragraph.
	 *
	 * @testWith ["<p>First</p>\n<p>Second</p>"]
	 *           ["First\n\nSecond"]
	 *           ["<!-- wp:html --><p>First</p><p>Second</p><!-- /wp:html -->"]
	 *
	 * @param string $post_content Post content holding two paragraphs that are not paragraph blocks.
	 */
	public function testItSpacesParagraphsThatAreNotParagraphBlocks( string $post_content ): void {
		$paragraphs = $this->render_paragraph_styles( $post_content );

		$this->assertSame( array( 'First', 'Second' ), array_keys( $paragraphs ) );
		$this->assertStringNotContainsString( 'margin-top', $paragraphs['First'] );
		$this->assertStringEndsWith( 'margin-top: 16px;', $paragraphs['Second'] );
	}

	/**
	 * The gap between paragraphs that are not paragraph blocks follows the email's block gap setting.
	 * A gap that is not a single length or spacing preset adds no rule, so it can't add other styles to the email.
	 *
	 * @testWith ["24px", "display: block; margin: 0; margin-top: 24px;"]
	 *           ["1.5rem", "display: block; margin: 0; margin-top: 1.5rem;"]
	 *           [".5rem", "display: block; margin: 0; margin-top: .5rem;"]
	 *           ["var:preset|spacing|20", "display: block; margin: 0; margin-top: 24px;"]
	 *           ["16px; font-size: 0", "display: block; margin: 0;"]
	 *           ["16px } p { display: none", "display: block; margin: 0;"]
	 *           ["var(--x} p { display:none)", "display: block; margin: 0;"]
	 *           ["junk", "display: block; margin: 0;"]
	 *
	 * @param string $block_gap      Block gap set in the email's theme.json.
	 * @param string $expected_style Expected style of the second paragraph.
	 */
	public function testItSpacesParagraphsThatAreNotParagraphBlocksByTheBlockGap( string $block_gap, string $expected_style ): void {
		$set_block_gap = static function ( \WP_Theme_JSON $theme ) use ( $block_gap ): \WP_Theme_JSON {
			$theme->merge(
				new \WP_Theme_JSON(
					array(
						'version' => 3,
						'styles'  => array( 'spacing' => array( 'blockGap' => $block_gap ) ),
					)
				)
			);
			return $theme;
		};
		add_filter( 'woocommerce_email_editor_theme_json', $set_block_gap );

		$paragraphs = $this->render_paragraph_styles( '<!-- wp:html --><p>First</p><p>Second</p><!-- /wp:html -->' );

		$this->assertSame( $expected_style, $paragraphs['Second'] );
	}

	/**
	 * Paragraph blocks already get the block gap on their wrappers, so the paragraphs themselves get no margin.
	 */
	public function testItAddsNoMarginToParagraphBlocks(): void {
		$paragraphs = $this->render_paragraph_styles( '<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second</p><!-- /wp:paragraph -->' );

		$this->assertSame( array( 'First', 'Second' ), array_keys( $paragraphs ) );
		$this->assertStringNotContainsString( 'margin-top', $paragraphs['First'] );
		$this->assertStringNotContainsString( 'margin-top', $paragraphs['Second'] );
	}

	/**
	 * Renders the post content and returns the style attribute of each paragraph, keyed by its text.
	 *
	 * @param string $post_content Post content.
	 * @return array<string, string>
	 */
	private function render_paragraph_styles( string $post_content ): array {
		$email_post_id = $this->factory->post->create( array( 'post_content' => $post_content ) );
		$this->assertIsInt( $email_post_id );
		$email_post = get_post( $email_post_id );
		$this->assertInstanceOf( \WP_Post::class, $email_post );

		$template          = new \WP_Block_Template();
		$template->id      = 'template-id';
		$template->content = '<!-- wp:post-content /-->';
		$rendered          = $this->renderer->render( $email_post, $template );

		preg_match_all( '/<p[^>]*style="([^"]*)"[^>]*>(\w+)<\/p>/', $rendered, $matches, PREG_SET_ORDER );
		$styles = array();
		foreach ( $matches as $match ) {
			$styles[ $match[2] ] = $match[1];
		}
		return $styles;
	}
}
