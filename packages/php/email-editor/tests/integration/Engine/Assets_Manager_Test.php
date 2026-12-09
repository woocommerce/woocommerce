<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Assets_Manager;

/**
 * Integration test for Assets_Manager class
 */
class Assets_Manager_Test extends \Email_Editor_Integration_Test_Case {
	private const EMAIL_POST_TYPE = 'test_email';

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->swapEnqueueRegistries();
		// Hooks added on rest_api_init are removed after each test, so every test needs a new server.
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the REST server between tests.
		register_post_type(
			self::EMAIL_POST_TYPE,
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
	}

	/**
	 * Tear down after each test
	 */
	public function tearDown(): void {
		$this->restoreEnqueueRegistries();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the REST server between tests.
		parent::tearDown();
	}

	/**
	 * Test it inlines the shared rich text comment stylesheet into the admin document exactly once.
	 */
	public function testItInlinesRichTextCommentStylesIntoAdminDocumentOnce(): void {
		$expected_css   = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Engine/rich-text-comment.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local package file.
		$assets_manager = $this->di_container->get( Assets_Manager::class );

		$assets_manager->enqueue_admin_styles();

		$this->assertTrue( wp_style_is( 'wp-edit-post', 'enqueued' ), 'The inline styles are only printed when wp-edit-post is enqueued' );
		$inline_styles = wp_styles()->get_data( 'wp-edit-post', 'after' );
		$this->assertIsArray( $inline_styles, 'Inline styles must be attached to the wp-edit-post handle' );
		$this->assertCount( 1, array_keys( $inline_styles, $expected_css, true ), 'The admin document must receive the shared rich-text-comment.css unchanged and exactly once' );
	}

	/**
	 * Test it preloads a route added by the filter and restores the global post, which REST API controllers replace.
	 */
	public function testItPreloadsRouteAddedByTheFilterAndRestoresTheGlobalPost(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$post            = $this->create_email( 'Hello' );
		$other_route     = '/wp/v2/' . self::EMAIL_POST_TYPE . '/' . $this->create_email( 'Other' )->ID . '?context=edit';
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The editor page sets the global post before it loads the assets.
		add_filter(
			'woocommerce_email_editor_preload_rest_api_routes',
			function ( $routes ) use ( $other_route ) {
				$routes[] = $other_route;
				return $routes;
			}
		);

		$this->di_container->get( Assets_Manager::class )->load_editor_assets( $post, 'test-email-editor' );

		$this->assertArrayHasKey( $other_route, $this->get_preloaded_data(), 'A route added by the filter must be preloaded' );
		$this->assertSame( $post, $GLOBALS['post'], 'The global post must be the same as before the preload' );
	}

	/**
	 * Create a user with the given role.
	 *
	 * @param string $role User role.
	 * @return int
	 */
	private function create_user( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		$this->assertIsInt( $user_id );
		return $user_id;
	}

	/**
	 * Create an email post.
	 *
	 * @param string $content Post content.
	 * @return \WP_Post
	 */
	private function create_email( string $content ): \WP_Post {
		$post = self::factory()->post->create_and_get(
			array(
				'post_type'    => self::EMAIL_POST_TYPE,
				'post_content' => $content,
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $post );
		return $post;
	}

	/**
	 * Get the data passed to the preloading middleware, whichever script handle carries it.
	 *
	 * @return array
	 */
	private function get_preloaded_data(): array {
		foreach ( wp_scripts()->registered as $script ) {
			foreach ( (array) ( $script->extra['after'] ?? array() ) as $inline_script ) {
				if ( is_string( $inline_script ) && preg_match( '/createPreloadingMiddleware\( (.*) \) \);$/s', $inline_script, $matches ) ) {
					return (array) json_decode( $matches[1], true );
				}
			}
		}
		$this->fail( 'The preloading middleware script was not added' );
	}
}
