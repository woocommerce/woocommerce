<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\POS\StoreApi;

use Automattic\WooCommerce\Internal\POS\StoreApi\Context;
use Automattic\WooCommerce\Utilities\PointOfSaleUtil;
use WC_Unit_Test_Case;

/**
 * Tests for the Context class.
 */
class ContextTest extends WC_Unit_Test_Case {

	private const POS_PROBE = '/wc/internal/pos/v1/probe';
	private const WEB_PROBE = '/wc-test/v1/probe';

	/**
	 * What each probe route saw, in the order the observations were made.
	 *
	 * @var array<int, array{string, bool, int}>
	 */
	private array $observations = array();

	/**
	 * Set up a REST server holding only the probe routes.
	 */
	public function setUp(): void {
		parent::setUp();

		Context::register();

		$this->observations = array();

		add_action(
			'rest_api_init',
			function () {
				foreach ( array( 'wc/internal/pos/v1', 'wc-test/v1' ) as $namespace ) {
					register_rest_route(
						$namespace,
						'/probe',
						array(
							'methods'             => 'GET',
							'callback'            => array( $this, 'probe_callback' ),
							'permission_callback' => array( $this, 'probe_permission_callback' ),
						)
					);
				}
			}
		);

		global $wp_rest_server;
		$wp_rest_server = new \Spy_REST_Server();
		self::with_rest_route_context(
			'/wc/store/v1',
			static function () use ( $wp_rest_server ) {
				// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Core hook, fired to build the test server.
				do_action( 'rest_api_init', $wp_rest_server );
			}
		);
	}

	/**
	 * Tear down the REST server.
	 */
	public function tearDown(): void {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::tearDown();
	}

	/**
	 * Permission callback of the probe routes: records what it sees and can refuse the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	public function probe_permission_callback( \WP_REST_Request $request ): bool {
		$this->observe( 'permission ' . $request->get_route() );

		return 'yes' !== $request->get_param( 'deny' );
	}

	/**
	 * Callback of the probe routes: records what it sees before and after dispatching the nested routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function probe_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$this->observe( 'callback ' . $request->get_route() );

		if ( 'yes' === $request->get_param( 'throw' ) ) {
			throw new \Error( 'The handler failed.' );
		}

		$nested = array_filter( explode( ',', (string) $request->get_param( 'nested' ) ) );
		if ( $nested ) {
			$next = new \WP_REST_Request( 'GET', array_shift( $nested ) );
			$next->set_param( 'nested', implode( ',', $nested ) );
			$next->set_param( 'throw', $request->get_param( 'throw_nested' ) );
			try {
				rest_get_server()->dispatch( $next );
			} catch ( \Error $e ) {
				$this->observe( 'caught ' . $request->get_route() );
			}

			$this->observe( 'resumed ' . $request->get_route() );
		}

		return new \WP_REST_Response( array() );
	}

	/**
	 * @testdox Should be false when no REST route is being handled.
	 */
	public function test_is_false_outside_a_dispatch(): void {
		$this->assertFalse( Context::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_dispatch_id() );
	}

	/**
	 * @testdox Should be true during the permission check and the callback of a POS route, and false again afterwards.
	 */
	public function test_is_true_while_a_pos_route_is_handled(): void {
		$this->dispatch( self::POS_PROBE );

		$this->assertSame(
			array(
				array( 'permission ' . self::POS_PROBE, true ),
				array( 'callback ' . self::POS_PROBE, true ),
			),
			$this->seen()
		);
		$this->assertFalse( Context::is_pos_request(), 'The context must end with the dispatch.' );
	}

	/**
	 * @testdox Should stay false on a web route whose URL and query arguments only look like a POS request.
	 */
	public function test_is_false_for_a_web_route_that_looks_like_pos(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/internal/pos/v1/cart';
		$_GET['rest_route']     = '/wc/internal/pos/v1/cart';

		try {
			$this->dispatch( self::WEB_PROBE, array( 'arg' => '/wc/internal/pos/v1/cart' ) );
		} finally {
			unset( $_GET['rest_route'] );
		}

		$this->assertSame(
			array(
				array( 'permission ' . self::WEB_PROBE, false ),
				array( 'callback ' . self::WEB_PROBE, false ),
			),
			$this->seen()
		);
	}

	/**
	 * @testdox Should describe the innermost route while dispatches nest, and the outer one again once it resumes.
	 */
	public function test_follows_nested_dispatches(): void {
		$this->dispatch( self::POS_PROBE, array( 'nested' => self::WEB_PROBE . ',' . self::POS_PROBE ) );

		$this->assertSame(
			array(
				array( 'permission ' . self::POS_PROBE, true ),
				array( 'callback ' . self::POS_PROBE, true ),
				array( 'permission ' . self::WEB_PROBE, false ),
				array( 'callback ' . self::WEB_PROBE, false ),
				array( 'permission ' . self::POS_PROBE, true ),
				array( 'callback ' . self::POS_PROBE, true ),
				array( 'resumed ' . self::WEB_PROBE, false ),
				array( 'resumed ' . self::POS_PROBE, true ),
			),
			$this->seen()
		);
		$this->assertFalse( Context::is_pos_request() );
	}

	/**
	 * @testdox Should give nested dispatches the id of their outermost dispatch, and a new one to the next request.
	 */
	public function test_outer_dispatch_id_is_shared_by_nested_dispatches_only(): void {
		$this->dispatch( self::POS_PROBE, array( 'nested' => self::POS_PROBE ) );
		$first = array_unique( array_column( $this->observations, 2 ) );

		$this->observations = array();
		$this->dispatch( self::POS_PROBE );
		$second = array_unique( array_column( $this->observations, 2 ) );

		$this->assertCount( 1, $first, 'Nested dispatches should share one id.' );
		$this->assertCount( 1, $second );
		$this->assertGreaterThan( 0, $first[0] );
		$this->assertNotSame( $first[0], $second[0], 'A new outermost dispatch should get a new id.' );
	}

	/**
	 * @testdox Should be false after a POS request that was refused or matched no route.
	 * @testWith ["/wc/internal/pos/v1/probe", 401]
	 *           ["/wc/internal/pos/v1/missing", 404]
	 *
	 * @param string $route  Route to dispatch.
	 * @param int    $status Expected response status.
	 */
	public function test_is_false_after_a_failed_pos_dispatch( string $route, int $status ): void {
		$response = $this->dispatch( $route, array( 'deny' => 'yes' ) );

		$this->assertSame( $status, $response->get_status() );
		$this->assertFalse( Context::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_dispatch_id() );
	}

	/**
	 * @testdox Should be false after a POS handler threw an uncaught error, outside REST and in the web request that follows.
	 */
	public function test_is_false_after_a_pos_handler_threw(): void {
		try {
			$this->dispatch( self::POS_PROBE, array( 'throw' => 'yes' ) );
			$this->fail( 'The handler should have thrown.' );
		} catch ( \Error $e ) {
			$failed_id = $this->observations[1][2];
		}

		$this->assertFalse( Context::is_pos_request(), 'Outside a dispatch.' );
		$this->assertFalse( PointOfSaleUtil::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_dispatch_id() );

		$this->observations = array();
		$this->dispatch( self::WEB_PROBE );

		$this->assertSame(
			array(
				array( 'permission ' . self::WEB_PROBE, false ),
				array( 'callback ' . self::WEB_PROBE, false ),
			),
			$this->seen()
		);
		$this->assertGreaterThan( $failed_id, $this->observations[0][2], 'The next request must not share the id of the failed one.' );
		$this->assertFalse( Context::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_dispatch_id() );
	}

	/**
	 * @testdox Should describe the outer route again after it caught the error of a nested POS dispatch.
	 */
	public function test_is_false_in_a_web_route_that_caught_a_nested_pos_error(): void {
		$this->dispatch(
			self::WEB_PROBE,
			array(
				'nested'       => self::POS_PROBE,
				'throw_nested' => 'yes',
			)
		);

		$this->assertSame(
			array(
				array( 'permission ' . self::WEB_PROBE, false ),
				array( 'callback ' . self::WEB_PROBE, false ),
				array( 'permission ' . self::POS_PROBE, true ),
				array( 'callback ' . self::POS_PROBE, true ),
				array( 'caught ' . self::WEB_PROBE, false ),
				array( 'resumed ' . self::WEB_PROBE, false ),
			),
			$this->seen()
		);
		$this->assertFalse( Context::is_pos_request() );
		$this->assertSame( 0, Context::get_outer_dispatch_id() );
	}

	/**
	 * @testdox Should expose the same answer through the public PointOfSaleUtil check.
	 */
	public function test_public_check_matches_the_context(): void {
		$seen = array();
		add_filter(
			'rest_request_after_callbacks',
			static function ( $response ) use ( &$seen ) {
				$seen[] = PointOfSaleUtil::is_pos_request();
				return $response;
			}
		);

		$this->dispatch( self::POS_PROBE );
		$seen[] = PointOfSaleUtil::is_pos_request();
		$this->dispatch( self::WEB_PROBE );

		$this->assertSame( array( true, false, false ), $seen, 'True only while the POS route is handled.' );
	}

	/**
	 * Dispatch a GET request to a route.
	 *
	 * @param string                $route  Route.
	 * @param array<string, string> $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function dispatch( string $route, array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Record what a probe sees.
	 *
	 * @param string $label Where the observation is made.
	 */
	private function observe( string $label ): void {
		$this->observations[] = array( $label, Context::is_pos_request(), Context::get_outer_dispatch_id() );
	}

	/**
	 * The observations without the dispatch ids.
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
