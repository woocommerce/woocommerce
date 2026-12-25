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
	 * One byte over the limit WordPress applies to `comment_content`, and nine
	 * under the column's own, so only the length check can refuse this text.
	 */
	private const OVER_LENGTH_LIMIT = 65526;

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
	 * @testdox Rows with no rating are skipped silently.
	 */
	public function test_skips_rows_without_rating(): void {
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
	 * @testdox A review removed by the store can be written again, and the store's settings moderate it.
	 * @testWith ["trash"]
	 *           ["spam"]
	 *           ["delete"]
	 *
	 * @param string $removal How the store removes the first review.
	 */
	public function test_removed_review_can_be_written_again( string $removal ): void {
		update_option( 'comment_previously_approved', '1' );
		$built = $this->make_order( 1 );
		$args  = array( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5 );
		$first = $this->submit_review( ...array_merge( $args, array( 'First take.' ) ) );

		if ( 'delete' === $removal ) {
			wp_delete_comment( (int) $first['comment_id'], true );
		} else {
			wp_set_comment_status( (int) $first['comment_id'], $removal );
		}

		$second = $this->submit_review( ...array_merge( $args, array( 'Second take.' ) ) );

		$this->assertSame( 'pending_moderation', $second['status'] );
		$this->assertNotSame( (int) $first['comment_id'], (int) $second['comment_id'] );
	}

	/**
	 * @testdox Editing the text of a held review does not publish it.
	 */
	public function test_edit_does_not_publish_a_held_review(): void {
		update_option( 'comment_previously_approved', '1' );
		$built = $this->make_order( 1 );
		$args  = array( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5 );
		$this->submit_review( ...array_merge( $args, array( 'First take.' ) ) );

		$edit = $this->submit_review( ...array_merge( $args, array( 'Second take.' ) ) );

		$this->assertSame( 'pending_moderation', $edit['status'] );
	}

	/**
	 * @testdox A guest can rate without text on a store that only accepts verified owners.
	 */
	public function test_guest_can_rate_on_a_verified_owners_store(): void {
		update_option( 'woocommerce_review_rating_verification_required', 'yes' );
		$built = $this->make_order( 1 );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, '' );

		$this->assertSame( 'ok', $row['status'] );
		$this->assertNotFalse(
			has_action( 'pre_comment_on_post', array( \WC_Comments::class, 'validate_product_review_verified_owners' ) ),
			'The owner check must be restored after the submission.'
		);
	}

	/**
	 * @testdox Callbacks other plugins add to the product form's pre_comment_on_post hook also run for an order review.
	 */
	public function test_pre_comment_on_post_callbacks_run_for_an_order_review(): void {
		$built    = $this->make_order( 1 );
		$seen     = array();
		$callback = function ( $post_id ) use ( &$seen ) {
			$seen[] = (int) $post_id;
		};
		add_action( 'pre_comment_on_post', $callback );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Nice.' );

		remove_action( 'pre_comment_on_post', $callback );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( array( (int) $built['product_ids'][0] ), $seen );
	}

	/**
	 * @testdox A comment a callback saves for the same product does not take the order binding.
	 *
	 * The order binding and the author address. `$_POST` still carries the review's type and rating, so
	 * a comment saved here does become a review with that rating, exactly as on the product review form.
	 *
	 * @testWith ["pre_comment_on_post", false]
	 *           ["pre_comment_on_post", true]
	 *           ["comment_post", false]
	 *           ["comment_post", true]
	 *
	 * @param string $hook      Hook the other callback saves its comment from, before or after the review.
	 * @param bool   $same_text Whether it saves the same text as the review, so the text cannot tell them apart.
	 */
	public function test_nested_comment_does_not_take_the_order_binding( string $hook, bool $same_text ): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$review     = 'My own review.';

		$nested_id = null;
		$callback  = function () use ( &$nested_id, &$callback, $hook, $product_id, $review, $same_text ) {
			// Saving a comment fires this hook again; fire once.
			remove_action( $hook, $callback );
			$nested_id = wp_new_comment(
				array(
					'comment_post_ID'      => $product_id,
					'comment_author'       => 'Another plugin',
					'comment_author_email' => 'plugin@example.test',
					'comment_author_url'   => '',
					'comment_content'      => $same_text ? $review : 'Saved while the review was being submitted.',
				),
				true
			);
		};
		add_action( $hook, $callback );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, $review );

		remove_action( $hook, $callback );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertIsInt( $nested_id, 'The callback should have saved a comment of its own.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $row['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			"The customer's own review must carry the order it belongs to."
		);
		$this->assertSame(
			'',
			get_comment_meta( $nested_id, ItemEligibility::ORDER_META_KEY, true ),
			'A comment saved alongside must not be bound to the order.'
		);

		$nested_comment = get_comment( $nested_id );
		$own_comment    = get_comment( (int) $row['comment_id'] );
		$this->assertSame(
			'plugin@example.test',
			$nested_comment->comment_author_email,
			'A comment saved alongside must keep its own author address.'
		);
		$this->assertSame(
			$built['order']->get_billing_email(),
			$own_comment->comment_author_email,
			"The customer's own review must still carry the order's billing address."
		);

		// The page resolves each row from that binding, so it has to find the customer's review.
		ItemEligibility::reset_cache();
		$items    = array_values( $built['order']->get_items() );
		$decision = ItemEligibility::decide( $items[0], $built['order'] );
		$this->assertInstanceOf( \WP_Comment::class, $decision['comment'] );
		$this->assertSame( (int) $row['comment_id'], (int) $decision['comment']->comment_ID );
	}

	/**
	 * A logger of the kind `woocommerce_logging_class` can supply, whose `error()` fails.
	 *
	 * A mock of the interface is not a `WC_Logger`, so the object `wc_get_logger()` caches is
	 * replaced on the next lookup instead of satisfying its `is_a()` check for good.
	 *
	 * @return \WC_Logger_Interface
	 */
	private function throwing_logger(): \WC_Logger_Interface {
		$logger = $this->createMock( \WC_Logger_Interface::class );
		$logger->method( 'error' )->willThrowException( new \RuntimeException( 'Logger failure.' ) );

		return $logger;
	}

	/**
	 * A callback that throws, as a misbehaving plugin's would.
	 *
	 * @return callable
	 */
	private static function thrower(): callable {
		return function () {
			throw new \RuntimeException( 'Callback failure.' );
		};
	}

	/**
	 * @testdox An address our filter holds survives a callback that re-enters the chain after kses.
	 */
	public function test_nested_run_of_the_email_chain_does_not_encode_our_address(): void {
		$built      = $this->make_order_with_email( 'a&b@example.test' );
		$product_id = $built['product_ids'][0];

		// Priority 20 runs after core's kses, which is where the outer value is already encoded and our
		// own override is all that puts it back. The guard stops the recursion without removing the
		// callback, since removing it mid-chain truncates the outer run instead.
		$done      = false;
		$run_again = function ( $email ) use ( &$done ) {
			if ( $done ) {
				return $email;
			}
			$done = true;
			apply_filters( 'pre_comment_author_email', 'plugin@example.test' );

			return $email;
		};
		add_filter( 'pre_comment_author_email', $run_again, 20 );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'Ampersand intact.' );

		remove_filter( 'pre_comment_author_email', $run_again, 20 );
		$this->assertTrue( $done, 'The fixture must have re-entered the chain.' );
		$this->assertSame(
			'a&b@example.test',
			get_comment( (int) ( $row['comment_id'] ?? 0 ) )->comment_author_email,
			'The outer address must be stored verbatim, not left encoded by the inner run.'
		);
	}

	/**
	 * @testdox A review a callback deletes while it is being saved is reported as a failed insert.
	 */
	public function test_review_deleted_during_the_save_is_reported_as_a_failed_insert(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		// Core ends on `get_comment()`, so a comment removed here makes it hand back null rather than
		// a `WP_Error`.
		$callback = function ( $comment_id ) {
			wp_delete_comment( (int) $comment_id, true );
		};
		add_action( 'comment_post', $callback );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'Gone before it landed.' );

		remove_action( 'comment_post', $callback );
		$this->assertSame( 'insert_failed', $row['error'] ?? null, 'The row must report the insert as failed.' );
		$this->assertArrayNotHasKey( 'comment_id', $row, 'A row that failed must not claim a comment.' );
	}

	/**
	 * @testdox A callback that throws on the order meta write does not cost the other rows their results.
	 */
	public function test_callback_that_throws_on_the_meta_write_does_not_cost_the_others(): void {
		$built              = $this->make_order( 2 );
		$failing_product_id = $built['product_ids'][0];

		// The order meta is written after the insert, so this callback runs outside the insert's own
		// guard. Scoped to one product, since the write runs for every row.
		$callback = function ( $check, $comment_id, $meta_key ) use ( $failing_product_id ) {
			$comment        = get_comment( (int) $comment_id );
			$is_the_binding = ItemEligibility::ORDER_META_KEY === $meta_key
				&& $comment instanceof \WP_Comment
				&& (int) $comment->comment_post_ID === $failing_product_id;
			if ( $is_the_binding ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $check;
		};
		add_filter( 'update_comment_metadata', $callback, 10, 3 );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $failing_product_id,
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'This row throws on its meta.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'This row saves.',
				),
			)
		);

		remove_filter( 'update_comment_metadata', $callback, 10 );
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $results[1]['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			"The other row's review must still carry its order."
		);
	}

	/**
	 * @testdox A logger a plugin supplies that throws is recorded in the PHP error log and does not cost the other rows their results.
	 */
	public function test_logger_that_throws_does_not_cost_the_others(): void {
		$built              = $this->make_order( 2 );
		$failing_product_id = $built['product_ids'][0];

		// The failure is reported through `wc_get_logger()`, which builds whatever class a plugin
		// names, so the report itself can fail while another failure is being handled.
		$logger  = $this->throwing_logger();
		$use_it  = function () use ( $logger ) {
			return $logger;
		};
		$thrower = function ( $comment_id, $approved, $commentdata ) use ( $failing_product_id ) {
			unset( $comment_id, $approved ); // Avoid parameter not used PHPCS errors.
			if ( (int) $commentdata['comment_post_ID'] === $failing_product_id ) {
				throw new \RuntimeException( 'Callback failure.' );
			}
		};
		add_filter( 'woocommerce_logging_class', $use_it );
		add_action( 'comment_post', $thrower, 10, 3 );

		$error_log          = tempnam( sys_get_temp_dir(), 'wc-order-reviews-error-log' );
		$previous_error_log = ini_set( 'error_log', $error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky

		try {
			$results  = $this->submit_rows(
				$built['order'],
				array(
					array(
						'product_id'    => $failing_product_id,
						'order_item_id' => $built['item_ids'][0],
						'rating'        => 5,
						'text'          => 'This row throws.',
					),
					array(
						'product_id'    => $built['product_ids'][1],
						'order_item_id' => $built['item_ids'][1],
						'rating'        => 4,
						'text'          => 'This row saves.',
					),
				)
			);
			$fallback = file_get_contents( $error_log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} finally {
			ini_set( 'error_log', $previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky
			wp_delete_file( $error_log );
		}

		remove_action( 'comment_post', $thrower, 10 );
		remove_filter( 'woocommerce_logging_class', $use_it );
		$this->assertNotSame( $logger, wc_get_logger(), 'The fake must not outlive this test in the logger cache.' );
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );

		$this->assertStringContainsString( 'Callback failure.', $fallback, 'The original failure must reach the PHP error log when the logger fails.' );
		$this->assertStringContainsString( 'Logger failure.', $fallback, 'The logging failure itself must be recorded alongside it.' );
	}

	/**
	 * @testdox A callback that throws on the auto-rejected tag does not cost the other rows their results.
	 */
	public function test_callback_that_throws_after_the_insert_does_not_cost_the_others(): void {
		$built              = $this->make_order( 2 );
		$failing_product_id = $built['product_ids'][0];

		// The spam verdict makes the handler tag the row, which happens after `insert_review()` has
		// returned and so outside the insert's own guard.
		$to_spam = function ( $approved, $comment_data ) use ( $failing_product_id ) {
			return (int) ( $comment_data['comment_post_ID'] ?? 0 ) === $failing_product_id ? 'spam' : $approved;
		};
		$thrower = function ( $check, $comment_id, $meta_key ) {
			unset( $comment_id );
			if ( '_wc_auto_rejected' === $meta_key ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $check;
		};
		add_filter( 'pre_comment_approved', $to_spam, 10, 2 );
		add_filter( 'update_comment_metadata', $thrower, 10, 3 );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $failing_product_id,
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'This row is tagged and throws.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'This row saves.',
				),
			)
		);

		remove_filter( 'update_comment_metadata', $thrower, 10 );
		remove_filter( 'pre_comment_approved', $to_spam, 10 );
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );
	}

	/**
	 * @testdox A second row for a slot whose insert threw reuses that failure instead of storing another review.
	 */
	public function test_second_row_for_a_failed_slot_does_not_store_another_review(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// `verified` is written after the insert, so the review is already stored when this throws.
		$thrower = function ( $check, $comment_id, $meta_key ) {
			unset( $comment_id ); // Avoid parameter not used PHPCS errors.
			if ( 'verified' === $meta_key ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $check;
		};
		add_filter( 'update_comment_metadata', $thrower, 10, 3 );

		// The page sends one row per slot; a tampered POST can repeat one.
		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'This row throws on its meta.',
				),
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 4,
					'text'          => 'The same slot again.',
				),
			)
		);

		remove_filter( 'update_comment_metadata', $thrower, 10 );
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
		$this->assertSame( 'insert_failed', $results[1]['error'] ?? null, 'The repeated row must report the same failure.' );
		$this->assertCount(
			1,
			get_comments(
				array(
					'post_id' => $product_id,
					'type'    => 'review',
					'status'  => 'all',
				)
			),
			'The repeated row must not store a second review.'
		);
	}

	/**
	 * @testdox A repeated row that throws does not replace the outcome the rows after it reuse.
	 */
	public function test_repeated_row_that_throws_does_not_replace_the_reused_outcome(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		// Matched on the text, since core filters other content through the same hook.
		$thrower = function ( $content ) {
			if ( is_string( $content ) && false !== strpos( $content, 'THROW' ) ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $content;
		};
		add_filter( 'pre_kses', $thrower );

		// Three rows for one slot: the first stores the review, the second would throw on its text
		// if it ever reached the filter, and the third reads whatever the slot ended up holding.
		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 5,
					'text'          => 'This row saves.',
				),
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 4,
					'text'          => 'This row would THROW in the text filter.',
				),
				array(
					'product_id'    => $product_id,
					'order_item_id' => $item_id,
					'rating'        => 3,
					'text'          => 'The same slot once more.',
				),
			)
		);

		remove_filter( 'pre_kses', $thrower );
		$comment_id = (int) ( $results[0]['comment_id'] ?? 0 );
		$this->assertGreaterThan( 0, $comment_id, 'The first row must store its review.' );
		$this->assertSame( $comment_id, (int) ( $results[1]['comment_id'] ?? 0 ), 'The repeated row must reuse that review.' );
		$this->assertSame( $comment_id, (int) ( $results[2]['comment_id'] ?? 0 ), 'The row after it must reuse the same review.' );
		$this->assertArrayNotHasKey( 'error', $results[2], 'A stored review must not be reported as a failure.' );
	}

	/**
	 * @testdox A callback that throws while filtering the text does not cost the other rows their results.
	 */
	public function test_callback_that_throws_on_the_text_filter_does_not_cost_the_others(): void {
		$built = $this->make_order( 2 );

		// `wp_kses()` fires `pre_kses` on the row's text, ahead of every lookup and the insert.
		// Matched on the text, since core filters other content through the same hook.
		$thrower = function ( $content ) {
			if ( is_string( $content ) && false !== strpos( $content, 'THROW' ) ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $content;
		};
		add_filter( 'pre_kses', $thrower );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'This row will THROW in the text filter.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'This row saves.',
				),
			)
		);

		remove_filter( 'pre_kses', $thrower );
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );
	}

	/**
	 * @testdox A review saved before a callback threw still carries its order, so a retry edits it.
	 */
	public function test_review_saved_before_a_callback_threw_still_carries_its_order(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		// The order binding is written before the rest, so a throw on a later key leaves a review this
		// page can still find.
		$thrower = function ( $check, $comment_id, $meta_key ) {
			unset( $comment_id );
			if ( 'verified' === $meta_key ) {
				throw new \RuntimeException( 'Callback failure.' );
			}

			return $check;
		};
		add_filter( 'update_comment_metadata', $thrower, 10, 3 );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'Saved before the throw.' );

		remove_filter( 'update_comment_metadata', $thrower, 10 );
		$this->assertSame( 'insert_failed', $row['error'] ?? null, 'The row must report the insert as failed.' );

		$reviews = get_comments(
			array(
				'post_id' => $product_id,
				'type'    => 'review',
				'status'  => 'all',
			)
		);
		$this->assertCount( 1, $reviews, 'The review core saved must still be there.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $reviews[0]->comment_ID, ItemEligibility::ORDER_META_KEY, true ),
			'A review saved before the throw must still carry its order.'
		);

		$retry = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 4, 'Second attempt.' );
		$this->assertSame(
			(int) $reviews[0]->comment_ID,
			(int) ( $retry['comment_id'] ?? 0 ),
			'The retry must edit that review rather than stack a second one.'
		);
	}

	/**
	 * @testdox A callback that throws while a review is edited does not cost the other rows their results.
	 */
	public function test_callback_that_throws_during_an_edit_does_not_cost_the_others(): void {
		$built = $this->make_order( 2 );

		// Review the first product, so resubmitting it below takes the edit path a retry always takes.
		$first      = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'First pass.' );
		$comment_id = (int) ( $first['comment_id'] ?? 0 );
		$this->assertGreaterThan( 0, $comment_id, 'The fixture must have saved a review to edit.' );

		$callback = self::thrower();
		add_action( 'edit_comment', $callback );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 3,
					'text'          => 'This edit throws.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'This row saves.',
				),
			)
		);

		remove_action( 'edit_comment', $callback );
		$this->assertSame( 'update_failed', $results[0]['error'] ?? null, 'The throwing edit must report a failed update.' );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );
	}

	/**
	 * @testdox A callback that throws on one row does not cost the other rows their results.
	 */
	public function test_callback_that_throws_on_one_row_does_not_cost_the_others(): void {
		$built              = $this->make_order( 2 );
		$failing_product_id = $built['product_ids'][0];

		$callback = function ( $comment_id, $approved, $commentdata ) use ( $failing_product_id ) {
			unset( $comment_id, $approved ); // Avoid parameter not used PHPCS errors.
			if ( (int) $commentdata['comment_post_ID'] === $failing_product_id ) {
				throw new \RuntimeException( 'Callback failure.' );
			}
		};
		add_action( 'comment_post', $callback, 10, 3 );

		$results = $this->submit_rows(
			$built['order'],
			array(
				array(
					'product_id'    => $failing_product_id,
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'This row throws.',
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
					'text'          => 'This row saves.',
				),
			)
		);

		remove_action( 'comment_post', $callback, 10 );
		$this->assertArrayNotHasKey( 'error', $results[1], 'The other row must still save.' );
		$this->assertGreaterThan( 0, (int) ( $results[1]['comment_id'] ?? 0 ), 'The other row must report its review.' );
		// The throw leaves core's hook state unwound, so prove the next row's own callbacks still ran.
		$this->assertSame(
			'4',
			get_comment_meta( (int) $results[1]['comment_id'], 'rating', true ),
			"The other row's rating must still be written."
		);
		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null, 'The throwing row must report a failed insert.' );
	}

	/**
	 * @testdox A comment saved from a callback that runs before ours does not take the order binding.
	 */
	public function test_comment_saved_from_an_earlier_callback_does_not_take_the_order_binding(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		// Priority -1 runs ahead of every ordinary callback, so this is the earliest a plugin can
		// save a comment of its own while the review is being saved.
		$nested_id = null;
		$callback  = function ( $comment_data ) use ( &$nested_id, &$callback, $product_id ) {
			remove_filter( 'preprocess_comment', $callback, -1 );
			$nested_id = wp_new_comment(
				array(
					'comment_post_ID'      => $product_id,
					'comment_author'       => 'Another plugin',
					'comment_author_email' => 'plugin@example.test',
					'comment_author_url'   => '',
					'comment_content'      => 'Saved from a preprocess_comment callback.',
				),
				true
			);

			return $comment_data;
		};
		add_filter( 'preprocess_comment', $callback, -1 );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'My own review.' );

		remove_filter( 'preprocess_comment', $callback, -1 );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertIsInt( $nested_id, 'The callback should have saved a comment of its own.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $row['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			"The customer's own review must still carry the order."
		);
		$this->assertSame(
			'',
			get_comment_meta( $nested_id, ItemEligibility::ORDER_META_KEY, true ),
			'A comment saved before the review must not be bound to the order.'
		);
	}

	/**
	 * @testdox A second submission saved while the review is being saved does not take the order binding.
	 */
	public function test_nested_submission_does_not_take_the_order_binding(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		$nested   = null;
		$callback = function () use ( &$nested, &$callback, $product_id ) {
			remove_action( 'comment_post', $callback );
			$nested = wp_handle_comment_submission(
				array(
					'comment_post_ID' => $product_id,
					'author'          => 'Another plugin',
					'email'           => 'plugin@example.test',
					'comment'         => 'Saved by a second submission.',
				)
			);
		};
		add_action( 'comment_post', $callback );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'My own review.' );

		remove_action( 'comment_post', $callback );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertInstanceOf( \WP_Comment::class, $nested, 'The callback should have saved its own submission.' );
		$this->assertSame(
			'',
			get_comment_meta( (int) $nested->comment_ID, ItemEligibility::ORDER_META_KEY, true ),
			'A submission saved alongside must not be bound to the order.'
		);
	}

	/**
	 * @testdox A rating-only edit of a review that is already over the length limit still saves.
	 */
	public function test_rating_only_edit_of_an_over_long_review_is_saved(): void {
		$built = $this->make_order( 1 );

		$first = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Short enough.' );
		$this->assertSame( 'ok', $first['status'] );

		// Longer than a new review may be, which is the length a merchant's own edit can leave behind.
		$long = str_repeat( 'a', self::OVER_LENGTH_LIMIT );
		wp_update_comment(
			array(
				'comment_ID'      => (int) $first['comment_id'],
				'comment_content' => $long,
			)
		);

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 2, $long );

		$this->assertSame( 'ok', $row['status'], 'Only changed text is measured, so this edit should save.' );
		$this->assertSame( '2', get_comment_meta( (int) $first['comment_id'], 'rating', true ) );
	}

	/**
	 * @testdox A callback that rewrites the text first does not cost the review its order binding.
	 */
	public function test_review_keeps_its_binding_when_a_callback_rewrites_the_text(): void {
		$built = $this->make_order( 1 );

		// Priority 0 is registered before the handler's own callback, so it runs first.
		add_filter(
			'preprocess_comment',
			function ( $comment_data ) {
				$comment_data['comment_content'] = 'Rewritten by another plugin.';

				return $comment_data;
			},
			0
		);

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'My own review.' );

		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame(
			'Rewritten by another plugin.',
			get_comment( (int) $row['comment_id'] )->comment_content,
			'The callback under test should have rewritten the text.'
		);
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $row['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			'A review whose text a callback changed still belongs to the order.'
		);
	}

	/**
	 * @testdox A submission saved from the hook that arms the order binding does not take it.
	 */
	public function test_submission_from_the_arming_hook_does_not_take_the_order_binding(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		// Priority 11 runs before the handler's own callback, which sits last in the chain.
		$nested   = null;
		$callback = function ( $allow ) use ( &$nested, &$callback, $product_id ) {
			remove_filter( 'allow_empty_comment', $callback, 11 );
			$nested = wp_handle_comment_submission(
				array(
					'comment_post_ID' => $product_id,
					'author'          => 'Another plugin',
					'email'           => 'plugin@example.test',
					'comment'         => 'Saved from the allow_empty_comment hook.',
				)
			);

			return $allow;
		};
		add_filter( 'allow_empty_comment', $callback, 11 );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, 'My own review.' );

		remove_filter( 'allow_empty_comment', $callback, 11 );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertInstanceOf( \WP_Comment::class, $nested, 'The callback should have saved its own submission.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $row['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			"The customer's own review must still carry the order."
		);
		$this->assertSame(
			'',
			get_comment_meta( (int) $nested->comment_ID, ItemEligibility::ORDER_META_KEY, true ),
			'A submission saved from that hook must not be bound to the order.'
		);
	}

	/**
	 * @testdox A nested submission repeating the review's product and text does not cost it the order.
	 */
	public function test_nested_identical_submission_does_not_cost_the_review_its_order(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$text       = 'My own review.';

		// Repeating both the product and the text is the one case the arming cannot tell apart, so
		// the order meta is written on the comment core returns rather than through the hook.
		$nested   = null;
		$callback = function () use ( &$nested, &$callback, $product_id, $text ) {
			remove_action( 'pre_comment_on_post', $callback );
			$nested = wp_handle_comment_submission(
				array(
					'comment_post_ID' => $product_id,
					'author'          => 'Another plugin',
					'email'           => 'plugin@example.test',
					'comment'         => $text,
				)
			);
		};
		add_action( 'pre_comment_on_post', $callback );

		$row = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 5, $text );

		remove_action( 'pre_comment_on_post', $callback );
		$this->assertSame( 'ok', $row['status'] );
		$this->assertInstanceOf( \WP_Comment::class, $nested, 'The callback should have saved its own submission.' );
		$this->assertSame(
			(string) $built['order']->get_id(),
			get_comment_meta( (int) $row['comment_id'], ItemEligibility::ORDER_META_KEY, true ),
			"The customer's own review must keep its order whatever else was saved on the way."
		);
		$this->assertSame(
			'',
			get_comment_meta( (int) $nested->comment_ID, ItemEligibility::ORDER_META_KEY, true ),
			'The comment saved alongside must not be bound to the order.'
		);
	}

	/**
	 * @testdox A rating alone is still accepted when an extension refuses empty comments.
	 */
	public function test_rating_only_review_is_accepted_when_an_extension_refuses_empty_comments(): void {
		$built = $this->make_order( 1 );
		add_filter( 'allow_empty_comment', '__return_false', 11 );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, '' );

		$this->assertSame( 'ok', $row['status'], 'A rating with no text is what this page exists to accept.' );
	}

	/**
	 * @testdox A signed in visitor holding a guest order link does not become the author.
	 * @testWith ["customer"]
	 *           ["administrator"]
	 *
	 * @param string $role Role of the signed in visitor.
	 */
	public function test_signed_in_visitor_does_not_take_over_a_guest_review( string $role ): void {
		update_option( 'comment_previously_approved', '1' );
		update_option( 'woocommerce_review_rating_verification_required', 'yes' );
		$built = $this->make_order( 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$row     = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Nice.' );
		$comment = get_comment( (int) $row['comment_id'] );

		$this->assertSame( 'pending_moderation', $row['status'] );
		$this->assertSame( 0, (int) $comment->user_id );
		$this->assertSame( trim( $built['order']->get_formatted_billing_full_name() ), $comment->comment_author );
		$this->assertSame( $built['order']->get_billing_email(), $comment->comment_author_email );
		$this->assertSame( '', $comment->comment_author_url );
		$this->assertSame( '1', get_comment_meta( (int) $comment->comment_ID, 'verified', true ) );
	}

	/**
	 * @testdox A signed in customer reviews under their account, so their approved reviews count.
	 */
	public function test_signed_in_customer_reviews_under_their_account(): void {
		update_option( 'comment_previously_approved', '1' );
		$user_id = self::factory()->user->create(
			array(
				'role'         => 'customer',
				'display_name' => 'Account Name',
				'user_email'   => 'account@example.test',
			)
		);
		wp_insert_comment(
			array(
				'comment_post_ID'  => self::factory()->post->create(),
				'comment_content'  => 'Approved earlier.',
				'comment_approved' => 1,
				'user_id'          => $user_id,
			)
		);
		$built = $this->make_order( 1 );
		$built['order']->set_customer_id( $user_id );
		$built['order']->save();
		wp_set_current_user( $user_id );

		$row     = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Nice.' );
		$comment = get_comment( (int) $row['comment_id'] );

		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( $user_id, (int) $comment->user_id );
		$this->assertSame( 'Account Name', $comment->comment_author );
		$this->assertSame( 'account@example.test', $comment->comment_author_email );
	}

	/**
	 * @testdox Products that cannot take a new review are not offered.
	 * @testWith [{"post_status": "draft"}]
	 *           [{"post_status": "private"}]
	 *           [{"post_password": "secret"}]
	 *
	 * @param array $change Product post fields to change.
	 */
	public function test_unavailable_product_is_skipped( array $change ): void {
		$built = $this->make_order( 1 );
		wp_update_post( array_merge( array( 'ID' => $built['product_ids'][0] ), $change ) );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Nice.' );

		$this->assertSame( 'reviews_not_open', $row['error'] );
	}

	/**
	 * @testdox Over long review text is refused, as on the product form.
	 */
	public function test_over_long_text_is_refused(): void {
		$built = $this->make_order( 1 );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, str_repeat( 'a', self::OVER_LENGTH_LIMIT ) );

		$this->assertSame( 'insert_failed', $row['error'] );
	}

	/**
	 * @testdox Over long text is refused when editing an existing review, as on a new one.
	 */
	public function test_over_long_edit_is_refused(): void {
		$built = $this->make_order( 1 );

		$first = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, 'Short enough.' );
		$this->assertSame( 'ok', $first['status'] );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 4, str_repeat( 'a', self::OVER_LENGTH_LIMIT ) );

		$this->assertSame( 'update_failed', $row['error'] );
		$this->assertSame(
			'Short enough.',
			get_comment( (int) $first['comment_id'] )->comment_content,
			'A refused edit must leave the stored review alone.'
		);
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
				),
				array(
					'product_id'    => 999999,
					'order_item_id' => 999999,
					'rating'        => 5,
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
				),
				array(
					'product_id'    => $built['product_ids'][1],
					'order_item_id' => $built['item_ids'][1],
					'rating'        => 4,
				),
			),
		);

		$response = $this->dispatch();
		$this->assertTrue( $response['success'] );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertNotEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox Completion is stamped when the only item left is one the page does not offer.
	 * @testWith [{"post_status": "draft"}]
	 *           [{"post_status": "private"}]
	 *           [{"post_password": "secret"}]
	 *           [{"comment_status": "closed"}]
	 *
	 * @param array $change Product post fields that take the second item off the page.
	 */
	public function test_marks_order_complete_when_an_item_cannot_be_reviewed( array $change ): void {
		$built = $this->make_order( 2 );
		wp_update_post( array_merge( array( 'ID' => $built['product_ids'][1] ), $change ) );

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Nice.' );
		$this->assertSame( 'ok', $row['status'] );

		$fresh = wc_get_order( $built['order']->get_id() );
		$this->assertNotEmpty(
			$fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ),
			'An item that can never be reviewed must not hold completion open.'
		);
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
	 * @testdox An order without a billing email cannot be reviewed.
	 */
	public function test_order_without_billing_email_is_not_found(): void {
		$order = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$_POST    = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
		);
		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Order not found.', $response['message'] );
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
