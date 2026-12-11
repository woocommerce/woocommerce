<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Settings\Search;

use Automattic\WooCommerce\Admin\Settings\Search\SearchProviderRegistry;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchCache;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchOptions;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SearchProviderEntries;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsApiCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsPagesCrawler;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearch;
use Automattic\WooCommerce\Internal\Admin\Settings\Search\SettingsSearchRestController;
use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the SettingsSearchRestController class.
 */
class SettingsSearchRestControllerTest extends WC_REST_Unit_Test_Case {

	private const ENDPOINT        = '/wc-admin/settings/search';
	private const PUBLIC_ENDPOINT = '/wc/v3/settings-search/search';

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
	 * @param array  $params   The query parameters.
	 * @param string $endpoint The route to request: the one of the search box by default.
	 * @return \WP_REST_Response
	 */
	private function request( array $params, string $endpoint = self::ENDPOINT ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $endpoint );
		$request->set_query_params( $params );
		return $this->server->dispatch( $request );
	}

	/**
	 * Run a search request to the public endpoint.
	 *
	 * @param array $params The query parameters.
	 * @return \WP_REST_Response
	 */
	private function request_public( array $params ): \WP_REST_Response {
		return $this->request( $params, self::PUBLIC_ENDPOINT );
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
		$this->assertArrayHasKey( 'highlights', $data['results'][0], 'The search box always gets the highlights' );
	}

	/**
	 * Create a search service, as a new request would.
	 *
	 * @return SettingsSearch
	 */
	private function create_search(): SettingsSearch {
		$cache    = new SearchCache();
		$registry = new SearchProviderRegistry();
		$registry->init( new SearchOptions() );
		$providers = new SearchProviderEntries();
		$providers->init( $cache, $registry );
		$search = new SettingsSearch();
		$search->init( new SettingsPagesCrawler(), new SettingsApiCrawler(), $providers, $cache );

		return $search;
	}

	/**
	 * Get the titles of the sections found by a search request, as a new request would.
	 *
	 * @param string $search The searched text.
	 * @return string[]
	 */
	private function search_sections( string $search ): array {
		$this->sut->init( $this->create_search() );
		$response = $this->request(
			array(
				'search' => $search,
				'scope'  => 'section',
			)
		);

		return array_column( $response->get_data()['results'], 'title' );
	}

	/**
	 * @testdox Should find what only exists in admin screens once a settings screen has been opened.
	 */
	public function test_finds_admin_only_settings(): void {
		// Some plugins only add their settings pages and sections in admin screens.
		add_filter(
			'woocommerce_get_sections_advanced',
			function ( $sections ) {
				if ( is_admin() ) {
					$sections['time_circuits'] = 'Time circuits';
				}
				return $sections;
			}
		);

		$before = $this->search_sections( 'time circuits' );
		set_current_screen( 'woocommerce_page_wc-settings' );
		try {
			$this->create_search()->collect_for_other_requests();
		} finally {
			set_current_screen( 'front' );
		}
		$after = $this->search_sections( 'time circuits' );

		$this->assertSame( array(), $before );
		$this->assertSame( array( 'Time circuits' ), $after );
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

	/**
	 * @testdox Should return a list of results, with the totals in the headers.
	 */
	public function test_public_search(): void {
		$response = $this->request_public(
			array(
				'search'   => 'stock',
				'per_page' => 2,
			)
		);
		$data     = $response->get_data();
		$headers  = $response->get_headers();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 2, $data );
		$this->assertGreaterThan( 2, (int) $headers['X-WP-Total'] );
		$this->assertSame( (string) ceil( (int) $headers['X-WP-Total'] / 2 ), $headers['X-WP-TotalPages'] );
		$this->assertArrayHasKey( 'title', $data[0] );
		$this->assertArrayHasKey( 'breadcrumb', $data[0] );
		$this->assertFalse( $data[0]['fuzzy'] );
	}

	/**
	 * @testdox Should leave out what is only there for the search box and for the abilities, and the highlights when not asked for.
	 */
	public function test_result_has_no_internal_keys(): void {
		$result = $this->request_public( array( 'search' => 'manage stock' ) )->get_data()[0];

		$this->assertArrayNotHasKey( 'highlights', $result );
		$this->assertArrayNotHasKey( 'abilities', $result );
		$this->assertArrayNotHasKey( 'parent', $result );
		$this->assertArrayNotHasKey( 'capability', $result );
		$this->assertArrayNotHasKey( 'selector', $result );
	}

	/**
	 * @testdox Should link each setting of a settings page to its resource in the REST settings API.
	 */
	public function test_setting_links_to_the_settings_api(): void {
		$results = $this->request_public(
			array(
				'search' => 'manage stock',
				'kind'   => 'setting',
			)
		)->get_data();
		$result  = current( array_filter( $results, fn( $item ) => 'woocommerce_manage_stock' === $item['id'] ) );

		$this->assertSame( 'products', $result['settings_group'] );
		$this->assertSame( 'woocommerce_manage_stock', $result['setting_id'] );
		$href = $result['_links']['setting'][0]['href'];
		$this->assertSame( rest_url( '/wc/v3/settings/products/woocommerce_manage_stock' ), $href );

		$setting = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/settings/products/woocommerce_manage_stock' ) );
		$this->assertSame( 200, $setting->get_status() );
		$this->assertSame( 'woocommerce_manage_stock', $setting->get_data()['id'] );
	}

	/**
	 * @testdox Should not link the results that are not settings of a settings page.
	 */
	public function test_other_results_have_no_link(): void {
		$results = $this->request_public(
			array(
				'search' => 'products',
				'kind'   => 'tab',
			)
		)->get_data();

		$this->assertNotEmpty( $results );
		$this->assertArrayNotHasKey( '_links', $results[0] );
		$this->assertArrayNotHasKey( 'setting_id', $results[0] );
	}

	/**
	 * @testdox Should say when the results are for words similar to the searched ones.
	 */
	public function test_fuzzy_results(): void {
		$fuzzy = $this->request_public( array( 'search' => 'shiping' ) )->get_data();
		$exact = $this->request_public(
			array(
				'search' => 'shiping',
				'fuzzy'  => false,
			)
		)->get_data();

		$this->assertNotEmpty( $fuzzy );
		$this->assertTrue( $fuzzy[0]['fuzzy'] );
		$this->assertSame( array(), $exact );
	}

	/**
	 * @testdox Should return the highlights of each result, in the unit asked for, when asked to.
	 *
	 * @testWith ["characters"]
	 *           ["utf16-code-units"]
	 *
	 * @param string $unit The unit asked for.
	 */
	public function test_public_highlights( string $unit ): void {
		$results = $this->request_public(
			array(
				'search'     => 'manage stock',
				'highlights' => $unit,
			)
		)->get_data();
		$result  = current( array_filter( $results, fn( $result ) => 'Manage stock' === $result['title'] ) );

		$this->assertIsObject( $result['highlights'] );
		$this->assertSame( array( array( 0, 6 ), array( 7, 5 ) ), $result['highlights']->title );
	}

	/**
	 * @testdox Should reject requests without a search text, or with an unknown scope or unit of highlights.
	 *
	 * @testWith [{}]
	 *           [{"search": "tax", "scope": "nonsense"}]
	 *           [{"search": "tax", "highlights": "nonsense"}]
	 *
	 * @param array $params The query parameters.
	 */
	public function test_public_invalid_requests( array $params ): void {
		$this->assertSame( 400, $this->request_public( $params )->get_status() );
	}

	/**
	 * @testdox Should reject users who can't manage the store.
	 */
	public function test_public_permissions(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'customer' ) ) );

		$this->assertSame( 403, $this->request_public( array( 'search' => 'tax' ) )->get_status() );
	}

	/**
	 * @testdox Should describe a result in the schema of the route.
	 */
	public function test_schema(): void {
		$response   = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', self::PUBLIC_ENDPOINT ) );
		$properties = $response->get_data()['schema']['properties'];

		$this->assertArrayHasKey( 'title', $properties );
		$this->assertArrayHasKey( 'setting_id', $properties );
		$this->assertArrayHasKey( 'highlights', $properties );
	}

	/**
	 * @testdox Should be registered by WooCommerce when the REST API starts, with the feature enabled.
	 */
	public function test_registered_when_the_rest_api_starts(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->server   = rest_get_server();

		$this->assertArrayHasKey( self::PUBLIC_ENDPOINT, $this->server->get_routes( 'wc/v3' ) );
		$this->assertSame( 200, $this->request_public( array( 'search' => 'tax' ) )->get_status() );
	}

	/**
	 * @testdox Should not register the route when the feature is disabled.
	 */
	public function test_public_feature_disabled(): void {
		update_option( 'woocommerce_feature_settings_search_enabled', 'no' );
		global $wp_rest_server;
		$wp_rest_server = null;
		$this->server   = rest_get_server();
		$this->sut->register_routes();

		$this->assertSame( 404, $this->request_public( array( 'search' => 'tax' ) )->get_status() );
	}
}
