<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\OrderReviews;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility;
use Automattic\WooCommerce\Internal\OrderReviews\SubmissionHandler;
use WC_Helper_Product;
use WC_Order;
use WC_Unit_Test_Case;
use WPAjaxDieContinueException;

/**
 * Tests for the Review Order submission handler.
 */
class SubmissionHandlerTest extends WC_Unit_Test_Case {

	/**
	 * The store's comment_registration setting as the test found it.
	 *
	 * @var mixed
	 */
	private $comment_registration;

	/**
	 * Feature flag gates the OrderReviews stack.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->comment_registration = get_option( 'comment_registration' );
		update_option( 'woocommerce_feature_customer_review_request_enabled', 'yes' );
		// These tests need published reviews; core's default holds a first-time reviewer.
		update_option( 'comment_previously_approved', '0' );

		// The container wires this in production via init(); the test dispatches the
		// handler directly, so register the moderation-transition hooks here to exercise
		// the tag lifecycle. WP_UnitTestCase restores hooks on tearDown.
		$handler = new SubmissionHandler();
		add_action( 'transition_comment_status', array( $handler, 'clear_auto_rejected_flag' ), 10, 3 );
		add_action( 'transition_comment_status', array( $handler, 'record_moderator_hold' ), 10, 3 );
	}

	/**
	 * Reset state between tests.
	 */
	public function tearDown(): void {
		$_POST = array();
		update_option( 'comment_moderation', '0' );
		update_option( 'comment_max_links', 2 );
		update_option( 'moderation_keys', '' );
		update_option( 'disallowed_keys', '' );
		update_option( 'comment_registration', $this->comment_registration );
		delete_option( 'woocommerce_feature_customer_review_request_enabled' );
		parent::tearDown();
	}

	/**
	 * Dispatch and stop at the first `wp_send_json_*`, the way production does.
	 * `dispatch()` lets `wp_die()` return, so the handler runs past a refusal
	 * and the body ends up holding several JSON payloads that will not decode.
	 *
	 * The HTTP status is deliberately not returned: `wp_send_json()` only calls
	 * `status_header()` when `! headers_sent()`, and the suite's bootstrap has
	 * already written to stdout, so no status is ever set under PHPUnit. The
	 * message identifies which guard refused instead.
	 *
	 * @return array{success:bool, message:string}
	 */
	private function dispatch_once(): array {

		add_filter(
			'wp_die_ajax_handler',
			function () {
				return function () {
					throw new WPAjaxDieContinueException( 'stopped at the first response' );
				};
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );

		ob_start();
		$handler = new SubmissionHandler();
		try {
			$handler->handle();
		} catch ( WPAjaxDieContinueException $e ) {
			unset( $e );
		}
		$decoded = json_decode( (string) ob_get_clean(), true );

		return array(
			'success' => is_array( $decoded ) && ! empty( $decoded['success'] ),
			'message' => is_array( $decoded ) ? (string) ( $decoded['data']['message'] ?? '' ) : '',
		);
	}

	/**
	 * Build an empty completed order for review submissions.
	 */
	private function make_empty_order(): WC_Order {
		$order = new WC_Order();
		// Guest order: the order key is the only credential, which is the case
		// these tests exercise. Orders owned by a registered customer need that
		// customer's session, covered separately.
		$order->set_customer_id( 0 );
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'jane@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		return $order;
	}

	/**
	 * Build a completed order with the given number of products.
	 *
	 * @param int $product_count How many products to attach.
	 * @return array{order:WC_Order, product_ids:int[], item_ids:int[]}
	 */
	private function make_order( int $product_count = 1 ): array {
		$order = $this->make_empty_order();

		$product_ids = array();
		for ( $i = 0; $i < $product_count; $i++ ) {
			$product       = WC_Helper_Product::create_simple_product();
			$product_ids[] = $product->get_id();
			$order->add_product( $product, 1 );
		}
		$order->save();

		$item_ids = array();
		foreach ( $order->get_items() as $item ) {
			$item_ids[] = $item->get_id();
		}

		return array(
			'order'       => $order,
			'product_ids' => $product_ids,
			'item_ids'    => $item_ids,
		);
	}

	/**
	 * Build a completed order with one product and the given billing email.
	 *
	 * @param string $email Billing email.
	 * @return array{order:WC_Order, product_ids:int[], item_ids:int[]}
	 */
	private function make_order_with_email( string $email ): array {
		$built = $this->make_order( 1 );
		$built['order']->set_billing_email( $email );
		$built['order']->save();

		return $built;
	}

	/**
	 * Invoke the handler and capture the JSON it would have sent.
	 *
	 * Note that `wp_die_ajax_handler` is filtered to a no-op here, so a
	 * `wp_send_json_*` does not stop the handler the way it does in production:
	 * the body can end up holding several payloads and failing to decode, and
	 * `success` then keeps its `false` default. Assertions beyond "did not
	 * succeed" belong on `dispatch_once()`.
	 *
	 * @return array{success:bool, data:mixed, status:int}
	 */
	private function dispatch(): array {
		$response = array(
			'success' => false,
			'data'    => null,
			'status'  => 200,
		);

		$capture = static function ( $payload, $status ) use ( &$response ) {
			$response['success'] = ! empty( $payload['success'] );
			$response['data']    = $payload['data'] ?? null;
			$response['status']  = (int) ( $status ?? 200 );
		};

		add_filter( 'wp_die_ajax_handler', static fn() => static fn() => null );

		add_filter(
			'wp_send_json_handler',
			static function () use ( $capture ) {
				return $capture;
			}
		);

		add_filter(
			'wp_doing_ajax',
			static function () {
				return true;
			}
		);

		// `wp_send_json_*` always calls `wp_die`, but we can short-circuit
		// the JSON output by hooking the early `wp_die_ajax_handler`.
		// Easier: just call the handler and trust it sends headers; capture
		// via output buffering.
		ob_start();
		$handler = new SubmissionHandler();
		try {
			$handler->handle();
		} catch ( WPAjaxDieContinueException $e ) {
			// Expected: wp_send_json_* calls wp_die().
			unset( $e );
		}
		$body = (string) ob_get_clean();

		$decoded = json_decode( $body, true );
		if ( is_array( $decoded ) ) {
			$response['success'] = ! empty( $decoded['success'] );
			$response['data']    = $decoded['data'] ?? null;
		}
		return $response;
	}

	/**
	 * @testdox Handler rejects requests with a missing or bad nonce.
	 */
	public function test_rejects_bad_nonce(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => 'not-the-right-nonce',
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Security check failed.', $response['message'] );
	}

	/**
	 * @testdox Handler rejects mismatched order keys.
	 */
	public function test_rejects_bad_key(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => 'wc_order_NOPE',
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Order not found.', $response['message'] );
	}

	/**
	 * @testdox A valid submission inserts a comment with rating + verified meta.
	 */
	public function test_inserts_review_with_meta(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Excellent product, highly recommended.',
				),
			),
		);

		$response = $this->dispatch();
		$this->assertTrue( $response['success'] );
		$this->assertIsArray( $response['data'] );
		$this->assertArrayHasKey( 'results', $response['data'] );
		$results = $response['data']['results'];
		$this->assertCount( 1, $results );
		$row = reset( $results );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertArrayHasKey( 'comment_id', $row );

		$comment = get_comment( $row['comment_id'] );
		$this->assertNotNull( $comment );
		$this->assertSame( (int) $product_id, (int) $comment->comment_post_ID );
		$this->assertSame( 'review', $comment->comment_type );
		$this->assertSame( '5', get_comment_meta( $row['comment_id'], 'rating', true ) );
		$this->assertSame( '1', get_comment_meta( $row['comment_id'], 'verified', true ) );
		// Simple products store variation_id `0`. Summary meta is omitted entirely (empty string would be misleading).
		$this->assertSame( '0', get_comment_meta( $row['comment_id'], ItemEligibility::VARIATION_META_KEY, true ) );
		$this->assertSame( '', get_comment_meta( $row['comment_id'], ItemEligibility::VARIATION_SUMMARY_META_KEY, true ) );
	}

	/**
	 * @testdox Two variations of one parent product each produce their own review with variation meta.
	 */
	public function test_writes_per_variation_meta_for_variable_product_rows(): void {
		$variable      = WC_Helper_Product::create_variation_product();
		$variation_ids = $variable->get_children();
		$variation_a   = wc_get_product( $variation_ids[0] );
		$variation_b   = wc_get_product( $variation_ids[1] );

		$order = $this->make_empty_order();
		$order->set_billing_email( 'shopper@example.test' );
		$order->add_product( $variation_a, 1 );
		$order->add_product( $variation_b, 1 );
		$order->save();

		$items  = array_values( $order->get_items() );
		$item_a = $items[0];
		$item_b = $items[1];

		// The page template posts each row's product_id as the *variation* id
		// (it reads `$product->get_id()` on the WC_Product_Variation), so the
		// test mirrors that to exercise the same path SubmissionHandler runs
		// in production.
		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $variation_a->get_id(),
					'order_item_id' => $item_a->get_id(),
					'rating'        => 5,
					'text'          => 'Loved variation A.',
				),
				array(
					'product_id'    => $variation_b->get_id(),
					'order_item_id' => $item_b->get_id(),
					'rating'        => 3,
					'text'          => 'Variation B was just OK.',
				),
			),
		);

		$response = $this->dispatch();
		$this->assertTrue( $response['success'] );
		$results = $response['data']['results'];
		$this->assertCount( 2, $results );

		$rows         = array_values( $results );
		$comment_a_id = (int) $rows[0]['comment_id'];
		$comment_b_id = (int) $rows[1]['comment_id'];
		$this->assertNotSame( $comment_a_id, $comment_b_id, 'Each variation row should produce its own comment.' );

		// Result rows canonicalise product_id to the parent and surface the variation_id separately.
		$this->assertSame( (int) $variable->get_id(), (int) $rows[0]['product_id'] );
		$this->assertSame( (int) $variable->get_id(), (int) $rows[1]['product_id'] );
		$this->assertSame( (int) $variation_a->get_id(), (int) $rows[0]['variation_id'] );
		$this->assertSame( (int) $variation_b->get_id(), (int) $rows[1]['variation_id'] );

		$this->assertSame( (string) $variation_a->get_id(), get_comment_meta( $comment_a_id, ItemEligibility::VARIATION_META_KEY, true ) );
		$this->assertSame( (string) $variation_b->get_id(), get_comment_meta( $comment_b_id, ItemEligibility::VARIATION_META_KEY, true ) );

		// Exact snapshot text — derived the same way the production helper builds it.
		$expected_a = ItemEligibility::format_variation_summary( $item_a );
		$expected_b = ItemEligibility::format_variation_summary( $item_b );
		$this->assertNotSame( '', $expected_a, 'Test setup precondition: variation A produces a non-empty summary.' );
		$this->assertNotSame( '', $expected_b, 'Test setup precondition: variation B produces a non-empty summary.' );
		$this->assertSame(
			$expected_a,
			get_comment_meta( $comment_a_id, ItemEligibility::VARIATION_SUMMARY_META_KEY, true )
		);
		$this->assertSame(
			$expected_b,
			get_comment_meta( $comment_b_id, ItemEligibility::VARIATION_SUMMARY_META_KEY, true )
		);
		$this->assertNotSame( $expected_a, $expected_b, 'Each variation should snapshot its own attribute summary.' );

		// Every row reviewed → order completion meta stamped.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertNotEmpty(
			$fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ),
			'When every reviewable slot has a current-order review, the order should be marked complete.'
		);
	}

	/**
	 * @testdox Empty rows are skipped silently.
	 */
	public function test_skips_empty_rows(): void {
		$built = $this->make_order( 2 );
		/** @var WC_Order $order */
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 4,
					'text'          => 'Great.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 0,
					'text'          => '',
				),
			),
		);

		$response = $this->dispatch();
		$this->assertTrue( $response['success'] );
		$results = $response['data']['results'];
		$this->assertCount( 1, $results, 'Skipped row should not appear in the results.' );
	}

	/**
	 * @testdox A review without text is refused, whether it is new or an edit that empties an existing one.
	 * @testWith [""]
	 *           ["   "]
	 *           ["<img src=x>"]
	 *
	 * @param string $text Submitted text.
	 */
	public function test_review_text_is_required( string $text ): void {
		$built   = $this->make_order( 1 );
		$order   = $built['order'];
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$new = $this->submit_review( $order, $product, $item, 5, $text );
		$this->assertSame( 'text_required', $new['error'] );
		$this->assertSame( 'Please write a review for this product.', $new['message'] );
		$this->assertCount( 0, get_comments( array( 'post_id' => $product ) ) );

		$saved = $this->submit_review( $order, $product, $item, 5, 'Great.' );
		$edit  = $this->submit_review( $order, $product, $item, 5, $text );
		$this->assertSame( 'text_required', $edit['error'] );
		$this->assertSame( 'Great.', get_comment( $saved['comment_id'] )->comment_content );
	}

	/**
	 * @testdox A stars-only review saved before text was required can be submitted again.
	 */
	public function test_existing_stars_only_review_is_still_accepted(): void {
		$built = $this->make_order( 1 );
		$saved = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great.' );
		wp_update_comment(
			array(
				'comment_ID'      => $saved['comment_id'],
				'comment_content' => '',
			)
		);

		$again = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 3, '' );

		$this->assertSame( 'ok', $again['status'] );
		$this->assertSame( $saved['comment_id'], $again['comment_id'] );
		$this->assertSame( '3', get_comment_meta( (int) $saved['comment_id'], 'rating', true ) );
	}

	/**
	 * @testdox A row without text does not stop the other rows from being saved.
	 */
	public function test_row_without_text_does_not_stop_the_others(): void {
		$built = $this->make_order( 2 );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => '',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'Good.',
				),
			)
		);

		$this->assertSame( 'text_required', $results[0]['error'] ?? null );
		$this->assertSame( 'ok', $results[1]['status'] );
		$this->assertSame( 'Good.', get_comment( (int) $results[1]['comment_id'] )->comment_content );
	}

	/**
	 * @testdox When comment_moderation is enabled, rows return pending_moderation.
	 */
	public function test_pending_moderation(): void {
		update_option( 'comment_moderation', '1' );

		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 4,
					'text'          => 'Pending text.',
				),
			),
		);

		$response = $this->dispatch();
		$results  = $response['data']['results'];
		$row      = reset( $results );
		$this->assertSame( 'pending_moderation', $row['status'] );

		$comment = get_comment( $row['comment_id'] );
		$this->assertSame( '0', $comment->comment_approved );
	}

	/**
	 * @testdox A first review waits for approval when the store requires a previously approved comment, and an edit does not publish it.
	 */
	public function test_first_review_waits_when_a_previously_approved_comment_is_required(): void {
		update_option( 'comment_previously_approved', '1' );
		$built = $this->make_order( 1 );

		$first = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great product.' );
		$edit  = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great product, still.' );

		$this->assertSame( 'pending_moderation', $first['status'] );
		$this->assertSame( 'pending_moderation', $edit['status'] );
		$this->assertSame( 'unapproved', wp_get_comment_status( $first['comment_id'] ) );
	}

	/**
	 * @testdox A customer with an approved review is published right away, and stays published after an edit.
	 */
	public function test_customer_with_an_approved_review_is_published(): void {
		update_option( 'comment_previously_approved', '1' );
		$previous = $this->make_order( 1 );
		$earlier  = $this->submit_review( $previous['order'], $previous['product_ids'][0], $previous['item_ids'][0], 5, 'First order.' );
		wp_set_comment_status( $earlier['comment_id'], 'approve' );
		$built = $this->make_order( 1 );

		$review = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Second order.' );
		$edit   = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Second order, edited.' );

		$this->assertSame( 'ok', $review['status'] );
		$this->assertSame( 'ok', $edit['status'] );
	}

	/**
	 * @testdox Editing a published guest review keeps it published when the email belongs to an account.
	 */
	public function test_edit_of_a_published_review_with_an_account_email_stays_published(): void {
		update_option( 'comment_previously_approved', '1' );
		$built = $this->make_order( 1 );
		self::factory()->user->create( array( 'user_email' => $built['order']->get_billing_email() ) );
		$first = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great prodct.' );
		wp_set_comment_status( $first['comment_id'], 'approve' );

		$edit = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great product.' );

		$this->assertSame( 'pending_moderation', $first['status'] );
		$this->assertSame( 'ok', $edit['status'] );
	}

	/**
	 * @testdox A review with more links than comment_max_links is held for moderation, like an ordinary comment.
	 */
	public function test_link_count_over_limit_is_held(): void {
		update_option( 'comment_max_links', 2 );

		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Great deal, see <a href="https://spam.test/a">here</a> and <a href="https://spam.test/b">here</a>.',
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$this->assertSame( 'pending_moderation', $row['status'] );

		$comment = get_comment( $row['comment_id'] );
		$this->assertSame( '0', $comment->comment_approved );
	}

	/**
	 * @testdox A review matching a moderation keyword is held for moderation, like an ordinary comment.
	 */
	public function test_moderation_keyword_match_is_held(): void {
		update_option( 'moderation_keys', "casino\nviagra" );

		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Won big at the casino thanks to this product!',
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$this->assertSame( 'pending_moderation', $row['status'] );

		$comment = get_comment( $row['comment_id'] );
		$this->assertSame( '0', $comment->comment_approved );
	}

	/**
	 * A second submission after a moderator's spam/trash verdict cannot auto-approve, whether the
	 * spammed review has a normal VARIATION_META_KEY value or predates that meta key entirely.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $with_variation_meta False simulates a review written before 10.9.0, with no VARIATION_META_KEY row.
	 */
	public function test_resubmit_after_spam_verdict_cannot_autoapprove( bool $with_variation_meta ): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $product_id,
				'comment_author'       => 'Jane Doe',
				'comment_author_email' => $order->get_billing_email(),
				'comment_content'      => 'Original review text.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );
		if ( $with_variation_meta ) {
			add_comment_meta( $comment_id, ItemEligibility::VARIATION_META_KEY, '0', true );
		}
		wp_spam_comment( $comment_id );
		ItemEligibility::reset_cache();

		// The customer resubmits the same row.
		$_POST    = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Trying again with clean text.',
				),
			),
		);
		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );

		$this->assertSame( 'error', $row['status'] );
		$this->assertSame( 'spam', wp_get_comment_status( $comment_id ), 'Moderator decision must stick; a second submission must not auto-approve.' );
	}

	/**
	 * A spam verdict recorded against one variation's explicit meta value is scoped to that variation and
	 * doesn't block a sibling. A verdict on a review predating VARIATION_META_KEY (pre-10.9.0) has no
	 * per-variation identity to scope to, so it blocks the whole product on that order instead.
	 *
	 * @testWith [true, "A", "error"]
	 *           [true, "B", "ok"]
	 *           [false, "A", "error"]
	 *           [false, "B", "error"]
	 *
	 * @param bool   $with_variation_meta False simulates a review written before 10.9.0, with no VARIATION_META_KEY row.
	 * @param string $resubmit Which variation, "A" or "B", resubmits a review.
	 * @param string $expected_status Expected row status for that resubmission.
	 */
	public function test_resubmit_after_spam_verdict_is_scoped_to_its_variation( bool $with_variation_meta, string $resubmit, string $expected_status ): void {
		$variable      = WC_Helper_Product::create_variation_product();
		$variation_ids = $variable->get_children();
		$variation_a   = wc_get_product( $variation_ids[0] );
		$variation_b   = wc_get_product( $variation_ids[1] );

		$order = $this->make_empty_order();
		$order->add_product( $variation_a, 1 );
		$order->add_product( $variation_b, 1 );
		$order->save();

		$items  = array_values( $order->get_items() );
		$item_a = $items[0];
		$item_b = $items[1];

		// A moderator marks variation A's review as spam.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'      => $variable->get_id(),
				'comment_author'       => 'Jane Doe',
				'comment_author_email' => $order->get_billing_email(),
				'comment_content'      => 'Original review text.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );
		if ( $with_variation_meta ) {
			add_comment_meta( $comment_id, ItemEligibility::VARIATION_META_KEY, (int) $variation_a->get_id(), true );
		}
		wp_spam_comment( $comment_id );
		ItemEligibility::reset_cache();

		$target = 'A' === $resubmit ? $variation_a : $variation_b;
		$item   = 'A' === $resubmit ? $item_a : $item_b;

		$_POST    = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $target->get_id(),
					'order_item_id' => $item->get_id(),
					'rating'        => 5,
					'text'          => 'Trying again.',
				),
			),
		);
		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );

		$this->assertSame( $expected_status, $row['status'] );
	}

	/**
	 * @testdox Rows referencing a product not on the order fail per-row, others succeed.
	 */
	public function test_per_row_isolation(): void {
		$built = $this->make_order( 1 );
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Great.',
				),
				array(
					'product_id'    => 999999,
					'order_item_id' => 999999,
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$results  = $response['data']['results'];

		$this->assertCount( 2, $results );
		$ok_count    = 0;
		$error_count = 0;
		foreach ( $results as $row ) {
			if ( 'ok' === $row['status'] ) {
				++$ok_count;
			} elseif ( 'error' === $row['status'] ) {
				++$error_count;
			}
		}
		$this->assertSame( 1, $ok_count );
		$this->assertSame( 1, $error_count );
	}

	/**
	 * @testdox Editing text while ratings are turned off keeps the stored rating.
	 */
	public function test_editing_with_ratings_off_keeps_the_stored_rating(): void {
		$built = $this->make_order( 1 );
		$this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Works well.' );
		update_option( 'woocommerce_enable_review_rating', 'no' );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 0, 'Still works well.' );

		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( '4', get_comment_meta( (int) $row['comment_id'], 'rating', true ) );
	}

	/**
	 * @testdox The store's rating settings decide what a row needs: $_dataName.
	 *
	 * @dataProvider provide_rating_settings
	 *
	 * @param string $enabled         Whether ratings are enabled.
	 * @param string $required        Whether ratings are required.
	 * @param int    $rating          Submitted rating, 0 for none.
	 * @param string $text            Submitted text.
	 * @param string $expected        Expected status or error, empty when the row is skipped.
	 * @param string $expected_rating Expected stored rating.
	 */
	public function test_follows_rating_settings( string $enabled, string $required, int $rating, string $text, string $expected, string $expected_rating = '' ): void {
		update_option( 'woocommerce_enable_review_rating', $enabled );
		update_option( 'woocommerce_review_rating_required', $required );
		$built = $this->make_order( 1 );

		$_POST   = array(
			'order_id' => $built['order']->get_id(),
			'key'      => $built['order']->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => $rating,
					'text'          => $text,
				),
			),
		);
		$results = $this->dispatch()['data']['results'];

		$this->assertSame( $expected, $results[0]['error'] ?? $results[0]['status'] ?? '' );
		if ( isset( $results[0]['error'] ) ) {
			$this->assertNotEmpty( $results[0]['message'] ?? '' );
		}
		if ( 'ok' === $expected ) {
			$this->assertSame( $expected_rating, get_comment_meta( (int) $results[0]['comment_id'], 'rating', true ) );
		}
	}

	/**
	 * @return array<string, array{string, string, int, string, string, 5?: string}>
	 */
	public function provide_rating_settings(): array {
		return array(
			'off, stars are ignored'   => array( 'no', 'yes', 5, 'Works well.', 'ok', '' ),
			'off, stars alone'         => array( 'no', 'yes', 5, '', 'text_required' ),
			'optional, text alone'     => array( 'yes', 'no', 0, 'Works well.', 'ok', '' ),
			'optional, text and stars' => array( 'yes', 'no', 4, 'Works well.', 'ok', '4' ),
			'optional, only markup'    => array( 'yes', 'no', 0, '<script></script>', 'text_required' ),
			'optional, stars alone'    => array( 'yes', 'no', 4, '', 'text_required' ),
			'required, text alone'     => array( 'yes', 'yes', 0, 'Works well.', 'rating_required' ),
			'required, empty row'      => array( 'yes', 'yes', 0, '', '' ),
			'required, text and stars' => array( 'yes', 'yes', 4, 'Works well.', 'ok', '4' ),
		);
	}

	/**
	 * @testdox Out-of-range ratings surface as a per-row error (invalid_rating).
	 */
	public function test_invalid_rating_returns_error(): void {
		$built = $this->make_order( 1 );
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 7,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$row      = $response['data']['results'][0];

		$this->assertSame( 'error', $row['status'] );
		$this->assertSame( 'invalid_rating', $row['error'] );
	}

	/**
	 * @testdox Submitting a product_id that doesn't match the order item surfaces product_mismatch.
	 */
	public function test_product_mismatch_returns_error(): void {
		$built = $this->make_order( 1 );
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0] + 99999,
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 4,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$row      = $response['data']['results'][0];

		$this->assertSame( 'error', $row['status'] );
		$this->assertSame( 'product_mismatch', $row['error'] );
	}

	/**
	 * @testdox Order completed-at meta is set when every item has been reviewed.
	 */
	public function test_marks_order_complete_when_every_item_reviewed(): void {
		$built = $this->make_order( 2 );
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Great.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$this->assertTrue( $response['success'] );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertNotEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox Order completed-at meta is NOT set when some items are still unreviewed.
	 */
	public function test_does_not_mark_complete_when_one_item_unreviewed(): void {
		$built = $this->make_order( 2 );
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Great.',
				),
				// Second product intentionally omitted.
			),
		);

		$this->dispatch();

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox Completion stamping ignores reviews tagged to a different order, even on the same parent product.
	 *
	 * Per-order scope guards against an older review from a previous order
	 * inflating the current order's review count. Two variation rows on the
	 * current order require two current-order reviews; an older review of
	 * the same parent must not count toward that quota.
	 */
	public function test_does_not_mark_complete_when_prior_order_review_exists_for_same_parent(): void {
		$variable      = WC_Helper_Product::create_variation_product();
		$variation_ids = $variable->get_children();
		$variation_a   = wc_get_product( $variation_ids[0] );
		$variation_b   = wc_get_product( $variation_ids[1] );
		$other_order   = $this->make_empty_order();

		// Pre-existing approved review from an older order, same parent, variation B.
		$prior_comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $variable->get_id(),
				'comment_author'       => 'Jane',
				'comment_author_email' => 'jane@example.test',
				'comment_content'      => 'Reviewed previously.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $prior_comment_id, 'rating', 4, true );
		add_comment_meta( $prior_comment_id, ItemEligibility::ORDER_META_KEY, (int) $other_order->get_id(), true );
		add_comment_meta( $prior_comment_id, ItemEligibility::VARIATION_META_KEY, (int) $variation_b->get_id(), true );

		$order = $this->make_empty_order();
		$order->add_product( $variation_a, 1 );
		$order->add_product( $variation_b, 1 );
		$order->save();

		$items  = array_values( $order->get_items() );
		$item_a = $items[0];

		// Customer reviews variation A on the CURRENT order. Variation B stays unreviewed.
		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $variable->get_id(),
					'order_item_id' => $item_a->get_id(),
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$this->dispatch();

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty(
			$fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ),
			'Older-order reviews on the same parent product must not inflate the current order\'s per-slot count; variation B is still unreviewed.'
		);
	}

	/**
	 * @testdox Duplicate comments for the same variation row do not satisfy a sibling row's quota.
	 *
	 * Guards the per-slot completion count against a double-submit (concurrent
	 * AJAX or client retry) writing two comments for the same variation: the
	 * sibling variation row should still be considered unreviewed.
	 */
	public function test_duplicate_comments_for_same_slot_do_not_complete_siblings(): void {
		$variable      = WC_Helper_Product::create_variation_product();
		$variation_ids = $variable->get_children();
		$variation_a   = wc_get_product( $variation_ids[0] );
		$variation_b   = wc_get_product( $variation_ids[1] );

		$order = $this->make_empty_order();
		$order->add_product( $variation_a, 1 );
		$order->add_product( $variation_b, 1 );
		$order->save();

		$order_id = (int) $order->get_id();

		// Simulate a double-submit by writing two approved comments tagged with variation A.
		foreach ( array( 'First click.', 'Retry click.' ) as $body ) {
			$cid = (int) wp_insert_comment(
				array(
					'comment_post_ID'      => $variable->get_id(),
					'comment_author'       => 'Jane',
					'comment_author_email' => 'jane@example.test',
					'comment_content'      => $body,
					'comment_type'         => 'review',
					'comment_approved'     => 1,
				)
			);
			add_comment_meta( $cid, 'rating', 5, true );
			add_comment_meta( $cid, ItemEligibility::ORDER_META_KEY, $order_id, true );
			add_comment_meta( $cid, ItemEligibility::VARIATION_META_KEY, (int) $variation_a->get_id(), true );
		}

		// Trigger completion evaluation via an empty submission.
		$_POST = array(
			'order_id' => $order_id,
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(),
		);

		$this->dispatch();

		$fresh = wc_get_order( $order_id );
		$this->assertEmpty(
			$fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ),
			'Two comments for variation A must not fill variation B\'s slot.'
		);
	}

	/**
	 * @testdox A successful submission fires the woocommerce_review_order_submitted action with order + per-row results.
	 */
	public function test_fires_review_order_submitted_action(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$captured = array(
			'order'   => null,
			'results' => null,
			'calls'   => 0,
		);

		add_action(
			'woocommerce_review_order_submitted',
			static function ( $order_arg, $results_arg ) use ( &$captured ) {
				$captured['order']   = $order_arg;
				$captured['results'] = $results_arg;
				++$captured['calls'];
			},
			10,
			2
		);

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 4,
					'text'          => 'Great.',
				),
			),
		);

		$this->dispatch();

		$this->assertSame( 1, $captured['calls'], 'Action should fire exactly once per submission.' );
		$this->assertInstanceOf( WC_Order::class, $captured['order'] );
		$this->assertSame( $order->get_id(), $captured['order']->get_id() );
		$this->assertIsArray( $captured['results'] );
		$this->assertCount( 1, $captured['results'] );
		$row = reset( $captured['results'] );
		$this->assertSame( 'ok', $row['status'] );
	}

	/**
	 * @testdox Submissions are rejected when the order's status is no longer eligible.
	 */
	public function test_rejects_when_order_status_ineligible(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Order not found.', $response['message'] );
		$this->assertSame(
			0,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			),
			'A refusal must not store anything.'
		);
	}

	/**
	 * @testdox Resubmitting for the same order updates the existing review in place (no duplicate row).
	 */
	public function test_resubmit_for_same_order_updates_existing_review(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// First submission inserts the comment with the order-id meta.
		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 3,
					'text'          => 'First take.',
				),
			),
		);
		$first      = $this->dispatch();
		$first_row  = reset( $first['data']['results'] );
		$comment_id = (int) $first_row['comment_id'];
		$this->assertGreaterThan( 0, $comment_id );

		// Second submission edits the same row.
		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'On reflection — outstanding.',
				),
			),
		);
		$second     = $this->dispatch();
		$second_row = reset( $second['data']['results'] );

		$this->assertSame( 'ok', $second_row['status'] );
		$this->assertSame( $comment_id, (int) $second_row['comment_id'], 'Re-submit must update the existing comment, not create a new one.' );

		$updated = get_comment( $comment_id );
		$this->assertSame( 'On reflection — outstanding.', $updated->comment_content );
		$this->assertSame( '5', get_comment_meta( $comment_id, 'rating', true ) );

		$total = (int) get_comments(
			array(
				'post_id'      => $product_id,
				'author_email' => $order->get_billing_email(),
				'type'         => 'review',
				'count'        => true,
				'status'       => 'all',
			)
		);
		$this->assertSame( 1, $total, 'No duplicate comment may exist after an edit-resubmit.' );
	}

	/**
	 * @testdox A review left for a previous order does not block re-reviewing the same product on a new order.
	 */
	public function test_review_from_previous_order_does_not_block_new_review(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// Simulate a review from a different order: same email + product, different
		// _review_order_id meta so the scoping doesn't surface it for this order.
		$older_comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $product_id,
				'comment_author'       => 'Jane Doe',
				'comment_author_email' => $order->get_billing_email(),
				'comment_content'      => 'First time round.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $older_comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id() + 999, true );

		$_POST    = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Second purchase, even better.',
				),
			),
		);
		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );

		$this->assertSame( 'ok', $row['status'] );
		$this->assertNotSame( $older_comment_id, (int) $row['comment_id'], 'New order must produce a fresh comment, not edit the previous order\'s review.' );

		// Two comments exist now: the legacy one and the new one for this order.
		$total = (int) get_comments(
			array(
				'post_id'      => $product_id,
				'author_email' => $order->get_billing_email(),
				'type'         => 'review',
				'count'        => true,
				'status'       => 'all',
			)
		);
		$this->assertSame( 2, $total );
	}

	/**
	 * @testdox A row whose product has comments closed is rejected with reviews_not_open.
	 */
	public function test_rejects_row_when_reviews_disabled_on_product(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		wp_update_post(
			array(
				'ID'             => $product_id,
				'comment_status' => 'closed',
			)
		);

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$results  = $response['data']['results'];
		$row      = reset( $results );
		$this->assertSame( 'error', $row['status'] );
		$this->assertSame( 'reviews_not_open', $row['error'] );

		$total = (int) get_comments(
			array(
				'post_id'      => $product_id,
				'author_email' => $order->get_billing_email(),
				'type'         => 'review',
				'count'        => true,
				'status'       => 'all',
			)
		);
		$this->assertSame( 0, $total );
	}

	/**
	 * @testdox Insert strips markup outside the comment allow-list.
	 */
	public function test_insert_strips_disallowed_markup(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => '<a href="https://example.test" data-wp-bind--href="state.url" style="position:fixed;inset:0">Nice</a><strong>Good</strong><script>alert(1)</script>',
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$comment  = get_comment( $row['comment_id'] );

		$this->assertStringContainsString( '<strong>Good</strong>', $comment->comment_content );
		$this->assertStringContainsString( 'href="https://example.test"', $comment->comment_content );
		$this->assertStringNotContainsString( 'data-wp-bind', $comment->comment_content );
		$this->assertStringNotContainsString( 'style=', $comment->comment_content );
		$this->assertStringNotContainsString( '<script', $comment->comment_content );
		$this->assertSame( '', $comment->comment_author_url );
	}

	/**
	 * @testdox Insert strips disallowed markup even when the site has removed the kses filters.
	 */
	public function test_insert_strips_disallowed_markup_with_kses_filters_removed(): void {
		kses_remove_filters();

		try {
			$built      = $this->make_order( 1 );
			$order      = $built['order'];
			$product_id = $built['product_ids'][0];
			$item_id    = $built['item_ids'][0];

			$_POST = array(
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
				'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
				'reviews'  => array(
					array(
						'product_id'    => $product_id,
						'order_item_id' => $item_id,
						'rating'        => 5,
						'text'          => '<a href="https://example.test" data-wp-bind--href="state.url" style="position:fixed;inset:0">Nice</a><strong>Good</strong><script>alert(1)</script>',
					),
				),
			);

			$response = $this->dispatch();
			$row      = reset( $response['data']['results'] );
			$comment  = get_comment( $row['comment_id'] );

			$this->assertStringNotContainsString( 'data-wp-bind', $comment->comment_content );
			$this->assertStringNotContainsString( 'style=', $comment->comment_content );
			$this->assertStringNotContainsString( '<script', $comment->comment_content );
		} finally {
			kses_init_filters();
		}
	}

	/**
	 * @testdox Guest billing name with markup is stripped from the stored comment author.
	 */
	public function test_insert_strips_markup_from_guest_billing_name(): void {
		$order = new WC_Order();
		$order->set_billing_first_name( '<img src=x onerror=alert(1)>Jane' );
		$order->set_billing_last_name( '' );
		$order->set_billing_email( 'jane@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$product = WC_Helper_Product::create_simple_product();
		$order->add_product( $product, 1 );
		$order->save();

		$items   = array_values( $order->get_items() );
		$item_id = $items[0]->get_id();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product->get_id(),
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Nice.',
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$comment  = get_comment( $row['comment_id'] );

		$this->assertStringNotContainsString( '<img', $comment->comment_author );
		$this->assertStringNotContainsString( 'onerror', $comment->comment_author );
		$this->assertStringContainsString( 'Jane', $comment->comment_author );
	}

	/**
	 * @testdox A guest billing name consisting only of markup falls back to the anonymous author label.
	 */
	public function test_insert_falls_back_to_anonymous_when_name_is_only_markup(): void {
		$order = new WC_Order();
		$order->set_billing_first_name( '<img src=x onerror=alert(1)>' );
		$order->set_billing_last_name( '' );
		$order->set_billing_email( 'jane@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$product = WC_Helper_Product::create_simple_product();
		$order->add_product( $product, 1 );
		$order->save();

		$items   = array_values( $order->get_items() );
		$item_id = $items[0]->get_id();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product->get_id(),
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Nice.',
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$comment  = get_comment( $row['comment_id'] );

		$this->assertSame( __( 'Anonymous', 'woocommerce' ), $comment->comment_author );
	}

	/**
	 * @testdox Billing email with an ampersand round-trips verbatim and a resubmit reuses the same comment.
	 */
	public function test_insert_preserves_ampersand_in_billing_email_and_resubmit_reuses_comment(): void {
		$order = new WC_Order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'a&b@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$product = WC_Helper_Product::create_simple_product();
		$order->add_product( $product, 1 );
		$order->save();

		$items   = array_values( $order->get_items() );
		$item_id = $items[0]->get_id();

		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product->get_id(),
					'order_item_id' => $item_id,
					'rating'        => 4,
					'text'          => 'First take.',
				),
			),
		);
		$first      = $this->dispatch();
		$first_row  = reset( $first['data']['results'] );
		$comment_id = (int) $first_row['comment_id'];

		$comment = get_comment( $comment_id );
		$this->assertSame( 'a&b@example.test', $comment->comment_author_email );

		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product->get_id(),
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Second take.',
				),
			),
		);
		$second     = $this->dispatch();
		$second_row = reset( $second['data']['results'] );

		$this->assertSame( $comment_id, (int) $second_row['comment_id'], 'Resubmit must reuse the same comment.' );
	}

	/**
	 * @testdox A moderator's trash verdict still blocks resubmission after the shopper has edited the review.
	 * @testWith ["a+b@example.test"]
	 *           ["a&b@example.test"]
	 *           ["o'neil&b@example.test"]
	 *
	 * @param string $email Billing email to run the flow with.
	 */
	public function test_trash_verdict_survives_an_edit( string $email ): void {
		$built   = $this->make_order_with_email( $email );
		$order   = $built['order'];
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first = $this->submit_review( $order, $product, $item, 4, 'First take.' );

		// The edit is the step that used to re-encode the stored address.
		$second = $this->submit_review( $order, $product, $item, 5, 'Second take.' );
		$this->assertSame( (int) $first['comment_id'], (int) $second['comment_id'], 'The edit must reuse the row.' );

		wp_trash_comment( (int) $first['comment_id'] );

		$third = $this->submit_review( $order, $product, $item, 5, 'Third take.' );

		$this->assertSame( 'error', $third['status'], 'A trashed review must block resubmission.' );
		$this->assertSame( 'update_failed', $third['error'] );
		$this->assertCount(
			1,
			get_comments(
				array(
					'post_id' => $product,
					'type'    => 'review',
					'status'  => 'any',
				)
			),
			'The refusal must not leave a second review behind.'
		);
	}

	/**
	 * @testdox Editing a review leaves an ampersand in the stored author email unencoded.
	 */
	public function test_edit_does_not_encode_the_stored_author_email(): void {
		$built   = $this->make_order_with_email( 'a&b@example.test' );
		$order   = $built['order'];
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first = $this->submit_review( $order, $product, $item, 4, 'First take.' );
		$this->submit_review( $order, $product, $item, 5, 'Second take.' );

		$comment = get_comment( (int) $first['comment_id'] );

		$this->assertSame( 'a&b@example.test', $comment->comment_author_email );
	}

	/**
	 * @testdox A trashed review is found whatever the stored author email says.
	 */
	public function test_trash_verdict_is_found_whatever_the_stored_email(): void {
		global $wpdb;

		$stored = 'drifted-past-recognition@example.test';

		$built   = $this->make_order_with_email( 'a&b@example.test' );
		$order   = $built['order'];
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first      = $this->submit_review( $order, $product, $item, 4, 'First take.' );
		$comment_id = (int) $first['comment_id'];

		// Stand in for a row another wp_update_comment() caller has drifted. Each write adds
		// another step, so the lookups key on the order instead of chasing the address.
		$wpdb->update(
			$wpdb->comments,
			array( 'comment_author_email' => $stored ),
			array( 'comment_ID' => $comment_id )
		);
		clean_comment_cache( $comment_id );
		$this->assertSame(
			$stored,
			get_comment( $comment_id )->comment_author_email,
			'The simulated drifted row must actually be encoded, or this proves nothing.'
		);

		wp_trash_comment( $comment_id );

		$second = $this->submit_review( $order, $product, $item, 5, 'Second take.' );

		$this->assertSame( 'error', $second['status'], 'A drifted row must still be found.' );
		$this->assertSame( 'update_failed', $second['error'] );
		$this->assertCount(
			1,
			get_comments(
				array(
					'post_id' => $product,
					'type'    => 'review',
					'status'  => 'any',
				)
			),
			'The refusal must not leave a second review behind.'
		);
	}

	/**
	 * @testdox A trashed review still blocks resubmission on an order with no billing email.
	 */
	public function test_trash_verdict_holds_for_an_order_without_a_billing_email(): void {
		// Built without an address rather than by clearing one: WC_Order keeps the stored
		// value when an existing billing email is set back to an empty string.
		$order = new WC_Order();
		$order->set_billing_first_name( 'Phone' );
		$order->set_billing_last_name( 'Order' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$wc_product = WC_Helper_Product::create_simple_product();
		$order->add_product( $wc_product, 1 );
		$order->save();

		$items   = array_values( $order->get_items() );
		$product = $wc_product->get_id();
		$item    = $items[0]->get_id();

		$this->assertSame(
			'',
			wc_get_order( $order->get_id() )->get_billing_email(),
			'The order must really have no billing email, or this proves nothing.'
		);

		$first = $this->submit_review( $order, $product, $item, 4, 'First take.' );
		wp_trash_comment( (int) $first['comment_id'] );

		$second = $this->submit_review( $order, $product, $item, 5, 'Second take.' );

		$this->assertSame( 'error', $second['status'], 'The guard must not depend on a billing email.' );
		$this->assertSame( 'update_failed', $second['error'] );
		$this->assertCount(
			1,
			get_comments(
				array(
					'post_id' => $product,
					'type'    => 'review',
					'status'  => 'any',
				)
			),
			'The refusal must not leave a second review behind.'
		);
	}

	/**
	 * @testdox Editing a review leaves another comment's author email alone.
	 */
	public function test_edit_does_not_rewrite_another_comments_author_email(): void {
		$built   = $this->make_order_with_email( 'a&b@example.test' );
		$order   = $built['order'];
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$this->submit_review( $order, $product, $item, 4, 'First take.' );

		$bystander_id = (int) self::factory()->comment->create(
			array(
				'comment_post_ID'      => $product,
				'comment_author_email' => 'bystander@example.test',
			)
		);

		// Stand in for a plugin that updates a different comment from inside this update.
		$meddle = function ( $data, $comment ) use ( $bystander_id ) {
			if ( (int) $comment['comment_ID'] !== $bystander_id ) {
				wp_update_comment(
					array(
						'comment_ID'      => $bystander_id,
						'comment_content' => 'Touched.',
					)
				);
			}

			return $data;
		};
		add_filter( 'wp_update_comment_data', $meddle, 10, 2 );
		try {
			$this->submit_review( $order, $product, $item, 5, 'Second take.' );
		} finally {
			remove_filter( 'wp_update_comment_data', $meddle, 10 );
		}

		$this->assertSame(
			'Touched.',
			get_comment( $bystander_id )->comment_content,
			'The nested update must actually have run, or this proves nothing.'
		);
		$this->assertSame(
			'bystander@example.test',
			get_comment( $bystander_id )->comment_author_email,
			'The override must apply to the review being edited, not to every comment update.'
		);
	}

	/**
	 * @testdox A logged-in admin who owns the order resubmitting disallowed markup gets it stripped on update too.
	 */
	public function test_resubmit_by_owning_admin_strips_disallowed_markup_on_update(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];
		$order->set_customer_id( $admin_id );
		$order->save();

		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 3,
					'text'          => 'Plain text first.',
				),
			),
		);
		$first      = $this->dispatch();
		$first_row  = reset( $first['data']['results'] );
		$comment_id = (int) $first_row['comment_id'];

		$_POST      = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => '<span data-wp-bind--href="state.url" style="position:fixed">Updated</span>',
				),
			),
		);
		$second     = $this->dispatch();
		$second_row = reset( $second['data']['results'] );

		$this->assertSame( $comment_id, (int) $second_row['comment_id'] );

		$comment = get_comment( $comment_id );
		$this->assertStringNotContainsString( 'data-wp-bind', $comment->comment_content );
		$this->assertStringNotContainsString( 'style=', $comment->comment_content );

		wp_set_current_user( 0 );
	}

	/**
	 * @testdox Quotes and backslashes in review text round-trip verbatim.
	 */
	public function test_insert_preserves_quotes_and_backslashes(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// $_POST is normally already magic-quoted by wp_magic_quotes() before the
		// handler unslashes it; simulate that here so a literal backslash survives.
		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => wp_slash( 'It\'s "great" \o/' ),
				),
			),
		);

		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$comment  = get_comment( $row['comment_id'] );

		$this->assertSame( 'It\'s "great" \o/', $comment->comment_content );
	}

	/**
	 * @testdox A row for a fully-refunded line item is rejected via the eligible-items filter.
	 */
	public function test_rejects_row_for_fully_refunded_item(): void {
		$built      = $this->make_order( 1 );
		$order      = $built['order'];
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// Stand in for the round-1 default callback that would normally
		// drop fully-refunded items. The handler uses the same filter, so
		// dropping the item here mirrors what the WC default does.
		add_filter(
			'woocommerce_review_order_eligible_items',
			static function ( $items, $order_arg ) use ( $item_id ) {
				unset( $order_arg );
				$filtered = array();
				foreach ( $items as $key => $item ) {
					if ( $item->get_id() !== $item_id ) {
						$filtered[ $key ] = $item;
					}
				}
				return $filtered;
			},
			10,
			2
		);

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch();
		$results  = $response['data']['results'];
		$row      = reset( $results );
		$this->assertSame( 'error', $row['status'] );
		$this->assertSame( 'invalid_row', $row['error'] );

		remove_all_filters( 'woocommerce_review_order_eligible_items' );

		$total = (int) get_comments(
			array(
				'post_id'      => $product_id,
				'author_email' => $order->get_billing_email(),
				'type'         => 'review',
				'count'        => true,
				'status'       => 'all',
			)
		);
		$this->assertSame( 0, $total );
	}

	/**
	 * Submit review rows for an order and return the per-row results.
	 *
	 * @param WC_Order $order The order being reviewed.
	 * @param array    $rows  Rows with product_id, order_item_id, rating and text.
	 * @return array Result rows, in submission order.
	 */
	private function submit_rows( WC_Order $order, array $rows ): array {
		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => $rows,
		);

		$response = $this->dispatch();
		$results  = array_values( (array) ( $response['data']['results'] ?? array() ) );
		$this->assertCount( count( $rows ), $results, 'Each submitted row should produce a result.' );

		return $results;
	}

	/**
	 * Submit a single-row review for the given order item.
	 *
	 * @param WC_Order $order      The order being reviewed.
	 * @param int      $product_id Product ID of the row.
	 * @param int      $item_id    Order item ID of the row.
	 * @param int      $rating     Star rating.
	 * @param string   $text       Review text.
	 * @return array Result row for the submitted review.
	 */
	private function submit_review( WC_Order $order, int $product_id, int $item_id, int $rating, string $text ): array {
		$results = $this->submit_rows(
			$order,
			array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => $rating,
					'text'          => $text,
				),
			)
		);

		return $results[0];
	}

	/**
	 * @testdox An approved review is included in the product's average rating, rating counts and review count.
	 */
	public function test_approved_review_updates_product_rating_aggregates(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'Great.' );
		$this->assertSame( 'ok', $row['status'] );

		$product = wc_get_product( $product_id );
		$this->assertEquals( 5, (float) $product->get_average_rating() );
		$this->assertSame( array( 5 => 1 ), $product->get_rating_counts() );
		$this->assertSame( 1, $product->get_review_count() );
	}

	/**
	 * @testdox Editing an approved review's rating updates the product aggregates to the new rating.
	 * @testWith ["Great."]
	 *           ["Changed my mind."]
	 *
	 * @param string $edited_text Text sent with the edit; the original text keeps the row's moderation state.
	 */
	public function test_editing_approved_review_updates_product_rating_aggregates( string $edited_text ): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Great.' );
		$edit  = $this->submit_review( $built['order'], $product_id, $item_id, 2, $edited_text );
		$this->assertSame( 'ok', $edit['status'] );
		$this->assertSame( $first['comment_id'], $edit['comment_id'] );

		$product = wc_get_product( $product_id );
		$this->assertEquals( 2, (float) $product->get_average_rating() );
		$this->assertSame( array( 2 => 1 ), $product->get_rating_counts() );
		$this->assertSame( 1, $product->get_review_count() );
	}

	/**
	 * @testdox A review held for moderation is not counted until it is approved.
	 */
	public function test_held_review_is_counted_only_after_approval(): void {
		update_option( 'comment_moderation', '1' );

		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 4, 'Pending.' );
		$this->assertSame( 'pending_moderation', $row['status'] );
		$this->assertSame( array(), wc_get_product( $product_id )->get_rating_counts() );

		wp_set_comment_status( $row['comment_id'], 'approve' );

		$product = wc_get_product( $product_id );
		$this->assertEquals( 4, (float) $product->get_average_rating() );
		$this->assertSame( array( 4 => 1 ), $product->get_rating_counts() );
	}

	/**
	 * @testdox A held review is counted once an edit removes the text that held it.
	 */
	public function test_held_review_approved_by_edit_updates_product_rating_aggregates(): void {
		update_option( 'moderation_keys', 'hold-this' );

		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$held = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Please hold-this review.' );
		$this->assertSame( 'pending_moderation', $held['status'] );

		$edit = $this->submit_review( $built['order'], $product_id, $item_id, 3, 'Clean text now.' );
		$this->assertSame( 'ok', $edit['status'] );
		$this->assertSame( $held['comment_id'], $edit['comment_id'] );

		$product = wc_get_product( $product_id );
		$this->assertEquals( 3, (float) $product->get_average_rating() );
		$this->assertSame( array( 3 => 1 ), $product->get_rating_counts() );
		$this->assertSame( 1, $product->get_review_count() );
	}

	/**
	 * @testdox An edit does not lift a hold a moderator set with Unapprove.
	 */
	public function test_edit_does_not_lift_a_moderators_unapprove(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Never arrived. Scam shop.' );
		$this->assertSame( 'ok', $first['status'] );

		// What the Unapprove row action under Products > Reviews does.
		wp_set_comment_status( (int) $first['comment_id'], 'hold' );

		$edit = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Never arrived. Scam shop!' );

		$this->assertSame( $first['comment_id'], $edit['comment_id'], 'The edit must still reuse the row.' );
		$this->assertSame( 'pending_moderation', $edit['status'] );
		$this->assertSame(
			'unapproved',
			wp_get_comment_status( (int) $first['comment_id'] ),
			'Approving a pending review is a staff action; an edit must not do it.'
		);
		$this->assertStringContainsString(
			'Scam shop!',
			get_comment( (int) $first['comment_id'] )->comment_content,
			'The edit itself still applies; only the status is held back.'
		);
	}

	/**
	 * @testdox A disallowed-keys verdict still applies to a review a moderator put on hold.
	 */
	public function test_disallowed_edit_of_a_moderator_held_review_is_still_rejected(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Fine at first.' );
		wp_set_comment_status( (int) $first['comment_id'], 'hold' );

		update_option( 'disallowed_keys', 'casino-bonus' );
		$this->submit_review( $built['order'], $product_id, $item_id, 5, 'Try my casino-bonus link.' );

		$this->assertContains(
			wp_get_comment_status( (int) $first['comment_id'] ),
			array( 'trash', 'spam' ),
			"A moderator's hold must not shield content the disallowed list rejects."
		);
	}

	/**
	 * @testdox A hold this handler applied is still lifted by a corrected edit.
	 */
	public function test_handlers_own_hold_stays_liftable(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$this->submit_review( $built['order'], $product_id, $item_id, 5, 'Clean to start.' );

		update_option( 'moderation_keys', 'hold-this' );
		$held = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Now with hold-this in it.' );
		$this->assertSame( 'pending_moderation', $held['status'] );

		update_option( 'moderation_keys', '' );
		$clean = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Clean again.' );

		$this->assertSame( 'ok', $clean['status'], "The handler's own hold must not read as a moderator's." );
	}

	/**
	 * @testdox An Unapprove is recorded on the review; a hold the checks applied is not.
	 */
	public function test_only_a_moderators_hold_is_recorded(): void {
		$built = $this->make_order( 2 );

		$approved = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Clean enough.' );
		wp_set_comment_status( (int) $approved['comment_id'], 'hold' );

		update_option( 'moderation_keys', 'hold-this' );
		$auto = $this->submit_review( $built['order'], $built['product_ids'][1], $built['item_ids'][1], 5, 'Please hold-this one.' );

		$this->assertNotEmpty(
			get_comment_meta( (int) $approved['comment_id'], '_wc_moderator_held', true ),
			"A moderator's Unapprove must be recorded."
		);
		$this->assertEmpty(
			get_comment_meta( (int) $auto['comment_id'], '_wc_moderator_held', true ),
			'An automatic hold must stay unrecorded so an edit can lift it.'
		);
	}

	/**
	 * @testdox An ordinary comment a moderator unapproves is left alone.
	 */
	public function test_moderator_hold_is_not_recorded_on_other_comment_types(): void {
		$comment_id = (int) self::factory()->comment->create(
			array(
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_approved' => 1,
			)
		);

		wp_set_comment_status( $comment_id, 'hold' );

		$this->assertEmpty(
			get_comment_meta( $comment_id, '_wc_moderator_held', true ),
			'The listener runs for every comment on the site; it must only touch reviews.'
		);
	}

	/**
	 * @testdox A review held before this tag existed can still be lifted by an edit.
	 */
	public function test_untagged_hold_is_still_liftable(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// Stand in for a row held on a site that upgraded into this change.
		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $product_id,
				'comment_author'       => 'Jane',
				'comment_author_email' => $built['order']->get_billing_email(),
				'comment_content'      => 'Held before the tag existed.',
				'comment_type'         => 'review',
				'comment_approved'     => 0,
			)
		);
		add_comment_meta( $comment_id, 'rating', 4, true );
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $built['order']->get_id(), true );
		add_comment_meta( $comment_id, ItemEligibility::VARIATION_META_KEY, 0, true );

		$edit = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Corrected text.' );

		$this->assertSame( $comment_id, (int) $edit['comment_id'], 'The edit must reuse the existing row.' );
		$this->assertSame( 'ok', $edit['status'], 'An untagged hold predates the tag and stays liftable.' );

		// Staff acting on it afterwards is what records the hold for the future.
		wp_set_comment_status( $comment_id, 'hold' );

		$this->assertNotEmpty(
			get_comment_meta( $comment_id, '_wc_moderator_held', true ),
			'The next staff action records the hold, so a later edit cannot lift it.'
		);
	}

	/**
	 * @testdox A rejected edit does not launder away a moderator's hold.
	 */
	public function test_auto_rejected_detour_does_not_lift_a_moderators_unapprove(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Fine at first.' );
		wp_set_comment_status( (int) $first['comment_id'], 'hold' );

		// A deliberately rejected edit moves the row out of hold and tags it auto-rejected.
		update_option( 'disallowed_keys', 'casino-bonus' );
		$this->submit_review( $built['order'], $product_id, $item_id, 5, 'Try my casino-bonus link.' );

		// Clean text now reuses that rejected row, which must not come back approved.
		update_option( 'disallowed_keys', '' );
		$third = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Perfectly ordinary text.' );

		$this->assertNotSame(
			'approved',
			wp_get_comment_status( (int) $first['comment_id'] ),
			"A rejected edit must not clear the moderator's hold."
		);
		$this->assertSame( 'pending_moderation', $third['status'] );
	}

	/**
	 * @testdox Once a moderator has acted on an automatically held review, a later edit cannot approve it.
	 */
	public function test_edit_does_not_lift_an_unapprove_that_followed_an_automatic_hold(): void {
		update_option( 'moderation_keys', 'hold-this' );

		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$held = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Please hold-this review.' );
		$this->assertSame( 'pending_moderation', $held['status'] );

		// The moderator approves it, then changes their mind. The second transition
		// leaves a hold that is theirs, not one the checks applied.
		wp_set_comment_status( (int) $held['comment_id'], 'approve' );
		wp_set_comment_status( (int) $held['comment_id'], 'hold' );

		$edit = $this->submit_review( $built['order'], $product_id, $item_id, 4, 'Clean text now.' );

		$this->assertSame( 'pending_moderation', $edit['status'] );
		$this->assertSame( 'unapproved', wp_get_comment_status( (int) $held['comment_id'] ) );
	}

	/**
	 * @testdox Reviews for two variations in one submission are both included in the parent product's aggregates.
	 */
	public function test_variation_reviews_update_parent_aggregates(): void {
		$variable      = WC_Helper_Product::create_variation_product();
		$variation_ids = $variable->get_children();
		$variation_a   = wc_get_product( $variation_ids[0] );
		$variation_b   = wc_get_product( $variation_ids[1] );

		$order = $this->make_empty_order();
		$order->add_product( $variation_a, 1 );
		$order->add_product( $variation_b, 1 );
		$order->save();
		$items = array_values( $order->get_items() );

		$results = $this->submit_rows(
			$order,
			array(
				array(
					'product_id'    => $variation_a->get_id(),
					'order_item_id' => $items[0]->get_id(),
					'rating'        => 5,
					'text'          => 'Loved variation A.',
				),
				array(
					'product_id'    => $variation_b->get_id(),
					'order_item_id' => $items[1]->get_id(),
					'rating'        => 3,
					'text'          => 'Variation B was just OK.',
				),
			)
		);
		$this->assertSame( array( 'ok', 'ok' ), array_column( $results, 'status' ) );

		$parent = wc_get_product( $variable->get_id() );
		$this->assertEquals( 4, (float) $parent->get_average_rating() );
		$this->assertSame(
			array(
				3 => 1,
				5 => 1,
			),
			$parent->get_rating_counts()
		);
		$this->assertSame( 2, $parent->get_review_count() );
	}

	/**
	 * @testdox A review auto-rejected for a disallowed word is counted once a clean resubmission approves it.
	 */
	public function test_resubmission_after_auto_rejection_updates_product_rating_aggregates(): void {
		update_option( 'disallowed_keys', 'casino-bonus' );

		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$rejected = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Visit casino-bonus now.' );
		$this->assertContains( wp_get_comment_status( $rejected['comment_id'] ), array( 'spam', 'trash' ) );
		$this->assertSame( array(), wc_get_product( $product_id )->get_rating_counts() );

		$resubmitted = $this->submit_review( $built['order'], $product_id, $item_id, 4, 'Clean text this time.' );
		$this->assertSame( 'ok', $resubmitted['status'] );
		$this->assertSame( $rejected['comment_id'], $resubmitted['comment_id'] );

		$product = wc_get_product( $product_id );
		$this->assertEquals( 4, (float) $product->get_average_rating() );
		$this->assertSame( array( 4 => 1 ), $product->get_rating_counts() );
		$this->assertSame( 1, $product->get_review_count() );
	}

	/**
	 * `make_order()` is a guest order, where requires_owner_login() is false by
	 * construction, so only a registered-customer order shows the key is checked
	 * before the login requirement.
	 *
	 * @testdox A bad key on a registered customer's order is not answered with a login prompt.
	 */
	public function test_key_check_outranks_the_login_requirement(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => 'wc_order_NOPE',
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame(
			'Order not found.',
			$response['message'],
			'A login prompt here would confirm the order exists and who owns it.'
		);
	}

	/**
	 * Neither new predicate fires for a signed-in visitor, so this pre-existing
	 * check is the only thing standing between a leaked key and somebody else's
	 * order. The page side is covered by EndpointTest::test_404_when_logged_in_customer_mismatch.
	 *
	 * @testdox A signed-in visitor cannot submit against another customer's order.
	 */
	public function test_rejects_a_submission_from_a_signed_in_non_owner(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->save();

		wp_set_current_user( self::factory()->user->create() );

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'This order belongs to a different account, so you cannot review it.', $response['message'] );
		$this->assertSame(
			0,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			),
			'A refusal must not store anything.'
		);
	}

	/**
	 * The page refuses an ineligible status before it considers who is asking,
	 * so the submit handler has to answer the same way round. Otherwise a 403
	 * saying a sign-in would help confirms an order the page just 404'd.
	 *
	 * @testdox An ineligible status is reported the same way as on the page, whoever is asking.
	 */
	public function test_ineligible_status_outranks_the_login_requirement(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Order not found.', $response['message'] );
		$this->assertSame(
			0,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			),
			'A refusal must not store anything.'
		);
	}

	/**
	 * @testdox A signed-out visitor cannot submit against a registered customer's order.
	 */
	public function test_rejects_a_signed_out_submission_for_a_registered_customers_order(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Please log in to your account to review this order.', $response['message'] );
		$this->assertSame(
			0,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			),
			'A refusal must not store anything.'
		);
	}

	/**
	 * @testdox A store that requires registration to comment rejects a signed-out submission.
	 */
	public function test_rejects_a_signed_out_submission_when_the_store_requires_registration(): void {
		update_option( 'comment_registration', 1 );
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You must be logged in to post a review.', $response['message'] );
		$this->assertSame(
			0,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			),
			'A refusal must not store anything.'
		);
	}

	/**
	 * @testdox A signed-in shopper can still submit when the store requires registration.
	 */
	public function test_accepts_a_signed_in_submission_when_the_store_requires_registration(): void {
		update_option( 'comment_registration', 1 );
		wp_set_current_user( self::factory()->user->create() );
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		$response = $this->dispatch_once();

		// `handle()` answers success even when every row failed, so check a
		// review was actually stored rather than just the envelope.
		$this->assertTrue( $response['success'] );
		$this->assertSame(
			1,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			)
		);
	}

	/**
	 * @testdox Turning the known-shopper filter off does not unblock submission when an account is also required.
	 */
	public function test_known_shopper_filter_does_not_override_the_account_requirement(): void {
		update_option( 'comment_registration', 1 );
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		add_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );
		$response = $this->dispatch_once();
		remove_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You must be logged in to post a review.', $response['message'] );
	}

	/**
	 * @testdox The known-shopper filter unblocks the submit path as well as the page.
	 */
	public function test_verify_known_shoppers_filter_unblocks_the_submit_path(): void {
		$built = $this->make_order( 1 );
		/** @var WC_Order $order */
		$order = $built['order'];
		$order->set_customer_id( self::factory()->user->create() );
		$order->save();

		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => '5',
					'text'          => 'Great product.',
				),
			),
		);

		add_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );
		$response = $this->dispatch_once();
		remove_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );

		$this->assertTrue( $response['success'] );
		$this->assertSame(
			1,
			(int) get_comments(
				array(
					'post_id' => $built['product_ids'][0],
					'type'    => 'review',
					'count'   => true,
					'status'  => 'all',
				)
			)
		);
	}
}
