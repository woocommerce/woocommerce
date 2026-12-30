<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\Jetpack\Constants;
use Automattic\WooCommerce\StoreApi\Exceptions\InvalidCartException;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractCartRoute;
use Automattic\WooCommerce\StoreApi\Routes\V1\AbstractRoute;
use Automattic\WooCommerce\StoreApi\Routes\V1\Batch;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;
use WC_Logger_Interface;
use WC_Unit_Test_Case;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Tests for unexpected Store API route errors.
 */
class UnexpectedErrorHandlingTest extends WC_Unit_Test_Case {
	/**
	 * Set up the current user.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( 0 );
		Constants::set_constant( 'WP_DEBUG', false );
	}

	/**
	 * Restore the current user.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * @testdox Should mask an engine failure from a public abstract route response.
	 */
	public function test_abstract_route_masks_engine_failure(): void {
		$route    = $this->create_abstract_route( new \TypeError( 'Fixture abstract route failure.' ) );
		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-error-fixture' ) );

		$this->assert_generic_error_response( $response );
	}

	/**
	 * @testdox Should mask an engine failure from a public cart route response.
	 */
	public function test_cart_route_masks_engine_failure(): void {
		$route    = $this->create_cart_route( new \TypeError( 'Fixture cart route failure.' ) );
		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-cart-error-fixture' ) );

		$this->assert_generic_error_response( $response );
	}

	/**
	 * @testdox Should show limited cart-session failure details to managers in debug mode.
	 */
	public function test_cart_session_failure_shows_limited_details_to_managers_in_debug_mode(): void {
		Constants::set_constant( 'WP_DEBUG', true );
		$this->login_as_administrator();
		$route = $this->create_cart_route( new \TypeError( 'Fixture cart session failure.' ), true );

		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-cart-error-fixture' ) );

		$this->assertSame( 500, $response->get_status(), 'Cart-session engine failures should keep status 500.' );
		$this->assertSame(
			array(
				'code'    => 'woocommerce_rest_unknown_server_error',
				'message' => 'Fixture cart session failure.',
				'data'    => array(
					'status'          => 500,
					'exception_class' => \TypeError::class,
				),
			),
			$response->get_data(),
			'Debug responses for managers should include only the cart-session failure message and class.'
		);
	}

	/**
	 * @testdox Should preserve the public cart-session failure message.
	 */
	public function test_cart_session_failure_preserves_public_message(): void {
		$route = $this->create_cart_route( new \TypeError( 'Fixture cart session failure.' ), true );

		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-cart-error-fixture' ) );

		$this->assertSame( 500, $response->get_status(), 'Cart-session engine failures should keep status 500.' );
		$this->assertSame(
			array(
				'code'    => 'woocommerce_rest_unknown_server_error',
				'message' => __( 'The cart could not be loaded. Please try again.', 'woocommerce' ),
				'data'    => array( 'status' => 500 ),
			),
			$response->get_data(),
			'Public cart-session errors should retain their established client-safe response.'
		);
	}

	/**
	 * @testdox Should not run cart update side effects after an engine failure.
	 */
	public function test_cart_route_skips_update_side_effects_after_engine_failure(): void {
		$route    = $this->create_cart_route( new \TypeError( 'Fixture cart update failure.' ) );
		$response = $route->get_response( new WP_REST_Request( 'POST', '/unexpected-cart-error-fixture' ) );

		$this->assert_generic_error_response( $response );
	}

	/**
	 * @testdox Should preserve cart update side effects after a successful update request.
	 */
	public function test_cart_route_preserves_update_side_effects_after_success(): void {
		$this->expectException( \LogicException::class );
		$this->expectExceptionMessage( 'Cart update side effects reached.' );

		$route = $this->create_cart_route( null );
		$route->get_response( new WP_REST_Request( 'POST', '/unexpected-cart-error-fixture' ) );
	}

	/**
	 * @testdox Should mask an engine failure from a public checkout route response.
	 */
	public function test_checkout_route_masks_engine_failure(): void {
		$route    = $this->create_checkout_route( new \TypeError( 'Fixture checkout route failure.' ) );
		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-checkout-error-fixture' ) );

		$this->assert_generic_error_response( $response );
	}

	/**
	 * @testdox Should mask an engine failure from a public batch route response.
	 */
	public function test_batch_route_masks_engine_failure(): void {
		$response = $this->dispatch_batch_route( new \TypeError( 'Fixture batch route failure.' ) );

		$this->assert_generic_error_response( $response );
	}

	/**
	 * Dispatchers for each route kind, each throwing the given failure during dispatch.
	 *
	 * @return array<string, array{\Closure}>
	 */
	public function provider_route_dispatchers(): array {
		$request = static fn() => new WP_REST_Request( 'GET', '/unexpected-error-fixture' );

		return array(
			'abstract' => array( static fn( self $test, \Throwable $failure ) => $test->create_abstract_route( $failure )->get_response( $request() ) ),
			'cart'     => array( static fn( self $test, \Throwable $failure ) => $test->create_cart_route( $failure )->get_response( $request() ) ),
			'checkout' => array( static fn( self $test, \Throwable $failure ) => $test->create_checkout_route( $failure )->get_response( $request() ) ),
			'batch'    => array( static fn( self $test, \Throwable $failure ) => $test->dispatch_batch_route( $failure ) ),
		);
	}

	/**
	 * @testdox Should preserve the existing ordinary exception response for the $_dataName route.
	 * @dataProvider provider_route_dispatchers
	 *
	 * @param \Closure $dispatch Dispatches a request whose route throws the given failure.
	 */
	public function test_ordinary_exception_response_is_unchanged( \Closure $dispatch ): void {
		$response = $dispatch( $this, new \RuntimeException( 'Fixture ordinary exception.' ) );

		$this->assertSame( 500, $response->get_status(), 'Ordinary exception responses should keep status 500.' );
		$this->assertSame(
			array(
				'code'    => 'woocommerce_rest_unknown_server_error',
				'message' => 'Fixture ordinary exception.',
				'data'    => array( 'status' => 500 ),
			),
			$response->get_data(),
			'Ordinary exception responses should remain byte-for-byte compatible.'
		);
	}

	/**
	 * @testdox Should log an ordinary exception, but not an expected route error, from the $_dataName route.
	 * @dataProvider provider_route_dispatchers
	 *
	 * @param \Closure $dispatch Dispatches a request whose route throws the given failure.
	 */
	public function test_ordinary_exception_is_logged_but_expected_route_error_is_not( \Closure $dispatch ): void {
		$logged = array();
		$this->record_logged_errors( $logged );

		$dispatch( $this, new RouteException( 'fixture_expected_error', 'Fixture expected error.', 400 ) );

		$this->assertSame( array(), $logged, 'Expected route errors should not be logged as errors.' );

		$dispatch( $this, new \RuntimeException( 'Fixture logged ordinary exception.' ) );

		$this->assertNotEmpty( $logged, 'Ordinary exceptions that return a 500 should be logged as errors.' );
		$this->assertSame( 'store-api', $logged[0]['context']['source'] ?? null, 'Ordinary exceptions should be logged to the store-api source.' );
		$this->assertStringContainsString( \RuntimeException::class, $logged[0]['message'], 'The log entry should name the exception class.' );
		$this->assertStringContainsString( 'Fixture logged ordinary exception.', $logged[0]['message'], 'The log entry should include the exception message.' );
	}

	/**
	 * @testdox Should log an ordinary exception, but not an invalid cart exception, from the cart route, and keep the existing response.
	 */
	public function test_cart_route_logs_ordinary_exception_but_not_invalid_cart_exception(): void {
		$logged = array();
		$this->record_logged_errors( $logged );

		$response = $this->create_cart_route(
			new InvalidCartException( 'woocommerce_cart_error', new \WP_Error( 'fixture_cart_error', 'Fixture cart error.' ) )
		)->get_response( new WP_REST_Request( 'GET', '/unexpected-cart-error-fixture' ) );

		$this->assertSame( array(), $logged, 'Invalid cart exceptions should not be logged as errors.' );
		$this->assertSame( 500, $response->get_status(), 'Invalid cart exceptions on cart routes should keep status 500.' );
		$this->assertSame( 'woocommerce_rest_unknown_server_error', $response->get_data()['code'] ?? null, 'Invalid cart exceptions on cart routes should keep the existing error code.' );

		$this->create_cart_route( new \RuntimeException( 'Fixture cart ordinary exception.' ) )
			->get_response( new WP_REST_Request( 'GET', '/unexpected-cart-error-fixture' ) );

		$this->assertCount( 1, $logged, 'Ordinary exceptions on cart routes should be logged once as errors.' );
		$this->assertSame( 'store-api', $logged[0]['context']['source'] ?? null, 'Ordinary exceptions on cart routes should be logged to the store-api source.' );
		$this->assertStringContainsString( 'Fixture cart ordinary exception.', $logged[0]['message'], 'The log entry should include the exception message.' );
	}

	/**
	 * @testdox Should preserve expected route error details.
	 */
	public function test_expected_route_exception_response_is_unchanged(): void {
		$route = $this->create_abstract_route(
			new RouteException(
				'fixture_expected_error',
				'Fixture expected error.',
				409,
				array( 'fixture' => true )
			)
		);

		$response = $route->get_response( new WP_REST_Request( 'GET', '/unexpected-error-fixture' ) );

		$this->assertSame( 409, $response->get_status(), 'Expected route errors should keep their status.' );
		$this->assertSame(
			array(
				'code'    => 'fixture_expected_error',
				'message' => 'Fixture expected error.',
				'data'    => array(
					'fixture' => true,
					'status'  => 409,
				),
			),
			$response->get_data(),
			'Expected route errors should keep their public payload.'
		);
	}

	/**
	 * Dispatch a batch request whose inner REST server dispatch throws the given failure.
	 *
	 * @param \Throwable $failure Failure thrown by the REST server while serving the batch.
	 * @return WP_REST_Response
	 */
	private function dispatch_batch_route( \Throwable $failure ): WP_REST_Response {
		global $wp_rest_server;

		$original_server = $wp_rest_server;
		$wp_rest_server  = new class( $failure ) extends WP_REST_Server {
			/** @var \Throwable */
			private $failure;

			/**
			 * @param \Throwable $failure Failure thrown while serving the batch.
			 */
			public function __construct( \Throwable $failure ) {
				parent::__construct();
				$this->failure = $failure;
			}

			/**
			 * @param WP_REST_Request $batch_request Batch request.
			 * @throws \Throwable Always throws the configured fixture failure.
			 */
			public function serve_batch_request_v1( WP_REST_Request $batch_request ) {
				throw $this->failure;
			}
		};

		try {
			$request = new WP_REST_Request( 'POST', '/unexpected-batch-error-fixture' );
			$request->set_param(
				'requests',
				array(
					array( 'path' => '/wc/store/v1/products' ),
				)
			);

			$route = new class() extends Batch {
				/**
				 * Create the fixture without production constructor dependencies.
				 */
				public function __construct() {}
			};

			return $route->get_response( $request );
		} finally {
			$wp_rest_server = $original_server;
		}
	}

	/**
	 * Create a generic route with a configurable failure.
	 *
	 * @param \Throwable $failure Failure thrown during route dispatch.
	 * @return AbstractRoute
	 */
	private function create_abstract_route( \Throwable $failure ): AbstractRoute {
		return new class( $failure ) extends AbstractRoute {
			use ConfiguredFailureRouteTrait;
		};
	}

	/**
	 * Create a cart route with a configurable dispatch failure.
	 *
	 * @param \Throwable|null $failure            Configured route failure, or null for success.
	 * @param bool            $fail_while_loading Whether to fail while loading the cart session.
	 * @return AbstractCartRoute
	 */
	private function create_cart_route( ?\Throwable $failure, bool $fail_while_loading = false ): AbstractCartRoute {
		return new class( $failure, $fail_while_loading ) extends AbstractCartRoute {
			use ConfiguredFailureRouteTrait {
				__construct as private configure_failure;
			}

			/** @var bool */
			private $fail_while_loading;

			/**
			 * @param \Throwable|null $failure            Configured route failure, or null for success.
			 * @param bool            $fail_while_loading Whether to fail while loading the cart session.
			 */
			public function __construct( ?\Throwable $failure, bool $fail_while_loading ) {
				$this->configure_failure( $failure );
				$this->fail_while_loading = $fail_while_loading;
			}

			/**
			 * @param WP_REST_Request $request Request object.
			 * @throws \Throwable The configured fixture failure, when set to fail while loading.
			 */
			protected function load_cart_session( WP_REST_Request $request ) {
				if ( $this->fail_while_loading ) {
					throw $this->failure;
				}
			}

			/**
			 * @param WP_REST_Request $request Request object.
			 * @throws \LogicException Always throws if this side effect is reached.
			 */
			protected function cart_updated( WP_REST_Request $request ) {
				throw new \LogicException( 'Cart update side effects reached.' );
			}
		};
	}

	/**
	 * Create a checkout route with a configurable dispatch failure.
	 *
	 * @param \Throwable $failure Failure thrown during route dispatch.
	 * @return Checkout
	 */
	private function create_checkout_route( \Throwable $failure ): Checkout {
		return new class( $failure ) extends Checkout {
			use ConfiguredFailureRouteTrait;

			/**
			 * @param WP_REST_Request $request Request object.
			 */
			protected function load_cart_session( WP_REST_Request $request ) {}
		};
	}

	/**
	 * Record error-level log entries written through wc_get_logger().
	 *
	 * @param array $logged Receives each logged message and context.
	 */
	private function record_logged_errors( array &$logged ): void {
		$logger = $this->createMock( WC_Logger_Interface::class );
		$logger->method( 'error' )->willReturnCallback(
			static function ( $message, $context = array() ) use ( &$logged ) {
				$logged[] = array(
					'message' => $message,
					'context' => $context,
				);
			}
		);
		add_filter( 'woocommerce_logging_class', fn() => $logger );
	}

	/**
	 * Assert a generic public Store API error response.
	 *
	 * @param WP_REST_Response $response Response object.
	 */
	private function assert_generic_error_response( WP_REST_Response $response ): void {
		$this->assertSame( 500, $response->get_status(), 'Engine failures should become status-500 Store API responses.' );
		$this->assertSame(
			array(
				'code'    => 'woocommerce_rest_unknown_server_error',
				'message' => __( 'Internal server error', 'woocommerce' ),
				'data'    => array( 'status' => 500 ),
			),
			$response->get_data(),
			'Public Store API responses must not disclose engine-error details.'
		);
	}
}
