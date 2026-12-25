<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Assets_Manager;
use Automattic\WooCommerce\EmailEditor\Engine\Email_Editor;
use Automattic\WooCommerce\EmailEditor\Engine\User_Theme;

/**
 * Integration test for Assets_Manager class
 */
class Assets_Manager_Test extends \Email_Editor_Integration_Test_Case {
	private const EMAIL_POST_TYPE = 'test_email';
	private const EMAIL_REST_BASE = 'test-emails';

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
				'rest_base'    => self::EMAIL_REST_BASE,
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
	 * Test it preloads the data the editor requests for an email with content.
	 */
	public function testItPreloadsRoutesForEmailWithContent(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$post = $this->create_email( 'Hello' );
		update_post_meta( $post->ID, '_wp_page_template', 'my-email-template' );
		$email_styles_id = $this->di_container->get( User_Theme::class )->get_user_theme_post()->ID;
		$theme           = get_stylesheet();

		$routes = $this->load_editor_and_get_routes( $post );

		$this->assertContains( '/wp/v2/' . self::EMAIL_REST_BASE . "/{$post->ID}?context=edit", $routes );
		$this->assertContains( '/wp/v2/' . self::EMAIL_REST_BASE . "/{$post->ID}/autosaves?context=edit", $routes );
		$this->assertContains( "/woocommerce-email-editor/v1/personalization_tags?context=view&per_page=-1&post_id={$post->ID}", $routes );
		$this->assertContains( "/wp/v2/global-styles/{$email_styles_id}?context=edit", $routes );
		$this->assertContains( "/wp/v2/templates/{$theme}//my-email-template?context=edit", $routes );
		$this->assertContains( '/wp/v2/templates/lookup?slug=email-general', $routes );
		$this->assertNotContains( '/wp/v2/block-patterns/patterns', $routes, 'Patterns are not requested when the email has content' );
		$this->assertNotContains( '/wp/v2/' . self::EMAIL_REST_BASE . '?context=edit&per_page=30&status=publish,sent', $routes );

		$preloaded = $this->get_preloaded_data();
		foreach (
			array(
				'/wp/v2/' . self::EMAIL_REST_BASE . "/{$post->ID}?context=edit",
				'/wp/v2/types/' . self::EMAIL_POST_TYPE . '?context=edit',
				'/wp/v2/types?context=view',
				'/wp/v2/settings',
				'/wp/v2/users/me',
				'/wp/v2/templates?context=view',
				"/wp/v2/global-styles/{$email_styles_id}?context=edit",
			) as $route
		) {
			$this->assertArrayHasKey( $route, $preloaded, 'The response must be in the data passed to the editor' );
		}
	}

	/**
	 * Test it preloads the data of the template selection modal for an email with no content.
	 */
	public function testItPreloadsPatternsAndRecentEmailsForEmptyEmail(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		// Registers the sent post status, which the recent emails request asks for.
		$this->di_container->get( Email_Editor::class )->initialize();
		$recent_email  = $this->create_email( 'Recent' );
		$recent_emails = '/wp/v2/' . self::EMAIL_REST_BASE . '?context=edit&per_page=30&status=publish,sent';

		$routes = $this->load_editor_and_get_routes( $this->create_email( '' ) );

		$this->assertContains( '/wp/v2/block-patterns/patterns', $routes );
		$this->assertContains( $recent_emails, $routes );
		$preloaded = $this->get_preloaded_data();
		$this->assertArrayHasKey( $recent_emails, $preloaded, 'The recent emails response must be in the data passed to the editor' );
		$this->assertContains( $recent_email->ID, array_column( $preloaded[ $recent_emails ]['body'], 'id' ), 'The response must list the published email' );
	}

	/**
	 * Test it preloads theme data in the view context for a user who cannot edit theme options.
	 */
	public function testItPreloadsViewContextForUserWhoCannotEditThemeOptions(): void {
		wp_set_current_user( $this->create_user( 'editor' ) );
		$post = $this->create_email( 'Hello' );
		update_post_meta( $post->ID, '_wp_page_template', 'my-email-template' );
		$email_styles_id = $this->di_container->get( User_Theme::class )->get_user_theme_post()->ID;
		$site_styles_id  = \WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$theme           = get_stylesheet();

		$routes = $this->load_editor_and_get_routes( $post );

		$this->assertContains( "/wp/v2/global-styles/{$email_styles_id}?context=view", $routes );
		$this->assertContains( "/wp/v2/global-styles/{$site_styles_id}?context=view", $routes );
		$this->assertContains( "/wp/v2/templates/{$theme}//my-email-template?context=view", $routes );
	}

	/**
	 * Test it preloads the edited template when the editor opens a template.
	 */
	public function testItPreloadsEditedTemplateInTemplateMode(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$template = register_block_template( 'test-plugin//my-email-template', array( 'content' => '<!-- wp:paragraph --><p>Template</p><!-- /wp:paragraph -->' ) );
		$this->assertInstanceOf( \WP_Block_Template::class, $template );
		$template_route = "/wp/v2/templates/{$template->id}?context=edit";

		$routes = $this->load_editor_and_get_routes( $template );
		unregister_block_template( 'test-plugin//my-email-template' );

		$this->assertContains( $template_route, $routes );
		$preloaded = $this->get_preloaded_data();
		$this->assertArrayHasKey( $template_route, $preloaded, 'The template response must be in the data passed to the editor' );
		$this->assertSame( $template->id, $preloaded[ $template_route ]['body']['id'] );
		$this->assertContains( '/wp/v2/block-patterns/patterns', $routes );
		foreach ( array( 'wp_template/', '/autosaves', 'personalization_tags' ) as $post_only_route ) {
			$this->assertStringNotContainsString( $post_only_route, implode( "\n", $routes ), 'This route is preloaded only when a post is edited' );
		}
	}

	/**
	 * Test it keeps the filtered list to GET routes and preloads the permission checks even when the filter returns no list.
	 */
	public function testItPreloadsPermissionChecksOutsideOfTheRoutesFilter(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$email_styles_id = $this->di_container->get( User_Theme::class )->get_user_theme_post()->ID;
		$filtered_routes = array();
		$filter          = function ( $routes ) use ( &$filtered_routes ) {
			$filtered_routes = $routes;
			return 'not-an-array';
		};
		add_filter( 'woocommerce_email_editor_preload_rest_api_routes', $filter );

		$this->di_container->get( Assets_Manager::class )->load_editor_assets( $this->create_email( 'Hello' ), 'test-email-editor' );

		$this->assertContainsOnly( 'string', $filtered_routes, true, 'Filter callbacks expect a list of paths' );
		$preloaded = $this->get_preloaded_data();
		$this->assertSame( array( 'OPTIONS' ), array_keys( $preloaded ), 'A non-array filter result must leave no GET routes' );
		$this->assertArrayHasKey( '/wp/v2/settings', $preloaded['OPTIONS'] );
		$this->assertArrayHasKey( "/wp/v2/global-styles/{$email_styles_id}", $preloaded['OPTIONS'] );
	}

	/**
	 * Test it preloads a route added by the filter and restores the global post, which REST API controllers replace.
	 */
	public function testItPreloadsRouteAddedByTheFilterAndRestoresTheGlobalPost(): void {
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$post            = $this->create_email( 'Hello' );
		$other_route     = '/wp/v2/' . self::EMAIL_REST_BASE . '/' . $this->create_email( 'Other' )->ID . '?context=edit';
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
	 * Load the editor assets and return the routes passed to the preload routes filter.
	 *
	 * @param \WP_Post|\WP_Block_Template $edited_item The edited post or template.
	 * @return string[]
	 */
	private function load_editor_and_get_routes( $edited_item ): array {
		$routes = array();
		$filter = function ( $filtered_routes ) use ( &$routes ) {
			$routes = $filtered_routes;
			return $filtered_routes;
		};
		add_filter( 'woocommerce_email_editor_preload_rest_api_routes', $filter );

		$this->di_container->get( Assets_Manager::class )->load_editor_assets( $edited_item, 'test-email-editor' );

		remove_filter( 'woocommerce_email_editor_preload_rest_api_routes', $filter );
		return $routes;
	}

	/**
	 * Get the data passed to the preloading middleware, whichever script handle carries it.
	 *
	 * @return array
	 */
	private function get_preloaded_data(): array {
		$prefix = 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ';
		$suffix = ' ) );';
		foreach ( wp_scripts()->registered as $script ) {
			foreach ( (array) ( $script->extra['after'] ?? array() ) as $inline_script ) {
				if ( is_string( $inline_script ) && 0 === strpos( $inline_script, $prefix ) ) {
					return (array) json_decode( substr( $inline_script, strlen( $prefix ), -strlen( $suffix ) ), true );
				}
			}
		}
		$this->fail( 'The preloading middleware script was not added' );
	}
}
