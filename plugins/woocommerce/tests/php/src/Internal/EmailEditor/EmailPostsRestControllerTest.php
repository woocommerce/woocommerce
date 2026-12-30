<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\EmailEditor;

use Automattic\WooCommerce\EmailEditor\Bootstrap;
use Automattic\WooCommerce\EmailEditor\Email_Editor_Container;
use Automattic\WooCommerce\Internal\EmailEditor\EmailPostsRestController;
use Automattic\WooCommerce\Internal\EmailEditor\Integration;
use Automattic\WooCommerce\Internal\EmailEditor\Package;
use WP_REST_Request;

/**
 * Tests for the EmailPostsRestController class.
 *
 * @group rest
 * @group email-editor
 */
class EmailPostsRestControllerTest extends \WC_REST_Unit_Test_Case {

	/**
	 * ID of a published woo_email post.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// Firing init again registers the block payment integrations a second time.
		$this->setExpectedIncorrectUsage( 'Automattic\\WooCommerce\\Blocks\\Integrations\\IntegrationRegistry::register' );

		update_option( 'woocommerce_feature_block_email_editor_enabled', 'yes' );
		wc_get_container()->get( Package::class )->init();
		wc_get_container()->get( Integration::class )->initialize();
		Email_Editor_Container::container()->get( Bootstrap::class )->initialize();

		/**
		 * Fires once WordPress, all plugins, and the theme are fully loaded and instantiated.
		 *
		 * @since 1.5.0
		 */
		do_action( 'init' );

		$this->post_id = self::factory()->post->create(
			array(
				'post_type'   => Integration::EMAIL_POST_TYPE,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * @testdox Should register the woo_email post type with the email posts REST controller.
	 */
	public function test_post_type_uses_email_posts_rest_controller(): void {
		$controller = get_post_type_object( Integration::EMAIL_POST_TYPE )->get_rest_controller();

		$this->assertInstanceOf( EmailPostsRestController::class, $controller );
	}

	/**
	 * @testdox Should reject reading email posts for users without the manage_woocommerce capability.
	 * @testWith [""]
	 *           ["customer"]
	 *           ["editor"]
	 *
	 * @param string $role User role, or an empty string for a logged-out request.
	 */
	public function test_read_requires_manage_woocommerce( string $role ): void {
		wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );

		$list_response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Integration::EMAIL_POST_TYPE ) );
		$item_response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Integration::EMAIL_POST_TYPE . '/' . $this->post_id ) );

		$this->assertSame( 'rest_forbidden', $list_response->as_error()->get_error_code(), 'Listing email posts should be rejected.' );
		$this->assertSame( 'rest_forbidden', $item_response->as_error()->get_error_code(), 'Reading an email post should be rejected.' );
	}

	/**
	 * @testdox Should allow reading email posts for users with the manage_woocommerce capability.
	 * @testWith ["administrator"]
	 *           ["shop_manager"]
	 *
	 * @param string $role User role.
	 */
	public function test_read_allowed_with_manage_woocommerce( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$list_response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Integration::EMAIL_POST_TYPE ) );
		$item_response = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/' . Integration::EMAIL_POST_TYPE . '/' . $this->post_id ) );

		$this->assertSame( 200, $list_response->get_status() );
		$this->assertContains( $this->post_id, wp_list_pluck( $list_response->get_data(), 'id' ) );
		$this->assertSame( 200, $item_response->get_status() );
		$this->assertArrayHasKey( 'woocommerce_data', $item_response->get_data() );
	}
}
