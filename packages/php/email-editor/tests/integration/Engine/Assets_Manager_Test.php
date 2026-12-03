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
	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->swapEnqueueRegistries();
	}

	/**
	 * Tear down after each test
	 */
	public function tearDown(): void {
		$this->restoreEnqueueRegistries();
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
	 * Test it hands the email editor the post lock of an email but not of a template.
	 */
	public function testItPassesPostLockSettingsForEmailsOnly(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertIsInt( $user_id );
		wp_set_current_user( $user_id );
		$post = self::factory()->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		$template     = new \WP_Block_Template();
		$template->id = 'theme//email-template';

		$post_settings     = $this->get_localized_editor_settings( $post );
		$template_settings = $this->get_localized_editor_settings( $template );

		$this->assertSame( array( 'isLocked' => false ), $post_settings['postLock'] );
		$this->assertArrayHasKey( 'postLockUtils', $post_settings );
		$this->assertSame( get_post_meta( $post->ID, '_edit_lock', true ), $post_settings['initialActivePostLock'] );
		$this->assertArrayNotHasKey( 'postLock', $template_settings );
		$this->assertArrayNotHasKey( 'initialActivePostLock', $template_settings );
	}

	/**
	 * Loads the editor assets for an item and returns the editor settings localized for the editor script.
	 *
	 * @param \WP_Post|\WP_Block_Template $edited_item The edited post or template.
	 * @return array<string, mixed>
	 */
	private function get_localized_editor_settings( $edited_item ): array {
		wp_register_script( 'email-editor-test', 'https://example.com/editor.js', array(), '1.0', true );
		$this->di_container->get( Assets_Manager::class )->load_editor_assets( $edited_item, 'email-editor-test' );
		$script_data = wp_scripts()->get_data( 'email-editor-test', 'data' );
		wp_deregister_script( 'email-editor-test' );
		$this->assertIsString( $script_data );
		$json = substr( $script_data, (int) strpos( $script_data, '{' ), (int) strrpos( $script_data, '}' ) - (int) strpos( $script_data, '{' ) + 1 );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		$settings = $data['editor_settings'] ?? null;
		$this->assertIsArray( $settings );
		/**
		 * The editor settings, keyed by setting name.
		 *
		 * @var array<string, mixed> $settings
		 */
		return $settings;
	}
}
