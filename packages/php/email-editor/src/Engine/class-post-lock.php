<?php
/**
 * This file is part of the WooCommerce Email Editor package
 *
 * @package Automattic\WooCommerce\EmailEditor
 */

declare(strict_types = 1);
namespace Automattic\WooCommerce\EmailEditor\Engine;

/**
 * Takes the post lock when the email editor loads and returns the editor settings for it.
 *
 * Core takes the lock on load only for its own editors (wp-admin/post.php and wp-admin/edit-form-blocks.php),
 * and an integration renders the email editor from the `replace_editor` filter, which runs before that.
 * Without this, the email has no lock until the editor's first heartbeat, about a minute after it opens.
 *
 * @since 3.2.0
 */
class Post_Lock {
	/**
	 * Takes the lock of the email unless another user holds it, and returns the editor settings for it:
	 * `postLock` and `postLockUtils` as core's block editor gets them, and `initialActivePostLock`.
	 *
	 * The lock taken here goes in `initialActivePostLock`, not in `postLock.activePostLock`.
	 * Core's editor would release that lock on `beforeunload`, which also fires when the person
	 * then cancels leaving the page, so the email editor releases it itself on `pagehide`.
	 *
	 * @since 3.2.0
	 *
	 * @param \WP_Post $post The email post.
	 * @return array{postLock: array<string, mixed>, postLockUtils: array<string, string>, initialActivePostLock: string}
	 */
	public function lock_post( \WP_Post $post ): array {
		if ( ! function_exists( 'wp_check_post_lock' ) ) {
			// @phpstan-ignore-next-line -- PHPStan tried to check if the file exists.
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		$active_post_lock = '';
		$user_id          = wp_check_post_lock( $post->ID );
		if ( ! $user_id ) {
			$lock             = wp_set_post_lock( $post->ID );
			$active_post_lock = $lock ? implode( ':', $lock ) : '';
			$post_lock        = array( 'isLocked' => false );
		} else {
			$post_lock = $this->get_locked_post_lock( $post, $user_id );
		}

		return array(
			'postLock'              => $post_lock,
			'postLockUtils'         => array(
				'nonce'       => wp_create_nonce( 'lock-post_' . $post->ID ),
				'unlockNonce' => wp_create_nonce( 'update-post_' . $post->ID ),
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			),
			'initialActivePostLock' => $active_post_lock,
		);
	}

	/**
	 * Returns the `postLock` setting for an email another user has open, as wp-admin/edit-form-blocks.php builds it.
	 *
	 * @param \WP_Post $post    The email post.
	 * @param int      $user_id The ID of the user who holds the lock.
	 * @return array<string, mixed>
	 */
	private function get_locked_post_lock( \WP_Post $post, int $user_id ): array {
		/** This filter is documented in wp-admin/includes/post.php */
		if ( ! apply_filters( 'show_post_locked_dialog', true, $post, $user_id ) ) {
			return array(
				'isLocked' => false,
				'user'     => null,
			);
		}

		$user    = get_userdata( $user_id );
		$details = array(
			'name' => $user instanceof \WP_User ? $user->display_name : __( 'Someone', 'woocommerce' ),
		);
		if ( get_option( 'show_avatars' ) ) {
			$details['avatar'] = (string) get_avatar_url( $user_id, array( 'size' => 128 ) );
		}

		return array(
			'isLocked' => true,
			'user'     => $details,
		);
	}
}
