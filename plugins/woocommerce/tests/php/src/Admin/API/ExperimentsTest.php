<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API;

use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the Experiments REST controller.
 */
class ExperimentsTest extends WC_REST_Unit_Test_Case {

	/**
	 * Endpoint.
	 *
	 * @var string
	 */
	private const ENDPOINT = '/wc-admin/experiments/assignment';

	/**
	 * Shop manager making the requests.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Arguments of the outgoing WordPress.com request.
	 *
	 * @var array|null
	 */
	private $captured_args;

	/**
	 * URL of the outgoing WordPress.com request.
	 *
	 * @var string|null
	 */
	private $captured_url;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->user_id = $this->factory->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $this->user_id );

		$this->captured_args = null;
		$this->captured_url  = null;

		add_filter( 'pre_http_request', array( $this, 'intercept_http_request' ), 10, 3 );
	}

	/**
	 * Captures the outgoing request and returns an assignment response.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array
	 */
	public function intercept_http_request( $preempt, $args, $url ) {
		unset( $preempt );
		$this->captured_args = $args;
		$this->captured_url  = $url;

		return array(
			'headers'  => array(),
			'body'     => '{"variations":{"my_experiment":"treatment"},"ttl":3600}',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Connects the current user to WordPress.com, so the request is sent with their token.
	 */
	private function connect_current_user(): void {
		$user_id = $this->user_id;

		add_filter(
			'pre_option_jetpack_options',
			static function () {
				return array( 'id' => 12345 );
			}
		);
		add_filter(
			'pre_option_jetpack_private_options',
			static function () use ( $user_id ) {
				return array( 'user_tokens' => array( $user_id => 'tokenkey.tokensecret.' . $user_id ) );
			}
		);
	}

	/**
	 * Requests an assignment with the given query parameters.
	 *
	 * @param array $query_params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function request_assignment( array $query_params ) {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( $query_params );

		return $this->server->dispatch( $request );
	}

	/**
	 * @testdox Should use standard request options when fetching an assignment.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_connected Whether the user is connected to WordPress.com.
	 */
	public function test_assignment_uses_standard_request_options( bool $is_connected ): void {
		if ( $is_connected ) {
			$this->connect_current_user();
		}

		$response = $this->request_assignment(
			array(
				'experiment_name' => 'my_experiment',
				'anon_id'         => 'anon-123',
				'method'          => 'POST',
				'timeout'         => '99',
				'redirection'     => '9',
				'headers'         => array( 'X-Assignment-Context' => 'preview' ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $this->captured_args );
		$this->assertSame( 'GET', $this->captured_args['method'] );
		$this->assertNotEquals( 99, $this->captured_args['timeout'] );
		$this->assertNotEquals( 9, $this->captured_args['redirection'] );
		$this->assertArrayNotHasKey( 'X-Assignment-Context', $this->captured_args['headers'] );
	}

	/**
	 * @testdox Should send only the experiment parameters in the URL of the WordPress.com request.
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_connected Whether the user is connected to WordPress.com.
	 */
	public function test_experiment_params_are_sent_in_url( bool $is_connected ): void {
		if ( $is_connected ) {
			$this->connect_current_user();
		}

		$response = $this->request_assignment(
			array(
				'experiment_name'  => 'my_experiment,other_experiment',
				'anon_id'          => 'anon 1&cohort=2',
				'woo_country_code' => 'US:CA',
				'preview'          => 'example-preview',
				'a&b'              => 'unknown',
			)
		);

		$this->assertSame( array( 'my_experiment' => 'treatment' ), $response->get_data()['variations'] );
		$this->assertSame( $is_connected, str_contains( $this->captured_url, 'signature=' ), 'Only a connected user sends a signed request' );
		$this->assertStringStartsWith( 'https://public-api.wordpress.com/wpcom/v2/experiments/0.1.0/assignments/woocommerce?', $this->captured_url );

		parse_str( (string) wp_parse_url( $this->captured_url, PHP_URL_QUERY ), $sent_params );
		$this->assertSame( 'my_experiment,other_experiment', $sent_params['experiment_name'] ?? null );
		$this->assertSame( 'anon 1&cohort=2', $sent_params['anon_id'] ?? null );
		$this->assertSame( 'US:CA', $sent_params['woo_country_code'] ?? null );
		$this->assertArrayNotHasKey( 'cohort', $sent_params );
		$this->assertArrayNotHasKey( 'preview', $sent_params );
		$this->assertStringNotContainsString( 'unknown', $this->captured_url, 'Only experiment parameters must be sent' );
	}

	/**
	 * @testdox Should reject a request with an invalid parameter without calling WordPress.com.
	 * @testWith [{"experiment_name": ["my_experiment"], "anon_id": "anon-123"}]
	 *           [{"experiment_name": "my_experiment", "anon_id": ["anon-123"]}]
	 *           [{"anon_id": "anon-123"}]
	 *
	 * @param array $query_params Query parameters.
	 */
	public function test_invalid_params_are_rejected( array $query_params ): void {
		$response = $this->request_assignment( $query_params );

		$this->assertSame( 400, $response->get_status() );
		$this->assertNull( $this->captured_url, 'No request must be sent to WordPress.com' );
	}
}
