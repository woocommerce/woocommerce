<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\Context;
use Automattic\WooCommerce\Internal\POS\StoreApi\OperatorSwap;
use Automattic\WooCommerce\Tests\Internal\POS\StoreApi\Routes\ProbeRoute;
use Automattic\WooCommerce\Utilities\PointOfSaleUtil;

/**
 * Tests for the Context class and its use by the POS route base.
 */
class ContextTest extends PosStoreApiTestCase {

	private const POS_PROBE = '/wc/internal/pos/v1/test-probe';
	private const WEB_PROBE = '/wc-test/v1/probe';

	/**
	 * What was seen at each observed moment, in order: a label, whether the context was on, and its outer run id.
	 *
	 * @var array<int, array{string, bool, int}>
	 */
	private array $observations = array();

	/**
	 * Register a POS probe route and a web probe route, and log in as an operator.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->observations = array();
		$this->log_in_as_operator();

		$this->register_probe_route(
			function ( ProbeRoute $route, \WP_REST_Request $request ) {
				return $this->probe( $request );
			}
		);

		register_rest_route(
			'wc-test/v1',
			'/probe',
			array(
				'methods'             => 'GET, POST',
				'callback'            => function ( \WP_REST_Request $request ) {
					return new \WP_REST_Response( $this->probe( $request ) );
				},
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @testdox Should be on during the permission check and the handler of a POS route, and off before, between and after them.
	 */
	public function test_is_on_while_a_pos_route_checks_permission_and_handles(): void {
		add_filter(
			'user_has_cap',
			function ( $allcaps, $caps ) {
				if ( in_array( 'manage_woocommerce', (array) $caps, true ) ) {
					$this->observe( 'permission' );
				}

				return $allcaps;
			},
			10,
			2
		);
		foreach ( array( 'rest_request_before_callbacks', 'rest_dispatch_request', 'rest_request_after_callbacks' ) as $hook ) {
			add_filter(
				$hook,
				function ( $value ) use ( $hook ) {
					$this->observe( $hook );

					return $value;
				}
			);
		}

		$response = $this->pos_request( 'GET', '/test-probe' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array( 'rest_request_before_callbacks', false ),
				array( 'permission', true ),
				array( 'rest_dispatch_request', false ),
				array( 'handler ' . self::POS_PROBE, true ),
				array( 'rest_request_after_callbacks', false ),
			),
			$this->seen()
		);
		$this->assertFalse( Context::is_pos_request() );
	}

	/**
	 * @testdox Should stay off on a web route whose URL and query arguments only look like a POS request.
	 */
	public function test_is_off_for_a_web_route_that_looks_like_pos(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/internal/pos/v1/cart';
		$_GET['rest_route']     = '/wc/internal/pos/v1/cart';

		try {
			$this->dispatch( 'GET', self::WEB_PROBE, array( 'arg' => '/wc/internal/pos/v1/cart' ) );
		} finally {
			unset( $_GET['rest_route'] );
		}

		$this->assertSame( array( array( 'handler ' . self::WEB_PROBE, false ) ), $this->seen() );
	}

	/**
	 * @testdox Should be off after a POS route threw an uncaught error, and right again for the requests that follow.
	 */
	public function test_is_off_after_a_pos_route_threw(): void {
		$operator_id = get_current_user_id();
		$this->throw_after_the_handler();

		try {
			$this->pos_request( 'POST', '/test-probe' );
			$this->fail( 'The route should have thrown.' );
		} catch ( \Error $error ) {
			$failed_id = $this->observations[0][2];
		}

		$this->assertFalse( Context::is_pos_request() );
		$this->assertFalse( PointOfSaleUtil::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_run_id() );
		$this->assertSame( $operator_id, get_current_user_id(), 'The operator must be put back.' );

		ProbeRoute::$after_handler = null;
		$this->observations        = array();
		$this->dispatch( 'GET', self::WEB_PROBE );
		$this->pos_request( 'GET', '/test-probe' );

		$this->assertSame(
			array(
				array( 'handler ' . self::WEB_PROBE, false ),
				array( 'handler ' . self::POS_PROBE, true ),
			),
			$this->seen()
		);
		$this->assertGreaterThan( $failed_id, $this->observations[1][2], 'The next POS request must not share the id of the failed one.' );
		$this->assertFalse( Context::is_pos_request() );
	}

	/**
	 * @testdox Should run the steps of a batch in one context, and end it when a step throws an uncaught error.
	 */
	public function test_batch_steps_share_a_context_that_ends_when_a_step_throws(): void {
		$operator_id = get_current_user_id();
		$step        = array(
			'method' => 'GET',
			'path'   => self::POS_PROBE,
		);
		$this->throw_after_the_handler();

		try {
			$this->pos_request( 'POST', '/batch', '', array( 'requests' => array( $step, $step, array( 'path' => self::POS_PROBE ), $step ) ) );
			$this->fail( 'The step should have thrown.' );
		} catch ( \Error $error ) {
			$this->assertCount( 3, $this->observations, 'The step after the one that threw must not run.' );
		}

		$this->assertSame( array( true, true, true ), array_column( $this->observations, 1 ) );
		$this->assertCount( 1, array_unique( array_column( $this->observations, 2 ) ), 'The steps of one batch share one id.' );
		$this->assertFalse( Context::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_run_id() );
		$this->assertSame( $operator_id, get_current_user_id() );
		$this->assertSame( 0, OperatorSwap::get_operator_id() );

		$batch_id                  = $this->observations[0][2];
		ProbeRoute::$after_handler = null;
		$this->observations        = array();
		$this->dispatch( 'GET', self::WEB_PROBE );
		$this->pos_request( 'POST', '/batch', '', array( 'requests' => array( $step ) ) );

		$this->assertSame(
			array(
				array( 'handler ' . self::WEB_PROBE, false ),
				array( 'handler ' . self::POS_PROBE, true ),
			),
			$this->seen()
		);
		$this->assertGreaterThan( $batch_id, $this->observations[1][2], 'The next batch must not share the id of the failed one.' );
	}

	/**
	 * The work of both probe routes: record what the handler sees.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function probe( \WP_REST_Request $request ): array {
		$this->observe( 'handler ' . $request->get_route() );

		return array();
	}

	/**
	 * Make the POS probe route throw where the route base catches nothing, after the handler of a POST request.
	 */
	private function throw_after_the_handler(): void {
		ProbeRoute::$after_handler = static function () {
			throw new \Error( 'The route failed.' );
		};
	}

	/**
	 * Dispatch a request to any route.
	 *
	 * @param string                $method HTTP method.
	 * @param string                $route  Route.
	 * @param array<string, string> $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function dispatch( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, $route );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Record what is seen at a moment.
	 *
	 * @param string $label The moment.
	 */
	private function observe( string $label ): void {
		$this->observations[] = array( $label, Context::is_pos_request(), Context::get_outer_run_id() );
	}

	/**
	 * The observations without the run ids.
	 *
	 * @return array<int, array{string, bool}>
	 */
	private function seen(): array {
		return array_map(
			static function ( array $observation ): array {
				return array( $observation[0], $observation[1] );
			},
			$this->observations
		);
	}
}
