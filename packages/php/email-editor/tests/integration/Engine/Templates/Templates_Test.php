<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine\Templates;

/**
 * Integration test for the Templates class
 */
class Templates_Test extends \Email_Editor_Integration_Test_Case {
	private const EMAIL_TEMPLATE_NAME = 'email-editor-test//post-editor-email-template';
	private const OTHER_TEMPLATE_NAME = 'email-editor-test//other-template';

	/**
	 * Templates.
	 *
	 * @var Templates
	 */
	private Templates $templates;

	/**
	 * The theme to restore after a test switched it.
	 *
	 * @var string|null
	 */
	private ?string $previous_theme = null;

	/**
	 * Set up before each test
	 */
	public function setUp(): void {
		parent::setUp();
		$this->templates = $this->di_container->get( Templates::class );
	}

	/**
	 * Tear down after each test
	 */
	public function tearDown(): void {
		global $post_ID;
		$post_ID = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset the global a test set like post.php does.
		foreach ( array( self::EMAIL_TEMPLATE_NAME, self::OTHER_TEMPLATE_NAME ) as $template_name ) {
			if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $template_name ) ) {
				unregister_block_template( $template_name );
			}
		}
		if ( null !== $this->previous_theme ) {
			switch_theme( $this->previous_theme );
		}
		parent::tearDown();
	}

	/**
	 * Test it can fetch block template
	 *
	 * @return void
	 */
	public function testItCanFetchBlockTemplate(): void {
		$this->templates->initialize( array( 'woocommerce_email' ) );
		$template = $this->templates->get_block_template( 'email-general' );

		self::assertInstanceOf( \WP_Block_Template::class, $template );
		$this->assertEquals( 'email-general', $template->slug );
		$this->assertStringContainsString( 'email-general', $template->id );
		$this->assertEquals( 'General Email', $template->title );
		$this->assertEquals( 'A general template for emails.', $template->description );
	}

	/**
	 * Test that action for registering templates is triggered
	 *
	 * @return void
	 */
	public function testItTriggersActionForRegisteringTemplates(): void {
		$trigger_check = false;
		add_filter(
			'woocommerce_email_editor_register_templates',
			function ( $registry ) use ( &$trigger_check ) {
				$trigger_check = true;
				return $registry;
			}
		);
		$this->templates->initialize( array( 'woocommerce_email' ) );
		$this->assertTrue( $trigger_check );
	}

	/**
	 * Test the post editor reads the Post Content block of an email template that has no customized copy in the database.
	 */
	public function testThePostEditorReadsAnUncustomizedEmailTemplate(): void {
		global $post_ID;
		add_filter(
			'woocommerce_email_editor_register_templates',
			function ( Templates_Registry $registry ) {
				$registry->register( new Template( 'email-editor-test', 'post-editor-email-template', 'Test', 'Test', '<!-- wp:post-content {"layout":{"type":"constrained"}} /-->', array( 'post' ) ) );
				return $registry;
			}
		);
		$this->templates->initialize( array( 'post' ) );
		$this->previous_theme = get_stylesheet();
		switch_theme( 'twentytwentyfour' );
		$post = self::factory()->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		update_post_meta( $post->ID, '_wp_page_template', 'post-editor-email-template' );
		$post_ID = $post->ID; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- post.php sets it, and core reads the template of this post.

		$this->assertSame( array( 'layout' => array( 'type' => 'constrained' ) ), wp_get_post_content_block_attributes() );
	}

	/**
	 * Test get_block_templates() keeps the keys of templates that are not email templates.
	 */
	public function testItKeepsTheKeysOfOtherTemplates(): void {
		$this->templates->initialize( array( 'post' ) );
		// @phpstan-ignore-next-line PHPStan is not aware of the register_block_template function's side effects.
		register_block_template( self::OTHER_TEMPLATE_NAME, array( 'content' => '<!-- wp:post-content /-->' ) );

		$templates = get_block_templates( array( 'slug__in' => array( 'other-template' ) ) );

		$this->assertArrayHasKey( self::OTHER_TEMPLATE_NAME, $templates );
	}
}
