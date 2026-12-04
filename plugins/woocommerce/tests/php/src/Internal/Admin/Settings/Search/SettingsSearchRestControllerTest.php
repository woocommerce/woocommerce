<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearchRestController;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the SettingsSearchRestController class.
 */
class SettingsSearchRestControllerTest extends WC_REST_Unit_Test_Case {

	private const ENDPOINT = '/wc-admin/settings/search';

	/**
	 * The System Under Test.
	 *
	 * @var SettingsSearchRestController
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		// The payment extensions suggested in the Payments screen come with promotions that are fetched from WooCommerce.com.
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				return false === strpos( (string) $url, '/wcpay/incentives' ) ? $response : new \WP_Error( 'no_network', 'No network in tests.' );
			},
			10,
			3
		);

		update_option( 'woocommerce_feature_settings_search_enabled', 'yes' );
		$this->sut = wc_get_container()->get( SettingsSearchRestController::class );
		$this->sut->register_routes();

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Run a search request.
	 *
	 * @param array $params The query parameters.
	 * @return \WP_REST_Response
	 */
	private function request( array $params ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request );
	}

	/**
	 * @testdox Should return the results with the totals in the body and in the headers.
	 */
	public function test_search(): void {
		$response = $this->request(
			array(
				'search'   => 'stock',
				'per_page' => 2,
			)
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $data['results'] );
		$this->assertGreaterThan( 2, $data['total'] );
		$this->assertSame( (string) $data['total'], $response->get_headers()['X-WP-Total'] );
		$this->assertSame( (string) $data['total_pages'], $response->get_headers()['X-WP-TotalPages'] );
		$this->assertArrayNotHasKey( 'formatted', $data['results'][0] );
	}

	/**
	 * @testdox Should add escaped texts with the matches wrapped when highlight tags are given.
	 */
	public function test_formatted_texts(): void {
		$response = $this->request(
			array(
				'search'             => 'lost password',
				'highlight_pre_tag'  => '<em>',
				'highlight_post_tag' => '</em>',
			)
		);

		$this->assertSame( '<em>Lost</em> <em>password</em>', $response->get_data()['results'][0]['formatted']['title'] );
	}

	/**
	 * @testdox Should reject requests without a search text or with an unknown scope.
	 *
	 * @testWith [{}]
	 *           [{"search": "tax", "scope": "nonsense"}]
	 *
	 * @param array $params The query parameters.
	 */
	public function test_invalid_requests( array $params ): void {
		$this->assertSame( 400, $this->request( $params )->get_status() );
	}

	/**
	 * @testdox Should reject users who can't manage the store.
	 */
	public function test_permissions(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assertSame( 403, $this->request( array( 'search' => 'tax' ) )->get_status() );
	}

	/**
	 * @testdox Should not register the route when the feature is disabled.
	 */
	public function test_feature_disabled(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->server   = rest_get_server();
		$this->sut->register_routes();

		$this->assertSame( 404, $this->request( array( 'search' => 'tax' ) )->get_status() );
	}
}
