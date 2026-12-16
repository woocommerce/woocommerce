<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Renderer;

use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\Theme_Controller;

/**
 * Integration test for how often a render builds the email theme.
 */
class Renderer_Theme_Cache_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Number of theme builds, counted through the theme filter that runs once per build.
	 *
	 * @var int
	 */
	private int $builds = 0;

	/**
	 * Email background the theme filter sets.
	 *
	 * @var string
	 */
	private string $background = '#a1b2c3';

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->di_container->get( Email_Editor::class )->initialize();
		add_filter( 'woocommerce_email_editor_theme_json', array( $this, 'filter_theme' ) );
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		remove_filter( 'woocommerce_email_editor_theme_json', array( $this, 'filter_theme' ) );
		parent::tearDown();
	}

	/**
	 * Counts the build and sets the email background.
	 *
	 * @param \WP_Theme_JSON $theme Theme.
	 * @return \WP_Theme_JSON
	 */
	public function filter_theme( $theme ) {
		++$this->builds;
		$theme->merge(
			new \WP_Theme_JSON(
				array(
					'version' => 3,
					'styles'  => array( 'color' => array( 'background' => $this->background ) ),
				),
				'custom'
			)
		);
		return $theme;
	}

	/**
	 * Test a render builds the theme as many times for a large post as for a one-block post.
	 */
	public function testItDoesNotRebuildTheThemeForEachBlock(): void {
		$paragraph = '<!-- wp:paragraph {"fontSize":"large","textColor":"vivid-red"} --><p class="has-vivid-red-color has-text-color has-large-font-size">Text</p><!-- /wp:paragraph -->';

		$this->render( $paragraph );
		$builds_for_one_block = $this->builds;

		$this->render( str_repeat( '<!-- wp:group --><div class="wp-block-group">' . $paragraph . '</div><!-- /wp:group -->', 30 ) );

		$this->assertSame( $builds_for_one_block, $this->builds );
	}

	/**
	 * Test each render picks up the theme as it is when that render starts.
	 */
	public function testItBuildsTheThemeAgainForTheNextRender(): void {
		$this->assertStringContainsString( '#a1b2c3', $this->render( '<!-- wp:paragraph --><p>Hello!</p><!-- /wp:paragraph -->' ) );

		$this->background = '#c3b2a1';
		$html             = $this->render( '<!-- wp:paragraph --><p>Hello!</p><!-- /wp:paragraph -->' );

		$this->assertStringContainsString( '#c3b2a1', $html );
		$this->assertStringNotContainsString( '#a1b2c3', $html );
	}

	/**
	 * Test the theme is built on every call outside a render.
	 */
	public function testItDoesNotCacheTheThemeOutsideARender(): void {
		$theme_controller = $this->di_container->get( Theme_Controller::class );
		$theme_controller->get_theme();

		$this->background = '#c3b2a1';

		$this->assertSame( '#c3b2a1', $theme_controller->get_theme()->get_data()['styles']['color']['background'] ?? null );
	}

	/**
	 * Render an email and reset the build count first.
	 *
	 * @param string $content Post content.
	 * @return string Email HTML.
	 */
	private function render( string $content ): string {
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );
		$this->assertIsInt( $post_id );
		$post = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->builds = 0;
		return $this->di_container->get( Renderer::class )->render( $post, 'Subject', '', 'en' )['html'];
	}
}
