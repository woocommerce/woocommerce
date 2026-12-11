<?php
/**
 * Test the API controller class that handles the marketing recommendations REST response.
 *
 * @package WooCommerce\Admin\Tests\Admin\API
 */

namespace Automattic\WooCommerce\Tests\Admin\API;

use Automattic\WooCommerce\Admin\Features\MarketingRecommendations\Init;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * MarketingRecommendations API controller test.
 *
 * @class MarketingRecommendationsTest.
 */
class MarketingRecommendationsTest extends WC_REST_Unit_Test_Case {
	/**
	 * Endpoint.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wc-admin/marketing/recommendations';

	/**
	 * Response mock
	 *
	 * @var response.
	 */
	private $response_mock_ref;

	/**
	 * Set up.
	 */
	public function setUp(): void {
		parent::setUp();

		// Register an administrator user and log in.
		$this->user = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
		wp_set_current_user( $this->user );

		// Clear any existing cache first.
		Init::delete_specs_transient();

		// Mock the response from woocommerce.com API.
		$this->response_mock_ref = function ( $preempt, $parsed_args, $url ) {
			if ( str_contains( $url, 'https://woocommerce.com/wp-json/wccom/marketing-tab/1.3/recommendations.json' ) ) {
				return array(
					'success' => true,
					'body'    => wp_json_encode(
						array(
							array(
								'title'          => 'Example Marketing Channel',
								'description'    => 'List your products and create ads, etc.',
								'url'            => 'https://woocommerce.com/products/example-channel',
								'direct_install' => true,
								'icon'           => 'https://woocommerce.com/example.svg',
								'product'        => 'example-channel',
								'plugin'         => 'example-channel/example-channel.php',
								'categories'     => array( Init::MARKETING_EXTENSION_CATEGORY_SLUG ),
								'subcategories'  => array(
									array(
										'slug' => Init::MARKETING_CHANNEL_SUBCATEGORY_SLUG,
										'name' => 'Sales channels',
									),
								),
								'tags'           => array(),
							),
							array(
								'title'          => 'Example Marketing Extension',
								'description'    => 'Automate your customer communications, etc.',
								'url'            => 'https://woocommerce.com/products/example-marketing-extension',
								'direct_install' => true,
								'icon'           => 'https://woocommerce.com/example-marketing-extension.svg',
								'product'        => 'example-marketing-extension',
								'plugin'         => 'example-marketing-extension/example-marketing-extension.php',
								'categories'     => array( Init::MARKETING_EXTENSION_CATEGORY_SLUG ),
								'subcategories'  => array(
									array(
										'slug' => 'email',
										'name' => 'Email',
									),
								),
								'tags'           => array(),
							),
							array(
								'title'          => 'Example NON Marketing Extension',
								'description'    => 'Handle coupons, etc.',
								'url'            => 'https://woocommerce.com/products/example-random-extension',
								'direct_install' => true,
								'icon'           => 'https://woocommerce.com/example-random-extension.svg',
								'product'        => 'example-random-extension',
								'plugin'         => 'example-random-extension/example-random-extension.php',
								'categories'     => array( 'coupons' ),
								'subcategories'  => array(),
								'tags'           => array(),
							),
						)
					),
				);
			}

			return $preempt;
		};

		// Make a new request -- this should populate the cache with the fake data.
		add_filter( 'pre_http_request', $this->response_mock_ref, 10, 3 );
	}

	/**
	 * Tests that the marketing channel recommendations are returned by the endpoint.
	 */
	public function test_returns_recommended_marketing_channels() {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'channels' ) );

		// $data should contain mocked data from `setUp` method above.
		$data = rest_get_server()->dispatch( $request )->get_data();

		// Confirm the current data returns expected title.
		$this->assertCount( 1, $data );
		$this->assertEquals( 'Example Marketing Channel', $data[0]['title'] );
		$this->assertSame( 'channels', $data[0]['section'] );
		$this->assertSame( '', $data[0]['learn_more_url'] );

		// Remove filter to test that a new request should return the cached data.
		remove_filter( 'pre_http_request', $this->response_mock_ref );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertCount( 1, $data );
		$this->assertEquals( 'Example Marketing Channel', $data[0]['title'] );
		$this->assertSame( 'channels', $data[0]['section'] );
		$this->assertSame( '', $data[0]['learn_more_url'] );
	}

	/**
	 * Tests that the marketing extension recommendations are returned by the endpoint.
	 */
	public function test_returns_recommended_marketing_extensions() {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'extensions' ) );

		// $data should contain mocked data from `setUp` method above.
		$data = rest_get_server()->dispatch( $request )->get_data();

		// Confirm the current data returns expected title.
		$this->assertCount( 1, $data );
		$this->assertEquals( 'Example Marketing Extension', $data[0]['title'] );

		// Remove filter to test that a new request should return the cached data.
		remove_filter( 'pre_http_request', $this->response_mock_ref );

		$data = rest_get_server()->dispatch( $request )->get_data();

		$this->assertCount( 1, $data );
		$this->assertEquals( 'Example Marketing Extension', $data[0]['title'] );
	}

	/**
	 * Tests that the endpoint returns an error if the provided category is invalid.
	 */
	public function test_returns_error_if_invalid_category_provided() {
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'test-non-existing-invalid-category' ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $data['code'] );
	}
	/**
	 * @testdox Should normalize section metadata from Woo.com and from cached recommendations.
	 * @testWith ["cross-channels", "cross-channels"]
	 *           ["channels", "channels"]
	 *           ["unsupported", "channels"]
	 *           [null, "channels"]
	 *           [123, "channels"]
	 *           [["cross-channels"], "channels"]
	 *
	 * @param mixed  $section Remote section metadata.
	 * @param string $expected Expected normalized section.
	 */
	public function test_section_metadata_and_cache( $section, string $expected ): void {
		update_option( 'woocommerce_show_marketplace_suggestions', 'yes' );
		$add_section = static function ( $response ) use ( $section ) {
			if ( ! is_array( $response ) || ! isset( $response['body'] ) ) {
				return $response;
			}
			$items               = json_decode( $response['body'], true );
			$items[0]['section'] = $section;
			$response['body']    = wp_json_encode( $items );
			return $response;
		};
		add_filter( 'pre_http_request', $add_section, 11 );

		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'channels' ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $response->get_data()[0]['section'] );

		remove_filter( 'pre_http_request', $this->response_mock_ref );
		remove_filter( 'pre_http_request', $add_section, 11 );
		$cached = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'example-channel', $cached[0]['product'] );
		$this->assertSame( $expected, $cached[0]['section'] );
	}

	/**
	 * @testdox Should preserve recommendation install permissions.
	 */
	public function test_recommendations_require_install_permission(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'shop_manager' ) ) );
		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'channels' ) );

		$this->assertSame( 403, $this->server->dispatch( $request )->get_status() );
	}

	/**
	 * @testdox Should sanitize learn more URLs from fresh and cached recommendations.
	 * @testWith ["https://example.com/learn?a=1&b=2", "https://example.com/learn?a=1&b=2"]
	 *           ["http://example.com/learn more", "http://example.com/learn%20more"]
	 *           ["javascript:alert(1)", ""]
	 *           ["data:text/html,test", ""]
	 *           [null, ""]
	 *           [["https://example.com/"], ""]
	 *
	 * @param mixed  $url Remote URL metadata.
	 * @param string $expected Sanitized URL.
	 */
	public function test_learn_more_url_and_cache( $url, string $expected ): void {
		update_option( 'woocommerce_show_marketplace_suggestions', 'yes' );
		$add_url = static function ( $response ) use ( $url ) {
			if ( ! is_array( $response ) || ! isset( $response['body'] ) ) {
				return $response;
			}
			$items                      = json_decode( $response['body'], true );
			$items[0]['learn_more_url'] = $url;
			$response['body']           = wp_json_encode( $items );
			return $response;
		};
		add_filter( 'pre_http_request', $add_url, 11 );

		$request = new WP_REST_Request( 'GET', self::ENDPOINT );
		$request->set_query_params( array( 'category' => 'channels' ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $response->get_data()[0]['learn_more_url'] );
		$this->assertSame( 'https://woocommerce.com/products/example-channel', $response->get_data()[0]['url'] );

		remove_filter( 'pre_http_request', $this->response_mock_ref );
		remove_filter( 'pre_http_request', $add_url, 11 );
		$cached = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 'example-channel', $cached[0]['product'] );
		$this->assertSame( $expected, $cached[0]['learn_more_url'] );
	}
}
