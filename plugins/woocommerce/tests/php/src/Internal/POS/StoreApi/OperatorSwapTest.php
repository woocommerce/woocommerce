<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes\ProbeRoute;

/**
 * Tests for the OperatorSwap class and its use by the POS route base.
 */
class OperatorSwapTest extends PosStoreApiTestCase {

	/**
	 * @testdox Should run the callback as user 0, expose the operator meanwhile, and put the operator back.
	 */
	public function test_runs_the_callback_as_a_guest(): void {
		$operator_id = $this->log_in_as_operator();

		$seen = OperatorSwap::run_as_guest(
			static function () {
				return array( get_current_user_id(), is_user_logged_in(), OperatorSwap::get_operator_id() );
			}
		);

		$this->assertSame( array( 0, false, $operator_id ), $seen );
		$this->assertSame( $operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id(), 'No operator is swapped out once the callback returned.' );
	}

	/**
	 * @testdox Should put the operator back when the callback throws.
	 */
	public function test_restores_the_operator_when_the_callback_throws(): void {
		$operator_id = $this->log_in_as_operator();

		try {
			OperatorSwap::run_as_guest(
				static function () {
					throw new \Error( 'Failure inside the handler.' );
				}
			);
			$this->fail( 'The error should reach the caller.' );
		} catch ( \Error $error ) {
			$this->assertSame( 'Failure inside the handler.', $error->getMessage() );
		}

		$this->assertSame( $operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id() );
	}

	/**
	 * @testdox Should let a POS route's handler, cart and session see only a guest, and restore the operator after a successful request.
	 * @testWith ["GET"]
	 *           ["POST"]
	 *
	 * @param string $method HTTP method; a POST also shows no nonce is needed.
	 */
	public function test_route_handler_sees_a_guest( string $method ): void {
		$operator_id = $this->log_in_as_operator();
		$this->register_probe_route(
			static function ( ProbeRoute $route ) {
				return array(
					'user_id'     => get_current_user_id(),
					'customer_id' => WC()->customer->get_id(),
					'session_id'  => (string) WC()->session->get_customer_id(),
					'operator_id' => $route->operator_id(),
				);
			}
		);

		$this->set_request_cart_token( '' );
		$response = rest_get_server()->dispatch( new \WP_REST_Request( $method, '/wc/internal/pos/v1/test-probe' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $data['user_id'] );
		$this->assertSame( 0, $data['customer_id'] );
		$this->assertMatchesRegularExpression( '/^t_[0-9a-f]{30}$/', $data['session_id'], 'The session must not be keyed on the operator.' );
		$this->assertSame( $operator_id, $data['operator_id'] );
		$this->assertSame( $operator_id, get_current_user_id(), 'The operator must be restored after the request.' );
	}

	/**
	 * @testdox Should restore the operator after a request that failed: $_dataName.
	 * @dataProvider provide_failing_requests
	 *
	 * @param callable $handler Work of the route.
	 * @param string   $token   Cart token to send.
	 * @param int      $status  Expected response status.
	 */
	public function test_operator_is_restored_after_a_failed_request( callable $handler, string $token, int $status ): void {
		$operator_id = $this->log_in_as_operator();
		$this->register_probe_route( $handler );

		$response = $this->pos_request( 'GET', '/test-probe', $token );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id() );
	}

	/**
	 * Requests that fail inside the swap.
	 *
	 * @return array<string, array{callable, string, int}>
	 */
	public function provide_failing_requests(): array {
		return array(
			'the handler throws an exception' => array(
				static function () {
					throw new \RuntimeException( 'Failure inside the handler.' );
				},
				'',
				500,
			),
			'the handler throws an error'     => array(
				static function () {
					throw new \Error( 'Failure inside the handler.' );
				},
				'',
				500,
			),
			'the cart token is refused'       => array(
				static function () {
					return array();
				},
				'garbage',
				400,
			),
		);
	}

	/**
	 * @testdox Should keep the sale out of the operator's own cart, even when their cart was loaded earlier in the request.
	 */
	public function test_sale_does_not_touch_the_operators_cart(): void {
		$operator_id = $this->log_in_as_operator();
		$product     = \WC_Helper_Product::create_simple_product();
		$this->end_http_request();
		wc_load_cart();
		$operator_cart = WC()->cart;

		$this->register_probe_route(
			static function () use ( $product ) {
				WC()->cart->add_to_cart( $product->get_id(), 1 );
				WC()->cart->calculate_totals();

				return array( 'session_id' => (string) WC()->session->get_customer_id() );
			}
		);
		$this->set_request_cart_token( '' );
		$data = rest_get_server()->dispatch( new \WP_REST_Request( 'POST', '/wc/internal/pos/v1/test-probe' ) )->get_data();

		$this->assertNotSame( (string) $operator_id, $data['session_id'] );
		$this->assertTrue( $operator_cart->is_empty(), 'The cart the operator had loaded must stay as it was.' );
		$this->assertEmpty( get_user_meta( $operator_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true ), 'Nothing may be saved to the operator\'s persistent cart.' );
	}

	/**
	 * @testdox Should leave the current user alone on a web Store API request.
	 */
	public function test_web_request_keeps_its_user(): void {
		$user_id = $this->log_in_as_operator();

		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/cart' ) );

		$this->assertSame( $user_id, $response->get_headers()['User-ID'] );
		$this->assertSame( $user_id, get_current_user_id() );
	}
}
