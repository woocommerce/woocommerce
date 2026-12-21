<?php
/**
 * Product review reply ability.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductReviewAbilityTrait;
use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Replies to an approved product review as the current user. Unlike wp-admin's "Approve and reply", a held review is refused, so approving stays a separate step.
 */
class ProductReviewReply extends ActionableAbility {

	use DomainAbilityHelpers;
	use ProductReviewAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-review-reply';

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.4.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Reply to product review', 'woocommerce' ),
			'description'         => __( 'Publish a reply to an approved product review, as the current user and under their display name. Approve a held review with woocommerce/product-review-update first. Check the review\'s store_reply_count first, so the store does not answer it twice. A reply can be held or trashed with woocommerce/product-review-update. Replies to replies are not supported.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::get_reply_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_reply_to_review' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Check reply access: the REST API's create and edit checks, and the admin reply's edit_post check on the product.
	 *
	 * @since 11.4.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_reply_to_review( $input = array() ): bool {
		$review_id = self::get_id_from_input( $input );

		if ( $review_id <= 0 || ! self::check_review_permission( 'create', 0 ) || ! self::check_review_permission( 'edit', $review_id ) ) {
			return false;
		}

		$review = self::get_review( $review_id );

		return null === $review || current_user_can( 'edit_post', (int) $review->comment_post_ID );
	}

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'product_review';
	}

	/**
	 * Load the approved review and start the reply to it.
	 *
	 * @param array $input Ability input.
	 * @return \WP_Comment|\WP_Error
	 */
	protected function load( array $input ) {
		$review = self::get_review_from_input( $input );
		if ( is_wp_error( $review ) ) {
			return $review;
		}

		if ( 'approved' !== self::get_review_status( $review ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_not_approved',
				__( 'Only approved reviews can get a reply. Approve the review with the woocommerce/product-review-update ability first.', 'woocommerce' ),
				array( 'status' => 409 )
			);
		}

		// Start from the defaults of WP_Comment, so no value of the review reaches the reply.
		$reply = new \WP_Comment( $review );
		foreach ( get_class_vars( \WP_Comment::class ) as $field => $default ) {
			$reply->$field = $default;
		}
		$reply->comment_ID      = '0';
		$reply->comment_post_ID = $review->comment_post_ID;
		$reply->comment_parent  = $review->comment_ID;
		return $reply;
	}

	/**
	 * Set the reply text and its author in memory.
	 *
	 * @param \WP_Comment $subject New reply.
	 * @param array       $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$content = trim( wp_kses_post( $input['content'] ) );
		if ( '' === $content ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_reply_empty',
				__( 'The reply has no text left after removing unsafe HTML.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$user                          = wp_get_current_user();
		$subject->comment_content      = $content;
		$subject->comment_author       = $user->display_name;
		$subject->comment_author_email = $user->user_email;
		$subject->comment_author_url   = $user->user_url;
		$subject->user_id              = (string) $user->ID;
		return null;
	}

	/**
	 * Add the reply with every column that the call set on it, Core's and those a field's `stage_callback` set, then give the
	 * object its stored values, so the after-save callbacks get the reply ID. A column still at its `WP_Comment` default, such
	 * as the empty date, is left for wp_new_comment() to fill.
	 *
	 * @param \WP_Comment $subject New reply.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$columns = array_diff_key( array_diff_assoc( get_object_vars( $subject ), get_class_vars( \WP_Comment::class ) ), array_flip( array( 'comment_ID', 'comment_approved' ) ) );
		$keep_id = static function ( $id ) use ( $subject ): void {
			if ( empty( $subject->comment_ID ) ) {
				$subject->comment_ID = (string) $id;
			}
		};
		add_action( 'wp_insert_comment', $keep_id, PHP_INT_MIN );
		try {
			$reply_id = wp_new_comment(
				wp_slash(
					array_merge(
						array(
							'comment_post_ID'      => (int) $subject->comment_post_ID,
							'comment_parent'       => (int) $subject->comment_parent,
							'comment_type'         => 'comment',
							'comment_content'      => $subject->comment_content,
							'comment_author'       => $subject->comment_author,
							'comment_author_email' => $subject->comment_author_email,
							'comment_author_url'   => $subject->comment_author_url,
							'user_id'              => (int) $subject->user_id,
						),
						$columns
					)
				),
				true
			);
		} finally {
			remove_action( 'wp_insert_comment', $keep_id, PHP_INT_MIN );
		}

		if ( is_wp_error( $reply_id ) || ! $reply_id ) {
			$data = is_wp_error( $reply_id ) ? $reply_id->get_error_data() : null;

			return new \WP_Error(
				'woocommerce_ability_product_review_reply_failed',
				// WordPress escapes these messages for HTML; the agent reads plain text.
				is_wp_error( $reply_id ) ? html_entity_decode( $reply_id->get_error_message(), ENT_QUOTES, 'UTF-8' ) : __( 'Failed to add the reply.', 'woocommerce' ),
				array( 'status' => is_int( $data ) ? $data : 500 )
			);
		}

		$subject->comment_ID = (string) $reply_id;
		$stored              = get_comment( (int) $reply_id );
		if ( ! $stored instanceof \WP_Comment ) {
			if ( DatabaseTransaction::is_enabled() ) {
				return new \WP_Error(
					'woocommerce_ability_product_review_reply_failed',
					__( 'The reply could not be read back after it was added, so it was not saved.', 'woocommerce' ),
					array( 'status' => 500 )
				);
			}
			return new \WP_Error(
				'woocommerce_ability_product_review_reply_failed',
				/* translators: %d: comment ID. */
				sprintf( __( 'Reply %d was added, but it could not be read back.', 'woocommerce' ), (int) $reply_id ),
				array(
					'status' => 500,
					'saved'  => true,
					'id'     => (int) $reply_id,
				)
			);
		}

		$review_id = (int) $subject->comment_parent;
		foreach ( get_object_vars( $stored ) as $field => $value ) {
			$subject->$field = $value;
		}

		// wp_new_comment() turns the reply into a top-level comment when the review left approved or held meanwhile.
		if ( (int) $subject->comment_parent !== $review_id ) {
			// A transaction undoes the comment with the error; on a site or table without one, the delete does.
			if ( ! wp_delete_comment( (int) $reply_id, true ) && ! DatabaseTransaction::is_enabled() ) {
				return new \WP_Error(
					'woocommerce_ability_product_review_reply_failed',
					/* translators: %d: comment ID. */
					sprintf( __( 'The review was moderated while the reply was being added, and the reply was saved as a separate comment %d that could not be removed.', 'woocommerce' ), (int) $reply_id ),
					array(
						'status' => 500,
						'saved'  => true,
						'id'     => (int) $reply_id,
					)
				);
			}
			return new \WP_Error(
				'woocommerce_ability_product_review_not_approved',
				__( 'The review was moderated while the reply was being added, so no reply was published.', 'woocommerce' ),
				array( 'status' => 409 )
			);
		}

		return null;
	}

	/**
	 * Return the saved reply.
	 *
	 * @param \WP_Comment $subject Saved reply.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$stored = self::get_stored_comment( $subject );
		return is_wp_error( $stored ) ? $stored : self::format_reply( $stored );
	}

	/**
	 * Get the input schema.
	 *
	 * @return array
	 */
	private static function build_input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'      => array(
					'type'        => 'integer',
					'description' => __( 'ID of the review to reply to, from the woocommerce/product-reviews-query ability.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'content' => array(
					'type'        => 'string',
					'description' => __( 'Reply text, shown publicly under the review. Plain text or safe HTML; Markdown is not rendered.', 'woocommerce' ),
					'minLength'   => 1,
					'pattern'     => '\S',
				),
			),
			'required'             => array( 'id', 'content' ),
			'additionalProperties' => false,
		);
	}
}
