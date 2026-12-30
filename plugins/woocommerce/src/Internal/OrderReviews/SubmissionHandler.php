<?php
/**
 * SubmissionHandler class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\OrderReviews;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use WC_Comments;
use WC_Order;

/**
 * Handles the AJAX submission of the Review Order form.
 *
 * One comment per rated row, with per-row outcome reported back so a single
 * row's failure cannot block the rest. A guest order is submitted with the
 * order key; an order that belongs to a registered customer needs that
 * customer's session.
 *
 * @internal Just for internal use.
 *
 * @since 10.8.0
 */
class SubmissionHandler {

	/**
	 * Action name registered with `wc-ajax`.
	 */
	public const ACTION = 'woocommerce_submit_order_reviews';

	/**
	 * Order meta stamped with the time the Review Order page first had no
	 * actionable rows left.
	 *
	 * Set by the submission handler once every eligible item has a review by
	 * this customer (approved or pending moderation), and also by the Endpoint
	 * when the page is loaded with no actionable rows (e.g. all items are
	 * already-reviewed or skipped because reviews are disabled on the products).
	 */
	public const COMPLETED_META_KEY = '_wc_review_request_completed_at';

	/**
	 * Comment meta flag set on reviews the comment pipeline auto-rejected (spam or
	 * trash, e.g. a disallowed-keys hit), so a quick retry counts as a flood.
	 */
	private const AUTO_REJECTED_META_KEY = '_wc_auto_rejected';

	/**
	 * Wire the AJAX endpoints.
	 *
	 * Auto-called by the WC dependency container after instantiation.
	 *
	 * @internal
	 */
	final public function init(): void {
		// Not admin-ajax: WooCommerce's product review hooks skip requests where is_admin() is true.
		add_action( 'wc_ajax_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'transition_comment_status', array( $this, 'clear_auto_rejected_flag' ), 10, 3 );
	}

	/**
	 * Drop the automatic-rejection tag when a tagged review's status later changes.
	 *
	 * A review a moderator acted on does not count as the customer's last attempt. Our own
	 * auto-rejection sets the tag after the status transition, so it is not affected.
	 *
	 * @param int|string  $new_status New comment status.
	 * @param int|string  $old_status Old comment status.
	 * @param \WP_Comment $comment    The comment whose status changed.
	 */
	public function clear_auto_rejected_flag( $new_status, $old_status, $comment ): void {
		unset( $new_status, $old_status );
		if ( ! $comment instanceof \WP_Comment || 'review' !== $comment->comment_type ) {
			return;
		}
		if ( get_comment_meta( (int) $comment->comment_ID, self::AUTO_REJECTED_META_KEY, true ) ) {
			delete_comment_meta( (int) $comment->comment_ID, self::AUTO_REJECTED_META_KEY );
		}
	}

	/**
	 * Does nothing. It recorded a moderator's hold, so that editing a review could not undo it.
	 *
	 * @since 11.4.0
	 * @deprecated 11.6.0 A submitted review can no longer be edited.
	 *
	 * @param int|string  $new_status New comment status.
	 * @param int|string  $old_status Old comment status.
	 * @param \WP_Comment $comment    The comment whose status changed.
	 */
	public function record_moderator_hold( $new_status, $old_status, $comment ): void {
		unset( $new_status, $old_status, $comment );
		wc_deprecated_function( __METHOD__, '11.6.0' );
	}

	/**
	 * Entry point fired by `wc-ajax`.
	 *
	 * Sends a JSON response and exits.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce is checked below.
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$key      = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
		$nonce    = isset( $_POST['_wcnonce'] ) && is_string( $_POST['_wcnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wcnonce'] ) ) : '';
		// Row-level fields are sanitized inside process_rows(); the array as a whole only needs unslashing.
		$rows_in = isset( $_POST['reviews'] ) && is_array( $_POST['reviews'] ) ? wp_unslash( $_POST['reviews'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'This page has expired. Copy any text you want to keep, then reload the page and try again.', 'woocommerce' ) ), 403 );
		}

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woocommerce' ) ), 404 );
		}

		if ( '' === $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woocommerce' ) ), 404 );
		}

		// Signed in as somebody else: say so, the way the page does.
		if ( $order->get_customer_id() && is_user_logged_in() && get_current_user_id() !== $order->get_customer_id() ) {
			wp_send_json_error( array( 'message' => __( 'This order belongs to a different account, so you cannot review it.', 'woocommerce' ) ), 403 );
		}

		// Reuse the same eligibility filter the page-load endpoint uses so the
		// submit path can never run on an order whose status no longer permits it.
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- documented on Endpoint::is_authorised().
		$eligible_statuses = (array) apply_filters(
			'woocommerce_review_order_eligible_statuses',
			array( OrderStatus::COMPLETED ),
			$order
		);

		if ( ! in_array( $order->get_status(), $eligible_statuses, true ) || ! is_email( $order->get_billing_email() ) ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woocommerce' ) ), 404 );
		}

		// Below the status check, matching `Endpoint::is_authorised()`: an order
		// the page would 404 has to answer the same way here rather than reply
		// that a sign-in would help.
		if ( Endpoint::requires_owner_login( $order ) ) {
			wp_send_json_error( array( 'message' => __( 'Please log in to your account to review this order.', 'woocommerce' ) ), 403 );
		}

		if ( Endpoint::requires_registered_account() ) {
			wp_send_json_error( array( 'message' => __( 'You must be logged in to post a review.', 'woocommerce' ) ), 403 );
		}

		$author_name = self::author_name( $order );
		if ( is_wp_error( $author_name ) ) {
			wp_send_json_error(
				array(
					'error'   => 'invalid_name',
					'message' => $author_name->get_error_message(),
				),
				400
			);
		}

		// Submissions for the same order take turns, so each one sees the reviews saved before it.
		if ( ! OrderController::lock_order( $order->get_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Your reviews are still being saved. Please try again in a moment.', 'woocommerce' ) ), 409 );
		}
		// The submission before this one may have recorded that every product is reviewed.
		$order->read_meta_data( true );

		$results = $this->process_rows( $order, $rows_in, (string) $author_name );

		// The reviews are stored, so a plugin failing from here on must not make them look unsaved.
		self::contain_failure(
			function () use ( $order ) {
				$this->maybe_mark_order_complete( $order );
			},
			$order,
			0
		);
		self::contain_failure(
			function () use ( $order, $results ) {
				/**
				 * Fires after the Review Order form has been processed.
				 *
				 * @since 10.8.0
				 *
				 * @param WC_Order $order   The order.
				 * @param array    $results Per-row outcomes — see `SubmissionHandler::process_rows()`.
				 */
				do_action( 'woocommerce_review_order_submitted', $order, $results );
			},
			$order,
			0
		);

		// Set the status, because a plugin stopped above may have set its own.
		wp_send_json_success( array( 'results' => $results ), 200 );
	}

	/**
	 * The name a guest typed in the form. Empty for the order's own customer, whose account name is used.
	 *
	 * @param WC_Order $order Order being reviewed.
	 * @return string|\WP_Error
	 */
	private static function author_name( WC_Order $order ) {
		if ( ! Endpoint::reviews_as_guest( $order ) ) {
			return '';
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce is checked in handle().
		if ( ! isset( $_POST['reviewer_name'] ) || ! is_string( $_POST['reviewer_name'] ) ) {
			// Theme templates copied before 11.6.0 have no name field.
			return trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		$name = sanitize_text_field( wp_unslash( $_POST['reviewer_name'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === $name && get_option( 'require_name_email', 1 ) ) {
			return new \WP_Error( 'name_required', __( 'Please enter your name.', 'woocommerce' ) );
		}

		$max_lengths = wp_get_comment_fields_max_lengths();
		if ( strlen( $name ) > $max_lengths['comment_author'] ) {
			return new \WP_Error( 'name_too_long', __( 'Your name is too long.', 'woocommerce' ) );
		}

		return $name;
	}

	/**
	 * Process the submitted row payload and return per-row outcomes.
	 *
	 * @param WC_Order $order       Order being reviewed.
	 * @param array    $rows_in     Raw `$_POST['reviews']` value.
	 * @param string   $author_name Name to show on a guest's reviews.
	 * @return array<int, array{product_id:int, status:string, comment_id?:int, error?:string, message?:string}>
	 */
	private function process_rows( WC_Order $order, array $rows_in, string $author_name ): array {
		$results      = array();
		$item_index   = $this->index_eligible_order_items( $order );
		$author_email = sanitize_email( $order->get_billing_email() );
		$as_guest     = Endpoint::reviews_as_guest( $order );

		// Drop any per-request memoisation a prior caller may have populated,
		// then preload the eligibility cache so the per-row decide() calls
		// below don't issue one already-reviewed query each. Reset matters
		// inside the suite (multiple submissions in one PHP process) and is
		// a no-op in production (each request runs in a fresh process).
		ItemEligibility::reset_cache();
		ItemEligibility::preload_for_items( $item_index, $order );

		// Comment id created in THIS request, keyed by product|variation
		// slot. The eligibility cache only reflects pre-request state, so this lets
		// the loop reject later rows for a slot already handled in the same request.
		$request_slot_comments = array();

		$ratings_enabled = wc_review_ratings_enabled();
		$rating_required = $ratings_enabled && wc_review_ratings_required();

		$was_deferring = wp_defer_comment_counting();

		foreach ( $rows_in as $row_index => $row ) {
			$row_index = (int) $row_index;
			$row       = is_array( $row ) ? $row : array();

			// $rows_in was already unslashed in handle(); avoid double-unslashing.
			$raw_text = isset( $row['text'] ) && is_string( $row['text'] ) ? trim( $row['text'] ) : '';
			$rating   = isset( $row['rating'] ) ? (int) $row['rating'] : 0;
			if ( 0 === $rating && '' === $raw_text ) {
				// The customer chose to skip this row; allowed.
				continue;
			}
			$rating = $ratings_enabled ? $rating : 0;

			$product_id    = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			$order_item_id = isset( $row['order_item_id'] ) ? absint( $row['order_item_id'] ) : 0;
			$text          = trim( wp_kses( $raw_text, 'pre_comment_content' ) );

			// Per-row result always carries `product_id` (parent product, where
			// the review lives) and `variation_id` (0 for simple products) so
			// callers don't have to know whether the client posted the parent
			// or the variation id as `product_id`. Both are echoed back as
			// soon as we resolve the line item; for early validation failures
			// they reflect the raw submitted product id with `variation_id: 0`.
			$result = array(
				'product_id'   => $product_id,
				'variation_id' => 0,
				'status'       => 'error',
			);

			if ( $rating < 0 || $rating > 5 ) {
				$result['error']       = 'invalid_rating';
				$results[ $row_index ] = $result;
				continue;
			}

			// invalid_row also covers fully-refunded line items: index_eligible_order_items()
			// runs them through woocommerce_review_order_eligible_items, which strips them.
			if ( ! $product_id || ! $order_item_id || ! isset( $item_index[ $order_item_id ] ) ) {
				$result['error']       = 'invalid_row';
				$result['message']     = self::not_reviewable_message();
				$results[ $row_index ] = $result;
				continue;
			}

			$item = $item_index[ $order_item_id ];

			// Variable products: the row template posts the variation id,
			// while $item->get_product_id() returns the parent. Accept either.
			$line_product_id   = (int) $item->get_product_id();
			$line_variation_id = (int) $item->get_variation_id();
			if ( $product_id !== $line_product_id && $product_id !== $line_variation_id ) {
				$result['error']       = 'product_mismatch';
				$results[ $row_index ] = $result;
				continue;
			}

			// Canonicalise the result fields now that we've resolved the line
			// item: parent product id + the line's variation id (0 for simple).
			$result['product_id']   = $line_product_id;
			$result['variation_id'] = $line_variation_id;

			// Reviews always attach to the parent product so they show on the
			// product page regardless of which variation was bought.
			$review_post_id = $line_product_id;

			// Reviews are stored and resolved per product/variation slot. If this
			// slot was already handled in this request (the stock page collapses to
			// one row per slot, but a theme override or a tampered POST can send
			// several), reuse that outcome instead of storing a second review, so
			// extra rows can't stack duplicates yet still report success.
			$slot_key = $line_product_id . '|' . $line_variation_id;
			if ( isset( $request_slot_comments[ $slot_key ] ) ) {
				$results[ $row_index ] = $request_slot_comments[ $slot_key ];
				continue;
			}

			// Reject submissions for products whose review form was never
			// rendered (comments disabled on the product).
			$decision = self::contain_failure(
				function () use ( $item, $order ) {
					return ItemEligibility::decide( $item, $order );
				},
				$order,
				$line_product_id
			);
			if ( is_wp_error( $decision ) ) {
				$result['error']       = 'insert_failed';
				$results[ $row_index ] = $result;
				continue;
			}
			if ( ItemEligibility::STATUS_SKIP === $decision['status'] ) {
				$result['error']       = 'reviews_not_open';
				$result['message']     = self::not_reviewable_message();
				$results[ $row_index ] = $result;
				continue;
			}

			// A submitted review is final, as on the product review form, so a merchant's
			// reply cannot end up under text it was not written for.
			if ( $decision['comment'] instanceof \WP_Comment ) {
				$results[ $row_index ] = array_merge( $result, self::result_for_existing_review( $decision['comment'], $text, $rating ) );
				continue;
			}

			if ( '' === $text ) {
				$result['error']       = 'text_required';
				$result['message']     = __( 'Please write a review for this product.', 'woocommerce' );
				$results[ $row_index ] = $result;
				continue;
			}

			// The script checks this too, but the setting can change while the page is open.
			if ( 0 === $rating && $rating_required ) {
				$result['error']       = 'rating_required';
				$result['message']     = __( 'Please rate this product before submitting your review.', 'woocommerce' );
				$results[ $row_index ] = $result;
				continue;
			}

			$order_meta = array(
				'verified'                          => 1,
				ItemEligibility::ORDER_META_KEY     => (int) $order->get_id(),
				ItemEligibility::VARIATION_META_KEY => $line_variation_id,
			);
			if ( $rating > 0 ) {
				$order_meta['rating'] = $rating;
			}

			$variation_summary = self::contain_failure(
				function () use ( $item ) {
					return ItemEligibility::format_variation_summary( $item );
				},
				$order,
				$line_product_id
			);
			if ( is_string( $variation_summary ) && '' !== $variation_summary ) {
				$order_meta[ ItemEligibility::VARIATION_SUMMARY_META_KEY ] = $variation_summary;
			}

			$submission = array(
				'comment_post_ID' => $review_post_id,
				'comment_parent'  => 0,
				'comment'         => $text,
				'rating'          => $rating > 0 ? $rating : '',
			);
			if ( $as_guest ) {
				// Core strips markup from the name; fall back when nothing would be left.
				$submission['author'] = '' !== sanitize_text_field( $author_name ) ? $author_name : __( 'Anonymous', 'woocommerce' );
				$submission['email']  = $author_email;
			}

			// Lets a plugin fail after the review and its meta are stored without making it look unsaved.
			$stored_id   = 0;
			$note_stored = function ( $id, $comment ) use ( &$stored_id, $order, $review_post_id ) {
				if ( 0 === $stored_id && (int) $comment->comment_post_ID === $review_post_id && (int) get_comment_meta( (int) $id, ItemEligibility::ORDER_META_KEY, true ) === $order->get_id() ) {
					$stored_id = (int) $id;
				}
			};
			add_action( 'wp_insert_comment', $note_stored, PHP_INT_MIN, 2 );
			$saved = self::contain_failure(
				function () use ( $submission, $order_meta, $as_guest, $order, $line_product_id, $line_variation_id ) {
					return self::insert_review( $submission, $order_meta, $as_guest, self::find_auto_rejected_review( $order, $line_product_id, $line_variation_id ) );
				},
				$order,
				$line_product_id
			);
			remove_action( 'wp_insert_comment', $note_stored, PHP_INT_MIN );

			// A plugin may also delete the review it refuses.
			$saved_id = $saved instanceof \WP_Comment ? (int) $saved->comment_ID : 0;
			if ( ! $saved_id && $stored_id && get_comment( $stored_id ) instanceof \WP_Comment ) {
				$saved_id = $stored_id;
			}
			if ( ! $saved_id ) {
				$result['error'] = 'insert_failed';
				$message         = is_wp_error( $saved ) ? self::plain_text( $saved->get_error_message() ) : '';
				if ( '' !== $message ) {
					$result['message'] = $message;
				}
				$results[ $row_index ] = $result;
				continue;
			}

			$comment_status = wp_get_comment_status( $saved_id );
			self::contain_failure(
				function () use ( $line_product_id, $saved_id, $comment_status ) {
					self::finish_saved_review( $line_product_id, $saved_id, (string) $comment_status );
				},
				$order,
				$line_product_id
			);

			$result['comment_id'] = $saved_id;
			$result['status']     = 'approved' === $comment_status ? 'ok' : 'pending_moderation';

			$request_slot_comments[ $slot_key ] = $result;
			$results[ $row_index ]              = $result;
		}//end foreach

		// Counts the products' comments, which insert_review() put off.
		$counted = self::contain_failure(
			function () use ( $was_deferring ) {
				wp_defer_comment_counting( $was_deferring );
			},
			$order,
			0
		);
		if ( is_wp_error( $counted ) ) {
			// Core stops at the first product a plugin fails on, so count each one separately.
			$product_ids = array_unique( array_column( $request_slot_comments, 'product_id' ) );
			foreach ( $product_ids as $product_id ) {
				self::contain_failure(
					function () use ( $product_id ) {
						wp_update_comment_count_now( $product_id );
					},
					$order,
					$product_id
				);
			}
		}

		return $results;
	}

	/**
	 * Finish a stored review: the automatic rejection tag and the product rating.
	 *
	 * @param int    $product_id Parent product id.
	 * @param int    $comment_id The stored review.
	 * @param string $status     Its comment status.
	 */
	private static function finish_saved_review( int $product_id, int $comment_id, string $status ): void {
		// Tag a row the checks rejected (spam/trash), so a quick retry counts as a flood.
		if ( in_array( $status, array( 'spam', 'trash' ), true ) ) {
			update_comment_meta( $comment_id, self::AUTO_REJECTED_META_KEY, 1 );
		}

		// Updated here too, in case a plugin fails when the comments are counted.
		if ( 'approved' === $status ) {
			WC_Comments::maybe_update_product_average_rating( $product_id );
		}
	}

	/**
	 * Run a step of saving one review, so a plugin that throws or calls `wp_die()` cannot end the whole request.
	 *
	 * @param callable $step       The step to run.
	 * @param WC_Order $order      Order being reviewed, for the log.
	 * @param int      $product_id Product being reviewed, for the log, or 0 for a step that covers the whole order.
	 * @return mixed What the step returned, or a `WP_Error` with the text given to `wp_die()`, if any.
	 */
	private static function contain_failure( callable $step, WC_Order $order, int $product_id ) {
		$die_message = null;
		$die_handler = function () use ( &$die_message ) {
			return function ( $message ) use ( &$die_message ) {
				$die_message = is_wp_error( $message ) ? $message->get_error_message() : $message;
				throw new \RuntimeException( 'wp_die() was called while a review was being saved.' );
			};
		};

		add_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
		// A plugin may print its own response before it stops, which would break ours.
		$buffer_level = ob_get_level();
		ob_start();
		try {
			return $step();
		} catch ( \Throwable $e ) {
			// Without a product there is no row to show the text given to `wp_die()`.
			if ( null === $die_message || ! $product_id ) {
				$step_name = $product_id ? "saving a review of product $product_id" : 'finishing the reviews';
				$reason    = is_string( $die_message ) && '' !== $die_message ? $die_message : $e->getMessage();
				wc_get_logger()->error(
					sprintf( 'Error while %1$s from order %2$d: %3$s in %4$s:%5$d', $step_name, $order->get_id(), $reason, $e->getFile(), $e->getLine() ),
					array( 'source' => 'order-reviews' )
				);
			}
			return new \WP_Error( 'review_blocked', is_string( $die_message ) ? $die_message : '' );
		} finally {
			$opened_buffers = ob_get_level() - $buffer_level;
			for ( $i = 0; $i < $opened_buffers; $i++ ) {
				ob_end_clean();
			}
			remove_filter( 'wp_die_ajax_handler', $die_handler, PHP_INT_MAX );
		}
	}

	/**
	 * Message for a product that takes no review for this order, where trying again cannot help.
	 *
	 * @return string
	 */
	private static function not_reviewable_message(): string {
		return __( 'This product can no longer be reviewed for this order.', 'woocommerce' );
	}

	/**
	 * Turn an error message from WordPress or a plugin into plain text, as the page prints it as text.
	 *
	 * @param mixed $message Error message, possibly with markup.
	 * @return string
	 */
	private static function plain_text( $message ): string {
		return is_string( $message ) ? trim( html_entity_decode( wp_strip_all_tags( $message ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
	}

	/**
	 * Result for a row the customer has already reviewed on this order. Sending the
	 * same review again, such as after a lost connection, reports it as saved.
	 *
	 * @param \WP_Comment $existing The stored review.
	 * @param string      $content  The submitted text (already run through comment kses).
	 * @param int         $rating   The submitted rating.
	 * @return array{comment_id?:int, status?:string, error?:string, message?:string}
	 */
	private static function result_for_existing_review( \WP_Comment $existing, string $content, int $rating ): array {
		$comment_id = (int) $existing->comment_ID;
		// Core changes links and some character codes on save, so compare both texts in the same filtered form.
		$content        = trim( convert_invalid_entities( $content ) );
		$stored_content = trim( convert_invalid_entities( wp_kses( $existing->comment_content, 'pre_comment_content' ) ) );

		if ( $content === $stored_content && (int) get_comment_meta( $comment_id, 'rating', true ) === $rating ) {
			return array(
				'comment_id' => $comment_id,
				'status'     => 'approved' === wp_get_comment_status( $existing ) ? 'ok' : 'pending_moderation',
			);
		}

		return array(
			'error'   => 'already_reviewed',
			'message' => __( 'You have already reviewed this product for this order.', 'woocommerce' ),
		);
	}

	/**
	 * Save a review through `wp_handle_comment_submission()`, as the product review form does.
	 *
	 * @param array            $submission   Unslashed fields, named as the product review form posts them.
	 * @param array            $order_meta   Comment meta that ties the review to the order.
	 * @param bool             $as_guest     Whether the visitor reviews the order as a guest.
	 * @param \WP_Comment|null $last_attempt The last rejected attempt at this same review, if any.
	 * @return \WP_Comment|\WP_Error Null instead, despite core's docblock, when a plugin deleted the review.
	 */
	private static function insert_review( array $submission, array $order_meta, bool $as_guest, ?\WP_Comment $last_attempt ) {
		// Runs before other callbacks, and only once, so a comment a plugin saves meanwhile is left alone.
		$attach_order = function ( $comment_data ) use ( &$attach_order, $submission, $order_meta ) {
			if ( (int) $comment_data['comment_post_ID'] === $submission['comment_post_ID'] && wp_unslash( $comment_data['comment_content'] ) === $submission['comment'] ) {
				remove_filter( 'preprocess_comment', $attach_order, PHP_INT_MIN );
				$comment_data['comment_meta'] = wp_slash( $order_meta );
			}
			return $comment_data;
		};

		// Core would store `&` encoded, but WordPress matches this column exactly elsewhere, the
		// privacy exporter and eraser included.
		$keep_raw_email = function ( $email ) use ( $submission ) {
			return is_string( $email ) && wp_specialchars_decode( wp_unslash( $email ) ) === $submission['email'] ? wp_slash( $submission['email'] ) : $email;
		};

		// Variations of a product in the same order may share text.
		$allow_other_variation = function ( $duplicate_id ) use ( $order_meta ) {
			if ( ! $duplicate_id || (int) get_comment_meta( (int) $duplicate_id, ItemEligibility::ORDER_META_KEY, true ) !== (int) $order_meta[ ItemEligibility::ORDER_META_KEY ] ) {
				return $duplicate_id;
			}
			$is_other_variation = (int) get_comment_meta( (int) $duplicate_id, ItemEligibility::VARIATION_META_KEY, true ) !== (int) $order_meta[ ItemEligibility::VARIATION_META_KEY ];
			return $is_other_variation ? 0 : $duplicate_id;
		};

		// Core compares with the customer's latest comment, which can be an order note or a review of
		// another item. When that looks like a flood, ask again with the last attempt at this review.
		$last_attempt_time = $last_attempt ? (int) mysql2date( 'U', $last_attempt->comment_date_gmt, false ) : 0;
		$limit_to_same_row = function ( $is_flood, $time_last_comment, $time_new_comment ) use ( $last_attempt_time ) {
			if ( ! $is_flood || (int) $time_last_comment === $last_attempt_time ) {
				return $is_flood;
			}
			if ( ! $last_attempt_time ) {
				return false;
			}

			/**
			 * This filter is documented in wp-includes/comment.php.
			 *
			 * @since 2.1.0
			 */
			return apply_filters( 'comment_flood_filter', false, $last_attempt_time, $time_new_comment );
		};

		// The order already proves the purchase.
		$owner_check         = array( WC_Comments::class, 'validate_product_review_verified_owners' );
		$removed_owner_check = remove_action( 'pre_comment_on_post', $owner_check );
		// Core credits whoever is signed in, but a guest review carries the name the visitor typed.
		$visitor_id    = get_current_user_id();
		$switch_user   = $as_guest && $visitor_id;
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is checked in handle().

		try {
			// Core counts a product's comments before it stores the meta that ties a review to its order.
			// A plugin failing on that count would leave a review a retry cannot find, so count afterwards.
			// Set for each review, because deleting a post turns it off.
			wp_defer_comment_counting( true );
			add_filter( 'preprocess_comment', $attach_order, PHP_INT_MIN );
			add_filter( 'duplicate_comment_id', $allow_other_variation );
			add_filter( 'comment_flood_filter', $limit_to_same_row, PHP_INT_MAX, 3 );
			if ( $as_guest ) {
				add_filter( 'pre_comment_author_email', $keep_raw_email, PHP_INT_MAX );
			}
			if ( $switch_user ) {
				// Being signed in already met this setting, which handle() checked.
				add_filter( 'pre_option_comment_registration', '__return_zero' );
				wp_set_current_user( 0 );
			}

			// WooCommerce and other plugins read the product form's fields from here. The rest of the
			// request stays, so plugins can also read the fields they added to this form.
			$_POST = array_merge( $original_post, wp_slash( array_map( 'strval', $submission ) ) );

			return wp_handle_comment_submission( $submission );
		} finally {
			$_POST = $original_post;
			remove_filter( 'preprocess_comment', $attach_order, PHP_INT_MIN );
			remove_filter( 'duplicate_comment_id', $allow_other_variation );
			remove_filter( 'comment_flood_filter', $limit_to_same_row, PHP_INT_MAX );
			remove_filter( 'pre_comment_author_email', $keep_raw_email, PHP_INT_MAX );
			if ( $removed_owner_check ) {
				add_action( 'pre_comment_on_post', $owner_check );
			}
			if ( $switch_user ) {
				remove_filter( 'pre_option_comment_registration', '__return_zero' );
				wp_set_current_user( $visitor_id );
			} elseif ( current_user_can( 'unfiltered_html' ) ) {
				// Core turned on stricter HTML filters for this user and leaves them on.
				kses_init();
			}
		}
	}

	/**
	 * The customer's latest auto-rejected (spam/trash, tagged) review for this
	 * order/product/variation, if any, so the flood check can be limited to
	 * attempts at the same review. Reviews a moderator acted on are not returned.
	 *
	 * @param WC_Order $order        Order being reviewed.
	 * @param int      $product_id   Parent product id.
	 * @param int      $variation_id Variation id (0 for simple products).
	 * @return \WP_Comment|null
	 */
	private static function find_auto_rejected_review( WC_Order $order, int $product_id, int $variation_id ): ?\WP_Comment {
		$comments = get_comments(
			array(
				'post_id'    => $product_id,
				'type'       => 'review',
				'status'     => array( 'spam', 'trash' ),
				'number'     => 1,
				'orderby'    => 'comment_date_gmt',
				'order'      => 'DESC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by post_id + the order meta.
					'relation' => 'AND',
					array(
						'key'   => ItemEligibility::ORDER_META_KEY,
						'value' => (string) $order->get_id(),
					),
					array(
						'key'     => self::AUTO_REJECTED_META_KEY,
						'compare' => 'EXISTS',
					),
					array(
						'relation' => 'OR',
						array(
							'key'   => ItemEligibility::VARIATION_META_KEY,
							'value' => (string) $variation_id,
						),
						array(
							'key'     => ItemEligibility::VARIATION_META_KEY,
							'compare' => 'NOT EXISTS',
						),
					),
				),
			)
		);

		if ( ! is_array( $comments ) || empty( $comments ) ) {
			return null;
		}

		$first = reset( $comments );
		return $first instanceof \WP_Comment ? $first : null;
	}

	/**
	 * Set the completed-at meta when every eligible item has a review by this
	 * customer (approved or pending moderation), whether posted in this
	 * submission or an earlier one. Spam/trash comments are excluded.
	 *
	 * @param WC_Order $order Order being reviewed.
	 */
	private function maybe_mark_order_complete( WC_Order $order ): void {
		// Recording the moment the order first became fully reviewed; never overwrite.
		if ( $order->get_meta( self::COMPLETED_META_KEY ) ) {
			return;
		}

		// Build the same eligible-row set the page uses, then collect the
		// distinct (parent product, variation) slots that need a review.
		// Counting by slot rather than per-line-item means a double-submit of
		// the same variation can't satisfy a sibling variation's quota, and
		// the same simple product appearing on multiple rows still only
		// needs one review (the page collapses those rows anyway).
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- documented at the page-template invocation site.
		$eligible_items = (array) apply_filters( 'woocommerce_review_order_eligible_items', $order->get_items(), $order );

		$required_slots = array();
		$product_ids    = array();
		foreach ( $eligible_items as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			// A product the page does not offer must not keep the order incomplete.
			if ( ItemEligibility::STATUS_SKIP === ItemEligibility::decide( $item, $order )['status'] ) {
				continue;
			}
			$product_id   = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			if ( $product_id > 0 ) {
				$required_slots[ $product_id . '|' . $variation_id ] = true;
				$product_ids[ $product_id ]                          = $product_id;
			}
		}

		if ( empty( $required_slots ) ) {
			return;
		}

		// Single grouped lookup, fetching the comment objects directly so we
		// can read comment_post_ID without a follow-up query per row. Limit
		// to approved + pending-moderation so spam/trash never count as
		// completion, AND to reviews tagged with this order so an older
		// review of the same parent product from a previous order doesn't
		// satisfy the per-row count for the current one. number=>0 disables
		// the default 20-row cap so this still works for orders with many
		// reviewable items.
		$comments = get_comments(
			array(
				'post__in'   => array_values( $product_ids ),
				'type'       => 'review',
				'status'     => array( 'approve', 'hold' ),
				'number'     => 0,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by post__in + the order meta.
					array(
						'key'   => ItemEligibility::ORDER_META_KEY,
						'value' => (string) $order->get_id(),
					),
				),
			)
		);

		if ( ! is_array( $comments ) || empty( $comments ) ) {
			return;
		}

		// Index reviewed slots by (parent_id, variation_id); duplicate comments
		// for the same slot still count as one toward completion.
		$reviewed_slots = array();
		foreach ( $comments as $comment ) {
			if ( $comment instanceof \WP_Comment ) {
				$slot_key                    = (int) $comment->comment_post_ID . '|' . (int) get_comment_meta( (int) $comment->comment_ID, ItemEligibility::VARIATION_META_KEY, true );
				$reviewed_slots[ $slot_key ] = true;
			}
		}

		foreach ( $required_slots as $slot_key => $_ ) {
			if ( ! isset( $reviewed_slots[ $slot_key ] ) ) {
				return;
			}
		}

		$order->update_meta_data( self::COMPLETED_META_KEY, (string) time() );
		$order->save();
	}

	/**
	 * Map order_item_id => `WC_Order_Item_Product` for fast row lookup,
	 * filtered through `woocommerce_review_order_eligible_items` so the
	 * handler agrees with the page on which items are reviewable. The
	 * default callback excludes fully-refunded items.
	 *
	 * @param WC_Order $order Order being reviewed.
	 * @return array<int, \WC_Order_Item_Product>
	 */
	private function index_eligible_order_items( WC_Order $order ): array {
		/**
		 * Filter the eligible items considered by the Review Order
		 * submission handler.
		 *
		 * Same hook the page uses; documented in
		 * `templates/order/customer-review-order.php`.
		 *
		 * @since 10.8.0
		 *
		 * @param \WC_Order_Item[] $items Order line items.
		 * @param WC_Order         $order The order being reviewed.
		 */
		$items = (array) apply_filters( 'woocommerce_review_order_eligible_items', $order->get_items(), $order );

		$index = array();
		foreach ( $items as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$index[ $item->get_id() ] = $item;
			}
		}
		return $index;
	}
}
