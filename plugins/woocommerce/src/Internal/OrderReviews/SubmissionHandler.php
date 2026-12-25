<?php
/**
 * SubmissionHandler class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\OrderReviews;

use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Comments;
use WC_Order;

/**
 * Handles the AJAX submission of the Review Order form.
 *
 * One comment per rated row, with per-row outcome reported back so a single
 * row's failure cannot block the rest. A guest order is submitted with the
 * order key; an order that belongs to a registered customer needs that
 * customer's session, and the store's `comment_registration` setting is
 * checked up front so the whole request is refused with one message.
 *
 * @internal Just for internal use.
 *
 * @since 10.8.0
 */
class SubmissionHandler {

	/**
	 * Action name registered with wc-ajax.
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
	 * trash, e.g. a disallowed-keys hit), so a later resubmission reuses the row
	 * instead of storing another.
	 */
	private const AUTO_REJECTED_META_KEY = '_wc_auto_rejected';

	/**
	 * Marks a review held by someone other than this handler, so a later edit cannot
	 * approve it. An untagged hold came from the moderation checks and an edit may lift it.
	 *
	 * @since 11.4.0
	 */
	private const MODERATOR_HELD_META_KEY = '_wc_moderator_held';

	/**
	 * The review whose status this handler is changing, so the transition it causes is not
	 * mistaken for a moderator's. Zero when idle. Scoped to one id so a callback that holds
	 * a different review during the same call is still recorded.
	 *
	 * @var int
	 */
	private static int $changing_status_for = 0;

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
		add_action( 'transition_comment_status', array( $this, 'record_moderator_hold' ), 10, 3 );
	}

	/**
	 * Drop the automatic-rejection tag when a tagged review's status later changes.
	 *
	 * A moderator confirming the rejection (or our own re-moderation approving a
	 * resubmission) is the final word, so the row should no longer be reused. Our own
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
	 * Record a hold this handler did not apply, so a resubmission cannot approve it.
	 *
	 * Approving a pending review is a staff action. Holds the moderation checks applied
	 * carry no tag and an edit may still lift them, which also leaves reviews held before
	 * this tag existed working as they did.
	 *
	 * @since 11.4.0
	 *
	 * @param int|string  $new_status New comment status.
	 * @param int|string  $old_status Old comment status.
	 * @param \WP_Comment $comment    The comment whose status changed.
	 */
	public function record_moderator_hold( $new_status, $old_status, $comment ): void {
		unset( $old_status );
		if ( ! $comment instanceof \WP_Comment || 'review' !== $comment->comment_type ) {
			return;
		}

		$comment_id = (int) $comment->comment_ID;
		if ( self::$changing_status_for > 0 && $comment_id === self::$changing_status_for ) {
			return;
		}

		if ( 'unapproved' === $new_status ) {
			update_comment_meta( $comment_id, self::MODERATOR_HELD_META_KEY, 1 );
			return;
		}

		// Guarded like the sibling method: delete_metadata() queries even on a cache hit.
		if ( get_comment_meta( $comment_id, self::MODERATOR_HELD_META_KEY, true ) ) {
			delete_comment_meta( $comment_id, self::MODERATOR_HELD_META_KEY );
		}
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
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'woocommerce' ) ), 403 );
		}

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woocommerce' ) ), 404 );
		}

		if ( '' === $key || ! hash_equals( $order->get_order_key(), $key ) || ! is_email( $order->get_billing_email() ) ) {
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

		if ( ! in_array( $order->get_status(), $eligible_statuses, true ) ) {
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

		$results = $this->process_rows( $order, $rows_in );

		$this->maybe_mark_order_complete( $order );

		/**
		 * Fires after the Review Order form has been processed.
		 *
		 * @since 10.8.0
		 *
		 * @param WC_Order $order   The order.
		 * @param array    $results Per-row outcomes — see `SubmissionHandler::process_rows()`.
		 */
		do_action( 'woocommerce_review_order_submitted', $order, $results );

		wp_send_json_success( array( 'results' => $results ) );
	}

	/**
	 * Process the submitted row payload and return per-row outcomes.
	 *
	 * @param WC_Order $order  Order being reviewed.
	 * @param array    $rows_in Raw `$_POST['reviews']` value.
	 * @return array<int, array{product_id:int, status:string, comment_id?:int, error?:string}>
	 */
	private function process_rows( WC_Order $order, array $rows_in ): array {
		$results      = array();
		$item_index   = $this->index_eligible_order_items( $order );
		$author_name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$author_email = $order->get_billing_email();
		$author_ip    = $order->get_customer_ip_address();
		$author_agent = $order->get_customer_user_agent();

		// Drop any per-request memoisation a prior caller may have populated,
		// then preload the eligibility cache so the per-row decide() calls
		// below don't issue one already-reviewed query each. Reset matters
		// inside the suite (multiple submissions in one PHP process) and is
		// a no-op in production (each request runs in a fresh process).
		ItemEligibility::reset_cache();
		ItemEligibility::preload_for_items( $item_index, $order );

		// Comment id created or updated in THIS request, keyed by product|variation
		// slot. The eligibility cache only reflects pre-request state, so this lets
		// the loop reject later rows for a slot already handled in the same request.
		$request_slot_comments = array();

		foreach ( $rows_in as $row_index => $row ) {
			$row_index = (int) $row_index;
			$row       = is_array( $row ) ? $row : array();

			$rating = isset( $row['rating'] ) ? (int) $row['rating'] : 0;
			if ( 0 === $rating ) {
				// Empty rating means the customer chose to skip this row; allowed.
				continue;
			}

			$product_id    = isset( $row['product_id'] ) ? absint( $row['product_id'] ) : 0;
			$order_item_id = isset( $row['order_item_id'] ) ? absint( $row['order_item_id'] ) : 0;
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

			if ( $rating < 1 || $rating > 5 ) {
				$result['error']       = 'invalid_rating';
				$results[ $row_index ] = $result;
				continue;
			}

			// invalid_row also covers fully-refunded line items: index_eligible_order_items()
			// runs them through woocommerce_review_order_eligible_items, which strips them.
			if ( ! $product_id || ! $order_item_id || ! isset( $item_index[ $order_item_id ] ) ) {
				$result['error']       = 'invalid_row';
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
			$slot_key       = $line_product_id . '|' . $line_variation_id;

			// Reviews are stored and resolved per product/variation slot. If this
			// slot was already handled in this request (the stock page collapses to
			// one row per slot, but a theme override or a tampered POST can send
			// several), reuse that outcome instead of storing a second review, so
			// extra rows can't stack duplicates yet still report success. This runs
			// before the try, so a repeated row's own failure can't replace it.
			if ( isset( $request_slot_comments[ $slot_key ] ) ) {
				$results[ $row_index ] = $request_slot_comments[ $slot_key ];
				continue;
			}

			// Every step below runs third-party code: the kses pass, the lookups, the insert, the edit
			// and the meta writes. A callback that throws costs this row its result and no other.
			try {
				// $rows_in was already unslashed in handle(); avoid double-unslashing.
				$text = isset( $row['text'] ) && is_string( $row['text'] ) ? trim( wp_kses( $row['text'], 'pre_comment_content' ) ) : '';

				// Reject submissions for products whose review form was never
				// rendered (comments disabled on the product).
				$decision = ItemEligibility::decide( $item, $order );
				if ( ItemEligibility::STATUS_SKIP === $decision['status'] ) {
					$result['error']       = 'reviews_not_open';
					$results[ $row_index ] = $result;
					continue;
				}

				// Only attribute the comment to a WP user when the current request is
				// authenticated as that user. Guests reaching the page via the order
				// key are not authenticated, so the comment stays unattributed (0).
				$customer_id     = (int) $order->get_customer_id();
				$current_user_id = get_current_user_id();
				$comment_user_id = ( $current_user_id > 0 && $current_user_id === $customer_id ) ? $current_user_id : 0;

				// If the customer already has a review tied to this order for this
				// product, update it in place instead of stacking duplicates. The
				// existing comment id comes from the server-side lookup, not the
				// client, so a tampered POST can't target someone else's review.
				$existing = $decision['comment'] instanceof \WP_Comment ? $decision['comment'] : null;

				if ( $existing instanceof \WP_Comment ) {
					// decide() only returns approved or held reviews; never edit a row that
					// was removed after that lookup.
					if ( in_array( wp_get_comment_status( $existing ), array( 'spam', 'trash' ), true ) ) {
						$result['error']       = 'update_failed';
						$results[ $row_index ] = $result;
						continue;
					}

					$result = array_merge( $result, self::edit_review( $existing, $text, $rating, $author_ip, $author_agent ) );
					if ( ! isset( $result['error'] ) ) {
						$request_slot_comments[ $slot_key ] = $result;
					}
					$results[ $row_index ] = $result;
					continue;
				}

				// A row the pipeline auto-rejected earlier is invisible to decide()
				// (it only looks at approved/held rows). Reuse it instead of storing a
				// fresh row on every retry, so a disallowed resubmission can't grow the
				// table without bound.
				$auto_rejected = self::find_auto_rejected_review( $order, $line_product_id, $line_variation_id );
				if ( $auto_rejected instanceof \WP_Comment ) {
					$result = array_merge( $result, self::edit_review( $auto_rejected, $text, $rating, $author_ip, $author_agent ) );
					if ( ! isset( $result['error'] ) ) {
						$request_slot_comments[ $slot_key ] = $result;
					}
					$results[ $row_index ] = $result;
					continue;
				}

				// This page finds a review by the order and variation keys together, so those two go first:
				// once both are written, a later write that fails leaves the review findable.
				$comment_meta = array(
					ItemEligibility::ORDER_META_KEY     => (int) $order->get_id(),
					ItemEligibility::VARIATION_META_KEY => $line_variation_id,
					'verified'                          => 1,
				);

				$variation_summary = ItemEligibility::format_variation_summary( $item );
				if ( '' !== $variation_summary ) {
					$comment_meta[ ItemEligibility::VARIATION_SUMMARY_META_KEY ] = $variation_summary;
				}

				$comment = self::insert_review(
					array(
						'comment_post_ID' => $review_post_id,
						// Core strips markup from the name; fall back when nothing would be left.
						'author'          => '' !== sanitize_text_field( $author_name ) ? $author_name : __( 'Anonymous', 'woocommerce' ),
						'email'           => sanitize_email( $author_email ),
						'comment'         => $text,
						'rating'          => $rating,
					),
					array(
						'comment_author_IP' => $author_ip,
						'comment_agent'     => $author_agent,
						'comment_meta'      => $comment_meta,
					),
					$comment_user_id
				);
				if ( ! $comment instanceof \WP_Comment ) {
					$result['error']       = 'insert_failed';
					$results[ $row_index ] = $result;
					continue;
				}
				$comment_id = (int) $comment->comment_ID;

				// Tag a row the checks rejected (spam/trash) as an automatic rejection,
				// so a later resubmission reuses this row.
				$comment_status = wp_get_comment_status( $comment_id );
				if ( in_array( $comment_status, array( 'spam', 'trash' ), true ) ) {
					update_comment_meta( (int) $comment_id, self::AUTO_REJECTED_META_KEY, 1 );
				}

				$result['comment_id'] = (int) $comment_id;
				$result['status']     = 'approved' === $comment_status ? 'ok' : 'pending_moderation';

				$request_slot_comments[ $slot_key ] = $result;
				$results[ $row_index ]              = $result;
			} catch ( \Throwable $e ) {
				self::log_callback_throw( $line_product_id, $e );

				// A throw can leave the review stored, so the slot is recorded here as well: a second row
				// for it must reuse this outcome rather than store another review.
				$result['error']                    = 'insert_failed';
				$request_slot_comments[ $slot_key ] = $result;
				$results[ $row_index ]              = $result;
			}
		}//end foreach

		return $results;
	}

	/**
	 * Edit a review with a callback's exception contained, so one row cannot cost the rest of the
	 * submission its results. `wp_update_comment()` and `wp_set_comment_status()` both call third-party
	 * code.
	 *
	 * @param \WP_Comment $existing The review being updated.
	 * @param string      $content  The new content (already run through comment kses).
	 * @param int         $rating   Rating value 1-5.
	 * @param string      $ip       Comment author IP.
	 * @param string      $agent    Comment author user agent.
	 * @return array{comment_id?:int, status?:string, error?:string}
	 */
	private static function edit_review( \WP_Comment $existing, string $content, int $rating, string $ip, string $agent ): array {
		try {
			return self::update_review_in_place( $existing, $content, $rating, $ip, $agent );
		} catch ( \Throwable $e ) {
			self::log_callback_throw( (int) $existing->comment_post_ID, $e );

			return array( 'error' => 'update_failed' );
		}
	}

	/**
	 * Record a throw against the product whose review was being saved. Must not raise: the row guard
	 * calls this from its `catch`, so a raise here would cost every row its result, not one.
	 *
	 * @param int        $product_id Product the review belongs to.
	 * @param \Throwable $throwable  What was thrown.
	 * @return void
	 */
	private static function log_callback_throw( int $product_id, \Throwable $throwable ): void {
		$log_message = sprintf(
			'Saving a Review Order review for product %1$d threw: %2$s: %3$s in %4$s:%5$d',
			$product_id,
			get_class( $throwable ),
			$throwable->getMessage(),
			$throwable->getFile(),
			$throwable->getLine()
		);

		try {
			wc_get_logger()->error( $log_message, array( 'source' => 'order-reviews' ) );
		} catch ( \Throwable $logging_error ) {
			// A failure that also broke logging should not vanish, but a host can put `error_log` in
			// `disable_functions`, and calling a disabled function raises.
			if ( function_exists( 'error_log' ) ) {
				error_log( $log_message . ' (logging failed: ' . $logging_error->getMessage() . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Update a review row in place: re-moderate changed content, write the rating,
	 * and move the row to the resulting status. Shared by the normal edit path and
	 * by resubmitting after an automatic rejection, so a rejected row is corrected
	 * rather than a new one stored.
	 *
	 * @param \WP_Comment $existing The review being updated.
	 * @param string      $content  The new content (already run through comment kses).
	 * @param int         $rating   Rating value 1-5.
	 * @param string      $ip       Comment author IP.
	 * @param string      $agent    Comment author user agent.
	 * @return array{comment_id?:int, status?:string, error?:string}
	 */
	private static function update_review_in_place( \WP_Comment $existing, string $content, int $rating, string $ip, string $agent ): array {
		$existing_id = (int) $existing->comment_ID;

		// Compare against the stored content run back through comment kses so that
		// filters core adds on save (e.g. rel="nofollow ugc" on links) don't read
		// as a content change. Only re-moderate when the text actually changed; a
		// rating-only edit keeps the row's current moderation state.
		$stored_content = trim( wp_kses( (string) $existing->comment_content, 'pre_comment_content' ) );
		$unchanged      = $content === $stored_content;

		// `wp_update_comment()` skips the length limits `wp_handle_comment_submission()` applies to a new
		// review. Only new text is measured, so a rating-only edit of an over-long review still goes through.
		if ( ! $unchanged && is_wp_error( wp_check_comment_data_max_lengths( array( 'comment_content' => $content ) ) ) ) {
			return array( 'error' => 'update_failed' );
		}

		$approved = $unchanged
			? $existing->comment_approved
			: self::moderate_edited_review( $existing, $content, $ip, $agent );

		// Core re-filters the stored address on every update and encodes `&`, drifting it one
		// step per write. Put it back for this row only, since callbacks inside
		// wp_update_comment() can update other comments. No sanitize_email() as the insert path
		// uses: that strips the `;` from an address an earlier write already encoded. No
		// wp_slash() either: wp_update_comment_data receives unslashed data.
		$stored_email   = (string) $existing->comment_author_email;
		$keep_raw_email = function ( $data, $comment ) use ( $existing_id, $stored_email ) {
			// A callback may short-circuit the update by returning WP_Error instead of data.
			if ( is_array( $data ) && (int) ( $comment['comment_ID'] ?? 0 ) === $existing_id ) {
				$data['comment_author_email'] = $stored_email;
			}

			return $data;
		};
		add_filter( 'wp_update_comment_data', $keep_raw_email, PHP_INT_MAX, 2 );
		try {
			$update_ok = wp_update_comment(
				wp_slash(
					array(
						'comment_ID'      => $existing_id,
						'comment_content' => $content,
						// Stored by core before it recounts the product's ratings.
						'comment_meta'    => array( 'rating' => $rating ),
					)
				)
			);
		} finally {
			remove_filter( 'wp_update_comment_data', $keep_raw_email, PHP_INT_MAX );
		}
		if ( false === $update_ok || is_wp_error( $update_ok ) ) {
			return array( 'error' => 'update_failed' );
		}

		// Drive the status explicitly so a previously auto-rejected row is untrashed
		// when it now approves or holds. Only when it actually changes, so an
		// unchanged status doesn't fire a redundant transition (or approval notice).
		// clear_auto_rejected_flag() drops the tag on a real transition; re-tag only
		// when the row stays rejected.
		$target = in_array( $approved, array( 'spam', 'trash' ), true )
			? (string) $approved
			: ( 1 === (int) $approved ? 'approve' : 'hold' );

		$status_vocab   = array(
			'approved'   => 'approve',
			'unapproved' => 'hold',
			'spam'       => 'spam',
			'trash'      => 'trash',
		);
		$current_status = $status_vocab[ wp_get_comment_status( $existing_id ) ] ?? '';

		// Hold back only the approval: a spam or trash verdict from the checks must still
		// apply. The tag outlives those, so a rejected edit cannot launder the hold away
		// and let the next clean one approve the row. Any staff action clears the tag.
		if ( 'approve' === $target && get_comment_meta( $existing_id, self::MODERATOR_HELD_META_KEY, true ) ) {
			$target = 'hold';
		}

		if ( $target !== $current_status ) {
			$previously_changing       = self::$changing_status_for;
			self::$changing_status_for = $existing_id;
			try {
				wp_set_comment_status( $existing_id, $target );
			} finally {
				self::$changing_status_for = $previously_changing;
			}
		}

		if ( in_array( $approved, array( 'spam', 'trash' ), true ) ) {
			update_comment_meta( $existing_id, self::AUTO_REJECTED_META_KEY, 1 );
		}

		return array(
			'comment_id' => $existing_id,
			'status'     => 'approved' === wp_get_comment_status( $existing_id ) ? 'ok' : 'pending_moderation',
		);
	}

	/**
	 * Approval status for an edited review, run through the same moderation an insert
	 * gets: the disallowed-keys list, moderation keywords and link limit, and the
	 * `pre_comment_approved` filter. `wp_update_comment()` never runs these itself.
	 *
	 * @param \WP_Comment $existing The review being edited.
	 * @param string      $content  The new content.
	 * @param string      $ip       Comment author IP.
	 * @param string      $agent    Comment author user agent.
	 * @return int|string 1 or 0 to approve/hold, or 'spam'/'trash' to reject.
	 */
	private static function moderate_edited_review( \WP_Comment $existing, string $content, string $ip, string $agent ) {
		$comment_data = array(
			'comment_ID'           => (int) $existing->comment_ID,
			'comment_post_ID'      => (int) $existing->comment_post_ID,
			'comment_author'       => $existing->comment_author,
			'comment_author_email' => $existing->comment_author_email,
			'comment_author_url'   => $existing->comment_author_url,
			'comment_content'      => $content,
			'comment_author_IP'    => $ip,
			'comment_agent'        => $agent,
			'comment_type'         => 'review',
			// A deleted author would make wp_check_comment_data() call has_cap() on
			// a false user and fatal, so fall back to an unattributed 0.
			'user_id'              => get_userdata( (int) $existing->user_id ) ? (int) $existing->user_id : 0,
		);

		$approved = wp_check_comment_data( $comment_data );

		// A filter may return WP_Error; fall back to holding for moderation.
		return is_wp_error( $approved ) ? 0 : $approved;
	}

	/**
	 * Insert a review through `wp_handle_comment_submission()`, as the product review form does.
	 *
	 * Core ends on `get_comment()`, so this also hands back null when a `comment_post` callback removed
	 * the comment, a case neither core's docblock nor its stubs admit. Callers must check for a comment.
	 *
	 * @param array $submission Unslashed fields, named as the product review form posts them.
	 * @param array $order_data Comment fields the form cannot carry: author IP, agent and order meta.
	 * @param int   $user_id    The order's customer when signed in, otherwise 0.
	 * @return \WP_Comment|\WP_Error
	 */
	private static function insert_review( array $submission, array $order_data, int $user_id ) {
		// The order meta is written on the comment core returns, not through `preprocess_comment`:
		// nothing on the insert path reads it, and off that path it cannot be lost to a callback that
		// saves a comment of its own while the review is being saved.
		$comment_meta = $order_data['comment_meta'] ?? array();
		unset( $order_data['comment_meta'] );

		// Core takes the author from whoever is signed in, who may only be holding the order link.
		if ( ! $user_id ) {
			$order_data += array(
				'user_id'              => 0,
				'user_ID'              => 0,
				'comment_author'       => $submission['author'],
				'comment_author_email' => $submission['email'],
				'comment_author_url'   => '',
			);
		}
		// Core's email filter would encode `&`, and WordPress matches this column exactly elsewhere.
		// One mark per run of the chain: a callback that saves a comment from inside it runs the chain
		// again, and that inner run must not answer for the outer one.
		$raw_email      = wp_slash( $user_id ? wp_get_current_user()->user_email : $submission['email'] );
		$email_marks    = array();
		$note_our_email = function ( $email ) use ( &$email_marks, $raw_email ) {
			$email_marks[] = $email === $raw_email;
			return $email;
		};
		$keep_raw_email = function ( $email ) use ( &$email_marks, $raw_email ) {
			return array_pop( $email_marks ) ? $raw_email : $email;
		};

		// Callbacks may save other comments during the same call, this product's included, so the order
		// data has to reach this submission's own comment and no other. This filter is registered only
		// for the moment core is saving that comment (see `$allow_empty_review`), runs ahead of every
		// other callback so nothing can save a comment before it sees ours, and drops itself once it
		// has. It matches on the product alone: by this point a callback may have rewritten the text.
		$add_order_data = function ( $comment_data ) use ( &$add_order_data, $submission, $order_data ) {
			if ( (int) ( $comment_data['comment_post_ID'] ?? 0 ) !== $submission['comment_post_ID'] ) {
				return $comment_data;
			}
			remove_filter( 'preprocess_comment', $add_order_data, PHP_INT_MIN );

			return array_merge( $comment_data, wp_slash( $order_data ) );
		};

		// The order already proves the purchase, and this check would end the request with wp_die().
		$verified_owner_check = array( \WC_Comments::class, 'validate_product_review_verified_owners' );
		$skip_owner_check     = remove_action( 'pre_comment_on_post', $verified_owner_check );

		// A rating alone is a valid review here, and core runs this immediately before it saves the
		// comment, the one point where the next `preprocess_comment` is this submission's own. Core
		// assembles the data it passes here from what we gave it and filters none of it on the way, so
		// the product and the text identify our own submission. A nested `wp_new_comment()` can never
		// arm this, since only `wp_handle_comment_submission()` reaches the filter. A nested submission
		// repeating the same product and text can, and is accepted: it costs the review the author and
		// IP fields below, not its order meta, which is written after the insert.
		$allow_empty_review = function ( $allow, $comment_data ) use ( $add_order_data, &$allow_empty_review, $submission ) {
			$is_this_review = (int) ( $comment_data['comment_post_ID'] ?? 0 ) === $submission['comment_post_ID']
				&& ( $comment_data['comment_content'] ?? null ) === trim( $submission['comment'] );
			if ( ! $is_this_review ) {
				return $allow;
			}

			remove_filter( 'allow_empty_comment', $allow_empty_review, PHP_INT_MAX );
			add_filter( 'preprocess_comment', $add_order_data, PHP_INT_MIN );

			return true;
		};

		add_filter( 'pre_comment_author_email', $note_our_email, PHP_INT_MIN );
		add_filter( 'pre_comment_author_email', $keep_raw_email, PHP_INT_MAX );
		add_filter( 'allow_empty_comment', $allow_empty_review, PHP_INT_MAX, 2 );
		// One request writes several rows, and variations of a product may share their text.
		add_filter( 'duplicate_comment_id', '__return_zero' );
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );

		// WooCommerce reads the type and rating from $_POST, so make it look like the product form.
		$original_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checked the nonce.
		$_POST         = wp_slash( $submission );

		try {
			$comment = wp_handle_comment_submission( $submission );
		} finally {
			$_POST = $original_post;
			remove_filter( 'preprocess_comment', $add_order_data, PHP_INT_MIN );
			remove_filter( 'pre_comment_author_email', $note_our_email, PHP_INT_MIN );
			remove_filter( 'pre_comment_author_email', $keep_raw_email, PHP_INT_MAX );
			remove_filter( 'allow_empty_comment', $allow_empty_review, PHP_INT_MAX );
			remove_filter( 'duplicate_comment_id', '__return_zero' );
			remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
			if ( $skip_owner_check ) {
				add_action( 'pre_comment_on_post', $verified_owner_check );
			}
		}

		if ( $comment instanceof \WP_Comment ) {
			foreach ( $comment_meta as $key => $value ) {
				// Slashed as the insert path slashed it: `update_comment_meta()` unslashes, and a
				// variation attribute may carry a backslash.
				update_comment_meta( (int) $comment->comment_ID, $key, wp_slash( $value ) );
			}
		}

		return $comment;
	}

	/**
	 * The customer's own auto-rejected (spam/trash, tagged) review for this
	 * order/product/variation, if any, so a resubmission reuses that row instead
	 * of stacking a new one. Moderator verdicts (untagged) are not returned.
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
			$product_id   = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			// A product the page skips can never be reviewed, so it must not hold completion open.
			if ( $product_id > 0 && ItemEligibility::accepts_reviews( $product_id ) ) {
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
