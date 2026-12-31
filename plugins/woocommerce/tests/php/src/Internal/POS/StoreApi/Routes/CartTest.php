<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes;

use Automattic\WooCommerce\Internal\POS\StoreApi\CartToken;
use Automattic\WooCommerce\Internal\POS\StoreApi\PosStoreApi;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\PosStoreApiTestCase;

/**
 * Tests for the POS Cart route and the route base it is the first user of.
 */
class CartTest extends PosStoreApiTestCase {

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
	 * A request each POS route accepts, keyed by path under the POS namespace.
	 *
	 * @return array<string, array{string, array<string, mixed>}> Method and body parameters.
	 */
	private function get_valid_requests(): array {
		$fee  = array(
			'id'     => 'fee-1',
			'name'   => 'Gift wrapping',
			'amount' => '250',
		);
		$item = array(
			'key'      => 'any-key',
			'quantity' => 1,
		);
		$step = array(
			'method' => 'GET',
			'path'   => '/wc/internal/pos/v1/cart',
		);

		return array(
			'/cart'               => array( 'GET', array() ),
			'/cart/add-items'     => array( 'POST', array( 'items' => array( array( 'id' => 1 ) ) ) ),
			'/cart/update-item'   => array( 'POST', $item ),
			'/cart/remove-item'   => array( 'POST', array( 'key' => 'any-key' ) ),
			'/cart/apply-coupon'  => array( 'POST', array( 'code' => 'any-code' ) ),
			'/cart/remove-coupon' => array( 'POST', array( 'code' => 'any-code' ) ),
			'/cart/add-fee'       => array( 'POST', $fee ),
			'/cart/remove-fee'    => array( 'POST', array( 'id' => 'fee-1' ) ),
			'/checkout'           => array( 'POST', array() ),
			'/batch'              => array( 'POST', array( 'requests' => array( $step ) ) ),
		);
	}

	/**
	 * @testdox Should refuse a logged-out caller and a user who cannot manage WooCommerce on every registered POS route, and start no cart for them.
	 */
	public function test_every_route_requires_manage_woocommerce(): void {
		$requests   = $this->get_valid_requests();
		$registered = array_keys( rest_get_server()->get_routes( 'wc/internal/pos/v1' ) );
		$expected   = array_map( fn( $path ) => '/wc/internal/pos/v1' . $path, array_keys( $requests ) );

		$this->assertEqualsCanonicalizing( array_merge( array( '/wc/internal/pos/v1' ), $expected ), $registered, 'Every registered POS route must be listed in this test.' );

		foreach ( $requests as $path => list( $method, $body ) ) {
			wp_set_current_user( 0 );
			$guest = $this->pos_request( $method, $path, '', $body );
			$this->log_in_as_operator( 'customer' );
			$customer = $this->pos_request( $method, $path, '', $body );

			$this->assertSame( 401, $guest->get_status(), $path );
			$this->assertSame( 403, $customer->get_status(), $path );
			$this->assertSame( 'woocommerce_pos_cannot_access', $customer->get_data()['code'], $path );
			$this->assertArrayNotHasKey( 'Cart-Token', $customer->get_headers(), $path );
		}
		$this->assertSame( 0, $this->count_sessions() );
	}

	/**
	 * @testdox Should refuse a bad cart token on every route that works on a cart, and restore the operator.
	 */
	public function test_every_cart_route_refuses_a_bad_token(): void {
		$operator_id = $this->log_in_as_operator();
		$requests    = $this->get_valid_requests();
		unset( $requests['/batch'] );

		foreach ( $requests as $path => list( $method, $body ) ) {
			$response = $this->pos_request( $method, $path, 'garbage', $body );

			$this->assertSame( 400, $response->get_status(), $path );
			$this->assertSame( 'woocommerce_pos_invalid_cart_token', $response->get_data()['code'], $path );
			$this->assertSame( $operator_id, get_current_user_id(), $path );
		}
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
