<?php
/**
 * UCP Catalog Route Tests.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

/**
 * Tests for the /wc/ucp/v1/catalog/* endpoints.
 */
class UcpCatalog extends ControllerTestCase {
	/**
	 * Published product IDs shared by the class, oldest first.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * SKU of the newest fixture product.
	 *
	 * @var string
	 */
	private const SKU = 'ucp-catalog-sku';

	/**
	 * Create immutable fixtures before route registration starts.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress unit test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		$products = self::create_class_fixture_products(
			array(
				array(
					'name'          => 'UCP Older Product',
					'regular_price' => '5.00',
					'price'         => '5.00',
				),
				array(
					'name'          => 'UCP Nebula Mug',
					'regular_price' => '19.99',
					'sale_price'    => '14.50',
					'price'         => '14.50',
					'sku'           => self::SKU,
				),
			)
		);

		self::$product_ids = array_map(
			static function ( $product ) {
				return $product->get_id();
			},
			$products
		);
	}

	/**
	 * Delete class fixtures.
	 */
	public static function wpTearDownAfterClass(): void {
		self::delete_class_fixture_products( self::$product_ids );
	}

	/**
	 * Option behind the `ucp` feature.
	 */
	private const FEATURE_OPTION = 'woocommerce_feature_ucp_enabled';

	/**
	 * Protocol version the suite runs under.
	 */
	protected const VERSION = '2026-04-08';

	/**
	 * Enable the UCP routes before the REST server is built.
	 */
	protected function setUp(): void {
		parent::setUp();
		update_option( self::FEATURE_OPTION, 'yes' );
		$this->initialize_store_api_server();
	}

	/**
	 * Dispatch a POST request with a JSON body.
	 *
	 * @param string $path Route path under /wc/ucp/v1.
	 * @param array  $body Request body.
	 * @return \WP_REST_Response
	 */
	protected function post( string $path, array $body = array() ) {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1' . $path );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		// This class names no version, as an agent of the default one may; a subclass names its own.
		if ( self::VERSION !== static::VERSION ) {
			$request->set_header( 'UCP-Agent', 'profile="https://agent.example/profile.json"; version="' . static::VERSION . '"' );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The routes must not exist unless a site opts in.
	 */
	public function test_routes_are_not_registered_by_default(): void {
		delete_option( self::FEATURE_OPTION );
		$this->initialize_store_api_server();

		foreach ( array( '/catalog/search', '/catalog/lookup', '/catalog/product' ) as $path ) {
			$this->assertSame( 404, $this->post( $path )->get_status(), $path . ' should not be registered' );
		}
	}

	/**
	 * @testdox The search action reports total matches on the first page, including zero matches.
	 */
	public function test_search_action_reports_match_count_on_first_page_only(): void {
		$calls    = array();
		$listener = static function ( ...$args ) use ( &$calls ) {
			$calls[] = $args;
		};

		add_action( 'woocommerce_ucp_catalog_search_completed', $listener, 10, 99 );
		try {
			$body = array(
				'query'      => ' UCP ',
				'pagination' => array( 'limit' => 1 ),
			);
			$data = $this->post( '/catalog/search', $body )->get_data();
			$this->assertCount( 1, $data['products'] );
			$this->assertArrayHasKey( 'cursor', $data['pagination'] );

			$body['pagination']['cursor'] = $data['pagination']['cursor'];
			$this->assertSame( 200, $this->post( '/catalog/search', $body )->get_status() );
			$this->assertSame( 200, $this->post( '/catalog/search', array( 'query' => 'missing-ucp-item' ) )->get_status() );
			$this->assertSame( 400, $this->post( '/catalog/search', array( 'query' => '   ' ) )->get_status() );

			$filters = array( 'categories' => array( 'no-such-category-72808' ) );
			$this->assertSame( 200, $this->post( '/catalog/search', array( 'filters' => $filters ) )->get_status() );
		} finally {
			remove_action( 'woocommerce_ucp_catalog_search_completed', $listener );
		}

		$this->assertCount( 2, $calls );
		$this->assertSame( array( 'UCP', 2 ), $calls[0] );
		$this->assertSame( array( 'missing-ucp-item', 0 ), $calls[1] );
	}

	/**
	 * @testdox Search returns published products in the UCP shape, with amounts in minor units.
	 */
	public function test_search_returns_published_products_in_minor_units(): void {
		$response = $this->post( '/catalog/search', array( 'query' => 'Nebula Mug' ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( static::VERSION, $data['ucp']['version'] );
		$this->assertSame( 'success', $data['ucp']['status'] );
		// The envelope names only the capability relevant to the operation answered.
		$this->assertSame( array( 'dev.ucp.shopping.catalog.search' ), array_keys( $data['ucp']['capabilities'] ) );
		$this->assertArrayHasKey( 'has_next_page', $data['pagination'] );

		$product = $this->find_product( $data['products'], end( self::$product_ids ) );

		$this->assertSame( 'UCP Nebula Mug', $product['title'] );
		$this->assertSame( 1450, $product['price_range']['min']['amount'] );
		$this->assertSame( get_woocommerce_currency(), $product['price_range']['min']['currency'] );
		// The regular price survives as the strike-through comparison.
		$this->assertSame( 1999, $product['list_price_range']['min']['amount'] );

		$this->assertCount( 1, $product['variants'] );
		$this->assertSame( self::SKU, $product['variants'][0]['sku'] );
		$this->assertSame( 1450, $product['variants'][0]['price']['amount'] );
		$this->assertTrue( $product['variants'][0]['availability']['available'] );
		$this->assertSame( 'in_stock', $product['variants'][0]['availability']['status'] );
	}

	/**
	 * @testdox A store whose number of decimals isn't the currency's minor unit warns in a successful response, without changing the amounts, and not in an error.
	 * @testWith ["USD", 2, 1450, null]
	 *           ["USD", 0, 15, "Amounts in this response are in 0 decimals, but the minor unit of USD is 2 decimals, so they may be misread."]
	 *           ["JPY", 2, 1450, "Amounts in this response are in 2 decimals, but the minor unit of JPY is 0 decimals, so they may be misread."]
	 *           ["XYZ", 3, 14500, null]
	 *
	 * @param string      $currency Store currency.
	 * @param int         $decimals Store's number of decimals.
	 * @param int         $amount   Price amount expected, in the store's decimals.
	 * @param string|null $expected Warning expected, or null for none.
	 */
	public function test_search_warns_when_decimals_differ_from_the_minor_unit( string $currency, int $decimals, int $amount, ?string $expected ): void {
		update_option( 'woocommerce_currency', $currency );
		update_option( 'woocommerce_price_num_decimals', $decimals );

		$data     = $this->post( '/catalog/search', array( 'query' => 'Nebula Mug' ) )->get_data();
		$warnings = array_values( wp_list_filter( $data['messages'] ?? array(), array( 'code' => 'amounts_not_in_minor_unit' ) ) );

		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( $amount, $this->find_product( $data['products'], end( self::$product_ids ) )['price_range']['min']['amount'], 'Amounts stay in the store\'s decimals' );
		$this->assertSame( null === $expected ? array() : array( 'warning' ), array_column( $warnings, 'type' ) );
		$this->assertSame( null === $expected ? array() : array( $expected ), array_column( $warnings, 'content' ) );

		$error = $this->post( '/catalog/lookup' )->get_data();
		$this->assertSame( 'error', $error['ucp']['status'] );
		$this->assertSame( array(), wp_list_filter( $error['messages'], array( 'code' => 'amounts_not_in_minor_unit' ) ), 'A response without amounts has no warning' );
	}

	/**
	 * Price bounds are taken in minor units and applied against the stored price.
	 */
	public function test_search_price_filter_takes_minor_units(): void {
		list( $older, $newest ) = self::$product_ids;

		// Both fixtures carry the "UCP" prefix, so the query scopes the assertions to them.
		$above = $this->post(
			'/catalog/search',
			array(
				'query'   => 'UCP',
				'filters' => array( 'price' => array( 'min' => 1000 ) ),
			)
		)->get_data();
		$this->assertSame( array( (string) $newest ), wp_list_pluck( $above['products'], 'id' ) );

		$below = $this->post(
			'/catalog/search',
			array(
				'query'   => 'UCP',
				'filters' => array( 'price' => array( 'max' => 1000 ) ),
			)
		)->get_data();
		$this->assertSame( array( (string) $older ), wp_list_pluck( $below['products'], 'id' ) );
	}

	/**
	 * @testdox Lookup should resolve product ids only, and report a SKU and an id with too many values as misses.
	 */
	public function test_lookup_resolves_ids_and_reports_misses(): void {
		$newest   = end( self::$product_ids );
		$oversize = $newest . ':' . str_repeat( 'a=1&', 1001 );
		$response = $this->post( '/catalog/lookup', array( 'ids' => array( (string) $newest, self::SKU, $oversize ) ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );

		$this->assertCount( 1, $data['products'] );
		$this->assertSame( (string) $newest, $data['products'][0]['id'] );
		$this->assertSame( array( (string) $newest ), wp_list_pluck( $data['products'][0]['variants'][0]['inputs'], 'id' ) );

		$this->assertCount( 2, $data['messages'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
		$this->assertSame( '$.ids', $data['messages'][0]['path'] );
	}

	/**
	 * Lookup follows the storefront's hide-out-of-stock setting.
	 */
	public function test_lookup_hides_out_of_stock_products_when_the_store_does(): void {
		$product = \WC_Helper_Product::create_simple_product( true, array( 'stock_status' => 'outofstock' ) );
		$body    = array( 'ids' => array( (string) $product->get_id() ) );

		$data = $this->post( '/catalog/lookup', $body )->get_data();
		$this->assertFalse( $data['products'][0]['variants'][0]['availability']['available'] );
		$this->assertSame( 'out_of_stock', $data['products'][0]['variants'][0]['availability']['status'] );

		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$data = $this->post( '/catalog/lookup', $body )->get_data();
		update_option( 'woocommerce_hide_out_of_stock_items', 'no' );

		$this->assertSame( array(), $data['products'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
	}

	/**
	 * Lookup and product details open what catalog search can return: every product but a
	 * hidden one, including "Search results only", which is_visible() refuses outside a
	 * storefront search.
	 *
	 * @testWith ["visible", true, true, true]
	 *           ["search", true, false, true]
	 *           ["catalog", false, true, true]
	 *           ["hidden", false, false, false]
	 *
	 * @param string $visibility    Catalog visibility.
	 * @param bool   $found_by_name Whether a search by name returns it.
	 * @param bool   $browsable     Whether a category search with no query returns it.
	 * @param bool   $opens         Whether lookup and product details return it.
	 */
	public function test_lookup_and_details_open_what_search_can_return( string $visibility, bool $found_by_name, bool $browsable, bool $opens ): void {
		$product = \WC_Helper_Product::create_simple_product( true, array( 'name' => 'UCP Zebra ' . $visibility ) );
		$product->set_catalog_visibility( $visibility );
		$product->save();
		$id   = (string) $product->get_id();
		$term = wp_insert_term( 'UCP Zebras ' . $visibility, 'product_cat' );
		wp_set_object_terms( $product->get_id(), (int) $term['term_id'], 'product_cat' );

		$found = wp_list_pluck( $this->post( '/catalog/search', array( 'query' => 'UCP Zebra ' . $visibility ) )->get_data()['products'], 'id' );
		$this->assertSame( $found_by_name, in_array( $id, $found, true ), 'Search by name' );

		$browsed = wp_list_pluck( $this->post( '/catalog/search', array( 'filters' => array( 'categories' => array( (string) $term['term_id'] ) ) ) )->get_data()['products'], 'id' );
		$this->assertSame( $browsable, in_array( $id, $browsed, true ), 'Search by category with no query' );

		$lookup = $this->post( '/catalog/lookup', array( 'ids' => array( $id ) ) )->get_data();
		$this->assertSame( $opens ? array( $id ) : array(), wp_list_pluck( $lookup['products'], 'id' ), 'Lookup' );

		$detail = $this->post( '/catalog/product', array( 'id' => $id ) )->get_data();
		$this->assertSame( $opens ? $id : null, $detail['product']['id'] ?? null, 'Product details' );
	}

	/**
	 * @testdox A variation id should open in lookup and product details when its parent is "Search results only".
	 */
	public function test_lookup_and_details_open_a_variation_of_a_search_only_product(): void {
		$product = \WC_Helper_Product::create_variation_product();
		$product->set_catalog_visibility( 'search' );
		$product->save();
		// The helper's third variation fixes every attribute, so its id is a variant id as is.
		$variation_id = (string) $product->get_children()[2];

		$data = $this->post( '/catalog/lookup', array( 'ids' => array( $variation_id ) ) )->get_data();

		$this->assertSame( array( (string) $product->get_id() ), wp_list_pluck( $data['products'], 'id' ) );
		$this->assertContains( $variation_id, wp_list_pluck( $data['products'][0]['variants'], 'id' ) );

		$detail = $this->post( '/catalog/product', array( 'id' => $variation_id ) )->get_data();
		$this->assertSame( $variation_id, $detail['product']['variants'][0]['id'] ?? null, 'Product details' );
	}

	/**
	 * A "Search results only" product still follows the hide-out-of-stock setting.
	 */
	public function test_lookup_hides_out_of_stock_search_only_products_when_the_store_does(): void {
		$product = \WC_Helper_Product::create_simple_product( true, array( 'stock_status' => 'outofstock' ) );
		$product->set_catalog_visibility( 'search' );
		$product->save();

		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$data = $this->post( '/catalog/lookup', array( 'ids' => array( (string) $product->get_id() ) ) )->get_data();
		update_option( 'woocommerce_hide_out_of_stock_items', 'no' );

		$this->assertSame( array(), $data['products'] );
	}

	/**
	 * Lookup still opens a "Search results only" product when an extension removes `visible`
	 * from the catalog visibility options (the temporary override path must not throw).
	 */
	public function test_lookup_opens_search_only_when_visible_option_is_removed(): void {
		$product = \WC_Helper_Product::create_simple_product();
		$product->set_catalog_visibility( 'search' );
		$product->save();
		$id = (string) $product->get_id();

		$filter = static function ( array $options ): array {
			unset( $options['visible'] );
			return $options;
		};
		add_filter( 'woocommerce_product_visibility_options', $filter );
		try {
			$data = $this->post( '/catalog/lookup', array( 'ids' => array( $id ) ) )->get_data();
		} finally {
			remove_filter( 'woocommerce_product_visibility_options', $filter );
		}

		$this->assertSame( array( $id ), wp_list_pluck( $data['products'], 'id' ) );
	}

	/**
	 * A category list resolving to no existing term matches nothing rather than everything.
	 */
	public function test_search_unknown_category_returns_no_products(): void {
		$newest = end( self::$product_ids );
		$term   = wp_insert_term( 'UCP Mugs', 'product_cat', array( 'slug' => 'ucp-mugs' ) );
		wp_set_object_terms( $newest, (int) $term['term_id'], 'product_cat' );

		$data = $this->post( '/catalog/search', array( 'filters' => array( 'categories' => array( 'ucp-mugs' ) ) ) )->get_data();
		$this->assertSame( array( (string) $newest ), wp_list_pluck( $data['products'], 'id' ) );

		$data = $this->post( '/catalog/search', array( 'filters' => array( 'categories' => array( 'does-not-exist' ) ) ) )->get_data();
		$this->assertSame( array(), $data['products'] );
		$this->assertFalse( $data['pagination']['has_next_page'] );
	}

	/**
	 * Search needs a query or a supported filter; an unrecognized filter alone does not count.
	 */
	public function test_search_without_recognized_input_returns_ucp_validation_error(): void {
		$response = $this->post( '/catalog/search', array( 'filters' => array( 'brand' => 'acme' ) ) );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $data['messages'][0]['code'] );
	}

	/**
	 * Price filters every catalog route refuses.
	 *
	 * @return array
	 */
	public function provider_malformed_price_filters(): array {
		return array(
			'not an object'             => array( '1000' ),
			'fractional bound'          => array( array( 'min' => 1000.9 ) ),
			'beyond the integer range'  => array( array( 'min' => '1e400' ) ),
			'reversed after truncation' => array(
				array(
					'min' => 1000.9,
					'max' => 1000.1,
				),
			),
		);
	}

	/**
	 * A malformed `filters.price` is refused rather than ignored or truncated.
	 *
	 * @dataProvider provider_malformed_price_filters
	 *
	 * @param mixed $price The `filters.price` value.
	 */
	public function test_malformed_price_filter_returns_ucp_validation_error( $price ): void {
		$id      = (string) self::$product_ids[0];
		$filters = array( 'filters' => array( 'price' => $price ) );

		foreach ( array(
			'/catalog/product' => array( 'id' => $id ),
			'/catalog/lookup'  => array( 'ids' => array( $id ) ),
			'/catalog/search'  => array( 'query' => 'product' ),
		) as $route => $body ) {
			$response = $this->post( $route, $filters + $body );

			$this->assertSame( 400, $response->get_status(), $route );
			$this->assertSame( 'VALIDATION_ERROR', $response->get_data()['messages'][0]['code'], $route );
		}
	}

	/**
	 * Zero and integer-valued bounds are accepted.
	 */
	public function test_integral_price_bounds_are_accepted(): void {
		$body = array(
			'ids'     => array( (string) self::$product_ids[0] ),
			'filters' => array(
				'price' => array(
					'min' => 0,
					'max' => '1500.0',
				),
			),
		);

		$this->assertSame( 200, $this->post( '/catalog/lookup', $body )->get_status() );
	}

	/**
	 * A missing `ids` list is a UCP validation error, not a WordPress one.
	 */
	public function test_lookup_without_ids_returns_ucp_validation_error(): void {
		$response = $this->post( '/catalog/lookup' );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $data['messages'][0]['code'] );
	}

	/**
	 * Input outside the JSON document does not act.
	 */
	public function test_lookup_ids_in_the_query_string_are_ignored(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/catalog/lookup' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_query_params( array( 'ids' => array( (string) self::$product_ids[0] ) ) );
		$request->set_body( '{}' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'VALIDATION_ERROR', $response->get_data()['messages'][0]['code'] );
	}

	/**
	 * A payload under any other content type is refused rather than read.
	 */
	public function test_a_non_json_payload_is_refused(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/catalog/lookup' );
		$request->set_header( 'content-type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( array( 'ids' => array( (string) self::$product_ids[0] ) ) );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 415, $response->get_status() );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'VALIDATION_ERROR', $data['messages'][0]['code'] );
	}

	/**
	 * A protocol version the store does not implement is refused.
	 */
	public function test_an_unsupported_version_is_refused(): void {
		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/catalog/lookup' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'UCP-Agent', 'profile="https://agent.example/profile.json"; version="2099-01-01"' );
		$request->set_body( wp_json_encode( array( 'ids' => array( (string) self::$product_ids[0] ) ) ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'version_unsupported', $response->get_data()['messages'][0]['code'] );
	}

	/**
	 * @testdox The catalog serves a later protocol version only with multi-version support enabled, under that version's spec URL.
	 *
	 * @testWith ["2026-04-08", "no",  200, "2026-04-08", "https://ucp.dev/2026-04-08/specification/catalog/lookup"]
	 *           ["2026-04-08", "yes", 200, "2026-04-08", "https://ucp.dev/2026-04-08/specification/catalog/lookup"]
	 *           ["2026-08-25", "no",  422, "2026-04-08", "https://ucp.dev/2026-04-08/specification/catalog/lookup"]
	 *           ["2026-08-25", "yes", 200, "2026-08-25", "https://ucp.dev/2026-08-25/specification/shopping/catalog/lookup"]
	 *
	 * @param string $version       Version the agent names.
	 * @param string $multi_version Value of the multi-version feature option.
	 * @param int    $status        Expected HTTP status.
	 * @param string $answered      Version the response must carry.
	 * @param string $spec          Spec URL the response must declare.
	 */
	public function test_versions_served_by_the_catalog( string $version, string $multi_version, int $status, string $answered, string $spec ): void {
		update_option( 'woocommerce_feature_ucp_multi_version_enabled', $multi_version );

		$request = new \WP_REST_Request( 'POST', '/wc/ucp/v1/catalog/lookup' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'UCP-Agent', 'profile="https://agent.example/profile.json"; version="' . $version . '"' );
		$request->set_body( wp_json_encode( array( 'ids' => array( (string) self::$product_ids[0] ) ) ) );

		$response = rest_get_server()->dispatch( $request );
		$ucp      = $response->get_data()['ucp'];

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $answered, $ucp['version'] );
		$this->assertSame( $spec, $ucp['capabilities']['dev.ucp.shopping.catalog.lookup'][0]['spec'] );
	}

	/**
	 * Product detail answers with `ucp.status`, and reports a miss as 200 + `not_found`.
	 */
	public function test_product_detail_reports_status_in_the_envelope(): void {
		$newest   = end( self::$product_ids );
		$response = $this->post( '/catalog/product', array( 'id' => (string) $newest ) );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( array( 'dev.ucp.shopping.catalog.lookup' ), array_keys( $data['ucp']['capabilities'] ) );
		$this->assertSame( (string) $newest, $data['product']['id'] );
		$this->assertSame( 1450, $data['product']['variants'][0]['price']['amount'] );

		$missing = $this->post( '/catalog/product', array( 'id' => '99999999' ) );
		$data    = $missing->get_data();

		$this->assertSame( 200, $missing->get_status(), 'A missing product is reported in the envelope, not as a 404' );
		$this->assertSame( 'error', $data['ucp']['status'] );
		$this->assertSame( 'not_found', $data['messages'][0]['code'] );
		$this->assertSame( 'unrecoverable', $data['messages'][0]['severity'] );
	}

	/**
	 * Price filters for the helper's variations, priced 10, 15, 16, 17, 18 and 19.
	 *
	 * @return array
	 */
	public function provider_variant_price_filters(): array {
		return array(
			'max is inclusive'                 => array( array( 'max' => 1500 ), array( 1000, 1500 ) ),
			'min skips the default first pick' => array(
				array(
					'min' => 1600,
					'max' => 1700,
				),
				array( 1600, 1700 ),
			),
			'nothing in range'                 => array( array( 'max' => 999 ), array() ),
		);
	}

	/**
	 * @testdox Lookup and product detail should return only the variants inside the price filter.
	 *
	 * @dataProvider provider_variant_price_filters
	 *
	 * @param array $price Price filter bounds in minor units.
	 * @param array $expected Variant amounts expected back, or none when the product is excluded.
	 */
	public function test_lookup_and_detail_apply_the_price_filter( array $price, array $expected ): void {
		$id   = (string) \WC_Helper_Product::create_variation_product()->get_id();
		$body = array( 'filters' => array( 'price' => $price ) );

		$detail = $this->post( '/catalog/product', $body + array( 'id' => $id ) )->get_data();
		$lookup = $this->post( '/catalog/lookup', $body + array( 'ids' => array( $id ) ) )->get_data();

		if ( empty( $expected ) ) {
			$this->assertSame( 'error', $detail['ucp']['status'] );
			$this->assertSame( array(), $lookup['products'] );
			$this->assertSame( '$.filters', $lookup['messages'][0]['path'], 'A filtered-out product is not reported as a missing id' );
			return;
		}

		// An "Any" variation comes back once per value, at one price.
		$amounts = static function ( array $product ): array {
			return array_values( array_unique( array_column( array_column( $product['variants'], 'price' ), 'amount' ) ) );
		};

		$this->assertSame( $expected, $amounts( $detail['product'] ) );
		$this->assertSame( $expected, $amounts( $lookup['products'][0] ) );
		$this->assertSame( $detail['product']['variants'][0]['options'], $detail['product']['selected'] );
	}

	/**
	 * @testdox A selection matching only variants outside the price filter should be relaxed until one inside it matches.
	 */
	public function test_product_detail_relaxes_a_selection_the_price_filter_excludes(): void {
		$id   = (string) \WC_Helper_Product::create_variation_product()->get_id();
		$data = $this->post(
			'/catalog/product',
			array(
				'id'       => $id,
				'selected' => array(
					array(
						'name'  => 'size',
						'label' => 'small',
					),
				),
				'filters'  => array( 'price' => array( 'min' => 1500 ) ),
			)
		)->get_data();

		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( array(), $data['product']['selected'] );
		$this->assertSame( 1500, $data['product']['variants'][0]['price']['amount'] );

		// Number 2 belongs to the huge/blue/2 variation, now out of range: the "Any" one beside it matches but has no variant for it.
		$selected = array();
		foreach ( array( 'huge', 'blue', '2' ) as $index => $label ) {
			$selected[] = array(
				'name'  => array( 'size', 'colour', 'number' )[ $index ],
				'label' => $label,
			);
		}

		$data = $this->post(
			'/catalog/product',
			array(
				'id'       => $id,
				'selected' => $selected,
				'filters'  => array( 'price' => array( 'min' => 1900 ) ),
			)
		)->get_data();

		$this->assertSame( 'success', $data['ucp']['status'] );
		$this->assertSame( array( 'huge', 'blue' ), wp_list_pluck( $data['product']['selected'], 'label' ) );
	}

	/**
	 * @testdox A bare id of an "Any" variation should lead with its first variant, select the options it fixes, and override a conflicting selection.
	 */
	public function test_product_detail_by_variation_id_leads_with_that_variation(): void {
		$children = \WC_Helper_Product::create_variation_product()->get_children();
		// The helper's last variation: size huge, colour blue, number left as "Any".
		$variation_id = (string) end( $children );

		// A term whose slug is 0 is still named by its slug in a variant id, not by its name.
		wp_update_term( get_term_by( 'slug', '0', 'pa_number' )->term_id, 'pa_number', array( 'name' => '0%' ) );

		$data = $this->post(
			'/catalog/product',
			array(
				'id'       => $variation_id,
				'selected' => array(
					array(
						'name'  => 'colour',
						'label' => 'red',
					),
				),
			)
		)->get_data();

		$this->assertSame(
			array(
				array(
					'name'  => 'size',
					'label' => 'huge',
				),
				array(
					'name'  => 'colour',
					'label' => 'blue',
				),
			),
			$data['product']['selected']
		);
		// Number 2 goes to the huge/blue/2 variation, which comes first, as on the storefront.
		$this->assertSame(
			array( $variation_id . ':pa_number=0', $variation_id . ':pa_number=1', (string) $children[4] ),
			wp_list_pluck( $data['product']['variants'], 'id' )
		);

		// A selection for the attribute left as "Any" narrows the variation's variants.
		$selected = array();
		foreach ( array( 'red', '1' ) as $index => $label ) {
			$selected[] = array(
				'name'  => array( 'colour', 'number' )[ $index ],
				'label' => $label,
			);
		}

		$product = $this->post(
			'/catalog/product',
			array(
				'id'       => $variation_id,
				'selected' => $selected,
			)
		)->get_data()['product'];

		$this->assertSame( array( 'huge', 'blue', '1' ), wp_list_pluck( $product['selected'], 'label' ) );
		$this->assertSame( array( $variation_id . ':pa_number=1' ), wp_list_pluck( $product['variants'], 'id' ) );
	}

	/**
	 * @testdox A variant of an "Any" variation should be found by the id naming its value, and by no other value.
	 */
	public function test_any_variation_variant_id_resolves_exactly(): void {
		$children   = \WC_Helper_Product::create_variation_product()->get_children();
		$variant_id = end( $children ) . ':pa_number=1';

		// Number 9 is no term; number 2 belongs to the earlier huge/blue/2 variation.
		$misses = array( end( $children ) . ':pa_number=9', end( $children ) . ':pa_number=2' );
		$lookup = $this->post( '/catalog/lookup', array( 'ids' => array_merge( array( $variant_id ), $misses ) ) )->get_data();

		$this->assertSame( array( $variant_id ), wp_list_pluck( $lookup['products'][0]['variants'], 'id' ) );
		$this->assertSame( 'exact', $lookup['products'][0]['variants'][0]['inputs'][0]['match'] );
		$this->assertSame( array( 'not_found', 'not_found' ), wp_list_pluck( $lookup['messages'], 'code' ) );

		$detail = $this->post( '/catalog/product', array( 'id' => $variant_id ) )->get_data();

		$this->assertSame( $variant_id, $detail['product']['variants'][0]['id'] );
		$this->assertSame( array( 'huge', 'blue', '1' ), wp_list_pluck( $detail['product']['selected'], 'label' ) );
		$this->assertSame( $detail['product']['selected'], $detail['product']['variants'][0]['options'] );

		// An unpriced variation claims nothing, as in the cart: number 2 now falls to the "Any" one.
		$earlier = wc_get_product( $children[4] );
		$earlier->set_regular_price( '' );
		$earlier->save();
		\WC_Product_Variable::sync( $earlier->get_parent_id() );

		$lookup = $this->post( '/catalog/lookup', array( 'ids' => array( $misses[1] ) ) )->get_data();

		$this->assertSame( array( $misses[1] ), wp_list_pluck( $lookup['products'][0]['variants'], 'id' ) );
	}

	/**
	 * @testdox A term named as another term's slug should be the one its variant id and its label select.
	 */
	public function test_a_term_named_as_another_terms_slug_is_not_taken_for_it(): void {
		$product = \WC_Helper_Product::create_variation_product();
		$small   = (string) $product->get_children()[0];

		// Size small is now labelled "huge", the slug of a size listed before it.
		wp_update_term( get_term_by( 'slug', 'huge', 'pa_size' )->term_id, 'pa_size', array( 'name' => 'Mega' ) );
		wp_update_term( get_term_by( 'slug', 'small', 'pa_size' )->term_id, 'pa_size', array( 'name' => 'huge' ) );

		$by_id    = $this->post( '/catalog/product', array( 'id' => $small ) )->get_data();
		$by_label = $this->post(
			'/catalog/product',
			array(
				'id'       => (string) $product->get_id(),
				'selected' => array(
					array(
						'name'  => 'size',
						'label' => 'huge',
					),
				),
			)
		)->get_data();

		$this->assertStringStartsWith( $small . ':', $by_id['product']['variants'][0]['id'] );
		$this->assertStringStartsWith( $small . ':', $by_label['product']['variants'][0]['id'] );
	}

	/**
	 * @testdox An "Any" variation should leave out every combination an earlier variation takes, whole values and single combinations alike.
	 */
	public function test_any_variation_leaves_out_combinations_earlier_variations_take(): void {
		$product = \WC_Helper_Product::create_variation_product();
		$any     = \WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-everything', 10, array() );

		// Small and large go whole, as does blue under huge; huge red 0 and huge red 2 go one by one.
		$lookup = $this->post( '/catalog/lookup', array( 'ids' => array( (string) $any->get_id() ) ) )->get_data();

		$this->assertSame(
			array( $any->get_id() . ':pa_size=huge&pa_colour=red&pa_number=1' ),
			wp_list_pluck( $lookup['products'][0]['variants'], 'id' )
		);
	}

	/**
	 * @testdox Attributes sharing one label should each keep their own key and values in variant ids.
	 */
	public function test_attributes_sharing_a_label_keep_their_own_values(): void {
		$product = \WC_Helper_Product::create_variation_product();
		$any     = \WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-everything', 10, array() );

		add_filter( 'woocommerce_attribute_label', fn() => 'Option' );
		$lookup = $this->post( '/catalog/lookup', array( 'ids' => array( (string) $any->get_id() ) ) )->get_data();
		remove_all_filters( 'woocommerce_attribute_label' );

		$this->assertSame(
			array( $any->get_id() . ':pa_size=huge&pa_colour=red&pa_number=1' ),
			wp_list_pluck( $lookup['products'][0]['variants'], 'id' )
		);
	}

	/**
	 * @testdox A variation's options should follow a value written straight to its meta, without the parent being saved.
	 */
	public function test_variant_options_follow_a_value_written_to_variation_meta(): void {
		$small = (string) \WC_Helper_Product::create_variation_product()->get_children()[0];

		$this->post( '/catalog/product', array( 'id' => $small ) );
		update_post_meta( (int) $small, 'attribute_pa_size', 'large' );
		$detail = $this->post( '/catalog/product', array( 'id' => $small ) )->get_data();

		$this->assertSame( 'large', array_column( $detail['product']['variants'][0]['options'], 'label', 'name' )['size'] );
	}

	/**
	 * @testdox The featured variant should take the default from the next match when an earlier variation has taken it from the first.
	 */
	public function test_featured_variant_keeps_the_default_an_earlier_variation_takes_from_the_first_match(): void {
		$fixtures = new \Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData();
		$parent   = $fixtures->get_variable_product(
			array( 'name' => 'UCP Default Tee' ),
			array(
				$fixtures->get_product_attribute( 'size', array( 'small', 'large' ) ),
				$fixtures->get_product_attribute( 'colour', array( 'blue', 'red' ) ),
			)
		);

		$small = get_term_by( 'name', 'small', 'pa_size' )->slug;
		$red   = get_term_by( 'name', 'red', 'pa_colour' )->slug;
		$parent->set_default_attributes( array( 'pa_colour' => $red ) );
		$parent->save();

		// Small red is out of the price range, yet still takes red from the small variation after it.
		$variation = function ( string $size, string $colour, string $price ) use ( $fixtures, $parent ): int {
			$attributes = array(
				'pa_size'   => $size,
				'pa_colour' => $colour,
			);

			return $fixtures->get_variation_product( $parent->get_id(), $attributes, array( 'regular_price' => $price ) )->get_id();
		};
		$variation( $small, $red, '100' );
		$variation( $small, '', '10' );
		$large = $variation( get_term_by( 'name', 'large', 'pa_size' )->slug, '', '10' );

		$data = $this->post(
			'/catalog/product',
			array(
				'id'      => (string) $parent->get_id(),
				'filters' => array( 'price' => array( 'max' => 5000 ) ),
			)
		)->get_data();

		$this->assertSame( $large . ':pa_colour=' . $red, $data['product']['variants'][0]['id'] );
		$this->assertSame( array( 'large', 'red' ), wp_list_pluck( $data['product']['selected'], 'label' ) );
	}

	/**
	 * @testdox An "Any" variation with every value taken by earlier variations should be a miss, not its siblings.
	 */
	public function test_any_variation_with_no_value_left_is_not_found(): void {
		$product = \WC_Helper_Product::create_variation_product();
		\WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-everything', 10, array() );
		$taken = (string) \WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-taken', 10, array() )->get_id();

		$detail = $this->post( '/catalog/product', array( 'id' => $taken ) )->get_data();

		$this->assertSame( 'error', $detail['ucp']['status'] );
		$this->assertArrayNotHasKey( 'product', $detail );
		$this->assertSame( array( 'not_found', '$.id' ), array( $detail['messages'][0]['code'], $detail['messages'][0]['path'] ) );
	}

	/**
	 * @testdox A cut variant list should give its total as an upper bound when an "Any" variation is counted.
	 */
	public function test_truncated_any_variation_reports_its_total_as_an_upper_bound(): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Batch' );
		$attribute->set_options( array_map( 'strval', range( 1, 101 ) ) );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'UCP Batches' );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		\WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-batch', 10, array() );

		$detail = $this->post( '/catalog/product', array( 'id' => (string) $product->get_id() ) )->get_data();

		$this->assertStringStartsWith( 'Showing 100 of up to 101 variants', $detail['messages'][0]['content'] );
	}

	/**
	 * @testdox A variation whose returned price falls outside the price filter should leave room under the cap for a later one.
	 */
	public function test_variants_the_price_filter_rejects_do_not_count_toward_the_cap(): void {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Batch' );
		$attribute->set_options( array_map( 'strval', range( 1, 101 ) ) );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'UCP Batches' );
		$product->set_attributes( array( $attribute ) );
		$product->save();
		$any   = \WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-any-batch', 10, array() )->get_id();
		$later = \WC_Helper_Product::create_product_variation_object( $product->get_id(), 'ucp-batch-1', 10, array( 'batch' => '1' ) )->get_id();

		// Only the returned price moves; the cached price list still has the "Any" variation in range.
		$raise = static fn( $price, $variation ) => $variation->get_id() === $any ? '50' : $price;
		add_filter( 'woocommerce_product_variation_get_price', $raise, 10, 2 );

		$detail = $this->post(
			'/catalog/product',
			array(
				'id'      => (string) $product->get_id(),
				'filters' => array( 'price' => array( 'max' => 2000 ) ),
			)
		)->get_data();

		remove_filter( 'woocommerce_product_variation_get_price', $raise, 10 );

		$this->assertSame( array( (string) $later ), array_column( $detail['product']['variants'], 'id' ) );
	}

	/**
	 * The opaque cursor walks forward through the result set.
	 */
	public function test_search_cursor_advances_to_the_next_page(): void {
		$first = $this->post(
			'/catalog/search',
			array(
				'query'      => 'UCP',
				'pagination' => array( 'limit' => 1 ),
			)
		)->get_data();

		$this->assertCount( 1, $first['products'] );
		$this->assertTrue( $first['pagination']['has_next_page'] );
		$this->assertNotEmpty( $first['pagination']['cursor'] );

		$second = $this->post(
			'/catalog/search',
			array(
				'query'      => 'UCP',
				'pagination' => array(
					'limit'  => 1,
					'cursor' => $first['pagination']['cursor'],
				),
			)
		)->get_data();

		$this->assertCount( 1, $second['products'] );
		$this->assertNotSame( $first['products'][0]['id'], $second['products'][0]['id'] );
	}

	/**
	 * Find a mapped product by id.
	 *
	 * @param array $products Mapped products.
	 * @param int   $product_id Product id to find.
	 * @return array
	 */
	private function find_product( array $products, int $product_id ): array {
		foreach ( $products as $product ) {
			if ( (string) $product_id === $product['id'] ) {
				return $product;
			}
		}

		$this->fail( 'Product ' . $product_id . ' was not returned by the search' );
	}
}
