<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\OrderReviews;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\OrderReviews\Endpoint;
use Automattic\WooCommerce\Internal\OrderReviews\ItemEligibility;
use Automattic\WooCommerce\Internal\OrderReviews\SubmissionHandler;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_Helper_Product;
use WC_Order;
use WC_Unit_Test_Case;
use WP_Query;

/**
 * Tests for the standalone Review Order endpoint and `wc_get_review_order_url()` helper.
 */
class EndpointTest extends WC_Unit_Test_Case {

	/**
	 * System under test.
	 *
	 * @var Endpoint
	 */
	private Endpoint $endpoint;

	/**
	 * The store's comment_registration setting as the test found it.
	 *
	 * @var mixed
	 */
	private $comment_registration;

	/**
	 * The My Account page id as the test found it.
	 *
	 * @var mixed
	 */
	private $myaccount_page_id;

	/**
	 * Set up a fresh endpoint instance and a clean query.
	 */
	public function setUp(): void {
		parent::setUp();
		// Restored verbatim in tearDown(): deleting it would not put back a
		// store that had the setting on.
		$this->comment_registration = get_option( 'comment_registration' );
		$this->myaccount_page_id    = get_option( 'woocommerce_myaccount_page_id' );
		// Feature flag gates the OrderReviews stack.
		update_option( 'woocommerce_feature_customer_review_request_enabled', 'yes' );
		$this->endpoint = new Endpoint();

		// `Endpoint::get_url()` derives the URL from the WC-managed Review
		// Order page; tests need that page to exist to exercise the helper.
		// Test transactions roll the post back between runs but the option
		// persists, so the existing id may point at a deleted post — recreate
		// when that's the case.
		$existing = (int) wc_get_page_id( Endpoint::PAGE_KEY );
		if ( $existing <= 0 || ! get_post( $existing ) instanceof \WP_Post ) {
			$page_id = (int) wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Review your order',
					'post_name'    => 'review-order',
					'post_content' => '[woocommerce_review_order]',
				)
			);
			update_option( 'woocommerce_review_order_page_id', $page_id );
		}
	}

	/**
	 * Reset $_GET, the global query, any logged-in user, and the Review Order
	 * assets between tests. The script and style registries are global and the
	 * base class does not own them, so a test that reaches `enqueue_assets()`
	 * would otherwise leave the handle registered for the rest of the process.
	 */
	public function tearDown(): void {
		$_GET = array();
		global $wp_query;
		if ( $wp_query instanceof WP_Query ) {
			$wp_query->is_404 = false;
		}
		wp_reset_postdata();
		wp_set_current_user( 0 );
		update_option( 'comment_registration', $this->comment_registration );
		update_option( 'woocommerce_myaccount_page_id', $this->myaccount_page_id );
		delete_option( 'woocommerce_feature_customer_review_request_enabled' );
		wp_dequeue_script( 'wc-order-review' );
		wp_deregister_script( 'wc-order-review' );
		wp_dequeue_style( 'wc-order-review' );
		wp_deregister_style( 'wc-order-review' );
		parent::tearDown();
	}

	/**
	 * Stage the globals `gate_request()` reads for a given order.
	 *
	 * @param \WC_Order $order Order the request is for.
	 */
	private function stage_review_order_request( $order ): void {
		global $wp, $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: singular page query so is_page() returns true.
		$wp_query = new WP_Query( array( 'page_id' => (int) wc_get_page_id( Endpoint::PAGE_KEY ) ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: matching main query.
		$wp_the_query = $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: stage a fresh WP instance carrying our query var.
		$wp                                    = new \WP();
		$wp->query_vars[ Endpoint::QUERY_VAR ] = (string) $order->get_id();
		$_GET                                  = array( 'key' => $order->get_order_key() );
	}

	/**
	 * Run `gate_request()` and return where it redirected, or null if it did not.
	 * `gate_request()` calls `exit` after `wp_safe_redirect()`, so the redirect
	 * is intercepted and turned into an exception the test can catch.
	 *
	 * @return string|null
	 */
	private function capture_gate_redirect(): ?string {
		$captured = null;
		$catch    = function ( $location ) use ( &$captured ) {
			$captured = $location;
			throw new \RuntimeException( 'redirected' );
		};

		add_filter( 'wp_redirect', $catch );
		try {
			$this->endpoint->gate_request();
		} catch ( \RuntimeException $e ) {
			unset( $e );
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}

		return $captured;
	}

	/**
	 * Run the gating + render with output captured.
	 *
	 * @param int $order_id Order id to dispatch.
	 * @return string Rendered HTML.
	 */
	private function render( int $order_id ): string {
		ob_start();
		$this->endpoint->render( $order_id );
		return (string) ob_get_clean();
	}

	/**
	 * @testdox The query var is registered with WP.
	 */
	public function test_query_var_filter_adds_review_order(): void {
		$vars = $this->endpoint->add_query_var( array( 'foo' ) );
		$this->assertContains( Endpoint::QUERY_VAR, $vars );
	}

	/**
	 * @testdox wc_get_review_order_url returns a tokenized URL pointing at the new endpoint.
	 */
	public function test_helper_returns_tokenized_url(): void {
		$order = OrderHelper::create_order( 0 );
		$url   = wc_get_review_order_url( $order );

		// Path style on pretty permalinks, query-arg style on plain — accept either.
		$this->assertMatchesRegularExpression(
			'#review-order[/=]' . $order->get_id() . '#',
			$url
		);
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $url );
	}

	/**
	 * @testdox wc_get_review_order_url returns empty string for non-order input.
	 */
	public function test_helper_empty_for_non_order(): void {
		$this->assertSame( '', wc_get_review_order_url( null ) );
		$this->assertSame( '', wc_get_review_order_url( 0 ) );
		$this->assertSame( '', wc_get_review_order_url( new \stdClass() ) );
	}

	/**
	 * @testdox The woocommerce_review_order_url filter can replace the helper output.
	 */
	public function test_helper_filterable(): void {
		$order    = OrderHelper::create_order( 0 );
		$override = static function () {
			return 'https://example.test/custom';
		};
		add_filter( 'woocommerce_review_order_url', $override );

		$this->assertSame( 'https://example.test/custom', wc_get_review_order_url( $order ) );
	}

	/**
	 * @testdox 404s when the order id does not resolve.
	 */
	public function test_404_when_order_missing(): void {
		$this->render( 999999 );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404 );
	}

	/**
	 * @testdox 404s when no key query arg is supplied.
	 */
	public function test_404_when_key_missing(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array();

		$this->render( $order->get_id() );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404 );
	}

	/**
	 * @testdox 404s when the supplied key does not match the order key.
	 */
	public function test_404_when_key_mismatched(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => 'wc_order_definitelywrong' );

		$this->render( $order->get_id() );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404 );
	}

	/**
	 * @testdox 404s when the order has no billing email.
	 */
	public function test_404_when_billing_email_missing(): void {
		$order = new \WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404 );
	}

	/**
	 * @testdox 404s when the order status is not in the eligible set.
	 */
	public function test_404_when_status_ineligible(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404 );
	}

	/**
	 * @testdox 404s when a logged-in user does not own the order.
	 */
	public function test_signed_in_non_owner_is_told_the_order_is_not_theirs(): void {
		$customer_id = self::factory()->user->create();
		$other_id    = self::factory()->user->create();

		$order = OrderHelper::create_order( $customer_id );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		wp_set_current_user( $other_id );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		global $wp_query;
		$this->assertFalse( $wp_query->is_404, 'Signing in again cannot help, so explain rather than 404.' );
		$this->assertStringContainsString( 'This order belongs to a different account, so you cannot review it.', $html );
		$this->assertStringNotContainsString( 'woocommerce-review-order__form', $html );
	}

	/**
	 * The guest-order fixtures cannot pin this: both login predicates are false
	 * for them, so only a registered-customer order shows that authorisation is
	 * decided before the login prompt. Otherwise a missing key would answer 200
	 * for an order that exists and 404 for one that does not.
	 *
	 * @testWith ["missing"]
	 *           ["mismatched"]
	 *           ["ineligible"]
	 *
	 * @param string $breach Which authorisation guard to breach.
	 */
	public function test_authorisation_outranks_the_login_prompt_on_a_registered_customers_order( string $breach ): void {
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( 'ineligible' === $breach ? OrderStatus::PROCESSING : OrderStatus::COMPLETED );
		$order->save();

		if ( 'missing' === $breach ) {
			$_GET = array();
		} elseif ( 'mismatched' === $breach ) {
			$_GET = array( 'key' => 'wc_order_NOPE' );
		} else {
			$_GET = array( 'key' => $order->get_order_key() );
		}

		$html = $this->render( $order->get_id() );

		global $wp_query;
		$this->assertTrue( $wp_query->is_404, 'An unauthorised request must 404, whoever is asking.' );
		$this->assertStringNotContainsString(
			'Please log in to your account to review this order.',
			$html,
			'A login prompt here would confirm the order exists and who owns it.'
		);
	}

	/**
	 * @testdox Renders the template for a valid completed-order link.
	 */
	public function test_renders_template_on_success(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		global $wp_query;
		$this->assertFalse( $wp_query->is_404 );
		$this->assertStringContainsString( 'woocommerce-review-order', $html );
		$this->assertStringContainsString( 'Review your order', $html );
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html );
	}

	/**
	 * @testdox A visitor holding only the order key is not shown the customer's name or billing email.
	 */
	public function test_meta_line_hides_billing_details_from_key_only_visitor(): void {
		$order = OrderHelper::create_order();
		$order->set_customer_id( 0 );
		$order->set_billing_first_name( 'Gina' );
		$order->set_billing_last_name( 'Guest' );
		$order->set_billing_email( 'gina.guest@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringNotContainsString(
			'gina.guest@example.test',
			$html,
			'The billing email is the second proof the order routes ask for on top of the key.'
		);
		$this->assertStringNotContainsString( 'Gina Guest', $html );
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html );
	}

	/**
	 * @testdox The signed-in customer the order belongs to still sees their name and billing email.
	 */
	public function test_meta_line_shows_billing_details_to_signed_in_owner(): void {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );

		$order = OrderHelper::create_order();
		$order->set_customer_id( $customer_id );
		$order->set_billing_first_name( 'Carl' );
		$order->set_billing_last_name( 'Customer' );
		$order->set_billing_email( 'carl.customer@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		wp_set_current_user( $customer_id );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'carl.customer@example.test', $html );
		$this->assertStringContainsString( 'Carl Customer', $html );
	}

	/**
	 * @testdox A logged-out visitor with the key is not shown a registered customer's billing email when the sign-in requirement is waived.
	 */
	public function test_meta_line_hides_billing_details_from_logged_out_visitor_on_a_customer_order(): void {
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );

		$order = OrderHelper::create_order();
		$order->set_customer_id( $customer_id );
		$order->set_billing_first_name( 'Carl' );
		$order->set_billing_last_name( 'Customer' );
		$order->set_billing_email( 'carl.customer@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		wp_set_current_user( 0 );
		$_GET = array( 'key' => $order->get_order_key() );

		add_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );
		$html = $this->render( $order->get_id() );
		remove_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );

		$this->assertStringNotContainsString(
			'carl.customer@example.test',
			$html,
			'Owning the key is not the same as being signed in as the customer.'
		);
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html );
	}

	/**
	 * @testdox A signed-in visitor who is not the customer is not shown a guest order's billing email.
	 */
	public function test_meta_line_hides_guest_billing_details_from_a_signed_in_stranger(): void {
		$stranger_id = self::factory()->user->create( array( 'role' => 'customer' ) );

		$order = OrderHelper::create_order();
		$order->set_customer_id( 0 );
		$order->set_billing_email( 'gina.guest@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		wp_set_current_user( $stranger_id );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringNotContainsString( 'gina.guest@example.test', $html );
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html );
	}

	/**
	 * @testdox render_shortcode() only renders on the managed page with a matching order key.
	 */
	public function test_render_shortcode_requires_managed_page_and_key(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$page_id       = (int) wc_get_page_id( Endpoint::PAGE_KEY );
		$other_page_id = (int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Some other page',
			)
		);

		global $wp, $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture.
		$wp             = new \stdClass();
		$wp->query_vars = array( Endpoint::QUERY_VAR => (string) $order->get_id() );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture.
		$wp_query          = new WP_Query();
		$wp_query->is_page = true;

		$wp_query->queried_object = get_post( $page_id );
		$_GET                     = array( 'key' => 'wc_order_definitelywrong' );
		$this->assertSame( '', $this->endpoint->render_shortcode(), 'Wrong key on the managed page.' );

		$wp_query->queried_object = get_post( $other_page_id );
		$_GET                     = array( 'key' => $order->get_order_key() );
		$this->assertSame( '', $this->endpoint->render_shortcode(), 'Correct key off the managed page.' );

		$wp_query->queried_object = get_post( $page_id );
		$html                     = $this->endpoint->render_shortcode();
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html, 'Correct key on the managed page.' );

		wc_add_notice( 'Your account was created.' );
		$this->assertStringContainsString( 'Your account was created.', $this->endpoint->render_shortcode(), 'Notices queued before the redirect are shown.' );
		$this->assertSame( 0, wc_notice_count() );
	}

	/**
	 * @testdox The woocommerce_review_order_eligible_statuses filter widens the eligible set.
	 */
	public function test_eligible_statuses_filter_widens_set(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$widen = static function () {
			return array( OrderStatus::COMPLETED, OrderStatus::PROCESSING );
		};
		add_filter( 'woocommerce_review_order_eligible_statuses', $widen );

		$html = $this->render( $order->get_id() );

		remove_filter( 'woocommerce_review_order_eligible_statuses', $widen );

		global $wp_query;
		$this->assertFalse( $wp_query->is_404 );
		$this->assertStringContainsString( 'woocommerce-review-order', $html );
	}

	/**
	 * Build a minimal `WP_Block` stand-in carrying the given `postId` context.
	 * Avoids constructing a real `WP_Block`, which would require fully-parsed
	 * block + registry plumbing.
	 *
	 * @param int $post_id Value to expose at `$instance->context['postId']`.
	 * @return \WP_Block
	 */
	private function make_block_instance( int $post_id ): \WP_Block {
		$instance          = $this->getMockBuilder( \WP_Block::class )
			->disableOriginalConstructor()
			->getMock();
		$instance->context = array( 'postId' => $post_id );
		return $instance;
	}

	/**
	 * @testdox A successful gate_request() registers the title-suppression filters so they fire on the rest of the request.
	 */
	public function test_gate_request_registers_title_filters_after_authorisation(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		// Stage the globals gate_request() reads: `is_page( review_order_page_id )`
		// for the early return, `$wp->query_vars[ QUERY_VAR ]` for the order id,
		// and `$_GET['key']` for the order key.
		global $wp, $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: singular page query so is_page() returns true.
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: matching main query.
		$wp_the_query = $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: stage a fresh WP instance carrying our query var.
		$wp                                    = new \WP();
		$wp->query_vars[ Endpoint::QUERY_VAR ] = (string) $order->get_id();
		$_GET                                  = array( 'key' => $order->get_order_key() );

		// Both filters must be absent before gate runs.
		$this->assertFalse(
			has_filter( 'the_title', array( $this->endpoint, 'maybe_hide_page_title' ) )
		);
		$this->assertFalse(
			has_filter( 'render_block_core/post-title', array( $this->endpoint, 'maybe_hide_post_title_block' ) )
		);

		$this->endpoint->gate_request();

		$this->assertNotFalse(
			has_filter( 'the_title', array( $this->endpoint, 'maybe_hide_page_title' ) )
		);
		$this->assertNotFalse(
			has_filter( 'render_block_core/post-title', array( $this->endpoint, 'maybe_hide_post_title_block' ) )
		);
	}

	/**
	 * @testdox maybe_hide_page_title() empties the title for the Review Order page when iterating the main loop.
	 */
	public function test_maybe_hide_page_title_empties_review_order_page_title_in_main_loop(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		// Stage a main query so in_the_loop() + is_main_query() both pass.
		global $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: drive a fake main query.
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: drive a fake main query.
		$wp_the_query = $wp_query;
		$wp_query->the_post();

		$this->assertSame(
			'',
			$this->endpoint->maybe_hide_page_title( 'Review your order', $page_id )
		);
	}

	/**
	 * @testdox maybe_hide_page_title() leaves titles for other posts alone (e.g. a nav link on the same render).
	 */
	public function test_maybe_hide_page_title_leaves_other_post_titles(): void {
		$other_id = (int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Sample Page',
			)
		);

		global $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: drive a fake main query on a different page.
		$wp_query = new WP_Query( array( 'page_id' => $other_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: drive a fake main query on a different page.
		$wp_the_query = $wp_query;
		$wp_query->the_post();

		$this->assertSame(
			'Sample Page',
			$this->endpoint->maybe_hide_page_title( 'Sample Page', $other_id )
		);
	}

	/**
	 * @testdox maybe_hide_page_title() leaves the title alone when the request is outside any loop (e.g. wp_get_document_title()).
	 */
	public function test_maybe_hide_page_title_leaves_title_when_not_in_loop(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		// Main query exists and `is_main_query()` is true, but `the_post()`
		// has not been called so `in_the_loop()` returns false. This is the
		// state `wp_get_document_title()` reads the post title in.
		global $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: main query without the_post().
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: keep is_main_query() true.
		$wp_the_query = $wp_query;

		$this->assertFalse( in_the_loop() );
		$this->assertTrue( is_main_query() );

		$this->assertSame(
			'Review your order',
			$this->endpoint->maybe_hide_page_title( 'Review your order', $page_id )
		);
	}

	/**
	 * @testdox maybe_hide_page_title() leaves the title alone when the loop belongs to a secondary query (is_main_query() is false).
	 */
	public function test_maybe_hide_page_title_leaves_title_when_not_main_query(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		// `$wp_the_query` is some other query (an empty one is enough), so
		// is_main_query() returns false even though we are inside `$wp_query`'s loop.
		global $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: separate main query.
		$wp_the_query = new WP_Query();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: secondary query iterating the page.
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		$wp_query->the_post();

		$this->assertTrue( in_the_loop() );
		$this->assertFalse( is_main_query() );

		$this->assertSame(
			'Review your order',
			$this->endpoint->maybe_hide_page_title( 'Review your order', $page_id )
		);
	}

	/**
	 * @testdox maybe_hide_post_title_block() empties `core/post-title` markup when bound to the Review Order page.
	 */
	public function test_maybe_hide_post_title_block_empties_when_bound_to_review_order_page(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		$this->assertSame(
			'',
			$this->endpoint->maybe_hide_post_title_block(
				'<h1 class="wp-block-post-title">Review your order</h1>',
				array( 'blockName' => 'core/post-title' ),
				$this->make_block_instance( $page_id )
			)
		);
	}

	/**
	 * @testdox maybe_hide_post_title_block() leaves the title alone when the block is bound to a different post (e.g. inside a Query Loop).
	 */
	public function test_maybe_hide_post_title_block_leaves_other_post_context(): void {
		$other_post_id = (int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Another page',
			)
		);

		$markup = '<h1 class="wp-block-post-title">Another page</h1>';
		$this->assertSame(
			$markup,
			$this->endpoint->maybe_hide_post_title_block(
				$markup,
				array( 'blockName' => 'core/post-title' ),
				$this->make_block_instance( $other_post_id )
			)
		);
	}

	/**
	 * @testdox maybe_hide_post_title_block() leaves the title alone when the third arg is not a WP_Block (defensive guard).
	 */
	public function test_maybe_hide_post_title_block_leaves_title_when_instance_missing(): void {
		$markup = '<h1 class="wp-block-post-title">Review your order</h1>';
		$this->assertSame(
			$markup,
			$this->endpoint->maybe_hide_post_title_block(
				$markup,
				array( 'blockName' => 'core/post-title' ),
				null
			)
		);
	}

	/**
	 * @testdox Loading the page when no actionable rows remain stamps the completed-at meta.
	 */
	public function test_no_actionable_rows_stamps_completed_meta(): void {
		$order   = OrderHelper::create_order( 0 );
		$product = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'reviewed@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		// Wipe the helper's default item, attach our reviewable product.
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $product, 1 );
		$order->save();

		// Pre-create a matching review tied to this order so decide() surfaces
		// the existing comment and the page treats every row as already reviewed.
		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'Already',
				'comment_author_email' => 'reviewed@example.test',
				'comment_content'      => 'Was good.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );

		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertNotEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox Loading the page with at least one actionable row leaves the completed-at meta unset.
	 */
	public function test_actionable_row_does_not_stamp_completed_meta(): void {
		$order   = OrderHelper::create_order( 0 );
		$product = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'fresh@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $product, 1 );
		$order->save();

		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox An item whose product has reviews closed is counted by the info notice and renders no form row, while the reviewable item still gets one.
	 */
	public function test_reviews_disabled_item_renders_notice_and_no_form_row(): void {
		$order      = OrderHelper::create_order( 0 );
		$reviewable = WC_Helper_Product::create_simple_product( true, array( 'name' => 'Reviewable Blue Lamp' ) );
		$disabled   = WC_Helper_Product::create_simple_product( true, array( 'name' => 'Closed Red Kettle' ) );
		wp_update_post(
			array(
				'ID'             => $disabled->get_id(),
				'comment_status' => 'closed',
			)
		);
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $reviewable, 1 );
		$order->add_product( $disabled, 1 );
		$order->save();

		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-info woocommerce-review-order__notice', $html );
		$this->assertStringContainsString( 'see all your products?', $html );
		$this->assertStringContainsString( 'woocommerce-review-order__form', $html );

		// `customer-review-order-row.php` opens each row with this exact class
		// attribute, so the occurrence count is the number of rendered rows.
		$this->assertSame(
			1,
			substr_count( $html, 'class="woocommerce-review-order__item"' ),
			'Only the item whose product accepts reviews should render a form row.'
		);
		$this->assertStringContainsString( 'Reviewable Blue Lamp', $html );
		$this->assertStringNotContainsString( 'Closed Red Kettle', $html );
	}

	/**
	 * @testdox The empty-state thank-you template renders the meta line, heading, and body when no actionable rows remain.
	 */
	public function test_empty_state_template_renders_meta_and_thank_you(): void {
		$order   = OrderHelper::create_order( 0 );
		$product = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'thanks@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $product, 1 );
		$order->save();

		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'Thanks',
				'comment_author_email' => 'thanks@example.test',
				'comment_content'      => 'Loved it.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );

		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-review-order--empty', $html );
		$this->assertStringContainsString( 'woocommerce-breadcrumb woocommerce-review-order__meta', $html );
		$this->assertStringContainsString( 'Order #' . $order->get_order_number(), $html );
		$this->assertStringContainsString( 'Thank you for your reviews', $html );
		$this->assertStringContainsString( 'Your feedback helps', $html );
		$this->assertStringNotContainsString(
			'thanks@example.test',
			$html,
			'The empty-state template withholds the billing email too.'
		);
	}

	/**
	 * @testdox The empty-state template renders the nothing-to-review arm, and no form, when the order has no reviewable items.
	 */
	public function test_empty_state_template_renders_nothing_to_review(): void {
		$order   = OrderHelper::create_order( 0 );
		$product = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'nothing@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $product, 1 );
		$order->save();

		// `ItemEligibility::decide()` marks an item SKIP when `comments_open()`
		// is false, and skipped rows never set `$has_unreviewed_row`. The order
		// therefore reaches the empty-state template with `$reviewed_count` at
		// 0, which is the arm the thank-you test above does not exercise.
		wp_update_post(
			array(
				'ID'             => $product->get_id(),
				'comment_status' => 'closed',
			)
		);

		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-review-order--empty', $html );
		$this->assertStringContainsString( 'Nothing to review here', $html );
		$this->assertStringContainsString( 'There are no products on this order that are open for reviews right now.', $html );
		$this->assertStringNotContainsString( 'woocommerce-review-order__form', $html );
	}

	/**
	 * @testdox The wc-order-review script is localized with the five strings the frontend renders.
	 */
	public function test_enqueued_script_localizes_the_submission_outcome_strings(): void {
		$page_id = (int) wc_get_page_id( Endpoint::PAGE_KEY );

		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		// Stage the globals gate_request() reads before it enqueues the assets:
		// `is_page( review_order_page_id )`, the order id query var, and the key.
		global $wp, $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: singular page query so is_page() returns true.
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: matching main query.
		$wp_the_query = $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: stage a fresh WP instance carrying our query var.
		$wp                                    = new \WP();
		$wp->query_vars[ Endpoint::QUERY_VAR ] = (string) $order->get_id();
		$_GET                                  = array( 'key' => $order->get_order_key() );

		$this->endpoint->gate_request();

		$data = (string) wp_scripts()->get_data( 'wc-order-review', 'data' );
		$this->assertStringStartsWith( 'var wcOrderReview = ', $data );

		$payload = json_decode( rtrim( substr( $data, strpos( $data, '=' ) + 1 ), " \t\n;" ), true );
		$this->assertIsArray( $payload, 'The localized wcOrderReview payload should be valid JSON.' );

		$this->assertEquals(
			array(
				'ok'                 => 'Thanks, your review is live.',
				'pending_moderation' => 'Thanks, your review is pending approval.',
				'error'              => 'Something went wrong, please try again.',
				'rating_required'    => 'Please rate this product before submitting your review.',
				'name_required'      => 'Please enter your name.',
				'submit_hint'        => 'Add a rating or review to submit.',
			),
			$payload['i18n'] ?? null,
			'The frontend renders these strings verbatim, so the page must ship them unchanged.'
		);
	}

	/**
	 * @testdox The page and its script follow the store's rating settings.
	 * @testWith ["yes", "yes", true, "yes"]
	 *           ["yes", "no", true, "no"]
	 *           ["no", "yes", false, "no"]
	 *
	 * @param string $enabled           Whether ratings are enabled.
	 * @param string $required          Whether ratings are required.
	 * @param bool   $has_stars         Whether the page should show stars.
	 * @param string $required_for_page Expected value for the script.
	 */
	public function test_page_follows_rating_settings( string $enabled, string $required, bool $has_stars, string $required_for_page ): void {
		update_option( 'woocommerce_enable_review_rating', $enabled );
		update_option( 'woocommerce_review_rating_required', $required );
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$this->endpoint->gate_request();
		$html = $this->endpoint->render_shortcode();
		$data = (string) wp_scripts()->get_data( 'wc-order-review', 'data' );

		$this->assertStringContainsString( 'woocommerce-review-order__item-review-textarea', $html );
		$this->assertStringContainsString( '[product_id]', $html );
		$this->assertSame( $has_stars, str_contains( $html, 'woocommerce-star-rating__input' ) );
		$this->assertSame( $has_stars, str_contains( $html, 'Your rating' ) );
		$this->assertStringContainsString( '"review_rating_required":"' . $required_for_page . '"', $data );
		$ajax_url = \WC_AJAX::get_endpoint( SubmissionHandler::ACTION );
		$this->assertStringContainsString( '"ajax_url":"' . $ajax_url . '"', $data );
		$this->assertStringContainsString( 'data-ajax-url="' . esc_url( $ajax_url ) . '"', $html );
		$this->assertSame( $has_stars, str_contains( $data, 'Add a rating' ) );
	}

	/**
	 * @testdox A reviewed product is shown read-only next to the form for the others.
	 */
	public function test_reviewed_product_is_read_only(): void {
		$order      = OrderHelper::create_order( 0 );
		$reviewed   = WC_Helper_Product::create_simple_product();
		$unreviewed = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'reviewed@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $reviewed, 1 );
		$order->add_product( $unreviewed, 1 );
		$order->save();

		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $reviewed->get_id(),
				'comment_author'       => 'Prefill',
				'comment_author_email' => 'reviewed@example.test',
				'comment_content'      => 'Solid four.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, 'rating', 4, true );
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );

		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertSame( 1, substr_count( $html, 'class="woocommerce-review-order__reviewed-item"' ) );
		$this->assertStringContainsString( 'Solid four.', $html );
		$this->assertStringContainsString( 'Rated 4 out of 5', wp_strip_all_tags( $html ) );
		$this->assertSame( 1, substr_count( $html, 'class="woocommerce-review-order__item"' ), 'Only the other product gets a form row.' );
		$this->assertSame( 1, substr_count( $html, '<textarea' ) );

		$tags = new \WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag( 'form' ) );
		$this->assertSame( 'off', $tags->get_attribute( 'autocomplete' ), 'A reload must not move typed text to another product.' );
		$this->assertTrue( $tags->next_tag( array( 'class_name' => 'woocommerce-star-rating__input' ) ) );
		$this->assertSame( 'off', $tags->get_attribute( 'autocomplete' ) );
		$this->assertTrue( $tags->next_tag( 'textarea' ) );
		$this->assertSame( 'off', $tags->get_attribute( 'autocomplete' ) );
	}

	/**
	 * @testdox The form row shows a review passed by an older copy of the page template read-only.
	 * @testWith [4, "Solid four."]
	 *           [0, "Solid four."]
	 *           [0, "0"]
	 *
	 * @param int    $rating Stored rating, 0 when the review has none.
	 * @param string $text   Stored review text.
	 */
	public function test_form_row_shows_an_existing_review_read_only( int $rating, string $text ): void {
		$order = OrderHelper::create_order( 0 );
		$items = array_values( $order->get_items() );

		$html = wc_get_template_html(
			'order/customer-review-order-row.php',
			array(
				'item'            => $items[0],
				'product'         => $items[0]->get_product(),
				'order'           => $order,
				'row_index'       => 0,
				'existing_rating' => $rating,
				'existing_text'   => $text,
			)
		);

		$this->assertStringContainsString( 'woocommerce-review-order__reviewed-item', $html );
		$this->assertStringContainsString( $text, wp_strip_all_tags( $html ) );
		$this->assertStringNotContainsString( '<textarea', $html );
	}

	/**
	 * @testdox The thank-you view tells the customer about a review that is awaiting approval.
	 * @testWith [true, 0, true]
	 *           [true, 1, false]
	 *           [false, 0, true]
	 *           [false, 1, false]
	 *
	 * @param bool $all_reviewed Whether every product is reviewed, so the page opens on the thank-you view.
	 * @param int  $approved     Approval status of the review.
	 * @param bool $shown        Whether the note is expected to be visible.
	 */
	public function test_thank_you_view_mentions_reviews_awaiting_approval( bool $all_reviewed, int $approved, bool $shown ): void {
		$order    = OrderHelper::create_order( 0 );
		$items    = array_values( $order->get_items() );
		$reviewed = $items[0]->get_product_id();
		if ( ! $all_reviewed ) {
			$order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		}
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $reviewed,
				'comment_author_email' => $order->get_billing_email(),
				'comment_content'      => 'Good.',
				'comment_type'         => 'review',
				'comment_approved'     => $approved,
			)
		);
		add_comment_meta( $comment_id, 'rating', 4, true );
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );
		$tags = new \WP_HTML_Tag_Processor( $html );

		$this->assertSame( $all_reviewed, ! str_contains( $html, 'woocommerce-review-order__form' ) );
		$found = $tags->next_tag( array( 'class_name' => 'woocommerce-review-order__pending' ) );
		$this->assertSame( $shown, $found && ! $tags->get_attribute( 'hidden' ) );
	}

	/**
	 * @testdox Guests get an empty name field, required only when the store requires a name.
	 * @testWith [false, false, "1", true, true]
	 *           [false, false, "0", true, false]
	 *           [false, true, "1", true, true]
	 *           [true, true, "1", false, false]
	 *
	 * @param bool   $owned     Whether the order belongs to an account.
	 * @param bool   $signed_in Whether a customer is signed in: the owner, for an owned order.
	 * @param string $setting   Value of the require_name_email option.
	 * @param bool   $shown     Whether the field is expected.
	 * @param bool   $required  Whether it is expected to be required.
	 */
	public function test_name_field( bool $owned, bool $signed_in, string $setting, bool $shown, bool $required ): void {
		update_option( 'require_name_email', $setting );
		$user_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		$order   = OrderHelper::create_order( $owned ? $user_id : 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		wp_set_current_user( $signed_in ? $user_id : 0 );
		$_GET = array( 'key' => $order->get_order_key() );

		$tags  = new \WP_HTML_Tag_Processor( $this->render( $order->get_id() ) );
		$found = $tags->next_tag( array( 'class_name' => 'woocommerce-review-order__name-input' ) );

		$this->assertSame( $shown, $found );
		if ( $shown ) {
			$this->assertNull( $tags->get_attribute( 'value' ) );
			$this->assertSame( $required, true === $tags->get_attribute( 'required' ) );
		}
	}

	/**
	 * @testdox The completed-at meta is never overwritten on subsequent loads.
	 */
	public function test_completed_meta_is_not_overwritten(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		// Empty the order so the no-actionable-rows path falls through and
		// would re-stamp `time()` if the early-return guard were removed;
		// keeping items here lets the loop's unreviewed-item bail-out hide
		// the guard's effect and the test would pass without it.
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$preset = (string) ( time() - 3600 );
		$order->update_meta_data( SubmissionHandler::COMPLETED_META_KEY, $preset );
		$order->save();

		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( $preset, (string) $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * @testdox maybe_create_host_page() re-aligns the option with the slug-routed page when duplicates exist.
	 *
	 * Prior activation/disable cycles can leave multiple pages with slug
	 * `review-order`. WP's permalink routing resolves `/review-order/` to the
	 * lowest-id match, so the option must agree with that or `gate_request()`
	 * silently skips its work (assets never enqueue).
	 */
	public function test_maybe_create_host_page_adopts_slug_canonical_when_option_dangles(): void {
		global $wpdb;

		// Wipe whatever the shared setUp seeded so this test controls state.
		$this->reset_review_order_pages();

		$first_id  = (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Review your order',
				'post_name'    => 'review-order',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_review_order]<!-- /wp:shortcode -->',
			)
		);
		$second_id = (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Review your order',
				'post_name'    => 'review-order-alt',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_review_order]<!-- /wp:shortcode -->',
			)
		);
		// Force the slug clash that WP's uniqueness check would normally avoid.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'review-order' ), array( 'ID' => $first_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->update( $wpdb->posts, array( 'post_name' => 'review-order' ), array( 'ID' => $second_id ) );
		clean_post_cache( $first_id );
		clean_post_cache( $second_id );

		// Option absent so the fast-path short-circuit fails and reconciliation runs.
		delete_option( 'woocommerce_review_order_page_id' );
		delete_option( 'woocommerce_review_order_flush_rewrite_pending' );

		$this->endpoint->maybe_create_host_page();

		$this->assertSame( $first_id, (int) wc_get_page_id( Endpoint::PAGE_KEY ), 'option should adopt the slug-routed (lowest-id) page' );
		$this->assertSame( 'yes', get_option( 'woocommerce_review_order_flush_rewrite_pending' ), 'rewrite flush should be queued when the option moves' );
	}

	/**
	 * @testdox Installing-mode requests defer the rewrite flush until the next normal request registers the endpoint.
	 * @dataProvider provide_pending_rewrite_option_autoload_cases
	 *
	 * @param bool $autoload Whether the pending option is autoloaded.
	 */
	public function test_pending_rewrite_flush_is_deferred_during_installing_mode( bool $autoload ): void {
		global $wp_actions, $wp_rewrite;

		$this->reset_review_order_pages();
		$page_id = (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Review your order',
				'post_name'    => 'review-order',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_review_order]<!-- /wp:shortcode -->',
			)
		);
		update_option( 'woocommerce_review_order_page_id', $page_id );

		$original_installing = wp_installing();
		$original_pending    = get_option( 'woocommerce_review_order_flush_rewrite_pending', null );
		$original_queue      = get_option( 'woocommerce_queue_flush_rewrite_rules', null );
		$original_rules      = get_option( 'rewrite_rules', null );
		$original_extra      = $wp_rewrite->extra_rules_top;
		$original_generated  = $wp_rewrite->rules;
		$original_permalink  = $wp_rewrite->permalink_structure;
		$original_wp_loaded  = $wp_actions['wp_loaded'] ?? null;

		$original_alloptions = wp_load_alloptions();

		delete_option( 'woocommerce_review_order_flush_rewrite_pending' );
		add_option( 'woocommerce_review_order_flush_rewrite_pending', 'no', '', $autoload );
		$this->assertSame( 'no', get_option( 'woocommerce_review_order_flush_rewrite_pending' ), 'Prime the option cache before the install-mode write.' );
		update_option( 'woocommerce_queue_flush_rewrite_rules', 'no' );
		update_option( 'rewrite_rules', array() );
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		$wp_rewrite->extra_rules_top = array();
		add_filter( 'flush_rewrite_rules_hard', '__return_false' );
		$wp_actions['wp_loaded'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulate wp_loaded so WP_Rewrite::flush_rules() would write rules if the install guard did not return early.
		wp_installing( true );

		try {
			// Republishing the draft host page queues the flush through the install-mode write path.
			$this->endpoint->maybe_create_host_page();
			$this->endpoint->maybe_flush_pending_rewrite();

			$this->assertSame( array(), (array) get_option( 'rewrite_rules' ), 'Installing mode should not persist rewrite rules.' );
			$this->assertSame( 'no', get_option( 'woocommerce_queue_flush_rewrite_rules' ), 'A soft endpoint flush should not use the shared hard-flush queue.' );

			wp_installing( false );
			$this->assertSame( 'yes', get_option( 'woocommerce_review_order_flush_rewrite_pending' ), 'The next normal request should see the queued flush through the option cache.' );
			$this->endpoint->add_rewrite_rule();
			$this->endpoint->maybe_flush_pending_rewrite();

			$review_order_rules = array_filter(
				(array) get_option( 'rewrite_rules' ),
				static function ( $query ): bool {
					return str_contains( $query, Endpoint::QUERY_VAR . '=' );
				}
			);

			$this->assertNotEmpty( $review_order_rules, 'The next normal request should persist the endpoint registered on init.' );
			$this->assertFalse( get_option( 'woocommerce_review_order_flush_rewrite_pending', false ), 'The normal request should consume the endpoint trigger.' );
		} finally {
			wp_installing( false );
			remove_action( 'wp_loaded', array( $wp_rewrite, 'flush_rules' ) );
			remove_filter( 'flush_rewrite_rules_hard', '__return_false' );
			delete_option( 'woocommerce_review_order_flush_rewrite_pending' );
			delete_option( 'woocommerce_queue_flush_rewrite_rules' );
			delete_option( 'rewrite_rules' );
			if ( null !== $original_pending ) {
				add_option( 'woocommerce_review_order_flush_rewrite_pending', $original_pending, '', array_key_exists( 'woocommerce_review_order_flush_rewrite_pending', $original_alloptions ) );
			}
			if ( null !== $original_queue ) {
				add_option( 'woocommerce_queue_flush_rewrite_rules', $original_queue, '', array_key_exists( 'woocommerce_queue_flush_rewrite_rules', $original_alloptions ) );
			}
			if ( null !== $original_rules ) {
				add_option( 'rewrite_rules', $original_rules, '', array_key_exists( 'rewrite_rules', $original_alloptions ) );
			}
			$wp_rewrite->set_permalink_structure( $original_permalink );
			$wp_rewrite->extra_rules_top = $original_extra;
			$wp_rewrite->rules           = $original_generated;
			if ( null === $original_wp_loaded ) {
				unset( $wp_actions['wp_loaded'] );
			} else {
				$wp_actions['wp_loaded'] = $original_wp_loaded; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original action count.
			}
			wp_installing( $original_installing );
		}
	}

	/**
	 * Pending rewrite option cache locations.
	 *
	 * @return array<string, array{bool}>
	 */
	public function provide_pending_rewrite_option_autoload_cases(): array {
		return array(
			'autoloaded in alloptions' => array( true ),
			'cached by option name'    => array( false ),
		);
	}

	/**
	 * @testdox maybe_create_host_page() republishes a draft host page and queues a rewrite flush.
	 */
	public function test_maybe_create_host_page_republishes_draft_host_page(): void {
		$this->reset_review_order_pages();

		$page_id = (int) wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_title'   => 'Review your order',
				'post_name'    => 'review-order',
				'post_content' => '<!-- wp:shortcode -->[woocommerce_review_order]<!-- /wp:shortcode -->',
			)
		);
		update_option( 'woocommerce_review_order_page_id', $page_id );
		delete_option( 'woocommerce_review_order_flush_rewrite_pending' );

		$this->endpoint->maybe_create_host_page();

		$fresh = get_post( $page_id );
		$this->assertSame( 'publish', $fresh->post_status, 'draft host page should be republished' );
		$this->assertSame( 'yes', get_option( 'woocommerce_review_order_flush_rewrite_pending' ) );
	}

	/**
	 * @testdox maybe_create_host_page() preserves an intentionally empty Shop page setting.
	 */
	public function test_maybe_create_host_page_preserves_empty_shop_page_option(): void {
		// Snapshot the Shop page option before staging: option values survive the
		// per-test DB-transaction rollback (see setUp()), so the `finally` block
		// must restore the pre-test value rather than leave it deleted for later
		// tests in the same PHPUnit process.
		$original_shop_page_id = get_option( 'woocommerce_shop_page_id' );

		$this->reset_review_order_pages();
		$this->reset_shop_pages();

		$shop_page_id = (int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Shop',
				'post_name'   => 'shop',
			)
		);
		update_option( 'woocommerce_shop_page_id', '' );
		delete_option( 'woocommerce_review_order_flush_rewrite_pending' );

		$customize_review_order_page = static function ( $pages ) {
			if ( isset( $pages[ Endpoint::PAGE_KEY ] ) ) {
					$pages[ Endpoint::PAGE_KEY ]['title'] = 'Customized review order page';

					$pages[ Endpoint::PAGE_KEY ]['content'] .= '<!-- extension-customization -->';
			}
			return $pages;
		};
		$restore_shop_page           = static function ( $pages ) {
			$pages['shop'] = array(
				'name'    => 'shop',
				'title'   => 'Shop',
				'content' => '',
			);
			return $pages;
		};

		add_filter( 'woocommerce_create_pages', array( $this->endpoint, 'inject_review_order_page' ) );
		add_filter( 'woocommerce_create_pages', $customize_review_order_page, 50 );
		add_filter( 'woocommerce_create_pages', $restore_shop_page, 200 );
		try {
			$this->endpoint->maybe_create_host_page();

			$this->assertSame( '', get_option( 'woocommerce_shop_page_id' ), 'intentional empty shop page option should stay empty' );

			$review_order_page = get_post( (int) wc_get_page_id( Endpoint::PAGE_KEY ) );
			$this->assertInstanceOf( \WP_Post::class, $review_order_page, 'review order page should still be created' );
			$this->assertSame( 'Customized review order page', $review_order_page->post_title, 'earlier page-definition customizations should be preserved' );
			$this->assertStringContainsString( '<!-- extension-customization -->', $review_order_page->post_content, 'earlier content customizations should be preserved' );

			\WC_Install::create_pages();
			$this->assertSame( $shop_page_id, (int) wc_get_page_id( 'shop' ), 'a later full repair should adopt the staged Shop page' );
		} finally {
			remove_filter( 'woocommerce_create_pages', array( $this->endpoint, 'inject_review_order_page' ) );
			remove_filter( 'woocommerce_create_pages', $customize_review_order_page, 50 );
			remove_filter( 'woocommerce_create_pages', $restore_shop_page, 200 );
			$this->reset_review_order_pages();
			$this->reset_shop_pages();

			// Restore the pre-test Shop page option. `reset_shop_pages()` deletes
			// it for a clean slate; put back whatever was there before so the
			// suite's shared option state is unchanged by this test.
			if ( false !== $original_shop_page_id ) {
				update_option( 'woocommerce_shop_page_id', $original_shop_page_id );
			}
		}
	}

	/**
	 * @testdox The `woocommerce_create_pages` filter injects the Review Order entry so any caller of `WC_Install::create_pages()` (e.g. Status → Tools repair) seeds the page.
	 */
	public function test_inject_review_order_page_filter_adds_entry_for_third_party_callers(): void {
		$pages = $this->endpoint->inject_review_order_page( array() );

		$this->assertArrayHasKey( Endpoint::PAGE_KEY, $pages );
		$this->assertSame( 'review-order', $pages[ Endpoint::PAGE_KEY ]['name'] );
		$this->assertStringContainsString( '[woocommerce_review_order]', $pages[ Endpoint::PAGE_KEY ]['content'] );

		// Defensive: a non-array value passes through untouched (matches the
		// guard inside the method so other filters in the chain stay intact).
		$this->assertNull( $this->endpoint->inject_review_order_page( null ) );
	}

	/**
	 * Remove every page that could match the Review Order lookup, plus the
	 * stored option, so a test can stage a clean slate before exercising
	 * `maybe_create_host_page()`. Trashed pages must go too: `'any'` skips
	 * `trash`, but `wc_create_page()` untrashes matching pages.
	 */
	private function reset_review_order_pages(): void {
		$candidates = get_posts(
			array(
				'name'             => 'review-order',
				'post_type'        => 'page',
				'post_status'      => array_keys( get_post_stati() ),
				'numberposts'      => -1,
				'suppress_filters' => false,
			)
		);
		foreach ( $candidates as $page ) {
			wp_delete_post( (int) $page->ID, true );
		}
		delete_option( 'woocommerce_review_order_page_id' );
	}

	/**
	 * Remove every page that could match the Shop page lookup, plus the
	 * stored option, so a test can stage an intentionally empty setting.
	 * Trashed pages must go too: `'any'` skips `trash`, but
	 * `wc_create_page()` untrashes matching pages.
	 */
	private function reset_shop_pages(): void {
		$candidates = get_posts(
			array(
				'name'             => 'shop',
				'post_type'        => 'page',
				'post_status'      => array_keys( get_post_stati() ),
				'numberposts'      => -1,
				'suppress_filters' => false,
			)
		);
		foreach ( $candidates as $page ) {
			wp_delete_post( (int) $page->ID, true );
		}
		delete_option( 'woocommerce_shop_page_id' );
	}

	/**
	 * @testdox A signed-out visitor is asked to log in, not shown the form, for a registered customer's order.
	 */
	public function test_signed_out_visitor_is_redirected_to_log_in_for_a_registered_customers_order(): void {
		update_option( 'woocommerce_myaccount_page_id', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$target = $this->capture_gate_redirect();

		$this->assertNotNull( $target, 'A signed-out visitor is sent to the login page.' );
		$this->assertStringContainsString(
			rawurlencode( Endpoint::get_url( $order ) ),
			(string) $target,
			'Signing in has to come back to this order, key and all.'
		);
		$this->assertStringNotContainsString( 'wc_review_register', (string) $target, 'A new account cannot review this order.' );
	}

	/**
	 * The My Account login form posts no redirect of its own, so the return
	 * journey depends entirely on this filter reading the arg back out.
	 *
	 * @testdox Signing in returns the customer to the review page.
	 */
	public function test_login_redirect_returns_to_the_review_page(): void {
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		$review_url = Endpoint::get_url( $order );
		$login_page = add_query_arg(
			Endpoint::RETURN_QUERY_VAR,
			rawurlencode( $review_url ),
			home_url( '/my-account/' )
		);

		$this->assertSame(
			$review_url,
			$this->endpoint->maybe_return_to_review( $login_page ),
			'The arg carried to the login page has to bring them back.'
		);
	}

	/**
	 * `wp_parse_str()` already decodes the arg once, so the target must not be
	 * decoded a second time or a percent-escape in it would be lost.
	 *
	 * @testdox A percent-escape in the return target survives the round trip.
	 */
	public function test_login_redirect_preserves_percent_escapes_in_the_target(): void {
		$review_url = home_url( '/checkout/order-received/?note=a%20b' );
		$login_page = add_query_arg(
			Endpoint::RETURN_QUERY_VAR,
			rawurlencode( $review_url ),
			home_url( '/my-account/' )
		);

		$this->assertSame(
			$review_url,
			$this->endpoint->maybe_return_to_review( $login_page ),
			'A percent-escape in the target must survive, not be decoded twice.'
		);
	}

	/**
	 * @testdox A login redirect without the return arg is left alone.
	 */
	public function test_login_redirect_without_the_return_arg_is_untouched(): void {
		$plain = home_url( '/my-account/' );

		$this->assertSame( $plain, $this->endpoint->maybe_return_to_review( $plain ) );
	}

	/**
	 * @testdox An array-shaped return arg is ignored rather than cast.
	 */
	public function test_login_redirect_ignores_an_array_return_arg(): void {
		$login_page = home_url( '/my-account/?' . Endpoint::RETURN_QUERY_VAR . '[]=x' );

		$this->assertSame( $login_page, $this->endpoint->maybe_return_to_review( $login_page ) );
	}

	/**
	 * @testdox An off-site return target is refused.
	 */
	public function test_login_redirect_refuses_an_off_site_return_target(): void {
		$login_page = add_query_arg(
			Endpoint::RETURN_QUERY_VAR,
			rawurlencode( 'https://example.org/somewhere-else' ),
			home_url( '/my-account/' )
		);

		$this->assertSame(
			$login_page,
			$this->endpoint->maybe_return_to_review( $login_page ),
			'wp_validate_redirect() must keep the shopper on this host.'
		);
	}

	/**
	 * @testdox Signing in as the order's customer shows the form.
	 */
	public function test_order_owner_sees_the_form(): void {
		$customer_id = self::factory()->user->create();
		$order       = OrderHelper::create_order( $customer_id );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		wp_set_current_user( $customer_id );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-review-order__form', $html );
	}

	/**
	 * @testdox A guest order is still reachable with the key alone.
	 */
	public function test_guest_order_still_renders_for_a_signed_out_visitor(): void {
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-review-order__form', $html );
	}

	/**
	 * @testdox The known-shopper filter restores signed-out access.
	 */
	public function test_verify_known_shoppers_filter_restores_signed_out_access(): void {
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$_GET = array( 'key' => $order->get_order_key() );

		$seen = null;
		$spy  = function ( $required, $filtered_order ) use ( &$seen ) {
			unset( $required );
			$seen = $filtered_order;
			return false;
		};
		add_filter( 'woocommerce_review_order_verify_known_shoppers', $spy, 10, 2 );
		$html = $this->render( $order->get_id() );
		remove_filter( 'woocommerce_review_order_verify_known_shoppers', $spy, 10 );

		$this->assertStringContainsString( 'woocommerce-review-order__form', $html );
		$this->assertInstanceOf( WC_Order::class, $seen, 'The filter is documented as receiving the order.' );
		$this->assertSame( $order->get_id(), $seen->get_id() );
	}

	/**
	 * The filter's docblock promises this, and a refactor of render_body() into
	 * if/else would break the promise with nothing going red.
	 *
	 * @testdox Turning the known-shopper filter off does not reopen the page when an account is also required.
	 */
	public function test_known_shopper_filter_does_not_override_the_account_requirement(): void {
		update_option( 'comment_registration', 1 );
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		add_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );
		$target = $this->capture_gate_redirect();
		remove_filter( 'woocommerce_review_order_verify_known_shoppers', '__return_false' );

		$this->assertNotNull( $target, 'The filter does not waive the store-wide account requirement.' );
	}

	/**
	 * @testdox A store that requires registration to comment shows a prompt instead of the form.
	 */
	public function test_registration_required_replaces_the_form_with_a_prompt(): void {
		update_option( 'comment_registration', 1 );

		// The test install has no My Account page; stage one so the redirect
		// has somewhere to point.
		$account_page_id = (int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'My account',
				'post_name'   => 'my-account',
			)
		);
		update_option( 'woocommerce_myaccount_page_id', $account_page_id );

		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$target = $this->capture_gate_redirect();

		$this->assertNotNull( $target, 'A store requiring an account sends the visitor to log in.' );
		$this->assertStringStartsWith( wc_get_page_permalink( 'myaccount', '' ), (string) $target );
		$this->assertStringContainsString(
			Endpoint::RETURN_QUERY_VAR . '=' . rawurlencode( Endpoint::get_url( $order ) ),
			(string) $target,
			'Signing in has to come back to this order.'
		);
		$this->assertStringContainsString( 'wc_review_register=1', (string) $target, 'A new account can review a guest order.' );
	}

	/**
	 * @testdox Without a My Account page the prompt says so in plain text rather than linking elsewhere.
	 */
	public function test_registration_prompt_has_no_link_without_a_my_account_page(): void {
		update_option( 'comment_registration', 1 );
		update_option( 'woocommerce_myaccount_page_id', 0 );

		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$target = $this->capture_gate_redirect();

		$this->assertNotNull( $target );
		$this->assertStringContainsString( 'wp-login.php', (string) $target, 'With no My Account page, fall back to wp-login.' );
	}

	/**
	 * @testdox A signed-in visitor is unaffected by the registration setting.
	 */
	public function test_registration_required_leaves_a_signed_in_visitor_alone(): void {
		update_option( 'comment_registration', 1 );
		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		wp_set_current_user( self::factory()->user->create() );
		$_GET = array( 'key' => $order->get_order_key() );

		$html = $this->render( $order->get_id() );

		$this->assertStringContainsString( 'woocommerce-review-order__form', $html );
	}

	/**
	 * Byte-identical to `test_no_actionable_rows_stamps_completed_meta`, which
	 * proves this fixture does stamp, apart from the store requiring an account.
	 * So a failure here can only mean the block stopped being honoured.
	 *
	 * @testdox A visitor held at the login prompt does not stamp the completed-at meta.
	 */
	public function test_visitor_held_at_login_does_not_stamp_completed_meta(): void {
		update_option( 'comment_registration', 1 );
		$order   = OrderHelper::create_order( 0 );
		$product = WC_Helper_Product::create_simple_product();
		$order->set_billing_email( 'reviewed@example.test' );
		$order->set_status( OrderStatus::COMPLETED );
		foreach ( $order->get_items() as $item ) {
			$order->remove_item( $item->get_id() );
		}
		$order->add_product( $product, 1 );
		$order->save();

		$comment_id = (int) wp_insert_comment(
			array(
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'Already',
				'comment_author_email' => 'reviewed@example.test',
				'comment_content'      => 'Was good.',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			)
		);
		add_comment_meta( $comment_id, ItemEligibility::ORDER_META_KEY, (int) $order->get_id(), true );

		$_GET = array( 'key' => $order->get_order_key() );

		$this->render( $order->get_id() );

		$fresh = wc_get_order( $order->get_id() );
		$this->assertEmpty( $fresh->get_meta( SubmissionHandler::COMPLETED_META_KEY ) );
	}

	/**
	 * Drives `gate_request()` rather than the test-facing `render()`, so the
	 * production path is covered too.
	 *
	 * @testdox gate_request() leaves the title filters and form assets alone for a blocked visitor.
	 */
	public function test_gate_request_redirects_a_signed_out_visitor_without_touching_the_page(): void {
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$target = $this->capture_gate_redirect();

		$this->assertNotNull( $target, 'The visitor is sent to the login page.' );
		$this->assertFalse(
			has_filter( 'the_title', array( $this->endpoint, 'maybe_hide_page_title' ) ),
			'Nothing of this page is rendered, so its title filters must not be registered.'
		);
		$this->assertFalse( has_filter( 'render_block_core/post-title', array( $this->endpoint, 'maybe_hide_post_title_block' ) ) );
		$this->assertFalse( wp_script_is( 'wc-order-review', 'registered' ), 'The form assets are not needed.' );
	}

	/**
	 * `render()` is only reachable from tests; this drives the shortcode the
	 * page actually renders through.
	 *
	 * @testdox render_shortcode() returns the login prompt, not the form, for a blocked visitor.
	 */
	public function test_render_shortcode_renders_nothing_for_a_visitor_who_must_sign_in(): void {
		$order = OrderHelper::create_order( self::factory()->user->create() );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$this->assertSame(
			'',
			$this->endpoint->render_shortcode(),
			'gate_request() redirects first; the shortcode must never render the form here.'
		);
	}

	/**
	 * Flipping the shared fixtures to guest orders left `gate_request()` with
	 * no coverage for the case the review emails actually produce.
	 *
	 * @testdox gate_request() registers the title filters for the signed-in owner of a registered customer's order.
	 */
	public function test_gate_request_registers_title_filters_for_the_signed_in_owner(): void {
		$page_id     = (int) wc_get_page_id( Endpoint::PAGE_KEY );
		$customer_id = self::factory()->user->create();

		$order = OrderHelper::create_order( $customer_id );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		wp_set_current_user( $customer_id );

		global $wp, $wp_query, $wp_the_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: singular page query so is_page() returns true.
		$wp_query = new WP_Query( array( 'page_id' => $page_id ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: matching main query.
		$wp_the_query = $wp_query;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test fixture: stage a fresh WP instance carrying our query var.
		$wp                                    = new \WP();
		$wp->query_vars[ Endpoint::QUERY_VAR ] = (string) $order->get_id();
		$_GET                                  = array( 'key' => $order->get_order_key() );

		$this->endpoint->gate_request();

		$this->assertNotFalse( has_filter( 'the_title', array( $this->endpoint, 'maybe_hide_page_title' ) ) );
		$this->assertNotFalse( has_filter( 'render_block_core/post-title', array( $this->endpoint, 'maybe_hide_post_title_block' ) ) );
	}

	/**
	 * @testdox gate_request() also stops short for the registration-required arm.
	 */
	public function test_gate_request_redirects_when_the_store_requires_registration(): void {
		update_option( 'comment_registration', 1 );

		$order = OrderHelper::create_order( 0 );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$this->stage_review_order_request( $order );

		$target = $this->capture_gate_redirect();

		$this->assertNotNull( $target );
		$this->assertFalse( has_filter( 'the_title', array( $this->endpoint, 'maybe_hide_page_title' ) ) );
		$this->assertFalse( wp_script_is( 'wc-order-review', 'registered' ) );
	}

	/**
	 * @testdox The login form says why the visitor is there, offering an account only when it would help.
	 * @testWith [{"wc_review_return": "x", "wc_review_register": "1"}, "yes", "Log in or create an account to review your order."]
	 *           [{"wc_review_return": "x", "wc_review_register": "1"}, "no", "Log in to review your order."]
	 *           [{"wc_review_return": "x"}, "yes", "Log in to review your order."]
	 *           [{}, "yes", ""]
	 *
	 * @param array  $query        Query args on the login page.
	 * @param string $registration The My Account registration setting.
	 * @param string $expected     Expected notice, or empty for none.
	 */
	public function test_login_notice( array $query, string $registration, string $expected ): void {
		update_option( 'woocommerce_enable_myaccount_registration', $registration );
		$_GET = $query;

		remove_all_actions( 'woocommerce_before_customer_login_form' );
		$this->endpoint->init();

		ob_start();
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- documented in templates/myaccount/form-login.php.
		do_action( 'woocommerce_before_customer_login_form' );

		$this->assertSame( $expected, trim( wp_strip_all_tags( (string) ob_get_clean() ) ) );
	}

	/**
	 * @testdox Registering returns to the review only when a new account can review the order.
	 */
	public function test_registration_returns_to_the_review(): void {
		$this->endpoint->init();
		$review_url  = home_url( '/review-order/12/?key=abc' );
		$owned_order = add_query_arg( Endpoint::RETURN_QUERY_VAR, rawurlencode( $review_url ), home_url( '/my-account/' ) );
		$guest_order = add_query_arg( 'wc_review_register', '1', $owned_order );

		// phpcs:disable WooCommerce.Commenting.CommentHooks.MissingHookComment -- documented in includes/class-wc-form-handler.php.
		$this->assertSame( $review_url, apply_filters( 'woocommerce_registration_redirect', $guest_order ) );
		$this->assertSame( $owned_order, apply_filters( 'woocommerce_registration_redirect', $owned_order ) );
		// phpcs:enable WooCommerce.Commenting.CommentHooks.MissingHookComment
	}
}
