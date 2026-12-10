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
	 * Test the admin styles load the block editor assets only when the post editor has not loaded them yet.
	 */
	public function testItLoadsBlockEditorAssetsOnlyOnce(): void {
		global $wp_actions;
		$assets_manager = $this->di_container->get( Assets_Manager::class );
		unset( $wp_actions['enqueue_block_editor_assets'] );

		$assets_manager->enqueue_admin_styles();
		$this->assertSame( 1, did_action( 'enqueue_block_editor_assets' ), 'The standalone editor page must load the block editor assets' );

		$assets_manager->enqueue_admin_styles();
		$this->assertSame( 1, did_action( 'enqueue_block_editor_assets' ), 'The post editor has already loaded the block editor assets' );
	}

	/**
	 * Test the editor plugin assets pass the email editor data to the plugin script.
	 */
	public function testEditorPluginAssetsLocalizeTheScript(): void {
		$assets_manager = $this->di_container->get( Assets_Manager::class );
		$post           = $this->create_post();
		wp_register_script( 'email-editor-plugin-test', 'https://example.com/plugin.js', array(), '1.0', true );

		$assets_manager->load_editor_plugin_assets( $post, 'email-editor-plugin-test' );

		$data = wp_scripts()->get_data( 'email-editor-plugin-test', 'data' );
		$this->assertIsString( $data );
		$this->assertStringContainsString( 'var WooCommerceEmailEditor', $data );
		$this->assertStringContainsString( '"current_post_id":"' . $post->ID . '"', $data );
		$this->assertStringContainsString( '"current_post_type":"post"', $data );
	}

	/**
	 * Test the editor plugin replaces the canvas settings of the edited post and keeps the other post editor settings.
	 */
	public function testEditorPluginAssetsReplaceTheEditorSettingsOfTheEditedPost(): void {
		$assets_manager = $this->di_container->get( Assets_Manager::class );
		$post           = $this->create_post();
		$other_post     = $this->create_post();
		wp_register_script( 'email-editor-plugin-test', 'https://example.com/plugin.js', array(), '1.0', true );
		$post_editor_settings = array(
			'styles'               => array( array( 'css' => 'site theme styles' ) ),
			'supportsTemplateMode' => false,
			'codeEditingEnabled'   => true,
			'postLock'             => array( 'isLocked' => false ),
		);

		$assets_manager->load_editor_plugin_assets( $post, 'email-editor-plugin-test' );
		$settings       = apply_filters( 'block_editor_settings_all', $post_editor_settings, new \WP_Block_Editor_Context( array( 'post' => $post ) ) );
		$other_settings = apply_filters( 'block_editor_settings_all', $post_editor_settings, new \WP_Block_Editor_Context( array( 'post' => $other_post ) ) );

		$this->assertTrue( $settings['supportsTemplateMode'], 'Emails always render in a template' );
		$this->assertFalse( $settings['codeEditingEnabled'] );
		$this->assertNotContains( array( 'css' => 'site theme styles' ), $settings['styles'] );
		$this->assertArrayHasKey( '__experimentalFeatures', $settings );
		$this->assertArrayHasKey( '__unstableResolvedAssets', $settings );
		$this->assertSame( array( 'isLocked' => false ), $settings['postLock'], 'Settings the email editor does not set stay as they are' );
		$this->assertFalse( $other_settings['supportsTemplateMode'], 'Other posts keep the post editor settings' );
		$this->assertTrue( $other_settings['codeEditingEnabled'], 'Other posts keep the post editor settings' );
		$this->assertArrayNotHasKey( '__experimentalFeatures', $other_settings, 'Other posts keep the post editor settings' );
	}

	/**
	 * Test the editor plugin preloads the templates list for the edited post only.
	 */
	public function testEditorPluginAssetsPreloadTheTemplatesListOfTheEditedPost(): void {
		$assets_manager = $this->di_container->get( Assets_Manager::class );
		$post           = $this->create_post();
		$other_post     = $this->create_post();
		wp_register_script( 'email-editor-plugin-test', 'https://example.com/plugin.js', array(), '1.0', true );
		$core_paths = array( '/wp/v2/types?context=view' );

		$assets_manager->load_editor_plugin_assets( $post, 'email-editor-plugin-test' );
		$paths       = apply_filters( 'block_editor_rest_api_preload_paths', $core_paths, new \WP_Block_Editor_Context( array( 'post' => $post ) ) );
		$other_paths = apply_filters( 'block_editor_rest_api_preload_paths', $core_paths, new \WP_Block_Editor_Context( array( 'post' => $other_post ) ) );

		$this->assertContains( '/wp/v2/types?context=view', $paths );
		$this->assertContains( '/wp/v2/templates?context=edit&per_page=-1', $paths );
		$this->assertNotContains( '/wp/v2/templates?context=edit&per_page=-1', $other_paths, 'Other posts keep the post editor preloads' );
	}

	/**
	 * Test the editor plugin page passes the settings for starting the post editor with the email editor settings.
	 */
	public function testEditorPluginPageAssetsPassThePostEditorSettings(): void {
		$assets_manager = $this->di_container->get( Assets_Manager::class );
		$template       = new \WP_Block_Template();
		$template->id   = 'theme//email-template';
		$template->slug = 'email-template';
		wp_register_script( 'email-editor-plugin-test', 'https://example.com/plugin.js', array(), '1.0', true );

		$assets_manager->load_editor_plugin_page_assets( $template, 'email-editor-plugin-test' );

		$this->assertTrue( wp_script_is( 'wp-edit-post', 'enqueued' ), 'The page starts the post editor' );
		$data = wp_scripts()->get_data( 'email-editor-plugin-test', 'data' );
		$this->assertIsString( $data );
		$this->assertSame( 1, preg_match( '/^var WooCommerceEmailEditor = (.*);$/s', $data, $matches ) );
		$localized = json_decode( $matches[1], true );
		$this->assertIsArray( $localized );
		$this->assertSame( 'wp_template', $localized['current_post_type'] );
		$this->assertSame( 'theme//email-template', $localized['current_post_id'] );
		$this->assertIsArray( $localized['post_editor_settings'] );
		$this->assertArrayHasKey( 'richEditingEnabled', $localized['post_editor_settings'] );
		$this->assertTrue( $localized['post_editor_settings']['supportsTemplateMode'] );
		$this->assertFalse( $localized['post_editor_settings']['codeEditingEnabled'], 'The email editor settings apply on top of the post editor ones' );
	}

	/**
	 * Create a post to edit.
	 */
	private function create_post(): \WP_Post {
		$post = self::factory()->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		return $post;
	}
}
