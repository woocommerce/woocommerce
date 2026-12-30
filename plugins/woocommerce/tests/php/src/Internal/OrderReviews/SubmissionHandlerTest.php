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
		delete_option( 'woocommerce_review_rating_verification_required' );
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
	 * @return array{success:bool, message:string, error:string}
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
			'error'   => is_array( $decoded ) ? (string) ( $decoded['data']['error'] ?? '' ) : '',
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
		$this->assertSame( 'This page has expired. Copy any text you want to keep, then reload the page and try again.', $response['message'] );
	}

	/**
	 * @testdox A plugin that stops one review does not stop the next one: $_dataName.
	 *
	 * @dataProvider provide_blocking_callbacks
	 *
	 * @param callable    $block   What the plugin does.
	 * @param string|null $message Message expected next to the blocked review.
	 */
	public function test_blocked_review_does_not_stop_the_others( callable $block, ?string $message ): void {
		$built = $this->make_order( 2 );
		add_filter(
			'preprocess_comment',
			function ( $data ) use ( $block ) {
				if ( 'Blocked.' === $data['comment_content'] ) {
					$block();
				}
				return $data;
			}
		);

		// get_comment() falls back to this one when it is given no id.
		$GLOBALS['comment'] = self::factory()->comment->create_and_get(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- cleared below.

		$buffer_level = ob_get_level();
		$results      = $this->submit_rows( $built['order'], $this->two_rows( $built, 'Blocked.', 'Good.' ) );
		unset( $GLOBALS['comment'] );
		$this->assertSame( $buffer_level, ob_get_level() );

		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null );
		$this->assertSame( $message, $results[0]['message'] ?? null );
		$this->assertSame( 0, $this->count_reviews( $built['product_ids'][0] ) );
		$this->assertSame( 'ok', $results[1]['status'] );
		$this->assertSame( 'Good.', get_comment( (int) $results[1]['comment_id'] )->comment_content );
	}

	/**
	 * @return array<string, array{callable, string|null}>
	 */
	public function provide_blocking_callbacks(): array {
		return array(
			'exception'           => array(
				function () {
					throw new \RuntimeException( 'Internal detail.' );
				},
				null,
			),
			'wp_die with text'    => array(
				function () {
					wp_die( '<p>Please solve the CAPTCHA.</p>' );
				},
				'Please solve the CAPTCHA.',
			),
			'wp_die with error'   => array(
				function () {
					wp_die( new \WP_Error( 'captcha', 'Please solve the CAPTCHA.' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test fixture.
				},
				'Please solve the CAPTCHA.',
			),
			'an open buffer'      => array(
				function () {
					ob_start();
					throw new \RuntimeException( 'Internal detail.' );
				},
				null,
			),
			'its own JSON answer' => array(
				function () {
					echo '{"success":false}';
					wp_die( '', '', array( 'response' => null ) );
				},
				null,
			),
		);
	}

	/**
	 * @testdox A plugin that fails on $hook, after the review is stored, does not make it look unsaved.
	 * @testWith ["woocommerce_update_product"]
	 *           ["wp_update_comment_count"]
	 *           ["wp_insert_comment"]
	 *           ["comment_post"]
	 *           ["woocommerce_review_order_submitted"]
	 *
	 * @param string $hook Hook the plugin fails on.
	 */
	public function test_failure_after_saving_reports_the_review_as_saved( string $hook ): void {
		$built = $this->make_order( 2 );
		$fail  = function () {
			throw new \RuntimeException( 'Internal detail.' );
		};
		add_action( $hook, $fail );

		$rows    = $this->two_rows( $built, 'Good.', 'Good too.' );
		$results = $this->submit_rows( $built['order'], $rows );
		remove_action( $hook, $fail );
		$retry = $this->submit_rows( $built['order'], $rows );

		$this->assertSame( 1, wc_get_product( $built['product_ids'][0] )->get_rating_count() );
		$this->assertSame( array( 'ok', 'ok' ), array_column( $results, 'status' ) );
		$this->assertSame( array_column( $results, 'comment_id' ), array_column( $retry, 'comment_id' ), 'A retry must not save a second review.' );
	}

	/**
	 * @testdox A plugin that fails while a product is checked stops only that review.
	 */
	public function test_failure_while_checking_a_product_stops_only_that_review(): void {
		$built = $this->make_order( 2 );
		add_filter(
			'comments_open',
			function ( $open, $post_id ) use ( $built ) {
				if ( (int) $post_id === $built['product_ids'][1] ) {
					throw new \RuntimeException( 'Internal detail.' );
				}
				return $open;
			},
			10,
			2
		);

		$results = $this->submit_rows( $built['order'], $this->two_rows( $built, 'Good.', 'Good too.' ) );

		$this->assertSame( 'ok', $results[0]['status'] );
		$this->assertSame( 'insert_failed', $results[1]['error'] );
		$this->assertArrayNotHasKey( 'message', $results[1] );
		$this->assertSame( '1', get_post( $built['product_ids'][0] )->comment_count );
	}

	/**
	 * @testdox A plugin that sends its own answer after the reviews are stored does not hide the results.
	 */
	public function test_own_answer_after_the_submission_keeps_the_results(): void {
		$built = $this->make_order( 2 );
		add_action(
			'woocommerce_review_order_submitted',
			function () {
				echo '{"success":false}';
				wp_die();
			}
		);

		$results = $this->submit_rows( $built['order'], $this->two_rows( $built, 'Good.', 'Good too.' ) );

		$this->assertSame( array( 'ok', 'ok' ), array_column( $results, 'status' ) );
	}

	/**
	 * @testdox A plugin that fails when one product's comments are counted does not stop the count of the other.
	 */
	public function test_failed_count_does_not_stop_the_other_products(): void {
		$built = $this->make_order( 2 );
		add_action(
			'wp_update_comment_count',
			function ( $post_id ) use ( $built ) {
				if ( (int) $post_id === $built['product_ids'][0] ) {
					throw new \RuntimeException( 'Internal detail.' );
				}
			}
		);

		$this->submit_rows( $built['order'], $this->two_rows( $built, 'Good.', 'Good too.' ) );

		$this->assertSame( '1', get_post( $built['product_ids'][1] )->comment_count );
		$this->assertFalse( wp_defer_comment_counting() );
	}

	/**
	 * @testdox A plugin that refuses a review on the product form's hooks stops only that one: $_dataName.
	 *
	 * @dataProvider provide_product_form_refusals
	 *
	 * @param string      $hook    Hook the plugin uses.
	 * @param callable    $refuse  What the plugin does, given the hook's first argument.
	 * @param string|null $message Message expected next to the refused review.
	 */
	public function test_refusal_on_the_product_form_hooks_stops_only_that_review( string $hook, callable $refuse, ?string $message ): void {
		$built = $this->make_order( 2 );
		// Reviews a guest order, so each save runs as a guest and has to switch back.
		$visitor_id = self::factory()->user->create();
		wp_set_current_user( $visitor_id );
		add_action(
			$hook,
			function ( $id ) use ( $refuse ) {
				if ( 'Blocked.' === ( $_POST['comment'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- test fixture.
					$refuse( $id );
				}
			}
		);

		$results = $this->submit_rows( $built['order'], $this->two_rows( $built, 'Blocked.', 'Good.' ) );

		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null );
		$this->assertSame( $message, $results[0]['message'] ?? null );
		$this->assertSame( 0, $this->count_reviews( $built['product_ids'][0] ) );
		$this->assertSame( 'ok', $results[1]['status'] );
		$this->assertSame( 1, $this->count_reviews( $built['product_ids'][1] ) );
		$this->assertSame( $visitor_id, get_current_user_id() );
		$this->assertArrayNotHasKey( 'comment', $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
	}

	/**
	 * @return array<string, array{string, callable, string|null}>
	 */
	public function provide_product_form_refusals(): array {
		return array(
			'exception before saving' => array(
				'pre_comment_on_post',
				function () {
					throw new \RuntimeException( 'Internal detail.' );
				},
				null,
			),
			'deleted silently'        => array(
				'comment_post',
				function ( $id ) {
					wp_delete_comment( $id, true );
				},
				null,
			),
			'deleted with a reason'   => array(
				'comment_post',
				function ( $id ) {
					wp_delete_comment( $id, true );
					wp_die( 'Please solve the CAPTCHA.' );
				},
				'Please solve the CAPTCHA.',
			),
		);
	}

	/**
	 * @testdox Saving a review of someone who can post any HTML leaves their HTML filters as they were.
	 */
	public function test_html_filters_are_restored_for_an_administrator(): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}
		$built = $this->make_order( 1 );
		$built['order']->set_customer_id( $admin_id );
		$built['order']->save();
		wp_set_current_user( $admin_id );

		$this->assertSame( 'ok', $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Good.' )['status'] );
		$this->assertFalse( has_filter( 'content_save_pre', 'wp_filter_post_kses' ) );
	}

	/**
	 * @testdox Plugins see each review the way the product form sends it, next to the fields they added themselves.
	 */
	public function test_plugins_see_the_product_form_fields(): void {
		$built = $this->make_order( 2 );
		$rows  = $this->two_rows( $built, 'A\\B is good.', 'Fine.' );
		$seen  = array();
		add_action(
			'pre_comment_on_post',
			function ( $post_id ) use ( &$seen ) {
				$seen[] = array( $post_id ) + wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
			}
		);

		$_POST  = array(
			'order_id'     => $built['order']->get_id(),
			'key'          => $built['order']->get_order_key(),
			'_wcnonce'     => wp_create_nonce( SubmissionHandler::ACTION ),
			'plugin_field' => 'token',
			'reviews'      => $rows,
		);
		$_POST  = wp_slash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
		$before = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
		$this->dispatch();

		$this->assertSame( $before, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
		$this->assertSame( $built['product_ids'], array_column( $seen, 0 ) );
		$this->assertSame( array_map( 'strval', $built['product_ids'] ), array_column( $seen, 'comment_post_ID' ) );
		$this->assertSame( array( '0', '0' ), array_column( $seen, 'comment_parent' ) );
		$this->assertSame( array( 'Jane Doe', 'Jane Doe' ), array_column( $seen, 'author' ) );
		$this->assertSame( array( 'A\\B is good.', 'Fine.' ), array_column( $seen, 'comment' ) );
		$this->assertSame( array( '5', '5' ), array_column( $seen, 'rating' ) );
		$this->assertSame( array( 'jane@example.test', 'jane@example.test' ), array_column( $seen, 'email' ) );
		$this->assertSame( array( 'token', 'token' ), array_column( $seen, 'plugin_field' ) );
	}

	/**
	 * @testdox A single-use CAPTCHA code covers the reviews sent together: $_dataName.
	 *
	 * @dataProvider provide_captcha_checks
	 *
	 * @param string $url      Address the plugin sends the code to.
	 * @param string $code     Code sent with the form.
	 * @param array  $expected Status of each review.
	 * @param int    $requests Requests that reached the service.
	 */
	public function test_captcha_code_covers_reviews_sent_together( string $url, string $code, array $expected, int $requests ): void {
		$used = array();
		// Stands in for the service, which accepts a good code once.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $requested_url ) use ( &$used ) {
				if ( false !== $response ) {
					return $response;
				}
				$code   = $args['body']['response'];
				$result = array( 'success' => 'good' === $code && ! in_array( $code, $used, true ) );
				$used[] = $code;
				$answer = array(
					'body'     => (string) wp_json_encode( $result ),
					'response' => array( 'code' => 200 ),
				);
				/** This filter is documented in wp-includes/class-wp-http.php */
				return apply_filters( 'http_response', $answer, $args, $requested_url );
			},
			20,
			3
		);
		add_action(
			'pre_comment_on_post',
			function () use ( $url, $code ) {
				$answer = wp_remote_post( $url, array( 'body' => array( 'response' => $code ) ) );
				if ( ! json_decode( wp_remote_retrieve_body( $answer ), true )['success'] ) {
					wp_die( 'Please solve the CAPTCHA.' );
				}
			}
		);
		$built = $this->make_order( 2 );

		$results = $this->submit_rows( $built['order'], $this->two_rows( $built, 'Good.', 'Fine.' ) );

		$this->assertSame( $expected, array_column( $results, 'status' ) );
		$this->assertCount( $requests, $used );

		// The next submission has to be checked again.
		$other = $this->make_order( 1 );
		$this->assertSame( 'error', $this->submit_review( $other['order'], $other['product_ids'][0], $other['item_ids'][0], 5, 'Good.' )['status'] );
	}

	/**
	 * @return array<string, array{string, string, string[], int}>
	 */
	public function provide_captcha_checks(): array {
		return array(
			'approved code'       => array( 'https://captcha.test/api/siteverify', 'good', array( 'ok', 'ok' ), 1 ),
			'refused code'        => array( 'https://captcha.test/api/siteverify', 'bad', array( 'error', 'error' ), 2 ),
			'some other endpoint' => array( 'https://captcha.test/api/score', 'good', array( 'ok', 'error' ), 2 ),
		);
	}

	/**
	 * @testdox Plugins can say that another service approved a single-use code.
	 */
	public function test_other_captcha_services_can_be_added(): void {
		add_filter(
			'woocommerce_review_order_captcha_approved',
			function ( $approved, $response, $url ) {
				return $approved || ( 'https://captcha.test/api/score' === $url && '{"success":true}' === $response['body'] );
			},
			10,
			3
		);

		$this->test_captcha_code_covers_reviews_sent_together( 'https://captcha.test/api/score', 'good', array( 'ok', 'ok' ), 1 );
	}

	/**
	 * @testdox The order's own customer sends no name or email, as on the product form.
	 */
	public function test_owner_sends_no_name_or_email(): void {
		$built = $this->make_order( 1 );
		$user  = self::factory()->user->create();
		$built['order']->set_customer_id( $user );
		$built['order']->save();
		wp_set_current_user( $user );
		$seen = array();
		add_action(
			'pre_comment_on_post',
			function () use ( &$seen ) {
				$seen = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- test fixture.
			}
		);

		$this->assertSame( 'ok', $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Good.' )['status'] );
		$this->assertSame( 'Good.', $seen['comment'] );
		$this->assertArrayNotHasKey( 'author', $seen );
		$this->assertArrayNotHasKey( 'email', $seen );
	}

	/**
	 * @testdox Comments are counted once every review is stored, even when a plugin deletes a post in between.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $initial Whether counting was already put off.
	 */
	public function test_comments_are_counted_after_the_reviews_are_stored( bool $initial ): void {
		$built = $this->make_order( 2 );
		$seen  = array();
		add_action(
			'comment_post',
			function () use ( &$seen ) {
				$seen[] = wp_defer_comment_counting();
				wp_delete_post( self::factory()->post->create(), true );
			}
		);
		$counted = array();
		add_action(
			'wp_update_comment_count',
			function ( $post_id ) use ( &$counted ) {
				$counted[] = $post_id;
			}
		);

		wp_defer_comment_counting( $initial );
		$this->submit_rows( $built['order'], $this->two_rows( $built, 'Good.', 'Fine.' ) );
		$after = wp_defer_comment_counting();
		wp_defer_comment_counting( false );

		$this->assertSame( array( true, true ), $seen );
		$this->assertSame( $initial, $after );
		$this->assertEqualsCanonicalizing( $built['product_ids'], $counted );
		$this->assertSame( '1', get_post( $built['product_ids'][1] )->comment_count );
	}

	/**
	 * @testdox The order proves the purchase when only verified owners can review, and the product form keeps its check.
	 */
	public function test_verified_owners_setting_does_not_block_the_order(): void {
		update_option( 'woocommerce_review_rating_verification_required', 'yes' );
		$built = $this->make_order( 1 );

		$this->assertSame( 'ok', $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Good.' )['status'] );
		$this->assertNotFalse( has_action( 'pre_comment_on_post', array( \WC_Comments::class, 'validate_product_review_verified_owners' ) ) );
	}

	/**
	 * @testdox A comment a plugin saves on $hook while a review is being saved keeps its own details.
	 * @testWith ["pre_comment_on_post"]
	 *           ["preprocess_comment"]
	 *           ["pre_comment_author_email"]
	 *
	 * @param string $hook Hook the plugin saves its comment on.
	 */
	public function test_comment_saved_by_a_plugin_is_left_alone( string $hook ): void {
		$built = $this->make_order_with_email( 'a&b@example.test' );
		$other = 0;
		$save  = function ( $value ) use ( &$other, &$save, $hook, $built ) {
			remove_filter( $hook, $save );
			$other = wp_new_comment(
				array(
					'comment_post_ID'      => $built['product_ids'][0],
					'comment_author'       => 'Plugin',
					'comment_author_email' => 'plugin@example.test',
					'comment_author_url'   => '',
					'comment_content'      => 'Note.',
				)
			);
			return $value;
		};
		add_filter( $hook, $save );

		$review = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Good.' );

		$this->assertSame( 'plugin@example.test', get_comment( $other )->comment_author_email );
		$this->assertSame( '', get_comment_meta( $other, ItemEligibility::ORDER_META_KEY, true ) );
		$this->assertNotSame( $other, $review['comment_id'] );
		$this->assertSame( 'a&b@example.test', get_comment( $review['comment_id'] )->comment_author_email );
		$this->assertSame( (string) $built['order']->get_id(), get_comment_meta( $review['comment_id'], ItemEligibility::ORDER_META_KEY, true ) );
	}

	/**
	 * One submitted row for each of the order's first two products.
	 *
	 * @param array  $built  Order fixture from make_order().
	 * @param string $first  Text of the first review.
	 * @param string $second Text of the second review.
	 * @return array<int, array<string, mixed>>
	 */
	private function two_rows( array $built, string $first, string $second ): array {
		$rows = array();
		foreach ( array( $first, $second ) as $index => $text ) {
			$rows[] = array(
				'product_id'    => $built['product_ids'][ $index ],
				'order_item_id' => $built['item_ids'][ $index ],
				'rating'        => 5,
				'text'          => $text,
			);
		}
		return $rows;
	}

	/**
	 * @testdox Text the customer already used for the product in another order is refused with the reason.
	 */
	public function test_text_repeated_from_another_order_is_refused(): void {
		$first  = $this->make_order( 1 );
		$second = wc_create_order();
		$second->set_billing_first_name( $first['order']->get_billing_first_name() );
		$second->set_billing_last_name( $first['order']->get_billing_last_name() );
		$second->set_billing_email( $first['order']->get_billing_email() );
		$item_id = $second->add_product( wc_get_product( $first['product_ids'][0] ), 1 );
		$second->set_status( 'completed' );
		$second->save();

		$row = array(
			'product_id'    => $first['product_ids'][0],
			'order_item_id' => $first['item_ids'][0],
			'rating'        => 5,
			'text'          => 'Works well.',
		);
		$this->submit_rows( $first['order'], array( $row ) );
		$row['order_item_id'] = $item_id;
		$repeated             = $this->submit_rows( $second, array( $row ) );
		$row['text']          = 'Still works well.';
		$changed              = $this->submit_rows( $second, array( $row ) );

		$this->assertSame( 'insert_failed', $repeated[0]['error'] ?? null );
		$this->assertStringContainsString( 'already said that', $repeated[0]['message'] ?? '' );
		$this->assertSame( 'ok', $changed[0]['status'] );
		$this->assertSame( 2, $this->count_reviews( $first['product_ids'][0] ) );
	}

	/**
	 * @testdox Text the customer already used on the product page is refused.
	 */
	public function test_text_repeated_from_the_product_page_is_refused(): void {
		$built = $this->make_order( 1 );
		$order = $built['order'];
		self::factory()->comment->create(
			array(
				'comment_post_ID'      => $built['product_ids'][0],
				'comment_type'         => 'review',
				'comment_author'       => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
				'comment_author_email' => $order->get_billing_email(),
				'comment_content'      => 'Works well.',
			)
		);

		$results = $this->submit_rows(
			$order,
			array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Works well.',
				),
			)
		);

		$this->assertSame( 'insert_failed', $results[0]['error'] ?? null );
		$this->assertSame( 1, $this->count_reviews( $built['product_ids'][0] ) );
	}

	/**
	 * @testdox Repeating the text of a review that was marked as spam is refused, as on the product page.
	 */
	public function test_repeating_the_text_of_a_spam_review_is_refused(): void {
		$built = $this->make_order( 1 );
		$rows  = array(
			array(
				'product_id'    => $built['product_ids'][0],
				'order_item_id' => $built['item_ids'][0],
				'rating'        => 5,
				'text'          => 'Works well.',
			),
		);
		$spam  = function () {
			return 'spam';
		};
		add_filter( 'pre_comment_approved', $spam );
		$this->submit_rows( $built['order'], $rows );
		remove_filter( 'pre_comment_approved', $spam );

		$retry = $this->submit_rows( $built['order'], $rows );

		$this->assertSame( 'insert_failed', $retry[0]['error'] ?? null );
		$this->assertStringContainsString( 'Duplicate comment detected', $retry[0]['message'] ?? '' );
		$this->assertSame( 1, $this->count_reviews( $built['product_ids'][0] ) );
	}

	/**
	 * @testdox A review that WordPress or a plugin refuses returns the reason as plain text.
	 * @testWith ["<strong>Error:</strong> it looks as though you&#8217;ve already said that!", "Error: it looks as though you\u2019ve already said that!"]
	 *           ["Don&apos;t use &lt;b&gt;.", "Don't use <b>."]
	 *           ["<script>alert(1)</script>", null]
	 *           ["", null]
	 *
	 * @param string      $reason   Message of the refusal.
	 * @param string|null $expected Message in the response, or null when there is none.
	 */
	public function test_refused_review_returns_the_reason( string $reason, ?string $expected ): void {
		$built = $this->make_order( 1 );
		add_filter(
			'pre_comment_approved',
			function () use ( $reason ) {
				return new \WP_Error( 'refused', $reason );
			}
		);

		$row = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Nice.' );

		$this->assertSame( 'insert_failed', $row['error'] ?? null );
		$this->assertSame( $expected, $row['message'] ?? null );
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
	 * @testdox A review without text is refused.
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
	 * @testdox A first review waits for approval when the store requires a previously approved comment.
	 */
	public function test_first_review_waits_when_a_previously_approved_comment_is_required(): void {
		update_option( 'comment_previously_approved', '1' );
		$built = $this->make_order( 1 );

		$first = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great product.' );

		$this->assertSame( 'pending_moderation', $first['status'] );
		$this->assertSame( 'unapproved', wp_get_comment_status( $first['comment_id'] ) );
	}

	/**
	 * @testdox A customer with an approved review is published right away.
	 */
	public function test_customer_with_an_approved_review_is_published(): void {
		update_option( 'comment_previously_approved', '1' );
		$previous = $this->make_order( 1 );
		$earlier  = $this->submit_review( $previous['order'], $previous['product_ids'][0], $previous['item_ids'][0], 5, 'First order.' );
		wp_set_comment_status( $earlier['comment_id'], 'approve' );
		$built = $this->make_order( 1 );

		$review = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Second order.' );

		$this->assertSame( 'ok', $review['status'] );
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
	 * @testdox A submitted review cannot be changed: a resubmission with $difference is refused.
	 * @testWith ["different text", 3, "Changed my mind."]
	 *           ["different rating", 5, "First take."]
	 *
	 * @param string $difference What differs from the stored review.
	 * @param int    $rating     Rating sent the second time.
	 * @param string $text       Text sent the second time.
	 */
	public function test_submitted_review_cannot_be_changed( string $difference, int $rating, string $text ): void {
		unset( $difference ); // Avoid parameter not used PHPCS errors.
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first  = $this->submit_review( $built['order'], $product_id, $item_id, 3, 'First take.' );
		$second = $this->submit_review( $built['order'], $product_id, $item_id, $rating, $text );

		$this->assertSame( 'error', $second['status'] );
		$this->assertSame( 'already_reviewed', $second['error'] );
		$this->assertSame( 'You have already reviewed this product for this order.', $second['message'] );
		$this->assertSame( 'First take.', get_comment( (int) $first['comment_id'] )->comment_content );
		$this->assertSame( '3', get_comment_meta( (int) $first['comment_id'], 'rating', true ) );
		$this->assertSame( 1, $this->count_reviews( $product_id ), 'The refusal must not add a second review.' );
		$this->assertSame( array( 3 => 1 ), wc_get_product( $product_id )->get_rating_counts() );
	}

	/**
	 * @testdox Sending the same review again reports it as saved instead of refusing it.
	 * @testWith ["0", "ok", "Great shop, see <a href=\"https://example.com\">here</a>."]
	 *           ["1", "pending_moderation", "Great shop, see <a href=\"https://example.com\">here</a>."]
	 *           ["0", "ok", "Worth &#128;10 & more."]
	 *
	 * @param string $moderation Value of the comment_moderation option.
	 * @param string $status     Status both submissions should report.
	 * @param string $text       Review text, which core changes on save.
	 */
	public function test_sending_the_same_review_again_reports_it_as_saved( string $moderation, string $status, string $text ): void {
		update_option( 'comment_moderation', $moderation );
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];

		$first  = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 4, $text );
		$second = $this->submit_review( $built['order'], $product_id, $built['item_ids'][0], 4, $text );

		$this->assertSame( $status, $first['status'] );
		$this->assertSame( $status, $second['status'] );
		$this->assertSame( $first['comment_id'], $second['comment_id'] );
		$this->assertSame( 1, $this->count_reviews( $product_id ) );
	}

	/**
	 * @testdox The deprecated callback for moderator holds does nothing.
	 */
	public function test_deprecated_moderator_hold_callback_does_nothing(): void {
		$this->setExpectedDeprecated( SubmissionHandler::class . '::record_moderator_hold' );
		$built  = $this->make_order( 1 );
		$review = $this->submit_review( $built['order'], $built['product_ids'][0], $built['item_ids'][0], 5, 'Great.' );
		$meta   = get_comment_meta( (int) $review['comment_id'] );

		wc_get_container()->get( SubmissionHandler::class )->record_moderator_hold( 'unapproved', 'approved', get_comment( (int) $review['comment_id'] ) );

		$this->assertSame( $meta, get_comment_meta( (int) $review['comment_id'] ) );
	}

	/**
	 * @testdox A review a moderator put on hold cannot be changed by the customer.
	 */
	public function test_review_put_on_hold_cannot_be_changed(): void {
		$built      = $this->make_order( 1 );
		$product_id = $built['product_ids'][0];
		$item_id    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Never arrived.' );
		wp_set_comment_status( (int) $first['comment_id'], 'hold' );
		$second = $this->submit_review( $built['order'], $product_id, $item_id, 5, 'Never arrived!' );

		$this->assertSame( 'already_reviewed', $second['error'] ?? null );
		$this->assertSame( 'unapproved', wp_get_comment_status( (int) $first['comment_id'] ) );
		$this->assertSame( 'Never arrived.', get_comment( (int) $first['comment_id'] )->comment_content );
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
		$this->assertSame( 'This product can no longer be reviewed for this order.', $row['message'] );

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
	 * @testdox The author of a review: $name typed by a $visitor is stored as $expected.
	 * @testWith ["guest", "1", "O'Neil \\o/", "O'Neil \\o/"]
	 *           ["guest", "0", "", "Anonymous"]
	 *           ["guest", "1", null, "Jane Doe"]
	 *           ["other customer", "1", "Typed", "Typed"]
	 *           ["owner", "1", null, "Shown Name"]
	 *           ["owner", "1", "Typed", "Shown Name"]
	 *
	 * @param string      $visitor  Who submits the review.
	 * @param string      $setting  Value of the require_name_email option.
	 * @param string|null $name     Name sent with the form, or null when the template has no field.
	 * @param string      $expected Stored author name.
	 */
	public function test_reviewer_name( string $visitor, string $setting, ?string $name, string $expected ): void {
		update_option( 'require_name_email', $setting );
		$built   = $this->make_order( 1 );
		$user_id = self::factory()->user->create( array( 'display_name' => 'Shown Name' ) );
		if ( 'owner' === $visitor ) {
			$built['order']->set_customer_id( $user_id );
			$built['order']->save();
		}
		wp_set_current_user( 'guest' === $visitor ? 0 : $user_id );
		$visitor_id = get_current_user_id();

		$this->stage_named_submission( $built, $name );
		$response = $this->dispatch();
		$row      = reset( $response['data']['results'] );
		$comment  = get_comment( (int) $row['comment_id'] );

		$this->assertSame( $expected, wp_specialchars_decode( $comment->comment_author, ENT_QUOTES ) );
		$this->assertSame( 'owner' === $visitor ? $user_id : 0, (int) $comment->user_id );
		$this->assertSame(
			'owner' === $visitor ? get_userdata( $user_id )->user_email : $built['order']->get_billing_email(),
			$comment->comment_author_email
		);
		$this->assertSame( $visitor_id, get_current_user_id() );
	}

	/**
	 * @testdox A guest's name is refused when it is missing or too long, and nothing is saved.
	 *
	 * @dataProvider provide_invalid_names
	 *
	 * @param string $name    Submitted name.
	 * @param string $message Expected error message.
	 */
	public function test_invalid_reviewer_name_is_refused( string $name, string $message ): void {
		update_option( 'require_name_email', '1' );
		$built = $this->make_order( 1 );

		$this->stage_named_submission( $built, $name );
		$response = $this->dispatch_once();

		$this->assertFalse( $response['success'] );
		$this->assertSame( $message, $response['message'] );
		$this->assertSame( 'invalid_name', $response['error'] );
		$this->assertSame( 0, $this->count_reviews( $built['product_ids'][0] ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public function provide_invalid_names(): array {
		return array(
			'empty'                       => array( '', 'Please enter your name.' ),
			'only markup'                 => array( '<b></b>', 'Please enter your name.' ),
			'too many characters'         => array( str_repeat( 'a', 246 ), 'Your name is too long.' ),
			'too many bytes when encoded' => array( str_repeat( 'Я', 130 ), 'Your name is too long.' ),
		);
	}

	/**
	 * @testdox A retry with a new name is saved after a review was rejected for the name.
	 */
	public function test_retry_with_a_new_name_after_an_automatic_rejection(): void {
		update_option( 'disallowed_keys', 'casino-bonus' );
		$built = $this->make_order( 1 );

		$this->stage_named_submission( $built, 'casino-bonus' );
		$first = $this->dispatch()['data']['results'][0];
		$this->assertContains( wp_get_comment_status( (int) $first['comment_id'] ), array( 'spam', 'trash' ) );

		// Past core's 15 second flood limit.
		wp_update_comment(
			array(
				'comment_ID'   => $first['comment_id'],
				'comment_date' => wp_date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			)
		);

		$this->stage_named_submission( $built, 'Jane' );
		$response = $this->dispatch();

		$row = $response['data']['results'][0];
		$this->assertSame( 'ok', $row['status'] );
		$this->assertSame( 'Jane', get_comment( (int) $row['comment_id'] )->comment_author );
	}

	/**
	 * Fill `$_POST` with one review and the given reviewer name.
	 *
	 * @param array       $built Order fixture from make_order().
	 * @param string|null $name  Reviewer name, or null to leave the field out.
	 */
	private function stage_named_submission( array $built, ?string $name ): void {
		$_POST = array(
			'order_id' => $built['order']->get_id(),
			'key'      => $built['order']->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $built['product_ids'][0],
					'order_item_id' => $built['item_ids'][0],
					'rating'        => 5,
					'text'          => 'Nice.',
				),
			),
		);
		if ( null !== $name ) {
			$_POST['reviewer_name'] = wp_slash( $name );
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
	 * @testdox A customer can write a new review after the store removed one: $removal, moderation $moderation.
	 * @testWith ["trash", "0", "ok"]
	 *           ["spam", "1", "pending_moderation"]
	 *           ["confirmed", "0", "ok"]
	 *
	 * @param string $removal    How the first review was removed.
	 * @param string $moderation Whether the store approves every review by hand.
	 * @param string $expected   Expected status of the new review.
	 */
	public function test_new_review_after_the_store_removed_one( string $removal, string $moderation, string $expected ): void {
		$built   = $this->make_order( 1 );
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];
		update_option( 'disallowed_keys', 'confirmed' === $removal ? 'casino-bonus' : '' );
		$first = (int) $this->submit_review( $built['order'], $product, $item, 5, 'Visit casino-bonus now.' )['comment_id'];
		if ( 'trash' === $removal ) {
			wp_trash_comment( $first );
		} else {
			wp_spam_comment( $first );
		}
		$removed = get_comment( $first );
		update_option( 'comment_moderation', $moderation );

		$second = $this->submit_review( $built['order'], $product, $item, 3, 'Clean text.' );
		$third  = $this->submit_review( $built['order'], $product, $item, 3, 'One more.' );

		$this->assertSame( $expected, $second['status'] );
		$this->assertNotSame( $first, $second['comment_id'] );
		$this->assertEquals( $removed, get_comment( $first ), 'The removed review must stay as the store left it.' );
		$this->assertSame( 'already_reviewed', $third['error'] ?? null );
	}

	/**
	 * @testdox A quick retry of a rejected review is refused with core's reason, also for a signed-in customer.
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $signed_in Whether the customer has an account and is signed in.
	 */
	public function test_quick_retry_is_refused_with_the_reason( bool $signed_in ): void {
		update_option( 'disallowed_keys', 'casino-bonus' );
		$built = $this->make_order( 1 );
		if ( $signed_in ) {
			$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
			$built['order']->set_customer_id( $customer_id );
			$built['order']->save();
			wp_set_current_user( $customer_id );
		}
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first = $this->submit_review( $built['order'], $product, $item, 5, 'Visit casino-bonus now.' );
		$retry = $this->submit_review( $built['order'], $product, $item, 5, 'Clean text.' );

		$this->assertSame( 'pending_moderation', $first['status'] );
		$this->assertSame( 'insert_failed', $retry['error'] ?? null );
		$this->assertStringContainsString( 'too quickly', $retry['message'] ?? '' );
		$this->assertSame( 1, $this->count_reviews( $product ) );
	}

	/**
	 * @testdox A clean retry leaves the rejected attempt and the review the store removed as they are.
	 */
	public function test_retry_leaves_earlier_reviews_as_they_are(): void {
		update_option( 'disallowed_keys', 'casino-bonus' );
		$built   = $this->make_order( 1 );
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$removed = (int) $this->submit_review( $built['order'], $product, $item, 5, 'First take.' )['comment_id'];
		wp_trash_comment( $removed );
		$rejected = (int) $this->submit_review( $built['order'], $product, $item, 5, 'Visit casino-bonus now.' )['comment_id'];
		// Past core's 15 second flood limit.
		wp_update_comment(
			array(
				'comment_ID'   => $rejected,
				'comment_date' => wp_date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			)
		);
		$saved = $this->submit_review( $built['order'], $product, $item, 5, 'Clean text.' );

		$this->assertSame( 'ok', $saved['status'] );
		$this->assertSame( 'trash', wp_get_comment_status( $removed ) );
		$this->assertContains( wp_get_comment_status( $rejected ), array( 'spam', 'trash' ) );
	}

	/**
	 * @testdox Restoring the removed review does not reopen the product for another one.
	 */
	public function test_restored_review_does_not_allow_a_third(): void {
		$built   = $this->make_order( 1 );
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first = (int) $this->submit_review( $built['order'], $product, $item, 5, 'First take.' )['comment_id'];
		wp_trash_comment( $first );
		$this->submit_review( $built['order'], $product, $item, 4, 'Second take.' );
		wp_untrash_comment( $first );
		$third = $this->submit_review( $built['order'], $product, $item, 3, 'Third take.' );

		$this->assertSame( 'already_reviewed', $third['error'] ?? null );
		$this->assertSame( 2, $this->count_reviews( $product ) );
	}

	/**
	 * @testdox A billing email with an ampersand is stored verbatim and the review is found on a resubmit.
	 */
	public function test_ampersand_in_billing_email_is_preserved_and_review_is_found(): void {
		$built   = $this->make_order_with_email( 'a&b@example.test' );
		$product = $built['product_ids'][0];
		$item    = $built['item_ids'][0];

		$first  = $this->submit_review( $built['order'], $product, $item, 4, 'First take.' );
		$second = $this->submit_review( $built['order'], $product, $item, 5, 'Second take.' );

		$this->assertSame( 'a&b@example.test', get_comment( (int) $first['comment_id'] )->comment_author_email );
		$this->assertSame( 'already_reviewed', $second['error'] ?? null );
	}

	/**
	 * @testdox A submitted review is found whatever the stored author email says.
	 */
	public function test_review_is_found_whatever_the_stored_email(): void {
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

		$second = $this->submit_review( $order, $product, $item, 5, 'Second take.' );

		$this->assertSame( 'error', $second['status'], 'A drifted row must still be found.' );
		$this->assertSame( 'already_reviewed', $second['error'] );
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
	 * @testdox An order is complete once every product that takes reviews has one.
	 */
	public function test_order_is_complete_without_a_product_that_takes_no_reviews(): void {
		$built = $this->make_order( 2 );
		$order = $built['order'];
		wp_update_post(
			array(
				'ID'          => $built['product_ids'][1],
				'post_status' => 'draft',
			)
		);

		$this->submit_review( $order, $built['product_ids'][0], $built['item_ids'][0], 5, 'Great.' );

		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox A submission for an order with no billing email is refused, like on the page.
	 */
	public function test_rejects_order_without_a_billing_email(): void {
		// WC_Order keeps the stored value when an existing email is cleared, so build one without it.
		$order = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$product = WC_Helper_Product::create_simple_product();
		$order->add_product( $product, 1 );
		$order->save();
		$_POST = array(
			'order_id' => $order->get_id(),
			'key'      => $order->get_order_key(),
			'_wcnonce' => wp_create_nonce( SubmissionHandler::ACTION ),
			'reviews'  => array(
				array(
					'product_id'    => $product->get_id(),
					'order_item_id' => current( $order->get_items() )->get_id(),
					'rating'        => 5,
					'text'          => 'Great.',
				),
			),
		);

		$response = $this->dispatch_once();

		$this->assertSame( 'Order not found.', $response['message'] );
		$this->assertCount( 0, get_comments( array( 'post_id' => $product->get_id() ) ) );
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
		$this->assertSame( 'This product can no longer be reviewed for this order.', $row['message'] );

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
	 * Count a product's reviews in every status.
	 *
	 * @param int $product_id Product ID.
	 * @return int
	 */
	private function count_reviews( int $product_id ): int {
		return (int) get_comments(
			array(
				'post_id' => $product_id,
				'type'    => 'review',
				'status'  => array( 'approve', 'hold', 'spam', 'trash' ),
				'count'   => true,
			)
		);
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

		// Past core's 15 second flood limit.
		wp_update_comment(
			array(
				'comment_ID'   => $rejected['comment_id'],
				'comment_date' => wp_date( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ),
			)
		);

		$resubmitted = $this->submit_review( $built['order'], $product_id, $item_id, 4, 'Clean text this time.' );
		$this->assertSame( 'ok', $resubmitted['status'] );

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
