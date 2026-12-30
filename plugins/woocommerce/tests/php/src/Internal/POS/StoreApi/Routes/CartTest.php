<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Blocks\Domain\BlockRegistrationContext;
use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\Internal\POS\StoreApi\PosStoreApi;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS Cart route and the route base it is the first user of.
 */
class CartTest extends PosStoreApiTestCase {

	/**
	 * @testdox Should refuse a request that is not from a user who can manage WooCommerce: $role.
	 * @testWith ["", 401]
	 *           ["customer", 403]
	 *           ["editor", 403]
	 *
	 * @param string $role   Role of the caller, or an empty string for a logged-out caller.
	 * @param int    $status Expected response status.
	 */
	public function test_refuses_callers_who_cannot_manage_woocommerce( string $role, int $status ): void {
		if ( '' !== $role ) {
			$this->log_in_as_operator( $role );
		}

		$response = $this->pos_request( 'GET', '/cart' );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_cannot_access', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $response->get_headers() );
	}

	/**
	 * @testdox Should not accept a woocommerce_pos_* capability in place of manage_woocommerce.
	 */
	public function test_pos_capabilities_do_not_grant_access(): void {
		$user_id = $this->log_in_as_operator( 'customer' );
		wp_get_current_user()->add_cap( 'woocommerce_pos_access' );
		wp_set_current_user( $user_id );

		$this->assertSame( 403, $this->pos_request( 'GET', '/cart' )->get_status() );
	}

	/**
	 * @testdox Should return a new, empty cart in the web cart schema, with a POS cart token, to a user who can manage WooCommerce: $role.
	 * @testWith ["shop_manager"]
	 *           ["administrator"]
	 *
	 * @param string $role Role of the operator.
	 */
	public function test_returns_the_cart_in_the_shared_schema( string $role ): void {
		$web_cart = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) )->get_data();
		$this->end_http_request();
		$this->log_in_as_operator( $role );

		$response = $this->pos_request( 'GET', '/cart' );
		$headers  = $response->get_headers();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array_keys( $web_cart ), array_keys( $response->get_data() ), 'The POS cart must use the web cart schema unchanged.' );
		$this->assertSame( 0, $response->get_data()['items_count'] );
		$this->assertMatchesRegularExpression( '/^t_[0-9a-f]{30}$/', (string) $this->get_response_session_id( $response ) );
		$this->assertFalse( CartTokenUtils::validate_cart_token( $headers['Cart-Token'] ), 'The token must not be usable on the web Store API.' );
		$this->assertSame( 'no-store', $headers['Cache-Control'] );
		$this->assertArrayNotHasKey( 'Nonce', $headers );
	}

	/**
	 * @testdox Should keep the same session and expiration when the next call sends the token back.
	 */
	public function test_next_call_with_the_token_stays_on_the_session(): void {
		$this->log_in_as_operator();
		$token = $this->pos_request( 'GET', '/cart' )->get_headers()['Cart-Token'];

		$next_token = $this->pos_request( 'GET', '/cart', $token )->get_headers()['Cart-Token'];

		$this->assertSame( CartToken::get_session( $token ), CartToken::get_session( $next_token ) );
	}

	/**
	 * @testdox Should start a separate cart for each call without a token.
	 */
	public function test_calls_without_a_token_get_separate_carts(): void {
		$this->log_in_as_operator();

		$first  = $this->get_response_session_id( $this->pos_request( 'GET', '/cart' ) );
		$second = $this->get_response_session_id( $this->pos_request( 'GET', '/cart' ) );

		$this->assertNotSame( $first, $second );
	}

	/**
	 * @testdox Should answer a bad cart token with an error instead of an empty cart: $_dataName.
	 * @dataProvider provide_bad_tokens
	 *
	 * @param callable $make_token Builds the token.
	 */
	public function test_bad_token_is_an_error( callable $make_token ): void {
		$this->log_in_as_operator();
		$loaded_session = WC()->session;

		$this->set_request_cart_token( $make_token() );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/internal/pos/v1/cart' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_pos_invalid_cart_token', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'Cart-Token', $response->get_headers() );
		$this->assertArrayNotHasKey( 'items', $response->get_data() );
		$this->assertSame( $loaded_session, WC()->session, 'No session may be started for a bad token.' );
	}

	/**
	 * Tokens the route must refuse.
	 *
	 * @return array<string, array{callable}>
	 */
	public function provide_bad_tokens(): array {
		return array(
			'web cart token'    => array(
				static function () {
					return CartTokenUtils::get_cart_token( 't_0123456789abcdef0123456789abcd' );
				},
			),
			'expired POS token' => array(
				static function () {
					return CartToken::create( 't_0123456789abcdef0123456789abcd', time() - 1 );
				},
			),
			'not a token'       => array(
				static function () {
					return 'garbage';
				},
			),
		);
	}

	/**
	 * @testdox Should give the token-less steps of one batch the same cart, and the next token-less request another one.
	 */
	public function test_batch_steps_without_a_token_share_one_cart(): void {
		$this->log_in_as_operator();
		$step = array(
			'method' => 'GET',
			'path'   => '/wc/internal/pos/v1/cart',
		);

		$batch = $this->pos_request( 'POST', '/batch', '', array( 'requests' => array( $step, $step ) ) );
		$next  = $this->pos_request( 'GET', '/cart' );

		$steps = array_map(
			static function ( array $response ): ?string {
				return CartToken::get_session( (string) ( $response['headers']['Cart-Token'] ?? '' ) )['session_id'] ?? null;
			},
			$batch->get_data()['responses']
		);
		$this->assertNotNull( $steps[0] );
		$this->assertSame( $steps[0], $steps[1] );
		$this->assertNotSame( $steps[0], $this->get_response_session_id( $next ) );
	}

	/**
	 * @testdox Should count as a Store API request, so block types and patterns are not registered for it.
	 * @testWith ["/wp-json/wc/internal/pos/v1/cart", ""]
	 *           ["/index.php?rest_route=/wc/internal/pos/v1/cart", "/wc/internal/pos/v1/cart"]
	 *
	 * @param string $request_uri Request URI.
	 * @param string $rest_route  The rest_route query argument, or empty for none.
	 */
	public function test_is_a_store_api_request_without_block_registration( string $request_uri, string $rest_route ): void {
		$_SERVER['REQUEST_URI'] = $request_uri;
		if ( '' !== $rest_route ) {
			$_GET['rest_route'] = $rest_route;
		}

		try {
			$this->assertTrue( WC()->is_store_api_request() );
			$this->assertFalse( ( new BlockRegistrationContext() )->should_register() );
		} finally {
			unset( $_GET['rest_route'] );
		}
	}

	/**
	 * @testdox Should register the POS routes only when the request is not for another WooCommerce namespace.
	 * @testWith ["/wc/internal/pos/v1/cart", true]
	 *           ["/wc/store/v1/cart", false]
	 *           ["/wc/v3/orders", false]
	 *
	 * @param string $rest_route Route of the request.
	 * @param bool   $expected   Whether the POS routes should be registered.
	 */
	public function test_routes_are_registered_for_pos_requests_only( string $rest_route, bool $expected ): void {
		global $wp_rest_server;
		$wp_rest_server = new \Spy_REST_Server();

		self::with_rest_route_context(
			$rest_route,
			static function () {
				wc_get_container()->get( PosStoreApi::class )->handle_rest_api_init();
			}
		);

		$this->assertSame( $expected, array_key_exists( '/wc/internal/pos/v1/cart', $wp_rest_server->get_routes() ) );
	}
}
