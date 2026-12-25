<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Tests\Integration\Engine;

use Automattic\WooCommerce\EmailEditor\Engine\Post_Lock;

/**
 * Integration test for Post_Lock class
 */
class Post_Lock_Test extends \Email_Editor_Integration_Test_Case {
	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->swapEnqueueRegistries();
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		$this->restoreEnqueueRegistries();
		parent::tearDown();
	}

	/**
	 * Test it locks a free email for the current user and hands the lock to core's editor.
	 */
	public function testItLocksFreeEmailForCurrentUser(): void {
		$user_id = $this->create_user();
		wp_set_current_user( $user_id );
		$post = $this->create_post();

		$settings = $this->di_container->get( Post_Lock::class )->lock_post( $post );

		$lock = get_post_meta( $post->ID, '_edit_lock', true );
		$this->assertIsString( $lock );
		$this->assertStringEndsWith( ':' . $user_id, $lock );
		$this->assertSame(
			array(
				'isLocked'       => false,
				'activePostLock' => $lock,
			),
			$settings['postLock']
		);
		$this->assertSame( admin_url( 'admin-ajax.php' ), $settings['postLockUtils']['ajaxUrl'] );
		$this->assertSame( 1, wp_verify_nonce( $settings['postLockUtils']['unlockNonce'], 'update-post_' . $post->ID ) );
		$this->assertTrue( wp_script_is( 'heartbeat', 'enqueued' ) );
		$this->assertStringContainsString( 'wp.heartbeat.interval( 10 )', wp_scripts()->get_inline_script_data( 'heartbeat', 'after' ) );
	}

	/**
	 * Test it leaves the lock of another user and returns who holds it.
	 */
	public function testItKeepsLockOfAnotherUser(): void {
		$other_user_id = $this->create_user( 'Other Editor' );
		$post          = $this->create_post();
		$other_lock    = ( time() - 10 ) . ':' . $other_user_id;
		update_post_meta( $post->ID, '_edit_lock', $other_lock );
		wp_set_current_user( $this->create_user() );

		$settings = $this->di_container->get( Post_Lock::class )->lock_post( $post );

		$this->assertTrue( $settings['postLock']['isLocked'] );
		$this->assertSame( array( 'name' => 'Other Editor' ), array_intersect_key( (array) $settings['postLock']['user'], array( 'name' => true ) ) );
		$this->assertArrayNotHasKey( 'activePostLock', $settings['postLock'] );
		$this->assertSame( $other_lock, get_post_meta( $post->ID, '_edit_lock', true ) );
	}

	/**
	 * Creates an editor and returns its ID.
	 *
	 * @param string $display_name The user's display name.
	 * @return int
	 */
	private function create_user( string $display_name = 'Editor' ): int {
		$user_id = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => $display_name,
			)
		);
		$this->assertIsInt( $user_id );
		return $user_id;
	}

	/**
	 * Creates a post.
	 *
	 * @return \WP_Post
	 */
	private function create_post(): \WP_Post {
		$post = self::factory()->post->create_and_get();
		$this->assertInstanceOf( \WP_Post::class, $post );
		return $post;
	}
}
