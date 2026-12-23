<?php
/**
 * Product review update ability.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ProductReviewAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Moderates a product review or a direct reply to one. Asking for the status it already has changes nothing.
 */
class ProductReviewUpdate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ProductReviewAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/product-review-update';

	/**
	 * Status the review had when it was loaded.
	 *
	 * @var string
	 */
	private string $previous_status = '';

	/**
	 * Status that the call asks for.
	 *
	 * @var string
	 */
	private string $new_status = '';

	/**
	 * Whether the subject is a reply to a review.
	 *
	 * @var bool
	 */
	private bool $is_reply = false;

	/**
	 * Whether the call sends extension fields.
	 *
	 * @var bool
	 */
	private bool $wrote_fields = false;

	/**
	 * The review when the call moves it to the trash, for the validators.
	 *
	 * @var \WP_Comment[]
	 */
	private array $trashing = array();

	/**
	 * The review when the call moved it to the trash, for the after-save callbacks.
	 *
	 * @var \WP_Comment[]
	 */
	private array $trashed = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @since 11.4.0
	 * @return array
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update product review', 'woocommerce' ),
			'description'         => __( 'Moderate a product review, or a reply to one: approve it, hold it for moderation (shown as Pending in wp-admin), mark it as spam or move it to the trash. Moderate for spam, abuse or off-topic content, never to hide negative reviews. Without a status, the call writes only the extension fields and keeps the status. Requesting the status a review already has changes nothing and returns changed false. Reviewer identity is withheld.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => self::build_input_schema(),
			'output_schema'       => self::build_output_schema(),
			'permission_callback' => array( __CLASS__, 'can_edit_review' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				// Not idempotent: the Abilities API run endpoint demands DELETE for destructive idempotent abilities.
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Check review edit access. A reply needs edit access to its review and the right to edit the reply itself.
	 * An ID that is neither passes for users who could edit any review, so they get the not-found error.
	 *
	 * @since 11.4.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_edit_review( $input = array() ): bool {
		$id = self::get_id_from_input( $input );
		if ( $id <= 0 ) {
			return false;
		}

		$reply = self::get_review_reply( $id );
		if ( null === $reply ) {
			return self::check_review_permission( 'edit', $id );
		}

		return self::check_review_permission( 'edit', (int) $reply->comment_parent ) && current_user_can( 'edit_comment', $id );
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
	 * Load the review, or the reply to a review, that the input names.
	 *
	 * @param array $input Ability input.
	 * @return \WP_Comment|\WP_Error
	 */
	protected function load( array $input ) {
		$reply          = self::get_review_reply( $input['id'] );
		$review         = $reply ?? self::get_review_from_input( $input );
		$this->is_reply = null !== $reply;
		$this->trashing = array();
		$this->trashed  = array();
		if ( is_wp_error( $review ) ) {
			return $review;
		}

		$this->wrote_fields = ! empty( array_filter( (array) ( $input['extensions'] ?? array() ) ) );
		if ( ! isset( $input['status'] ) && ! $this->wrote_fields ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_no_fields',
				__( 'No change was sent. Send a status or extension fields, in addition to the id.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$this->previous_status = self::get_review_status( $review );
		$this->new_status      = $input['status'] ?? $this->previous_status;
		return $review;
	}

	/**
	 * Check that the status can change, and set it on the review in memory, so validators see it.
	 *
	 * @param \WP_Comment $subject Review.
	 * @param array       $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$previous = $this->previous_status;
		if ( ! array_key_exists( $previous, self::get_review_statuses() ) ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_status_locked',
				'post-trashed' === $previous
					? __( 'The product of this review is in the trash. Restore the product to moderate its reviews.', 'woocommerce' )
					/* translators: %s: stored comment status. */
					: sprintf( __( 'The review has the status "%s", which this ability cannot change.', 'woocommerce' ), $previous ),
				array( 'status' => 409 )
			);
		}

		if ( $previous === $this->new_status ) {
			return null;
		}

		if ( 'trash' === $this->new_status ) {
			/**
			 * Filters whether a review can go to the trash. When it cannot, the REST API deletes it permanently instead, which this ability never does.
			 *
			 * @since 3.5.0
			 *
			 * @param bool        $supports_trash Whether reviews can be trashed.
			 * @param \WP_Comment $review         Review, or reply to a review, to trash.
			 */
			$trashable = (bool) apply_filters( 'woocommerce_rest_product_review_trashable', ( EMPTY_TRASH_DAYS > 0 ), $subject );

			// wp_trash_comment() deletes permanently when trash is off, whatever the filter says.
			if ( ! $trashable || EMPTY_TRASH_DAYS <= 0 ) {
				return new \WP_Error(
					'woocommerce_ability_product_review_trash_not_supported',
					__( 'This site deletes trashed comments immediately, so the review cannot be moved to the trash.', 'woocommerce' ),
					array( 'status' => 501 )
				);
			}

			if ( $this->wrote_fields ) {
				return new \WP_Error(
					'woocommerce_ability_product_review_trash_with_extensions',
					__( 'A review cannot get extension fields in the call that moves it to the trash. First call this ability with the extension fields and no status, then call it again with status "trash" and no extensions.', 'woocommerce' ),
					array( 'status' => 400 )
				);
			}
			$this->trashing = array( $subject );
		}

		$subject->comment_approved = self::get_review_statuses()[ $this->new_status ];
		return null;
	}

	/**
	 * Write the whole review when a field's `stage_callback` ran on it, then move the review to its new status, and give the
	 * object its stored values, so the after-save callbacks get the stored state. Columns come first, as in the REST API.
	 * A review leaves the trash or spam through WordPress's untrash and unspam first, so the trash metadata is
	 * cleared and spam filters such as Akismet learn from the correction.
	 *
	 * @param \WP_Comment $subject Review.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$review_id = (int) $subject->comment_ID;
		$staged    = $this->has_staged_fields( $subject );
		if ( ! $staged && $this->previous_status === $this->new_status ) {
			return null;
		}

		if ( $staged ) {
			$columns = array_diff_key( get_object_vars( $subject ), array( 'comment_approved' => true ) );
			$updated = wp_update_comment( wp_slash( $columns ), true );
			if ( is_wp_error( $updated ) ) {
				return new \WP_Error( 'woocommerce_ability_product_review_update_failed', $updated->get_error_message(), array( 'status' => 500 ) );
			}
		}

		$status  = $this->new_status;
		$ok      = true;
		$current = $this->previous_status;
		if ( $current !== $status && 'trash' === $current ) {
			$ok      = wp_untrash_comment( $review_id );
			$current = self::get_stored_status( $review_id, $current );
		}
		// Trashing a spam review keeps it spam on untrash; only a move to another status unspams it.
		if ( $ok && 'spam' === $current && ! in_array( $status, array( 'spam', 'trash' ), true ) ) {
			$ok      = wp_unspam_comment( $review_id );
			$current = self::get_stored_status( $review_id, $current );
		}

		if ( $ok && $current !== $status ) {
			switch ( $status ) {
				case 'spam':
					$ok = wp_spam_comment( $review_id );
					break;
				case 'trash':
					$ok = wp_trash_comment( $review_id );
					if ( true === $ok ) {
						$this->trashed = array( $subject );
					}
					break;
				default:
					$ok = wp_set_comment_status( $review_id, 'approved' === $status ? 'approve' : 'hold', true );
			}
		}

		if ( true !== $ok ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_status_failed',
				is_wp_error( $ok ) ? $ok->get_error_message() : __( 'Failed to update the review status.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}

		$stored = get_comment( $review_id );
		if ( ! $stored instanceof \WP_Comment ) {
			return new \WP_Error(
				'woocommerce_ability_product_review_status_failed',
				__( 'The review could not be read back.', 'woocommerce' ),
				array( 'status' => 500 )
			);
		}
		foreach ( get_object_vars( $stored ) as $field => $value ) {
			$subject->$field = $value;
		}
		return null;
	}

	/**
	 * The review that the call moves to the trash.
	 *
	 * @return \WP_Comment[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->trashing;
	}

	/**
	 * The review that the call moved to the trash.
	 *
	 * @return \WP_Comment[]
	 */
	protected function get_trashed_objects(): array {
		return $this->trashed;
	}

	/**
	 * Return the saved review or reply.
	 *
	 * @param \WP_Comment $subject Saved review.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$output = array(
			'changed'         => $this->previous_status !== $this->new_status || $this->wrote_fields,
			'previous_status' => $this->previous_status,
		);
		$stored = self::get_stored_comment( $subject );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$review = $this->is_reply ? self::format_reply( $stored ) : self::format_review( $stored, true, true );
		if ( is_wp_error( $review ) ) {
			return $review;
		}
		$output[ $this->is_reply ? 'reply' : 'review' ] = $review;
		return $output;
	}

	/**
	 * Re-read the stored status after WordPress changed it.
	 *
	 * @param int    $review_id Review ID.
	 * @param string $fallback  Status to report when the review cannot be read.
	 * @return string
	 */
	private static function get_stored_status( int $review_id, string $fallback ): string {
		$review = get_comment( $review_id );

		return $review instanceof \WP_Comment ? self::get_review_status( $review ) : $fallback;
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
				'id'     => array(
					'type'        => 'integer',
					'description' => __( 'Review ID from the woocommerce/product-reviews-query ability, or the ID of a reply to a review.', 'woocommerce' ),
					'minimum'     => 1,
				),
				'status' => array(
					'type'        => 'string',
					'description' => __( 'New moderation status. "hold" puts the review back in the moderation queue. Leave it out to write only extension fields.', 'woocommerce' ),
					'enum'        => array_keys( self::get_review_statuses() ),
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the output schema.
	 *
	 * @return array
	 */
	private static function build_output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'changed'         => array( 'type' => 'boolean' ),
				'previous_status' => array( 'type' => 'string' ),
				'review'          => ExtensibleAbilitiesRuntime::add_fields_schema( self::get_review_output_schema(), 'product_review' ),
				'reply'           => self::get_reply_output_schema(),
			),
		);
	}
}
