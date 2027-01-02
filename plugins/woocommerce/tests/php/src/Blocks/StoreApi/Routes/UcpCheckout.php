<?php
/**
 * UCP Checkout Route Tests.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Routes\V1\Ucp\AbstractCheckoutRoute;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\CheckoutSessionClaim;
use Automattic\WooCommerce\StoreApi\Utilities\Ucp\Utils;

/**
 * Tests for the /wc/ucp/v1/checkout-sessions endpoints.
 */
class UcpCheckout extends ControllerTestCase {
	/**
	 * Protocol version the suite runs under.
	 */
	protected const VERSION = '2026-04-08';

	/**
	 * What the version adds to a fulfillment destination in a response.
	 */
	protected const DESTINATION_TYPE = array();

	/**
	 * Published product IDs shared by the class.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * Option behind the `ucp` feature.
	 */
	private const FEATURE_OPTION = 'woocommerce_feature_ucp_enabled';

	/**
	 * The WC() singletons the harness set up, restored after each test.
	 *
	 * @var array{session: \WC_Session|null, customer: \WC_Customer|null, cart: \WC_Cart|null}
	 */
	private $wc_globals_backup = array();

	/**
	 * Create immutable fixtures before route registration starts.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::$product_ids = array_map(
			static function ( $product ) {
				return $product->get_id();
			},
			self::create_class_fixture_products(
				array(
					array(
						'name'          => 'UCP Checkout Mug',
						'regular_price' => '19.99',
						'price'         => '19.99',
					),
					array(
						'name'          => 'UCP Checkout Poster',
						'regular_price' => '5.00',
						'price'         => '5.00',
					),
				)
			)
		);
	}

	/**
	 * Delete class fixtures.
	 */
	public static function wpTearDownAfterClass(): void {
		self::delete_class_fixture_products( self::$product_ids );
	}

	/**
	 * Enable the UCP routes and start from a fresh request.
	 */
	protected function setUp(): void {
		parent::setUp();

		update_option( self::FEATURE_OPTION, 'yes' );
		$this->initialize_store_api_server();

		$this->wc_globals_backup = array(
			'session'  => WC()->session,
			'customer' => WC()->customer,
			'cart'     => WC()->cart,
		);

		// No request has run yet, so there is nothing to persist. Saving here would write the harness's own
		// session, and leave its cookie flag and its concurrency baseline changed for every later test.
		$this->simulate_new_request( '', false );
	}

	/**
	 * Restore the WC() singletons and the token slot.
	 */
	protected function tearDown(): void {
		unset( $_SERVER['HTTP_CART_TOKEN'] );

		if ( WC()->session ) {
			WC()->session->set( AbstractCheckoutRoute::CHECKOUT_SESSION_KEY, null );
			WC()->session->set( 'store_api_draft_order', null );
		}

		WC()->session  = $this->wc_globals_backup['session'];
		WC()->customer = $this->wc_globals_backup['customer'];
		WC()->cart     = $this->wc_globals_backup['cart'];
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'], $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] );

		parent::tearDown();
	}

	/**
	 * Dispatch a request with a JSON body.
	 *
	 * @param string $method HTTP method.
	 * @param string $path Route path under /wc/ucp/v1.
	 * @param array  $body Request body.
	 * @param array  $headers Extra request headers; an `Idempotency-Key` replaces the fresh one.
	 * @return \WP_REST_Response
	 */
	protected function request( string $method, string $path, array $body = array(), array $headers = array() ) {
		$request = new \WP_REST_Request( $method, '/wc/ucp/v1' . $path );
		$request->set_headers( $headers );
		// This class names no version, as an agent of the default one may; a subclass names its own.
		if ( self::VERSION !== static::VERSION && null === $request->get_header( 'UCP-Agent' ) ) {
			$request->set_header( 'UCP-Agent', 'profile="https://agent.example/profile.json"; version="' . static::VERSION . '"' );
		}
		$request->set_header( 'content-type', 'application/json' );
		// A write needs a key of its own; the key itself is the UcpIdempotency suite's concern.
		if ( null === $request->get_header( 'Idempotency-Key' ) ) {
			$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
		}
		$request->set_body( wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Persist the current session and drop the WC() singletons, as the end of a real request does.
	 *
	 * @param string $cart_token Cart token the next request carries, or '' for none.
	 * @param bool   $persist    Whether to save the current session first, as the end of a request does.
	 */
	private function simulate_new_request( string $cart_token = '', bool $persist = true ): void {
		if ( $persist && WC()->session ) {
			if ( WC()->session instanceof \WC_Session_Handler ) {
				// save_data() is a no-op without a session cookie, which this suite never sends.
				$has_cookie = new \ReflectionProperty( WC()->session, '_has_cookie' );
				$has_cookie->setAccessible( true );
				$has_cookie->setValue( WC()->session, true );
			}

			WC()->session->save_data();
		}

		if ( '' === $cart_token ) {
			unset( $_SERVER['HTTP_CART_TOKEN'] );
		} else {
			$_SERVER['HTTP_CART_TOKEN'] = $cart_token;
		}

		if ( WC()->cart instanceof \WC_Cart ) {
			// A real request ends with its cart; left hooked, this one would go on saving itself into later sessions.
			$cart_session = new \ReflectionProperty( \WC_Cart::class, 'session' );
			$cart_session->setAccessible( true );
			remove_action( 'woocommerce_after_calculate_totals', array( $cart_session->getValue( WC()->cart ), 'set_session' ), 1000 );
		}

		WC()->session  = null;
		WC()->customer = null;
		WC()->cart     = null;
		unset( $GLOBALS['wp_actions']['woocommerce_load_cart_from_session'], $GLOBALS['wp_actions']['woocommerce_after_calculate_totals'] );
	}

	/**
	 * Build a UCP line item for one of the fixture products.
	 *
	 * @param int $index Fixture index.
	 * @param int $quantity Quantity.
	 * @return array
	 */
	private function line_item( int $index, int $quantity ): array {
		return array(
			'item'     => array( 'id' => (string) self::$product_ids[ $index ] ),
			'quantity' => $quantity,
		);
	}

	/**
	 * Create a checkout holding one mug, or the given line item, with everything it needs to complete.
	 *
	 * @param array|null $line_item Line item to check out instead of the mug.
	 * @return array The response data.
	 */
	protected function create_ready_checkout( ?array $line_item = null ): array {
		$response = $this->request(
			'POST',
			'/checkout-sessions',
			array(
				'line_items'       => array( $line_item ?? $this->line_item( 0, 1 ) ),
				'buyer'            => array(
					'email'        => 'buyer@example.com',
					'first_name'   => 'Ada',
					'last_name'    => 'Buyer',
					'phone_number' => '5550100',
				),
				'shipping_address' => array(
					'street_address'   => '1 Main St',
					'address_locality' => 'San Francisco',
					'address_region'   => 'CA',
					'postal_code'      => '94103',
					'address_country'  => 'US',
				),
			)
		);

		$this->assertSame( 201, $response->get_status() );

		return $response->get_data();
	}

	/**
	 * @testdox The checkout routes do not exist while the UCP feature is off.
	 */
	public function test_routes_are_not_registered_by_default(): void {
		delete_option( self::FEATURE_OPTION );
		$this->initialize_store_api_server();

		$this->assertSame( 404, $this->request( 'POST', '/checkout-sessions' )->get_status() );
		$this->assertSame( 'rest_no_route', $this->request( 'GET', '/checkout-sessions/abc' )->get_data()['code'] );
	}

	/**
	 * @testdox Creating from line items applies the lines and the buyer, and derives the status.
	 */
	public function test_create_from_line_items(): void {
		$data = $this->create_ready_checkout();

		$this->assertSame( array( 'dev.ucp.shopping.checkout', 'dev.ucp.shopping.discount', 'dev.ucp.shopping.fulfillment' ), array_keys( $data['ucp']['capabilities'] ) );
		$this->assertInstanceOf( \stdClass::class, $data['ucp']['payment_handlers'], 'A checkout envelope must carry the payment_handlers registry.' );
		$this->assertSame( 'ready_for_complete', $data['status'] );
		$this->assertSame( 'buyer@example.com', $data['buyer']['email'] );
		$this->assertSame( 1999, $data['line_items'][0]['item']['price'] );
		$this->assertArrayNotHasKey( 'continue_url', $data );

		$missing = $this->request( 'POST', '/checkout-sessions', array() );
		$this->assertSame( 400, $missing->get_status(), 'line_items is required without a cart_id.' );
	}

	/**
	 * @testdox A replayed create answers the same body, with payment_handlers still an empty object.
	 */
	public function test_replay_keeps_the_empty_payment_handlers_object(): void {
		$key   = wp_generate_uuid4();
		$body  = array( 'line_items' => array( $this->line_item( 0, 1 ) ) );
		$first = $this->request( 'POST', '/checkout-sessions', $body, array( 'Idempotency-Key' => $key ) );
		$this->assertSame( 201, $first->get_status() );
		$this->simulate_new_request();
		$replay = $this->request( 'POST', '/checkout-sessions', $body, array( 'Idempotency-Key' => $key ) );

		$this->assertSame( 'true', $replay->get_headers()['Idempotency-Replayed'] ?? '' );
		$this->assertInstanceOf( \stdClass::class, $replay->get_data()['ucp']['payment_handlers'] );
		$this->assertSame( wp_json_encode( $first->get_data() ), wp_json_encode( $replay->get_data() ) );
	}

	/**
	 * Version cases for the `UCP-Agent` header.
	 *
	 * @return array<string, array{string, int}>
	 */
	public function provider_agent_versions(): array {
		$profile = 'profile="https://agent.example/profile.json"';

		return array(
			'supported'                   => array( $profile . '; version="' . Utils::VERSION . '"', 201 ),
			'newer'                       => array( $profile . '; version="2099-01-01"', 422 ),
			'older'                       => array( $profile . '; version="2026-01-23"', 422 ),
			'bare comma'                  => array( $profile . ',version="2099-01-01"', 422 ),
			'duplicate, unsupported last' => array( $profile . ', version="' . Utils::VERSION . '", version="2099-01-01"', 422 ),
			'duplicate, supported last'   => array( $profile . ', version="2099-01-01", version="' . Utils::VERSION . '"', 201 ),
			'escaped quote, newer'        => array( $profile . ', note="a\\"b", version="2099-01-01"', 422 ),
			'escaped quote, supported'    => array( $profile . ', note="a\\"b", version="' . Utils::VERSION . '"', 201 ),
		);
	}

	/**
	 * Only the protocol version the store implements is served.
	 *
	 * @dataProvider provider_agent_versions
	 *
	 * @param string $header UCP-Agent header.
	 * @param int    $status Expected HTTP status.
	 */
	public function test_agent_version_is_negotiated( string $header, int $status ): void {
		$response = $this->request(
			'POST',
			'/checkout-sessions',
			array( 'line_items' => array( $this->line_item( 0, 1 ) ) ),
			array( 'UCP-Agent' => $header )
		);

		$this->assertSame( $status, $response->get_status() );
		if ( 422 === $status ) {
			$this->assertSame( 'version_unsupported', $response->get_data()['messages'][0]['code'] );
		}
	}

	/**
	 * @testdox Creating from a cart keeps the cart id and contents; a checkout without a buyer email is incomplete.
	 */
	public function test_create_from_cart_id(): void {
		$cart = $this->request( 'POST', '/carts', array( 'line_items' => array( $this->line_item( 1, 3 ) ) ) )->get_data();
		$this->simulate_new_request();

		$response = $this->request( 'POST', '/checkout-sessions', array( 'cart_id' => $cart['id'] ) );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( $cart['id'], $data['id'] );
		$this->assertSame( 3, $data['line_items'][0]['quantity'] );
		$this->assertSame( 'incomplete', $data['status'] );
		$this->assertContains( '$.buyer.email', array_column( $data['messages'], 'path' ) );
	}

	/**
	 * @testdox An id that never named a checkout is a 404, from the path or from cart_id.
	 */
	public function test_unknown_id_is_not_found(): void {
		$get = $this->request( 'GET', '/checkout-sessions/not-a-token' );
		$this->assertSame( 404, $get->get_status() );
		$this->assertSame( 'not_found', $get->get_data()['messages'][0]['code'] );

		$this->assertSame( 404, $this->request( 'POST', '/checkout-sessions', array( 'cart_id' => 'not-a-token' ) )->get_status() );

		// A real cart that was never promoted is not a checkout.
		$cart = $this->request( 'POST', '/carts', array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) )->get_data();
		$this->assertSame( 404, $this->request( 'GET', '/checkout-sessions/' . $cart['id'] )->get_status() );
	}

	/**
	 * @testdox An update replaces the lines and cancels an order already handed off for the old ones.
	 */
	public function test_update_replaces_line_items(): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$handed_off = (int) WC()->session->get( 'store_api_draft_order' );

		$data = $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array( 'line_items' => array( $this->line_item( 1, 2 ) ) ) )->get_data();

		$this->assertCount( 1, $data['line_items'] );
		$this->assertSame( (string) self::$product_ids[1], $data['line_items'][0]['item']['id'] );
		$this->assertSame( 2, $data['line_items'][0]['quantity'] );
		$this->assertSame( 'ready_for_complete', $data['status'] );
		$this->assertTrue( wc_get_order( $handed_off )->has_status( OrderStatus::CANCELLED ), 'An order for the old lines must no longer be payable.' );
		$this->assertNotSame( $handed_off, (int) WC()->session->get( 'store_api_draft_order' ) );

		// An order cancelled behind the checkout's back, as the hold-stock timer does, drops the hand-off.
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->update_status( OrderStatus::CANCELLED );
		$this->assertSame( 'ready_for_complete', $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data()['status'] );
	}

	/**
	 * @testdox An update that changes nothing keeps the hand-off, and one refused after changing the lines drops it.
	 */
	public function test_update_drops_the_hand_off_only_for_a_change(): void {
		$created   = $this->create_ready_checkout();
		$path      = '/checkout-sessions/' . $created['id'];
		$completed = $this->request( 'POST', $path . '/complete' )->get_data();
		$order_id  = (int) WC()->session->get( 'store_api_draft_order' );

		foreach ( array( array(), array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) ) as $body ) {
			$this->simulate_new_request( $created['id'] );
			$same = $this->request( 'PUT', $path, $body )->get_data();
			$this->assertSame( $completed['continue_url'], $same['continue_url'] ?? null );
			$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::PENDING ) );
		}

		$refused = $this->request(
			'PUT',
			$path,
			array(
				'line_items'       => array( $this->line_item( 1, 2 ) ),
				'shipping_address' => array( 'address_country' => 'ZZ' ),
			)
		);

		$this->assertSame( 400, $refused->get_status() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ), 'The lines changed, so the order for the old ones must not stay payable.' );
		$this->assertArrayNotHasKey( 'continue_url', $this->request( 'GET', $path )->get_data() );

		// A cart changed through the Store API after a hand-off makes it stale before the update arrives.
		$this->request( 'POST', $path . '/complete' );
		$stale = (int) WC()->session->get( 'store_api_draft_order' );
		WC()->cart->set_quantity( (string) array_key_first( WC()->cart->get_cart() ), 3 );

		$this->assertArrayNotHasKey( 'continue_url', $this->request( 'PUT', $path, array() )->get_data() );
		$this->assertTrue( wc_get_order( $stale )->has_status( OrderStatus::CANCELLED ) );
	}

	/**
	 * @testdox An order paid, or put on hold, while an update is under way stays the checkout's order.
	 * @testWith ["processing", "completed"]
	 *           ["on-hold", "complete_in_progress"]
	 *
	 * @param string $order_status Status the order moves to mid-request.
	 * @param string $expected     Checkout status afterwards.
	 */
	public function test_update_keeps_an_order_paid_mid_request( string $order_status, string $expected ): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );

		$pay = static function () use ( $order_id, $order_status ) {
			wc_get_order( $order_id )->update_status( $order_status );
		};
		add_action( 'woocommerce_add_to_cart', $pay );
		$updated = $this->request( 'PUT', $path, array( 'line_items' => array( $this->line_item( 1, 1 ) ) ) )->get_data();
		remove_action( 'woocommerce_add_to_cart', $pay );
		$this->assertSame( $expected, $updated['status'] );
		$this->assertSame( (string) self::$product_ids[0], $updated['line_items'][0]['item']['id'], 'A paid checkout lists what was paid for, not the late change.' );

		$this->assertSame( $expected, $this->request( 'GET', $path )->get_data()['status'] );
		$this->assertSame( $order_id, (int) WC()->session->get( 'ucp_checkout' )['order_id'] );
	}

	/**
	 * @testdox An order that could not be cancelled stays the checkout's order, so no second one is handed off beside it.
	 */
	public function test_failed_cancellation_keeps_the_hand_off(): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );
		WC()->cart->set_quantity( (string) array_key_first( WC()->cart->get_cart() ), 2 );

		$fail = static function ( $order ) {
			if ( $order->has_status( OrderStatus::CANCELLED ) ) {
				throw new \Exception( 'Save failed.' );
			}
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$statuses = array(
			$this->request( 'POST', $path . '/complete' )->get_status(),
			$this->request( 'POST', $path . '/cancel' )->get_status(),
		);
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$this->assertSame( array( 500, 500 ), $statuses );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::PENDING ) );
		$this->assertSame( $order_id, (int) WC()->session->get( 'ucp_checkout' )['order_id'] );
		$this->assertCount(
			1,
			wc_get_orders(
				array(
					'status' => 'any',
					'return' => 'ids',
					'limit'  => -1,
				)
			)
		);

		$this->assertArrayHasKey( 'continue_url', $this->request( 'POST', $path . '/complete' )->get_data() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ), 'The retry cancels the order the failed attempt left payable.' );
	}

	/**
	 * @testdox A request using another idempotency key is refused while another request holds the checkout's claim.
	 *
	 * @dataProvider provide_claimed_requests
	 *
	 * @param string $method HTTP method.
	 * @param string $suffix Path after the checkout id.
	 */
	public function test_checkout_changes_are_refused_while_the_checkout_is_claimed( string $method, string $suffix ): void {
		$created = $this->create_ready_checkout();
		$claim   = CheckoutSessionClaim::acquire( Utils::session_id_payload( $created['id'] )['user_id'] );

		if ( ! $claim instanceof CheckoutSessionClaim ) {
			$this->fail( 'The test must own the checkout claim.' );
		}

		try {
			$response = $this->request( $method, '/checkout-sessions/' . $created['id'] . $suffix );

			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
			$this->assertSame( 0, (int) WC()->session->get( 'store_api_draft_order' ), 'The refused worker must not create an order.' );
			$this->assertSame( 200, $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_status(), 'A read is not a change, so it needs no claim.' );
		} finally {
			$claim->release();
		}
	}

	/**
	 * Requests that change a checkout.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provide_claimed_requests(): array {
		return array(
			'complete' => array( 'POST', '/complete' ),
			'update'   => array( 'PUT', '' ),
			'cancel'   => array( 'POST', '/cancel' ),
		);
	}

	/**
	 * @testdox A request whose stale claim was taken over cannot release its new owner's claim.
	 */
	public function test_a_claim_taken_over_is_not_released_by_its_first_owner(): void {
		global $wpdb;

		$first = CheckoutSessionClaim::acquire( 't_stale_owner' );
		$age   = static function () use ( $wpdb ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ages the claim past the takeover window.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys SET created_at = %s WHERE idempotency_key LIKE %s", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), 'ucp-checkout:%' ) );
		};

		$age();
		$this->assertTrue( $first->is_held() );
		$this->assertFalse( CheckoutSessionClaim::acquire( 't_stale_owner' ), 'A claim its owner proved it holds is renewed, not stale.' );

		$age();
		$second = CheckoutSessionClaim::acquire( 't_stale_owner' );

		$this->assertInstanceOf( CheckoutSessionClaim::class, $first );
		$this->assertInstanceOf( CheckoutSessionClaim::class, $second, 'A stale claim can be taken over.' );

		$first->release();

		$this->assertFalse( $first->is_held() );
		$this->assertFalse( CheckoutSessionClaim::acquire( 't_stale_owner' ), 'The first owner must not free the claim its new owner holds.' );

		$second->release();
	}

	/**
	 * @testdox A completion that lost its claim to another request before writing the order is refused and makes no order.
	 */
	public function test_complete_refuses_to_write_an_order_after_losing_its_claim(): void {
		global $wpdb;

		$created = $this->create_ready_checkout();

		// Runs after the claim is taken and before the order is written, where a takeover would land.
		$other_request_takes_over = static function ( $needs_payment ) use ( $wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewrites the claim's owner as a takeover would.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys SET request_fingerprint = %s WHERE idempotency_key LIKE %s", str_repeat( 'a', 64 ), 'ucp-checkout:%' ) );

			return $needs_payment;
		};
		add_filter( 'woocommerce_cart_needs_payment', $other_request_takes_over );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		} finally {
			remove_filter( 'woocommerce_cart_needs_payment', $other_request_takes_over );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_ucp_idempotency_keys WHERE idempotency_key LIKE %s", 'ucp-checkout:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drops the simulated owner's claim.
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
		$this->assertSame( 0, (int) WC()->session->get( 'store_api_draft_order' ), 'The request that lost its claim must not create an order.' );
	}

	/**
	 * @testdox A completion that lost its claim while writing the order leaves it a draft the payment page refuses.
	 */
	public function test_complete_leaves_a_draft_after_losing_its_claim_while_writing_the_order(): void {
		global $wpdb;

		$created = $this->create_ready_checkout();

		// Runs once the order is written and before it is made payable.
		$other_request_takes_over = static function () use ( $wpdb ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewrites the claim's owner as a takeover would.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys SET request_fingerprint = %s WHERE idempotency_key LIKE %s", str_repeat( 'a', 64 ), 'ucp-checkout:%' ) );
		};
		add_action( 'woocommerce_store_api_checkout_update_order_meta', $other_request_takes_over );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		} finally {
			remove_action( 'woocommerce_store_api_checkout_update_order_meta', $other_request_takes_over );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_ucp_idempotency_keys WHERE idempotency_key LIKE %s", 'ucp-checkout:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drops the simulated owner's claim.
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
		$this->assertTrue( wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->has_status( OrderStatus::CHECKOUT_DRAFT ), 'The order must not be left payable.' );
	}

	/**
	 * @testdox A completion that lost its claim after making its order payable cancels that order, whether or not building the response then throws.
	 *
	 * @testWith [false, 409]
	 *           [true, 500]
	 *
	 * @param bool $throws Whether building the response then throws.
	 * @param int  $status Expected response status.
	 */
	public function test_complete_cancels_its_order_after_losing_its_claim_once_payable( bool $throws, int $status ): void {
		global $wpdb;

		$created = $this->create_ready_checkout();

		$throw = static function () {
			throw new \RuntimeException( 'Refused.' );
		};

		// Runs once the order is payable and before the session that records it is saved.
		$order_id                 = 0;
		$other_request_takes_over = static function ( $order ) use ( $wpdb, &$order_id, $throws, $throw ): void {
			$order_id = $order->get_id();

			if ( $throws ) {
				add_filter( 'woocommerce_order_is_paid', $throw );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewrites the claim's owner as a takeover would.
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys SET request_fingerprint = %s WHERE idempotency_key LIKE %s", str_repeat( 'a', 64 ), 'ucp-checkout:%' ) );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $other_request_takes_over );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		} finally {
			remove_action( 'woocommerce_store_api_checkout_order_processed', $other_request_takes_over );
			remove_filter( 'woocommerce_order_is_paid', $throw );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_ucp_idempotency_keys WHERE idempotency_key LIKE %s", 'ucp-checkout:%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drops the simulated owner's claim.
		}

		$this->assertSame( $status, $response->get_status() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ), 'An order no session records must not stay payable.' );
	}

	/**
	 * @testdox A completion refused as it ends cancels its order, so a retry leaves one payable order, not two.
	 */
	public function test_complete_refused_as_it_ends_leaves_one_payable_order_after_a_retry(): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'] . '/complete';
		$this->simulate_new_request();

		// Fails the claim renewals made once the order is payable, the last of them as the request ends.
		$fail_renewal  = static function ( $sql ) {
			return 0 === strpos( $sql, 'UPDATE' ) && false !== strpos( $sql, 'wc_ucp_idempotency_keys' ) && false !== strpos( $sql, 'SET `created_at`' ) ? '' : $sql;
		};
		$order_id      = 0;
		$renewals_fail = static function ( $order ) use ( &$order_id, $fail_renewal ): void {
			$order_id = $order->get_id();
			add_filter( 'query', $fail_renewal );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $renewals_fail );

		try {
			$response = $this->request( 'POST', $path );
		} finally {
			remove_action( 'woocommerce_store_api_checkout_order_processed', $renewals_fail );
			remove_filter( 'query', $fail_renewal );
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ), 'An order no session records must not stay payable.' );

		$this->simulate_new_request( '', false );
		$retry = $this->request( 'POST', $path )->get_data();

		$this->assertNotEmpty( $retry['continue_url'] );
		$this->assertCount( 1, wc_get_orders( array( 'status' => OrderStatus::PENDING ) ) );
	}

	/**
	 * @testdox A completion whose order lock another request took while it ran leaves the order a draft.
	 */
	public function test_complete_leaves_a_draft_after_losing_its_order_lock(): void {
		global $wpdb;

		$created = $this->create_ready_checkout();

		// A refused first attempt leaves the draft the second one reuses, and so locks as it opens the checkout.
		$refuse = static function ( $order, $errors ) {
			$errors->add( 'refused', 'Refused by an extension.' );
		};
		add_action( 'woocommerce_checkout_validate_order_before_payment', $refuse, 10, 2 );
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		remove_action( 'woocommerce_checkout_validate_order_before_payment', $refuse, 10 );

		$lock = OrderController::ORDER_LOCK_OPTION_PREFIX . (int) WC()->session->get( 'store_api_draft_order' );

		// Runs once the order is written and before it is made payable.
		$other_request_takes_the_lock = static function () use ( $wpdb, $lock ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewrites the lock's owner as a takeover of a lapsed lock would.
			$wpdb->update( $wpdb->options, array( 'option_value' => number_format( microtime( true ) + 60, 6, '.', '' ) ), array( 'option_name' => $lock ) );
		};
		add_action( 'woocommerce_store_api_checkout_update_order_meta', $other_request_takes_the_lock );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		} finally {
			remove_action( 'woocommerce_store_api_checkout_update_order_meta', $other_request_takes_the_lock );
			$wpdb->delete( $wpdb->options, array( 'option_name' => $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drops the simulated owner's lock.
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
		$this->assertTrue( wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->has_status( OrderStatus::CHECKOUT_DRAFT ), 'The order must not be left payable.' );
	}

	/**
	 * @testdox A request that lost its claim is refused and saves nothing over what the claim's new owner saved.
	 */
	public function test_a_request_that_lost_its_claim_does_not_save_its_session(): void {
		global $wpdb;

		$created     = $this->create_ready_checkout();
		$session_key = Utils::session_id_payload( $created['id'] )['user_id'];
		$handed_off  = array(
			'created_at' => time(),
			'order_id'   => 999999,
		);
		$this->simulate_new_request();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads and writes the claim and session rows as another request would.
		$persisted = static function () use ( $wpdb, $session_key ): array {
			return (array) maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", $session_key ) ) );
		};

		// Runs once the cancel has changed its session, where a takeover and the new owner's save would land.
		$other_request_takes_over = static function ( $needs_payment ) use ( $wpdb, $session_key, $persisted, $handed_off ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_ucp_idempotency_keys SET request_fingerprint = %s WHERE idempotency_key LIKE %s", str_repeat( 'a', 64 ), 'ucp-checkout:%' ) );
			$data = array_merge( $persisted(), array( AbstractCheckoutRoute::CHECKOUT_SESSION_KEY => $handed_off ) );
			$wpdb->update( $wpdb->prefix . 'woocommerce_sessions', array( 'session_value' => maybe_serialize( $data ) ), array( 'session_key' => $session_key ) );

			return $needs_payment;
		};
		add_filter( 'woocommerce_cart_needs_payment', $other_request_takes_over );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/cancel' );
		} finally {
			remove_filter( 'woocommerce_cart_needs_payment', $other_request_takes_over );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_ucp_idempotency_keys WHERE idempotency_key LIKE %s", 'ucp-checkout:%' ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$this->assertSame( 409, $response->get_status(), 'A cancellation that was not saved must not be reported as made.' );
		$this->assertSame( $handed_off, $persisted()[ AbstractCheckoutRoute::CHECKOUT_SESSION_KEY ], 'The request must not save over the new owner\'s state.' );
		$this->assertFalse( has_action( 'shutdown', array( WC()->session, 'save_data' ) ), 'Nor may it save at shutdown.' );
	}

	/**
	 * @testdox A request that loaded its session before another request saved it is refused and leaves that save alone.
	 *
	 * @dataProvider provide_stale_requests
	 *
	 * @param bool   $promoted Whether the cart is already a checkout when the request loads it.
	 * @param string $suffix Path after `/checkout-sessions`, with `%s` for the id; none sends the id as `cart_id`.
	 */
	public function test_a_session_another_request_changed_after_it_loaded_is_refused( bool $promoted, string $suffix ): void {
		global $wpdb;

		$created     = $promoted ? $this->create_ready_checkout() : $this->request( 'POST', '/carts', array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) )->get_data();
		$session_key = Utils::session_id_payload( $created['id'] )['user_id'];
		$handed_off  = array(
			'created_at' => time(),
			'order_id'   => 999999,
		);
		$this->simulate_new_request();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads and writes the session row as another request would.
		$persisted = static function () use ( $wpdb, $session_key ): array {
			return (array) maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s", $session_key ) ) );
		};

		// Fires once the request has loaded its session, where another request's save would land.
		$other_request_saves = static function () use ( $wpdb, $session_key, $persisted, $handed_off ): void {
			$data = array_merge( $persisted(), array( AbstractCheckoutRoute::CHECKOUT_SESSION_KEY => $handed_off ) );
			$wpdb->update( $wpdb->prefix . 'woocommerce_sessions', array( 'session_value' => maybe_serialize( $data ) ), array( 'session_key' => $session_key ) );
		};
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		add_action( 'woocommerce_cart_loaded_from_session', $other_request_saves );

		try {
			$response = '' === $suffix
				? $this->request( 'POST', '/checkout-sessions', array( 'cart_id' => $created['id'] ) )
				: $this->request( 'POST', '/checkout-sessions' . sprintf( $suffix, $created['id'] ) );
		} finally {
			remove_action( 'woocommerce_cart_loaded_from_session', $other_request_saves );
		}

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'CONFLICT', $response->get_data()['messages'][0]['code'] );
		$this->assertSame( 0, (int) WC()->session->get( 'store_api_draft_order' ), 'The refused request must not create an order.' );
		$this->assertSame( $handed_off, $persisted()[ AbstractCheckoutRoute::CHECKOUT_SESSION_KEY ], 'The refused request must not overwrite the other request\'s hand-off.' );
	}

	/**
	 * Requests that write to a checkout's session.
	 *
	 * @return array<string, array{bool, string}>
	 */
	public function provide_stale_requests(): array {
		return array(
			'complete'            => array( true, '/%s/complete' ),
			'promotion of a cart' => array( false, '' ),
		);
	}

	/**
	 * @testdox Completing again returns the hand-off unchanged with a warning, and no request that leaves it standing saves the order the buyer may be paying.
	 */
	public function test_complete_again_returns_the_hand_off_unchanged(): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$first   = $this->request( 'POST', $path . '/complete' )->get_data();
		$order   = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$order->update_status( OrderStatus::FAILED );
		$processed = did_action( 'woocommerce_store_api_checkout_order_processed' );
		$saves     = 0;
		$count     = static function ( $saved ) use ( &$saves, $order ) {
			$saves += (int) ( $saved->get_id() === $order->get_id() );
		};

		add_action( 'woocommerce_before_order_object_save', $count );
		$second = $this->request( 'POST', $path . '/complete' )->get_data();
		$this->request( 'PUT', $path, array() );
		remove_action( 'woocommerce_before_order_object_save', $count );

		$this->assertSame( 0, $saves, 'Neither a repeated complete nor an update that changes nothing saves the order.' );
		$this->assertSame( $first['continue_url'], $second['continue_url'] );
		$this->assertContains( 'ALREADY_HANDED_OFF', array_column( $second['messages'], 'code' ) );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::FAILED ), 'A failed order the buyer may be retrying is not reset.' );
		$this->assertSame( $processed, did_action( 'woocommerce_store_api_checkout_order_processed' ) );
	}

	/**
	 * @testdox Completing a changed cart makes no second order when the first is paid while the request is under way.
	 */
	public function test_complete_stops_for_an_order_paid_mid_request(): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );
		WC()->cart->set_quantity( (string) array_key_first( WC()->cart->get_cart() ), 2 );

		// Fires while the cart response is built, after the checkout was found open.
		$pay = static function ( $ids ) use ( $order_id ) {
			wc_get_order( $order_id )->update_status( OrderStatus::PROCESSING );

			return $ids;
		};
		add_filter( 'woocommerce_cart_crosssell_ids', $pay );
		$response = $this->request( 'POST', $path . '/complete' );
		remove_filter( 'woocommerce_cart_crosssell_ids', $pay );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $order_id, (int) WC()->session->get( 'ucp_checkout' )['order_id'] );
		$this->assertSame( (string) $order_id, $this->request( 'GET', $path )->get_data()['order']['id'] );
	}

	/**
	 * @testdox A paid checkout reads from its order, whatever happens to the product afterwards.
	 */
	public function test_completed_checkout_reads_from_the_order(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 1,
				'regular_price'  => 10,
				'price'          => 10,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 1,
			)
		);
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );

		// Paying takes the last unit; the price is raised afterwards.
		wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->payment_complete();
		$product = wc_get_product( $product->get_id() );
		$product->set_regular_price( '25' );
		$product->save();
		$this->simulate_new_request( $created['id'] );

		$paid = $this->request( 'GET', $path )->get_data();

		$this->assertSame( 'completed', $paid['status'] );
		$this->assertSame( $created['totals'], $paid['totals'] );
		$this->assertSame( $created['line_items'][0]['item'], $paid['line_items'][0]['item'] );
		$this->assertSame( $created['line_items'][0]['totals'], $paid['line_items'][0]['totals'] );
		$this->assertArrayNotHasKey( 'messages', $paid, 'The buyer\'s own purchase must not read as a stock problem.' );
	}

	/**
	 * @testdox A paid checkout keeps the variant id naming the value chosen for an "Any" variation, whatever happens to the variation afterwards.
	 */
	public function test_completed_checkout_keeps_the_variant_id_of_an_any_variation(): void {
		$children   = \WC_Helper_Product::create_variation_product()->get_children();
		$variant_id = end( $children ) . ':pa_number=1';
		$created    = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => $variant_id ),
				'quantity' => 1,
			)
		);
		$path       = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );

		wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->payment_complete();

		// The variation stops leaving its number as "Any".
		$variation = wc_get_product( end( $children ) );
		$variation->set_attributes( array_merge( $variation->get_attributes(), array( 'pa_number' => '0' ) ) );
		$variation->save();
		$this->simulate_new_request( $created['id'] );

		$this->assertSame( $variant_id, $this->request( 'GET', $path )->get_data()['line_items'][0]['item']['id'] );
	}

	/**
	 * @testdox A checkout paid once stays completed when its order is later refunded or cancelled, so it cannot be completed again.
	 * @testWith ["processing", "cancelled"]
	 *           ["on-hold", "refunded"]
	 *
	 * @param string $paid_status The status the payment left the order in.
	 * @param string $later_status The status the store moved it to afterwards.
	 */
	public function test_paid_checkout_stays_completed_after_a_refund_or_cancellation( string $paid_status, string $later_status ): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'POST', $path . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$order->update_status( $paid_status );
		$order->update_status( $later_status );
		$this->simulate_new_request( $created['id'] );

		$this->assertSame( 'completed', $this->request( 'GET', $path )->get_data()['status'] );
		$this->assertSame( 409, $this->request( 'POST', $path . '/complete' )->get_status() );
	}

	/**
	 * @testdox A promoted cart is read but not written through the cart routes while its checkout is live, and is no longer a cart afterwards.
	 */
	public function test_cart_writes_are_refused_once_promoted(): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );

		$read = $this->request( 'GET', '/carts/' . $created['id'] );
		$this->assertSame( 200, $read->get_status() );
		$this->assertSame( $created['line_items'], $read->get_data()['line_items'] );

		foreach ( array( array( 'PUT', '', array( 'line_items' => array( $this->line_item( 1, 2 ) ) ) ), array( 'POST', '/cancel', array() ) ) as list( $method, $path, $body ) ) {
			$response = $this->request( $method, '/carts/' . $created['id'] . $path, $body );
			$this->assertSame( 409, $response->get_status(), $method . $path );
			$this->assertContains( 'CONFLICT', array_column( $response->get_data()['messages'], 'code' ), $method . $path );
		}

		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::PENDING ) );
		$this->assertSame( 'requires_escalation', $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data()['status'] );

		// Once the checkout ends the id is no longer a cart, while the checkout keeps reading back with its lines.
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/cancel' );
		$gone = $this->request( 'GET', '/carts/' . $created['id'] );
		$this->assertSame( 200, $gone->get_status() );
		$this->assertSame( 'error', $gone->get_data()['ucp']['status'] );
		$this->assertSame( 'not_found', $gone->get_data()['messages'][0]['code'] );
		$canceled = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 'canceled', $canceled['status'] );
		$this->assertSame( $created['line_items'], $canceled['line_items'] );
	}

	/**
	 * @testdox A payment awaiting the store's confirmation locks the checkout against completing again, changing and canceling.
	 */
	public function test_payment_awaiting_confirmation_locks_the_checkout(): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$order->update_status( OrderStatus::ON_HOLD );

		$writes = array(
			array( 'POST', '/complete', array() ),
			array( 'PUT', '', array( 'buyer' => array( 'email' => 'other@example.com' ) ) ),
			array( 'POST', '/cancel', array() ),
		);

		foreach ( $writes as list( $method, $path, $body ) ) {
			$response = $this->request( $method, '/checkout-sessions/' . $created['id'] . $path, $body );
			$this->assertSame( 409, $response->get_status(), $method . $path );
			$this->assertContains( 'CONFLICT', array_column( $response->get_data()['messages'], 'code' ), $method . $path );
		}

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::ON_HOLD ) );
		$this->assertCount(
			1,
			wc_get_orders(
				array(
					'status' => 'any',
					'return' => 'ids',
					'limit'  => -1,
				)
			),
			'No second order may be made for a payment already on its way.'
		);
		$read = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 'complete_in_progress', $read['status'], 'A payment already made must not read as one still to make.' );
		$this->assertArrayNotHasKey( 'continue_url', $read );
		$this->assertNotContains( 'error', array_column( $read['messages'] ?? array(), 'type' ) );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertSame( 'completed', $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data()['status'] );
	}

	/**
	 * @testdox A failed payment attempt the buyer could retry is cancelled when the checkout is canceled or changed.
	 * @dataProvider provider_requests_that_drop_the_hand_off
	 *
	 * @param string $method Request method.
	 * @param string $path   Route path after the checkout id.
	 * @param array  $body   Request body.
	 */
	public function test_failed_order_is_cancelled_with_the_hand_off( string $method, string $path, array $body ): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$order->update_status( OrderStatus::FAILED );
		$this->assertTrue( $order->needs_payment(), 'The payment page retries a failed order.' );

		$this->assertSame( 200, $this->request( $method, '/checkout-sessions/' . $created['id'] . $path, $body )->get_status() );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ) );
	}

	/**
	 * Requests that end the hand-off of an order.
	 *
	 * @return array<string, array{string, string, array}>
	 */
	public function provider_requests_that_drop_the_hand_off(): array {
		return array(
			'cancel' => array( 'POST', '/cancel', array() ),
			'update' => array( 'PUT', '', array( 'buyer' => array( 'email' => 'other@example.com' ) ) ),
		);
	}

	/**
	 * @testdox Complete hands off a pending order's payment page, which a later request reads back, and paying it completes the checkout.
	 */
	public function test_complete_escalates_and_persists(): void {
		$created = $this->create_ready_checkout();

		$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete', array( 'payment' => array( 'instruments' => array() ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'requires_escalation', $data['status'] );
		$this->assertContains( 'ESCALATION_REQUIRED', array_column( $data['messages'], 'code' ) );
		$this->assertContains( 'Payment must be completed by the buyer at continue_url.', array_column( $data['messages'], 'content' ) );

		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertTrue( $order->has_status( OrderStatus::PENDING ), 'The payment page only accepts an order awaiting payment.' );
		$this->assertSame( $order->get_checkout_payment_url(), $data['continue_url'] );

		$this->simulate_new_request( $created['id'] );
		$read_back = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 'requires_escalation', $read_back['status'] );
		$this->assertSame( $data['continue_url'], $read_back['continue_url'] );

		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$paid = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 'completed', $paid['status'] );
		$this->assertSame( (string) $order->get_id(), $paid['order']['id'] );
		$this->assertSame( 409, $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array() )->get_status() );
	}

	/**
	 * @testdox Complete hands a checkout with nothing to pay to the store with its cart, makes no order, and a later request reads the hand-off back.
	 */
	public function test_complete_hands_a_free_checkout_to_the_store(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => 0,
				'price'         => 0,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 1,
			)
		);

		$data = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();

		$this->assertSame( 'requires_escalation', $data['status'] );
		$this->assertStringStartsWith( add_query_arg( 'session', '', wc_get_cart_url() ), $data['continue_url'] );
		$this->assertStringNotContainsString( $created['id'], $data['continue_url'] );
		$this->assertStringNotContainsString( 'Payment must be completed', implode( ' ', array_column( $data['messages'], 'content' ) ) );
		$this->assertEmpty( WC()->session->get( 'store_api_draft_order' ) );

		$this->simulate_new_request( $created['id'] );
		$read_back = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 'requires_escalation', $read_back['status'] );
		$this->assertSame( $data['continue_url'], $read_back['continue_url'] );
	}

	/**
	 * @testdox A store that requires an account to check out serves no checkout route and declares no checkout capability.
	 */
	public function test_checkout_is_unavailable_when_an_account_is_required(): void {
		add_filter( 'woocommerce_checkout_registration_required', '__return_true' );
		$this->initialize_store_api_server();
		$response     = $this->request( 'POST', '/checkout-sessions', array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) );
		$capabilities = array_keys( Utils::capability_declarations() );
		remove_filter( 'woocommerce_checkout_registration_required', '__return_true' );

		$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
		$this->assertNotContains( Utils::CAPABILITY_CHECKOUT, $capabilities );
		$this->assertContains( Utils::CAPABILITY_CART, $capabilities );
	}

	/**
	 * @testdox Completing again after the cart changed outside the checkout routes cancels the order first handed off.
	 */
	public function test_complete_cancels_the_order_a_changed_cart_left_behind(): void {
		$created = $this->create_ready_checkout();
		$first   = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();
		$stale   = (int) WC()->session->get( 'store_api_draft_order' );

		// As code running on the store can, behind the checkout routes.
		$cart = WC()->cart;
		$cart->set_quantity( (string) array_key_first( $cart->get_cart() ), 2 );

		// Until then a read shows the changed cart without the payment URL of the order it no longer matches.
		$read = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertArrayNotHasKey( 'continue_url', $read );
		$this->assertSame( 'ready_for_complete', $read['status'] );
		$this->assertSame( 2, $read['line_items'][0]['quantity'] );

		$second = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();

		$this->assertSame( 'requires_escalation', $second['status'] );
		$this->assertNotSame( $first['continue_url'], $second['continue_url'] );
		$this->assertTrue( wc_get_order( $stale )->has_status( OrderStatus::CANCELLED ), 'The order for the old cart must no longer be payable.' );
		$this->assertTrue( wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * @testdox A shipping address no shipping method serves leaves the checkout incomplete, so no order is handed off.
	 */
	public function test_address_without_a_shipping_option_is_not_ready(): void {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'UCP US only' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );

		try {
			$created = $this->create_ready_checkout();
			$this->assertSame( 'ready_for_complete', $created['status'], 'A served address picks up the default rate.' );

			$unserved = array(
				'street_address'   => '1 Front St',
				'address_locality' => 'Toronto',
				'address_region'   => 'ON',
				'postal_code'      => 'M5V 2T6',
				'address_country'  => 'CA',
			);
			$updated  = $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array( 'shipping_address' => $unserved ) )->get_data();

			$this->assertSame( 'incomplete', $updated['status'] );
			$this->assertContains( '$.fulfillment.methods[0].destinations', array_column( $updated['messages'], 'path' ) );

			$completed = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();
			$this->assertSame( 'incomplete', $completed['status'] );
			$this->assertArrayNotHasKey( 'continue_url', $completed );
		} finally {
			$zone->delete();
		}
	}

	/**
	 * @testdox The fulfillment extension returns the store's rates for the address, and selecting one updates the totals to the store's own.
	 */
	public function test_fulfillment_returns_rates_and_takes_a_selection(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'UCP US only' );
		$zone->add_location( 'US', 'country' );
		$zone->save();
		$rates = array();
		foreach ( array(
			'Standard'        => '5',
			"Driver's choice" => '12',
		) as $title => $cost ) {
			$instance_id = $zone->add_shipping_method( 'flat_rate' );
			update_option(
				'woocommerce_flat_rate_' . $instance_id . '_settings',
				array(
					'title'      => $title,
					'tax_status' => 'taxable',
					'cost'       => $cost,
				)
			);
			$rates[] = 'flat_rate:' . $instance_id;
		}
		\WC_Cache_Helper::get_transient_version( 'shipping', true );

		$destination = array(
			'id'               => 'home',
			'street_address'   => '1 Main St',
			'address_locality' => 'San Francisco',
			'address_region'   => 'CA',
			'postal_code'      => '94103',
			'address_country'  => 'US',
		);
		$put         = function ( string $id, array $method ): array {
			return $this->request( 'PUT', '/checkout-sessions/' . $id, array( 'fulfillment' => array( 'methods' => array( $method ) ) ) )->get_data();
		};

		try {
			$created = $this->request(
				'POST',
				'/checkout-sessions',
				array(
					'line_items' => array( $this->line_item( 0, 1 ) ),
					'buyer'      => array(
						'email'        => 'buyer@example.com',
						'first_name'   => 'Ada',
						'last_name'    => 'Buyer',
						'phone_number' => '5550100',
					),
				)
			)->get_data();

			$this->assertContains( '$.fulfillment.methods[0].destinations', array_column( $created['messages'], 'path' ) );

			$data   = $put(
				$created['id'],
				array(
					'type'         => 'shipping',
					'destinations' => array( $destination ),
				)
			);
			$method = $data['fulfillment']['methods'][0];
			$group  = $method['groups'][0];

			$this->assertSame( 'ready_for_complete', $data['status'] );
			$this->assertSame( 'home', $method['selected_destination_id'] );
			// The name and phone the address takes from the buyer are left out, as this request did not send them.
			$this->assertEquals( array_merge( $destination, static::DESTINATION_TYPE ), $method['destinations'][0] );
			$this->assertSame( array( $data['line_items'][0]['id'] ), $method['line_item_ids'] );
			$this->assertSame( array( $data['line_items'][0]['id'] ), $group['line_item_ids'] );
			$this->assertSame( $rates, array_column( $group['options'], 'id' ) );
			$this->assertSame( array( 'Standard', 'Driver’s choice' ), array_column( $group['options'], 'title' ) );
			$this->assertSame( array( 500, 50, 550 ), array_column( $group['options'][0]['totals'], 'amount' ) );
			$this->assertSame( $rates[0], $group['selected_option_id'] );

			$select   = array(
				'selected_destination_id' => 'home',
				'groups'                  => array(
					array(
						'id'                 => $group['id'],
						'selected_option_id' => $rates[1],
					),
				),
			);
			$selected = $put( $created['id'], $select );
			$totals   = array_column( $selected['totals'], 'amount', 'type' );

			$this->assertSame( $rates[1], $selected['fulfillment']['methods'][0]['groups'][0]['selected_option_id'] );
			$this->assertArrayNotHasKey( 'street_address', $selected['fulfillment']['methods'][0]['destinations'][0], 'The address goes only to a request that sent it.' );
			$this->assertSame( 1200, $totals['fulfillment'] );
			$this->assertSame( 320, $totals['tax'] );
			$this->assertSame( 3519, $totals['total'] );

			$select['groups'][0]['selected_option_id'] = 'flat_rate:0';

			$refused = $put( $created['id'], $select );
			$this->assertSame( $rates[1], $refused['fulfillment']['methods'][0]['groups'][0]['selected_option_id'] );
			$this->assertSame( array( '$.fulfillment.methods[0].groups[0].selected_option_id' ), array_column( $refused['messages'], 'path' ) );

			$unknown = $put( $created['id'], array( 'selected_destination_id' => 'elsewhere' ) );
			$this->assertSame( 'home', $unknown['fulfillment']['methods'][0]['selected_destination_id'] );
			$this->assertSame( array( '$.fulfillment.methods[0].selected_destination_id' ), array_column( $unknown['messages'], 'path' ) );

			$pickup = $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array( 'fulfillment' => array( 'methods' => array( array( 'type' => 'pickup' ) ) ) ) );
			$this->assertSame( 400, $pickup->get_status() );

			// A storefront cart with the same product, address and rate.
			$this->simulate_new_request();
			wc_load_cart();
			WC()->customer->set_shipping_location( 'US', 'CA', '94103', 'San Francisco' );
			WC()->cart->add_to_cart( self::$product_ids[0] );
			WC()->cart->calculate_totals();
			WC()->session->set( 'chosen_shipping_methods', array( $rates[1] ) );
			WC()->cart->calculate_totals();
			$this->assertSame( '35.19', wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 ) );
		} finally {
			$zone->delete( true );
			\WC_Tax::_delete_tax_rate( $tax_rate_id );
		}
	}

	/**
	 * @testdox The buyer is returned only to a request that set it, and an empty value reads nothing back.
	 */
	public function test_buyer_is_not_returned_to_a_request_that_did_not_set_it(): void {
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];

		$requests = array(
			'GET'             => array( 'GET', $path ),
			'PUT'             => array( 'PUT', $path, array() ),
			'PUT empty buyer' => array( 'PUT', $path, array( 'buyer' => array( 'phone_number' => '' ) ) ),
			'complete'        => array( 'POST', $path . '/complete' ),
		);

		foreach ( $requests as $label => $args ) {
			$response = $this->request( ...$args );

			$this->assertSame( 200, $response->get_status(), $label );
			$this->assertArrayNotHasKey( 'buyer', $response->get_data(), $label );
		}
	}

	/**
	 * @testdox Billing follows the shipping address, and a checkout stays incomplete until the buyer's name and phone are known.
	 */
	public function test_billing_follows_shipping_and_is_required(): void {
		$body    = array(
			'line_items'       => array( $this->line_item( 0, 1 ) ),
			'buyer'            => array( 'email' => 'buyer@example.com' ),
			'shipping_address' => array(
				'street_address'   => '1 Main St',
				'address_locality' => 'San Francisco',
				'address_region'   => 'CA',
				'postal_code'      => '94103',
				'address_country'  => 'US',
			),
		);
		$created = $this->request( 'POST', '/checkout-sessions', $body )->get_data();

		$this->assertSame( 'incomplete', $created['status'] );
		$this->assertContains( '$.billing_address', array_column( $created['messages'], 'path' ) );

		$buyer   = array(
			'first_name'   => 'Ada',
			'last_name'    => 'Buyer',
			'phone_number' => '5550100',
		);
		$updated = $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array( 'buyer' => $buyer ) )->get_data();
		$this->assertSame( 'ready_for_complete', $updated['status'] );
		$this->assertSame( $buyer, $updated['buyer'], 'Only the fields this request set are confirmed.' );

		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertSame( '1 Main St', $order->get_billing_address_1() );
		$this->assertSame( 'Ada', $order->get_shipping_first_name() );
	}

	/**
	 * @testdox Complete refuses an order the Store API checkout validation refuses, and leaves it unpayable.
	 */
	public function test_complete_runs_checkout_validation(): void {
		$refuse = static function ( $order, $errors ) {
			$errors->add( 'refused', 'Refused by an extension.' );
		};
		add_action( 'woocommerce_checkout_validate_order_before_payment', $refuse, 10, 2 );

		$created  = $this->create_ready_checkout();
		$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();
		remove_action( 'woocommerce_checkout_validate_order_before_payment', $refuse, 10 );

		$this->assertSame( 'VALIDATION_ERROR', $response['messages'][0]['code'] );
		$this->assertSame( 'Refused by an extension.', $response['messages'][0]['content'] );
		$this->assertTrue( wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) )->has_status( OrderStatus::CHECKOUT_DRAFT ), 'The order must stay a draft, which the payment page refuses.' );
	}

	/**
	 * @testdox Complete fires the Store API checkout actions, and reports an order a callback paid as completed.
	 */
	public function test_complete_fires_the_store_api_checkout_actions(): void {
		$seen = array();
		$meta = static function ( $order ) use ( &$seen ) {
			$seen[] = 'meta:' . $order->get_status();
		};
		$pay  = static function ( $order ) use ( &$seen ) {
			$seen[] = 'processed:' . $order->get_status();
			$order->payment_complete();
		};
		add_action( 'woocommerce_store_api_checkout_update_order_meta', $meta );
		add_action( 'woocommerce_store_api_checkout_order_processed', $pay );

		$created = $this->create_ready_checkout();
		$data    = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();
		remove_action( 'woocommerce_store_api_checkout_update_order_meta', $meta );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $pay );

		$this->assertSame( array( 'meta:checkout-draft', 'processed:pending' ), $seen );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertArrayNotHasKey( 'continue_url', $data );
	}

	/**
	 * @testdox A cart changed by a checkout action no longer matches the order handed off, so the next update drops it.
	 */
	public function test_cart_changed_by_a_checkout_action_makes_the_hand_off_stale(): void {
		$change = static function () {
			WC()->cart->set_quantity( (string) array_key_first( WC()->cart->get_cart() ), 2 );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $change );
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $change );
		$order_id = (int) WC()->session->get( 'ucp_checkout' )['order_id'];

		$this->assertArrayNotHasKey( 'continue_url', $this->request( 'PUT', '/checkout-sessions/' . $created['id'], array() )->get_data() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ) );
	}

	/**
	 * @testdox Creating again from a cart that already is a checkout returns that checkout and changes nothing.
	 */
	public function test_create_from_an_existing_checkout_returns_it_unchanged(): void {
		$created   = $this->create_ready_checkout();
		$completed = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();

		$body     = array(
			'cart_id'          => $created['id'],
			'shipping_address' => array( 'address_locality' => 'Oakland' ),
		);
		$response = $this->request( 'POST', '/checkout-sessions', $body );

		$data = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $completed['continue_url'], $data['continue_url'] );
		$this->assertSame( 'San Francisco', WC()->customer->get_shipping_city() );
		$this->assertContains( 'FIELDS_IGNORED', array_column( $data['messages'], 'code' ), 'The agent must learn its address was not applied.' );

		$plain = $this->request( 'POST', '/checkout-sessions', array( 'cart_id' => $created['id'] ) )->get_data();
		$this->assertEquals( $completed, $plain, 'A bare repeat has nothing ignored to warn about.' );
	}

	/**
	 * @testdox Complete holds the order's stock, as the payment page trusts a pending order to have.
	 */
	public function test_complete_holds_stock(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 3,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 2,
			)
		);

		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );

		$this->assertSame( 2, wc_get_held_stock_quantity( $product ) );
	}

	/**
	 * @testdox Complete refuses a checkout whose stock another order took first and hands over no payable order.
	 */
	public function test_complete_refuses_stock_it_cannot_hold(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 1,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 1,
			)
		);

		// A rival checkout takes the last unit after this cart was checked and before its order is held.
		$rival = wc_create_order();
		$rival->add_product( $product, 1 );
		$rival->save();
		$hold_rival = static function () use ( $rival, &$hold_rival ) {
			remove_action( 'woocommerce_order_before_calculate_totals', $hold_rival );
			wc_reserve_stock_for_order( $rival );
		};
		add_action( 'woocommerce_order_before_calculate_totals', $hold_rival );
		$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'out_of_stock', $response->get_data()['messages'][0]['code'] );

		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertTrue( $order->has_status( OrderStatus::CHECKOUT_DRAFT ), 'A refused hold must not leave a payable order.' );
		$this->assertSame( 0, wc_get_held_stock_quantity( $product, $rival->get_id() ) );
	}

	/**
	 * @testdox Completing again cancels the order already handed off when its stock can no longer be held.
	 */
	public function test_complete_again_cancels_an_order_it_cannot_hold_stock_for(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 1,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 1,
			)
		);
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );

		// The hold lapses and a rival takes the unit.
		wc_release_stock_for_order( $order );
		$rival = wc_create_order();
		$rival->add_product( $product, 1 );
		$rival->save();
		wc_reserve_stock_for_order( $rival );
		$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );

		$this->assertContains( 'out_of_stock', array_column( $response->get_data()['messages'], 'code' ) );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ) );
		$this->assertArrayNotHasKey( 'continue_url', $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data() );
	}

	/**
	 * @testdox Stock that ran short after the cart was built is reported, not absorbed by lowering the quantity.
	 */
	public function test_stock_shortfall_is_reported_not_absorbed(): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 3,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 2,
			)
		);

		wc_update_product_stock( $product, 1 );
		$this->simulate_new_request( $created['id'] );

		$read = $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data();
		$this->assertSame( 2, $read['line_items'][0]['quantity'], 'The agent asked for 2 and must still see 2.' );
		$this->assertSame( 'incomplete', $read['status'] );
		$this->assertContains( 'out_of_stock', array_column( $read['messages'], 'code' ) );

		$completed = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();
		$this->assertSame( 'incomplete', $completed['status'] );
		$this->assertArrayNotHasKey( 'continue_url', $completed );
		$this->assertEmpty( WC()->session->get( 'store_api_draft_order' ) );
	}

	/**
	 * @testdox A line on backorder carries a warning only when its product notifies customers, and never blocks the checkout.
	 *
	 * @testWith ["notify", ["$.line_items[1]"]]
	 *           ["yes", []]
	 *
	 * @param string   $backorders Backorders setting of the product.
	 * @param string[] $expected Paths of the expected warnings.
	 */
	public function test_backorder_warning_follows_the_product_setting( string $backorders, array $expected ): void {
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 1,
				'backorders'     => $backorders,
			)
		);
		$created = $this->create_ready_checkout();

		$data = $this->request(
			'PUT',
			'/checkout-sessions/' . $created['id'],
			array(
				'line_items' => array(
					$this->line_item( 0, 1 ),
					array(
						'item'     => array( 'id' => (string) $product->get_id() ),
						'quantity' => 2,
					),
				),
			)
		)->get_data();

		$this->assertSame( 'ready_for_complete', $data['status'] );
		$this->assertSame( $expected, array_column( wp_list_filter( $data['messages'] ?? array(), array( 'code' => 'delayed_fulfillment' ) ), 'path' ) );
	}

	/**
	 * @testdox Complete leaves an incomplete checkout as it is and creates no order.
	 */
	public function test_complete_refuses_an_incomplete_checkout(): void {
		$created = $this->request( 'POST', '/checkout-sessions', array( 'line_items' => array( $this->line_item( 0, 1 ) ) ) )->get_data();

		$data = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' )->get_data();

		$this->assertSame( 'incomplete', $data['status'] );
		$this->assertArrayNotHasKey( 'continue_url', $data );
		$this->assertEmpty( WC()->session->get( 'store_api_draft_order' ) );
	}

	/**
	 * @testdox A canceled checkout keeps answering as canceled and refuses further changes.
	 */
	public function test_cancel_then_conflict(): void {
		$created = $this->create_ready_checkout();
		$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );

		$cancel = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/cancel' );
		$this->assertSame( 200, $cancel->get_status() );
		$this->assertSame( 'canceled', $cancel->get_data()['status'] );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ), 'The handed-off order must no longer be payable.' );

		$this->assertSame( 'canceled', $this->request( 'GET', '/checkout-sessions/' . $created['id'] )->get_data()['status'] );

		foreach ( array( '/cancel', '/complete' ) as $action ) {
			$this->assertSame( 409, $this->request( 'POST', '/checkout-sessions/' . $created['id'] . $action )->get_status(), $action );
		}
		$this->assertSame( 409, $this->request( 'POST', '/checkout-sessions', array( 'cart_id' => $created['id'] ) )->get_status() );
	}

	/**
	 * @testdox Complete holds the checkout's coupons, and refuses one whose last use another checkout took meanwhile.
	 */
	public function test_complete_holds_coupons(): void {
		$coupon  = \WC_Helper_Coupon::create_coupon(
			'once',
			array(
				'coupon_amount' => '1',
				'usage_limit'   => '1',
			)
		);
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];

		$updated = $this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'once' ) ) ) )->get_data();
		$this->assertSame( array( 'once' ), array_column( $updated['discounts']['applied'], 'code' ) );

		// A rival checkout holds the last use after this one passed validation.
		$hold_rival = static function () use ( $coupon, &$hold_rival ) {
			remove_action( 'woocommerce_checkout_validate_order_before_payment', $hold_rival );
			$coupon->get_data_store()->check_and_hold_coupon( $coupon );
		};
		add_action( 'woocommerce_checkout_validate_order_before_payment', $hold_rival );
		$response = $this->request( 'POST', $path . '/complete' );

		$this->assertSame( 'error', $response->get_data()['ucp']['status'] );
		$this->assertSame( 'discount_code_invalid', $response->get_data()['messages'][0]['code'] );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertTrue( $order->has_status( OrderStatus::CHECKOUT_DRAFT ), 'A coupon that cannot be held must not leave a payable order.' );
	}

	/**
	 * @testdox A handed-off checkout keeps the usage-limited coupon its own order spent, which stays spent for every other checkout.
	 */
	public function test_handed_off_checkout_keeps_its_own_coupon(): void {
		$coupon  = \WC_Helper_Coupon::create_coupon(
			'once',
			array(
				'coupon_amount' => '1',
				'usage_limit'   => '1',
			)
		);
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'once' ) ) ) );
		$first    = $this->request( 'POST', $path . '/complete' )->get_data();
		$order_id = (int) WC()->session->get( 'store_api_draft_order' );

		$this->assertSame( 1, ( new \WC_Coupon( 'once' ) )->get_usage_count(), 'The pending order spends the coupon.' );

		$this->simulate_new_request();
		$read = $this->request( 'GET', $path )->get_data();
		$this->assertSame( array( 'once' ), array_column( $read['discounts']['applied'] ?? array(), 'code' ) );
		$this->assertSame( $first['totals'], $read['totals'] );
		$this->assertSame( $first['continue_url'], $read['continue_url'] );

		$this->simulate_new_request();
		$second = $this->request( 'POST', $path . '/complete' )->get_data();
		$this->assertContains( 'ALREADY_HANDED_OFF', array_column( $second['messages'], 'code' ) );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::PENDING ) );

		$this->simulate_new_request();
		$rival = $this->create_ready_checkout();
		$rival = $this->request( 'PUT', '/checkout-sessions/' . $rival['id'], array( 'discounts' => array( 'codes' => array( 'once' ) ) ) )->get_data();
		$this->assertSame( array(), $rival['discounts']['applied'] ?? array(), 'Another checkout cannot spend the coupon again.' );
		$this->assertSame( 1, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );

		$this->simulate_new_request();
		$changed = $this->request( 'PUT', $path, array( 'line_items' => array( $this->line_item( 0, 2 ) ) ) )->get_data();
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ) );
		$this->assertSame( 0, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count(), 'The cancelled order gives its use back.' );
		$this->assertSame( array( 'once' ), array_column( $changed['discounts']['applied'] ?? array(), 'code' ) );

		$this->request( 'POST', $path . '/complete' );
		$this->assertNotSame( $order_id, (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertSame( 1, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
	}

	/**
	 * @testdox A coupon applied before the store turned coupons off is removed and reported, and is not carried into the order.
	 */
	public function test_coupon_is_removed_once_coupons_are_disabled(): void {
		\WC_Helper_Coupon::create_coupon( 'save1', array( 'coupon_amount' => '1' ) );
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$applied = $this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'save1' ) ) ) )->get_data();
		$this->assertSame( array( 'save1' ), array_column( $applied['discounts']['applied'], 'code' ) );

		update_option( 'woocommerce_enable_coupons', 'no' );
		$this->simulate_new_request();
		$refused = $this->request( 'POST', $path . '/complete' )->get_data();

		$this->assertSame( 'incomplete', $refused['status'], 'The total changed, so the buyer is not handed off on this request.' );
		$this->assertContains( 'discount_code_invalid', array_column( $refused['messages'], 'code' ) );
		$this->assertSame( array(), $refused['discounts']['applied'] ?? array() );
		$this->assertSame( $created['totals'], $refused['totals'] );

		$this->simulate_new_request();
		$completed = $this->request( 'POST', $path . '/complete' )->get_data();
		$order     = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );

		$this->assertSame( 'requires_escalation', $completed['status'] );
		$this->assertSame( array(), $order->get_coupon_codes() );
	}

	/**
	 * @testdox Complete gives the coupon holds back when holding stock fails for a reason other than stock.
	 */
	public function test_complete_releases_coupon_holds_when_the_stock_hold_throws(): void {
		$coupon  = \WC_Helper_Coupon::create_coupon(
			'once',
			array(
				'coupon_amount' => '1',
				'usage_limit'   => '1',
			)
		);
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'once' ) ) ) );

		$throw = static function () {
			throw new \RuntimeException( 'Broken filter.' );
		};
		add_filter( 'woocommerce_order_hold_stock_minutes', $throw );
		$response = $this->request( 'POST', $path . '/complete' );
		remove_filter( 'woocommerce_order_hold_stock_minutes', $throw );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 0, (int) $coupon->get_data_store()->get_tentative_usage_count( $coupon->get_id() ) );
	}

	/**
	 * @testdox Complete gives the coupon holds back when recording attribution throws.
	 */
	public function test_complete_releases_coupon_holds_when_attribution_throws(): void {
		$coupon  = \WC_Helper_Coupon::create_coupon(
			'once',
			array(
				'coupon_amount' => '1',
				'usage_limit'   => '1',
			)
		);
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'once' ) ) ) );

		$throw = static function () {
			throw new \RuntimeException( 'Broken listener.' );
		};
		add_action( 'woocommerce_order_save_attribution_data', $throw, 1 );
		$response = $this->request( 'POST', $path . '/complete' );
		remove_action( 'woocommerce_order_save_attribution_data', $throw, 1 );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 0, (int) $coupon->get_data_store()->get_tentative_usage_count( $coupon->get_id() ) );
	}

	/**
	 * @testdox Complete cancels the order a hook refused after it was saved, so a retry keeps the usage-limited coupon.
	 */
	public function test_complete_cancels_the_order_when_the_processed_hook_throws(): void {
		$coupon  = \WC_Helper_Coupon::create_coupon(
			'once',
			array(
				'coupon_amount' => '1',
				'usage_limit'   => '1',
			)
		);
		$created = $this->create_ready_checkout();
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'once' ) ) ) );

		$order_id = 0;
		$throw    = static function ( $order ) use ( &$order_id ) {
			$order_id = $order->get_id();
			throw new \RuntimeException( 'Refused.' );
		};
		add_action( 'woocommerce_store_api_checkout_order_processed', $throw );
		$response = $this->request( 'POST', $path . '/complete' );
		remove_action( 'woocommerce_store_api_checkout_order_processed', $throw );

		$this->assertSame( 500, $response->get_status() );
		$this->assertTrue( wc_get_order( $order_id )->has_status( OrderStatus::CANCELLED ) );
		$this->assertSame( 0, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );

		$this->simulate_new_request();
		$retry = $this->request( 'POST', $path . '/complete' )->get_data();
		$this->assertSame( array( 'once' ), array_column( $retry['discounts']['applied'] ?? array(), 'code' ) );
		$this->assertNotEmpty( $retry['continue_url'] );
		$this->assertNotSame( $order_id, (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertSame( 1, ( new \WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
	}

	/**
	 * @testdox A coupon removed because coupons were turned off is reported even when the cart has a stock error too.
	 */
	public function test_removed_coupon_is_reported_beside_a_stock_error(): void {
		\WC_Helper_Coupon::create_coupon( 'save1', array( 'coupon_amount' => '1' ) );
		$product = \WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 2,
			)
		);
		$created = $this->create_ready_checkout(
			array(
				'item'     => array( 'id' => (string) $product->get_id() ),
				'quantity' => 2,
			)
		);
		$path    = '/checkout-sessions/' . $created['id'];
		$this->request( 'PUT', $path, array( 'discounts' => array( 'codes' => array( 'save1' ) ) ) );

		wc_update_product_stock( $product, 1 );
		update_option( 'woocommerce_enable_coupons', 'no' );
		$this->simulate_new_request();
		$codes = array_column( $this->request( 'GET', $path )->get_data()['messages'], 'code' );

		$this->assertContains( 'out_of_stock', $codes );
		$this->assertContains( 'discount_code_invalid', $codes );
	}

	/**
	 * @testdox Complete records the host of the profile parameter as the order's source, or `ucp` when that host is missing or invalid, and keeps the order a Store API order.
	 * @testWith ["profile=\"https://Chatgpt.com/.well-known/ucp\"", "chatgpt.com"]
	 *           ["", "ucp"]
	 *           ["profile=\"not-a-url\"", "ucp"]
	 *           ["profile=\"https://evil<b>host/\"", "ucp"]
	 *           ["notprofile=\"https://example.com/\"", "ucp"]
	 *           ["profile=\"https://a..example/\"", "ucp"]
	 *           ["other=\"x\"; profile=\"https://shop.example/.well-known/ucp\"", "shop.example"]
	 *           ["other=\"x profile=\"; profile=\"https://shop.example/\"", "shop.example"]
	 *
	 * @param string $agent  The UCP-Agent header.
	 * @param string $source The expected utm_source.
	 */
	public function test_complete_records_the_agent_as_the_source( string $agent, string $source ): void {
		$created = $this->create_ready_checkout();

		$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete', array(), array( 'UCP-Agent' => $agent ) );
		$this->assertSame( 'requires_escalation', $response->get_data()['status'] );

		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertSame( 'ai_shopper', $order->get_meta( '_wc_order_attribution_source_type' ) );
		$this->assertSame( $source, $order->get_meta( '_wc_order_attribution_utm_source' ) );
		$this->assertSame( 'ucp', $order->get_meta( '_wc_order_attribution_utm_medium' ) );
		$this->assertSame( 'store-api', $order->get_created_via(), 'wc_cancel_unpaid_orders() only cancels checkout and store-api orders.' );
	}

	/**
	 * @testdox Complete sends unset attribution fields as (none), as the classic checkout does, and stores nothing for them.
	 */
	public function test_complete_sends_unset_attribution_fields_as_none(): void {
		$created  = $this->create_ready_checkout();
		$received = array();
		$listener = static function ( $order, $data ) use ( &$received ) {
			unset( $order ); // Avoid parameter not used PHPCS errors.
			$received = $data;
		};
		add_action( 'woocommerce_order_save_attribution_data', $listener, 20, 2 );

		try {
			$this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete' );
		} finally {
			remove_action( 'woocommerce_order_save_attribution_data', $listener, 20 );
		}

		$this->assertArrayHasKey( 'utm_campaign', $received );
		$this->assertSame( '(none)', $received['utm_campaign'] );
		$this->assertSame( 'ucp', $received['utm_medium'] );
		$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_utm_campaign' ) );
	}

	/**
	 * @testdox Complete keeps attribution the order already has.
	 */
	public function test_complete_keeps_existing_attribution(): void {
		$created  = $this->create_ready_checkout();
		$callback = static function ( \WC_Order $order ) {
			$order->update_meta_data( '_wc_order_attribution_source_type', 'referral' );
			$order->save_meta_data();
		};
		add_action( 'woocommerce_store_api_checkout_update_order_meta', $callback );

		try {
			$response = $this->request( 'POST', '/checkout-sessions/' . $created['id'] . '/complete', array(), array( 'UCP-Agent' => 'profile="https://chatgpt.com/"' ) );
			$this->assertSame( 'requires_escalation', $response->get_data()['status'] );

			$order = wc_get_order( (int) WC()->session->get( 'store_api_draft_order' ) );
			$this->assertSame( 'referral', $order->get_meta( '_wc_order_attribution_source_type' ) );
			$this->assertSame( '', $order->get_meta( '_wc_order_attribution_utm_source' ) );
		} finally {
			remove_action( 'woocommerce_store_api_checkout_update_order_meta', $callback );
		}
	}
}
