<?php
/**
 * Controller Tests.
 */

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes;

use Automattic\WooCommerce\Tests\Blocks\StoreApi\Routes\ControllerTestCase;
use Automattic\WooCommerce\Tests\Blocks\Helpers\FixtureData;
use Automattic\WooCommerce\Tests\Blocks\Helpers\ValidateSchema;

/**
 * Controller Tests.
 */
class ProductCollectionData extends ControllerTestCase {
	/**
	 * Product IDs shared by the class.
	 *
	 * @var int[]
	 */
	private static $product_ids = array();

	/**
	 * Create immutable products and reviews shared by all test methods.
	 */
	public static function wpSetUpBeforeClass(): void {
		$products = self::create_class_fixture_products(
			array(
				array(
					'name'          => 'Test Product 1',
					'regular_price' => 10,
				),
				array(
					'name'          => 'Test Product 2',
					'regular_price' => 100,
				),
			)
		);
		$fixtures = new FixtureData();
		$fixtures->add_product_review( $products[0]->get_id(), 5 );
		$fixtures->add_product_review( $products[1]->get_id(), 4 );

		self::$product_ids = array_map( static fn( $product ) => $product->get_id(), $products );
	}

	/**
	 * Delete class products and their reviews through WooCommerce data stores.
	 */
	public static function wpTearDownAfterClass(): void {
		self::delete_class_fixture_products( self::$product_ids );
	}

	/**
	 * Product attributes created during a test.
	 *
	 * @var array<string,int>
	 */
	private $created_product_attributes = array();

	/**
	 * Setup test product data. Called before every test.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->created_product_attributes = array();
		$this->products                   = array_map( 'wc_get_product', self::$product_ids );
	}

	/**
	 * Cleanup test product data. Called after every test.
	 */
	protected function tearDown(): void {
		global $wc_product_attributes;

		foreach ( $this->created_product_attributes as $taxonomy => $attribute_id ) {
			wc_delete_attribute( $attribute_id );

			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}

			unset( $wc_product_attributes[ $taxonomy ] );
		}

		delete_transient( 'wc_attribute_taxonomies' );
		\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );

		parent::tearDown();
	}

	/**
	 * Test getting items.
	 */
	public function test_get_items() {
		$response = rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' ) );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( null, $data['price_range'] );
		$this->assertEquals( null, $data['attribute_counts'] );
		$this->assertEquals( null, $data['rating_counts'] );
		$this->assertEquals( null, $data['taxonomy_counts'] );
		$this->assertSame( 'application/json', $response->get_headers()['Accept-Query'] );
	}

	/**
	 * @testdox QUERY accepts structured JSON parameters for collection data.
	 */
	public function test_query_items(): void {
		update_option( 'woocommerce_allow_tracking', 'yes' );
		$request = new \WP_REST_Request( 'QUERY', '/wc/store/v1/products/collection-data' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'calculate_price_range' => true ) ) );

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '1000', $data['price_range']->min_price );
		$this->assertSame( '10000', $data['price_range']->max_price );
		$this->assertSame( 'application/json', $response->get_headers()['Accept-Query'] );
		$this->assertSame( 'yes', get_option( 'woocommerce_store_api_query_used' ) );
	}

	/**
	 * @testdox QUERY rejects requests without content or media type information.
	 * @testWith ["", "application/json", 400, "woocommerce_rest_query_content_required"]
	 *           ["{}", "", 400, "woocommerce_rest_query_content_type_required"]
	 *           ["{}", "text/plain", 415, "woocommerce_rest_query_unsupported_content_type"]
	 *           ["{", "application/json", 400, "rest_invalid_json"]
	 *           ["[]", "application/json", 400, "woocommerce_rest_query_invalid_content"]
	 *           ["null", "application/json", 400, "woocommerce_rest_query_invalid_content"]
	 *           ["true", "application/json", 400, "woocommerce_rest_query_invalid_content"]
	 *
	 * @param string $body         Request body.
	 * @param string $content_type Content-Type header value.
	 * @param int    $status       Expected response status.
	 * @param string $code         Expected error code.
	 */
	public function test_query_content_requirements( string $body, string $content_type, int $status, string $code ): void {
		update_option( 'woocommerce_allow_tracking', 'yes' );
		$request = new \WP_REST_Request( 'QUERY', '/wc/store/v1/products/collection-data' );
		$request->set_body( $body );

		if ( $content_type ) {
			$request->set_header( 'Content-Type', $content_type );
		}

		$server   = rest_get_server();
		$response = $server->dispatch( $request );
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), $server, $request );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( 'application/json', $response->get_headers()['Accept-Query'] );
		$this->assertFalse( get_option( 'woocommerce_store_api_query_used', false ) );
	}

	/**
	 * @testdox QUERY content is validated before endpoint parameters.
	 */
	public function test_query_content_is_validated_before_endpoint_parameters(): void {
		$request = new \WP_REST_Request( 'QUERY', '/wc/store/v1/products/collection-data' );
		$request->set_header( 'Content-Type', 'text/plain' );
		$request->set_body( '{}' );
		$request->set_param( 'calculate_price_range', 'not-a-boolean' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 415, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_query_unsupported_content_type', $response->get_data()['code'] );
	}

	/**
	 * @testdox QUERY validation runs when an earlier pre-dispatch filter returns a falsy no-override value.
	 */
	public function test_query_validation_runs_after_falsy_pre_dispatch_result(): void {
		$falsy_pre_dispatch = static function () {
			return false;
		};
		add_filter( 'rest_pre_dispatch', $falsy_pre_dispatch, 5 );

		$request = new \WP_REST_Request( 'QUERY', '/wc/store/v1/products/collection-data' );
		$request->set_header( 'Content-Type', 'text/plain' );
		$request->set_body( '{}' );

		$response = rest_get_server()->dispatch( $request );

		remove_filter( 'rest_pre_dispatch', $falsy_pre_dispatch, 5 );

		$this->assertSame( 415, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_query_unsupported_content_type', $response->get_data()['code'] );
	}

	/**
	 * @testdox OPTIONS advertises GET, HEAD, QUERY, and OPTIONS support.
	 */
	public function test_query_method_discovery(): void {
		$server   = rest_get_server();
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/products/collection-data' );
		$response = $server->dispatch( $request );
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), $server, $request );
		$methods  = array_map( 'trim', explode( ',', $response->get_headers()['Allow'] ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'GET', 'HEAD', 'QUERY', 'OPTIONS' ), $methods );
		$this->assertSame( 'application/json', $response->get_headers()['Accept-Query'] );
	}

	/**
	 * @testdox QUERY media type discovery is limited to the collection data route.
	 */
	public function test_query_media_type_discovery_is_route_scoped(): void {
		$server   = rest_get_server();
		$request  = new \WP_REST_Request( 'OPTIONS', '/wc/store/v1/products' );
		$response = $server->dispatch( $request );
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $response ), $server, $request );

		$this->assertArrayNotHasKey( 'Accept-Query', $response->get_headers() );
	}

	/**
	 * Test calculation method.
	 */
	public function test_calculate_price_range() {
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param( 'calculate_price_range', true );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 2, $data['price_range']->currency_minor_unit );
		$this->assertEquals( '1000', $data['price_range']->min_price );
		$this->assertEquals( '10000', $data['price_range']->max_price );
		$this->assertEquals( null, $data['attribute_counts'] );
		$this->assertEquals( null, $data['rating_counts'] );
		$this->assertEquals( null, $data['taxonomy_counts'] );
	}

	/**
	 * Test calculation method.
	 */
	public function test_calculate_attribute_counts() {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_variable_product(
			array(),
			array(
				$this->create_product_attribute( 'size', array( 'small', 'medium', 'large' ) ),
			)
		);
		$fixtures->get_taxonomy_and_term( $product, 'pa_size', 'large', 'large' );

		// AND query type.
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param(
			'calculate_attribute_counts',
			array(
				array(
					'taxonomy'   => 'pa_size',
					'query_type' => 'and',
				),
			),
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( null, $data['price_range'] );
		$this->assertEquals( null, $data['rating_counts'] );
		$this->assertEquals( null, $data['taxonomy_counts'] );

		$this->assertIsArray( $data );

		$this->assertTrue( property_exists( $data['attribute_counts'][0], 'term' ) );
		$this->assertTrue( property_exists( $data['attribute_counts'][0], 'count' ) );

		// OR query type.
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param(
			'calculate_attribute_counts',
			array(
				array(
					'taxonomy'   => 'pa_size',
					'query_type' => 'or',
				),
			),
		);

		$request->set_param(
			'attributes',
			array(
				array(
					'attribute' => 'pa_size',
					'operator'  => 'in',
					'slug'      => array( 'large' ),
				),
			)
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( null, $data['price_range'] );
		$this->assertEquals( null, $data['rating_counts'] );
		$this->assertEquals( null, $data['taxonomy_counts'] );

		$this->assertIsArray( $data );

		$this->assertTrue( property_exists( $data['attribute_counts'][0], 'term' ) );
		$this->assertTrue( property_exists( $data['attribute_counts'][0], 'count' ) );
	}

	/**
	 * @testdox Store API counts and attribute filtering follow the lookup option.
	 * @testWith [true]
	 *           [false]
	 * @param bool $lookup_enabled Whether lookup filtering is enabled.
	 */
	public function test_attribute_counts_follow_lookup_option( bool $lookup_enabled ): void {
		update_option( 'woocommerce_attribute_lookup_enabled', $lookup_enabled ? 'yes' : 'no' );
		$fixtures  = new FixtureData();
		$attribute = $this->create_product_attribute( 'size', array( 'xs', 's' ) );
		$product   = $fixtures->get_variable_product( array(), array( $attribute ) );
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_size' => 's-slug' ) );
		$variation->set_regular_price( '10' );
		$variation->save();
		\WC_Product_Variable::sync( $product->get_id() );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore::class )->create_data_for_product( wc_get_product( $product->get_id() ) );

		$response = $this->dispatch_collection_data_request(
			array(
				'calculate_attribute_counts' => array(
					array(
						'taxonomy'   => 'pa_size',
						'query_type' => 'or',
					),
				),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$counts = wp_list_pluck( $response->get_data()['attribute_counts'], 'count', 'term' );
		$this->assertSame( $lookup_enabled ? 0 : 1, $counts[ term_exists( 'xs', 'pa_size' )['term_id'] ] ?? 0 );

		$cases = array(
			array(
				'slug'     => array( 'xs-slug' ),
				'operator' => 'in',
				'matches'  => ! $lookup_enabled,
			),
			array(
				'slug'     => array( 'xs-slug' ),
				'operator' => 'not_in',
				'matches'  => $lookup_enabled,
			),
			array(
				'term_id'  => array( $attribute['term_ids'][1] ),
				'operator' => 'in',
				'matches'  => true,
			),
			array(
				'slug'     => array( 'xs-slug', 's-slug' ),
				'operator' => 'and',
				'matches'  => ! $lookup_enabled,
			),
			array(
				'slug'     => array( 'unknown' ),
				'operator' => 'in',
				'matches'  => false,
			),
			array(
				'slug'     => array( 'unknown' ),
				'operator' => 'not_in',
				'matches'  => true,
			),
			array(
				'slug'     => array( 's-slug', 'unknown' ),
				'operator' => 'and',
				'matches'  => false,
			),
		);
		foreach ( $cases as $case ) {
			$matches = $case['matches'];
			unset( $case['matches'] );
			$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products' );
			$request->set_param( 'include', array( $product->get_id() ) );
			$request->set_param( 'attributes', array( array_merge( array( 'attribute' => 'pa_size' ), $case ) ) );
			$response = rest_get_server()->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $matches ? array( $product->get_id() ) : array(), wp_list_pluck( $response->get_data(), 'id' ), wp_json_encode( $case ) );
		}
	}

	/**
	 * @testdox OR attribute counts remove the counted facet while preserving price filters.
	 */
	public function test_attribute_count_matrix(): void {
		$fixtures    = new FixtureData();
		$attribute   = $this->create_product_attribute( 'color', array( 'blue', 'gray', 'red' ) );
		$term_ids    = array(
			'blue' => $attribute['term_ids'][0],
			'gray' => $attribute['term_ids'][1],
			'red'  => $attribute['term_ids'][2],
		);
		$product_ids = array();

		try {
			$product_ids[] = $this->create_attribute_count_product( $fixtures, $attribute, array( $term_ids['blue'] ), 10 );
			$product_ids[] = $this->create_attribute_count_product( $fixtures, $attribute, array( $term_ids['blue'], $term_ids['gray'] ), 20 );
			$product_ids[] = $this->create_attribute_count_product( $fixtures, $attribute, array( $term_ids['gray'] ), 30 );
			$product_ids[] = $this->create_attribute_count_product( $fixtures, $attribute, array( $term_ids['red'] ), 50 );

			$unfiltered_counts = array(
				$term_ids['blue'] => 2,
				$term_ids['gray'] => 2,
				$term_ids['red']  => 1,
			);
			$test_cases        = array(
				'selected blue'                  => array(
					'attributes' => array(
						array(
							'attribute' => 'pa_color',
							'operator'  => 'in',
							'slug'      => array( 'blue-slug' ),
						),
					),
					'expected'   => $unfiltered_counts,
				),
				'selected blue and gray'         => array(
					'attributes' => array(
						array(
							'attribute' => 'pa_color',
							'operator'  => 'in',
							'slug'      => array( 'blue-slug', 'gray-slug' ),
						),
					),
					'expected'   => $unfiltered_counts,
				),
				'selected blue with price range' => array(
					'attributes' => array(
						array(
							'attribute' => 'pa_color',
							'operator'  => 'in',
							'slug'      => array( 'blue-slug' ),
						),
					),
					'min_price'  => '1500',
					'max_price'  => '4000',
					'expected'   => array(
						$term_ids['blue'] => 1,
						$term_ids['gray'] => 2,
					),
				),
			);

			foreach ( $test_cases as $case_name => $test_case ) {
				$params = array(
					'attributes'                 => $test_case['attributes'],
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => 'pa_color',
							'query_type' => 'or',
						),
					),
				);

				if ( isset( $test_case['min_price'] ) ) {
					$params['min_price'] = $test_case['min_price'];
					$params['max_price'] = $test_case['max_price'];
				}

				$response = $this->dispatch_collection_data_request( $params );
				$counts   = array();

				foreach ( $response->get_data()['attribute_counts'] as $count ) {
					$counts[ $count->term ] = $count->count;
				}

				ksort( $counts );
				ksort( $test_case['expected'] );

				$this->assertSame( 200, $response->get_status(), "{$case_name}: the route should accept the count request." );
				$this->assertSame( $test_case['expected'], $counts, "{$case_name}: counts should ignore the active color facet and retain other filters." );
			}
		} finally {
			foreach ( $product_ids as $product_id ) {
				$product = wc_get_product( $product_id );

				if ( $product ) {
					$product->delete( true );
				}
			}
		}
	}

	/**
	 * Test calculation method.
	 */
	public function test_calculate_rating_counts() {
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param( 'calculate_rating_counts', true );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( null, $data['price_range'] );
		$this->assertEquals( null, $data['attribute_counts'] );
		$this->assertEquals( null, $data['taxonomy_counts'] );
		$this->assertEquals(
			array(
				(object) array(
					'rating' => 4,
					'count'  => 1,
				),
				(object) array(
					'rating' => 5,
					'count'  => 1,
				),
			),
			$data['rating_counts']
		);
	}

	/**
	 * Test taxonomy calculation method.
	 */
	public function test_calculate_taxonomy_counts() {
		// Create test categories.
		$category1 = wp_insert_term( 'Test Category 1', 'product_cat' );
		$category2 = wp_insert_term( 'Test Category 2', 'product_cat' );

		// Assign products to categories.
		wp_set_post_terms( $this->products[0]->get_id(), array( $category1['term_id'] ), 'product_cat' );
		wp_set_post_terms( $this->products[1]->get_id(), array( $category1['term_id'], $category2['term_id'] ), 'product_cat' );

		// Test product_cat taxonomy.
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param(
			'calculate_taxonomy_counts',
			array( 'product_cat' )
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( null, $data['price_range'] );
		$this->assertEquals( null, $data['attribute_counts'] );
		$this->assertEquals( null, $data['rating_counts'] );

		$this->assertIsArray( $data['taxonomy_counts'] );
		$this->assertNotEmpty( $data['taxonomy_counts'] );

		// Verify structure of taxonomy counts.
		foreach ( $data['taxonomy_counts'] as $taxonomy_count ) {
			$this->assertTrue( property_exists( $taxonomy_count, 'term' ) );
			$this->assertTrue( property_exists( $taxonomy_count, 'count' ) );
			$this->assertIsInt( $taxonomy_count->term );
			$this->assertIsInt( $taxonomy_count->count );
		}

		// Find our test categories in the results.
		$found_categories = array_filter(
			$data['taxonomy_counts'],
			function ( $item ) use ( $category1, $category2 ) {
				return in_array( $item->term, array( $category1['term_id'], $category2['term_id'] ), true );
			}
		);

		$this->assertNotEmpty( $found_categories, 'Test categories should be found in taxonomy counts' );

		// Test multiple taxonomies.
		$tag1 = wp_insert_term( 'Test Tag 1', 'product_tag' );
		wp_set_post_terms( $this->products[0]->get_id(), array( $tag1['term_id'] ), 'product_tag' );

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param(
			'calculate_taxonomy_counts',
			array( 'product_cat', 'product_tag' )
		);

		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertIsArray( $data['taxonomy_counts'] );
		$this->assertNotEmpty( $data['taxonomy_counts'] );

		// Find our test categories and tag in the results.
		$found_categories = array_filter(
			$data['taxonomy_counts'],
			function ( $item ) use ( $category1, $category2 ) {
				return in_array( $item->term, array( $category1['term_id'], $category2['term_id'] ), true );
			}
		);

		$found_tags = array_filter(
			$data['taxonomy_counts'],
			function ( $item ) use ( $tag1 ) {
				return $item->term === $tag1['term_id'];
			}
		);

		$this->assertNotEmpty( $found_categories, 'Test categories should be found in taxonomy counts' );
		$this->assertNotEmpty( $found_tags, 'Test tag should be found in taxonomy counts' );

		// Verify the counts are correct.
		foreach ( $found_categories as $category ) {
			if ( $category->term === $category1['term_id'] ) {
				$this->assertEquals( 2, $category->count, 'Category 1 should have 2 products' );
			} elseif ( $category->term === $category2['term_id'] ) {
				$this->assertEquals( 1, $category->count, 'Category 2 should have 1 product' );
			}
		}

		foreach ( $found_tags as $tag ) {
			if ( $tag->term === $tag1['term_id'] ) {
				$this->assertEquals( 1, $tag->count, 'Tag 1 should have 1 product' );
			}
		}
	}

	/**
	 * Test collection params getter.
	 */
	public function test_get_collection_params() {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'product-collection-data' );
		$params     = $controller->get_collection_params();

		$this->assertArrayHasKey( 'calculate_price_range', $params );
		$this->assertArrayHasKey( 'calculate_attribute_counts', $params );
		$this->assertArrayHasKey( 'calculate_rating_counts', $params );
		$this->assertArrayHasKey( 'calculate_taxonomy_counts', $params );
	}

	/**
	 * @testdox The count array params declare a default maxItems bound to limit query fan-out.
	 */
	public function test_count_params_declare_default_max_items(): void {
		$params = $this->get_collection_params();

		$this->assertArrayHasKey( 'maxItems', $params['calculate_attribute_counts'], 'calculate_attribute_counts must be bounded.' );
		$this->assertArrayHasKey( 'maxItems', $params['calculate_taxonomy_counts'], 'calculate_taxonomy_counts must be bounded.' );
		$this->assertSame( 25, $params['calculate_attribute_counts']['maxItems'], 'Default attribute-counts cap should be 25.' );
		$this->assertSame( 25, $params['calculate_taxonomy_counts']['maxItems'], 'Default taxonomy-counts cap should be 25.' );
	}

	/**
	 * @testdox An oversized calculate_attribute_counts array is rejected with HTTP 400.
	 */
	public function test_calculate_attribute_counts_rejects_oversized_array(): void {
		$too_many = array_fill(
			0,
			26,
			array(
				'taxonomy'   => 'pa_size',
				'query_type' => 'or',
			)
		);

		$response = $this->dispatch_collection_data_request(
			array(
				'calculate_attribute_counts' => $too_many,
			)
		);

		$this->assertEquals( 400, $response->get_status(), 'More than 25 attribute-count entries should be rejected.' );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * @testdox An oversized calculate_taxonomy_counts array is rejected with HTTP 400.
	 */
	public function test_calculate_taxonomy_counts_rejects_oversized_array(): void {
		$response = $this->dispatch_collection_data_request(
			array(
				'calculate_taxonomy_counts' => array_fill( 0, 26, 'product_cat' ),
			)
		);

		$this->assertEquals( 400, $response->get_status(), 'More than 25 taxonomy-count entries should be rejected.' );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * @testdox Count arrays exactly at the cap are accepted.
	 */
	public function test_count_arrays_at_cap_are_accepted(): void {
		$attribute_response = $this->dispatch_collection_data_request(
			array(
				'calculate_attribute_counts' => array_fill(
					0,
					25,
					array(
						'taxonomy'   => 'pa_size',
						'query_type' => 'or',
					)
				),
			)
		);
		$taxonomy_response  = $this->dispatch_collection_data_request(
			array(
				'calculate_taxonomy_counts' => array_fill( 0, 25, 'product_cat' ),
			)
		);

		$this->assertEquals( 200, $attribute_response->get_status(), 'Exactly 25 attribute-count entries should be accepted.' );
		$this->assertEquals( 200, $taxonomy_response->get_status(), 'Exactly 25 taxonomy-count entries should be accepted.' );
	}

	/**
	 * @testdox Attribute count requests are normalized and deduplicated before filter data is queried.
	 */
	public function test_calculate_attribute_counts_normalizes_and_deduplicates_taxonomies(): void {
		$this->create_size_attribute();
		$calls  = array();
		$filter = $this->register_filter_data_spy( $calls, array( array( 101 => 2 ) ) );

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => 'pa_size',
							'query_type' => 'or',
						),
						array(
							'taxonomy'   => ' pa_size ',
							'query_type' => 'or',
						),
						array(
							'taxonomy'   => 'PA_SIZE',
							'query_type' => 'or',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
			),
			$calls,
			'Text variants of the same attribute taxonomy should fan out to one filter-data call.'
		);
		$this->assertEquals(
			array(
				(object) array(
					'term'  => 101,
					'count' => 2,
				),
			),
			$response->get_data()['attribute_counts']
		);
	}

	/**
	 * @testdox The same attribute requested with both query types is counted once per query type.
	 */
	public function test_calculate_attribute_counts_keeps_query_types_separate(): void {
		$this->create_size_attribute();
		$calls  = array();
		$filter = $this->register_filter_data_spy(
			$calls,
			array(
				array( 201 => 3 ),
				array( 202 => 1 ),
			)
		);

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'attributes'                 => array(
						array(
							'attribute' => 'pa_size',
							'operator'  => 'in',
							'slug'      => array( 'large' ),
						),
					),
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => 'pa_size',
							'query_type' => 'or',
						),
						array(
							'taxonomy'   => 'pa_size',
							'query_type' => 'and',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
			),
			$calls,
			'The route should keep OR and AND fan-out separate for the same taxonomy.'
		);
		$this->assertEquals(
			array(
				(object) array(
					'term'  => 201,
					'count' => 3,
				),
				(object) array(
					'term'  => 202,
					'count' => 1,
				),
			),
			$response->get_data()['attribute_counts'],
			'Both query-type result sets should be returned, not merely the right number of rows.'
		);
	}

	/**
	 * @testdox Invalid attribute taxonomies are skipped before filter data is queried.
	 */
	public function test_calculate_attribute_counts_skips_invalid_taxonomies(): void {
		$this->create_size_attribute();
		$calls  = array();
		$filter = $this->register_filter_data_spy( $calls, array( array( 301 => 4 ) ) );

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => 'pa_size',
							'query_type' => 'or',
						),
						array(
							'taxonomy'   => 'product_cat',
							'query_type' => 'or',
						),
						array(
							'taxonomy'   => 'pa_does_not_exist',
							'query_type' => 'or',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
			),
			$calls,
			'Non-attribute and missing taxonomies should not reach filter data.'
		);
	}

	/**
	 * @testdox Numeric attribute IDs are resolved before filter data is queried.
	 */
	public function test_calculate_attribute_counts_accepts_numeric_attribute_id(): void {
		$attribute_id = $this->create_size_attribute();
		$calls        = array();
		$filter       = $this->register_filter_data_spy( $calls, array( array( 401 => 5 ) ) );

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => (string) $attribute_id,
							'query_type' => 'or',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
			),
			$calls,
			'Numeric attribute IDs should resolve to the canonical taxonomy name.'
		);
	}

	/**
	 * @testdox Taxonomy count requests are normalized and filtered before filter data is queried.
	 */
	public function test_calculate_taxonomy_counts_normalizes_deduplicates_and_skips_invalid_taxonomies(): void {
		$calls  = array();
		$filter = $this->register_filter_data_spy( $calls, array( array( 501 => 6 ) ) );

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'calculate_taxonomy_counts' => array(
						'product_cat',
						' product_cat ',
						'PRODUCT_CAT',
						'does_not_exist_tax',
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'taxonomy',
					'taxonomy' => 'product_cat',
				),
			),
			$calls,
			'Text variants and missing taxonomies should fan out to one taxonomy filter-data call.'
		);
		$this->assertEquals(
			array(
				(object) array(
					'term'  => 501,
					'count' => 6,
				),
			),
			$response->get_data()['taxonomy_counts']
		);
	}

	/**
	 * @testdox Attribute counts are computed through the filter-data provider path.
	 */
	public function test_calculate_attribute_counts_uses_filter_data_provider(): void {
		$this->create_size_attribute();
		$calls  = array();
		$filter = $this->register_filter_data_spy( $calls, array( array( 601 => 7 ) ) );

		try {
			$response = $this->dispatch_collection_data_request(
				array(
					'calculate_attribute_counts' => array(
						array(
							'taxonomy'   => 'pa_size',
							'query_type' => 'or',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_pre_product_filter_data', $filter, 10 );
		}

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'type'     => 'attribute',
					'taxonomy' => 'pa_size',
				),
			),
			$calls,
			'Attribute counts should use the shared filter-data provider path.'
		);
		$this->assertEquals(
			array(
				(object) array(
					'term'  => 601,
					'count' => 7,
				),
			),
			$response->get_data()['attribute_counts']
		);
	}

	/**
	 * @testdox Repeated attribute-count requests return stable counts.
	 */
	public function test_calculate_attribute_counts_stable_across_repeated_requests(): void {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_variable_product(
			array(),
			array(
				$this->create_product_attribute( 'size', array( 'small', 'medium', 'large' ) ),
			)
		);
		$fixtures->get_taxonomy_and_term( $product, 'pa_size', 'large', 'large' );

		$first  = $this->dispatch_collection_data_request(
			array(
				'calculate_attribute_counts' => array(
					array(
						'taxonomy'   => 'pa_size',
						'query_type' => 'or',
					),
				),
			)
		)->get_data();
		$second = $this->dispatch_collection_data_request(
			array(
				'calculate_attribute_counts' => array(
					array(
						'taxonomy'   => 'pa_size',
						'query_type' => 'or',
					),
				),
			)
		)->get_data();

		$this->assertNotEmpty( $first['attribute_counts'], 'First request should return counts.' );
		$this->assertEquals(
			$first['attribute_counts'],
			$second['attribute_counts'],
			'Repeated identical requests must return identical counts.'
		);
	}

	/**
	 * Get collection params for the product collection data route.
	 *
	 * @return array
	 */
	private function get_collection_params(): array {
		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'product-collection-data' );

		return $controller->get_collection_params();
	}

	/**
	 * Dispatch a product collection data request.
	 *
	 * @param array $params Request params.
	 * @return \WP_REST_Response
	 */
	private function dispatch_collection_data_request( array $params ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Create a product attribute taxonomy and track it for cleanup.
	 *
	 * @param string $raw_name Attribute name.
	 * @param array  $terms Attribute terms.
	 * @return array Attribute data and created terms.
	 */
	private function create_product_attribute( string $raw_name, array $terms ): array {
		$attribute_name = wc_sanitize_taxonomy_name( $raw_name );
		$existing_id    = wc_attribute_taxonomy_id_by_name( $attribute_name );
		$attribute      = FixtureData::get_product_attribute( $raw_name, $terms );
		$attribute_id   = (int) $attribute['attribute_id'];
		$taxonomy       = $attribute['attribute_taxonomy'];

		if ( ! $existing_id && $attribute_id ) {
			$this->created_product_attributes[ $taxonomy ] = $attribute_id;
		}

		return $attribute;
	}

	/**
	 * Create a simple product for the attribute-count matrix.
	 *
	 * @param FixtureData $fixtures Fixture data helper.
	 * @param array       $attribute Attribute taxonomy data.
	 * @param int[]       $term_ids Attribute term IDs assigned to the product.
	 * @param int         $price Product price.
	 * @return int Product ID.
	 */
	private function create_attribute_count_product( FixtureData $fixtures, array $attribute, array $term_ids, int $price ): int {
		$product_attribute = new \WC_Product_Attribute();
		$product_attribute->set_id( $attribute['attribute_id'] );
		$product_attribute->set_name( $attribute['attribute_taxonomy'] );
		$product_attribute->set_options( $term_ids );
		$product_attribute->set_visible( true );

		$product = $fixtures->get_simple_product(
			array(
				'name'          => "Attribute count product {$price}",
				'regular_price' => $price,
				'stock_status'  => 'instock',
			)
		);
		$product->set_attributes( array( $product_attribute ) );
		$product->save();

		return $product->get_id();
	}

	/**
	 * Create the size product attribute taxonomy.
	 *
	 * @return int
	 */
	private function create_size_attribute(): int {
		$attribute = $this->create_product_attribute( 'size', array( 'small', 'medium', 'large' ) );

		return (int) $attribute['attribute_id'];
	}

	/**
	 * Register a filter-data spy that returns canned counts.
	 *
	 * @param array $calls Captured filter-data calls.
	 * @param array $results_by_call Count results keyed by call index.
	 * @return callable
	 */
	private function register_filter_data_spy( array &$calls, array $results_by_call = array() ): callable {
		$filter = function ( $pre_filter_counts, $type, $_query_vars, $context ) use ( &$calls, $results_by_call ) {
			if ( ! in_array( $type, array( 'attribute', 'taxonomy' ), true ) || empty( $context['taxonomy'] ) ) {
				return $pre_filter_counts;
			}

			$calls[]    = array(
				'type'     => $type,
				'taxonomy' => $context['taxonomy'],
			);
			$call_index = count( $calls ) - 1;

			return $results_by_call[ $call_index ] ?? array( 1000 + $call_index => $call_index + 1 );
		};

		add_filter( 'woocommerce_pre_product_filter_data', $filter, 10, 4 );

		return $filter;
	}

	/**
	 * Test schema matches responses.
	 */
	public function test_get_item_schema() {
		$fixtures = new FixtureData();
		$product  = $fixtures->get_variable_product(
			array(),
			array(
				$this->create_product_attribute( 'size', array( 'small', 'medium', 'large' ) ),
			)
		);

		// Create test category for taxonomy counts.
		$category = wp_insert_term( 'Schema Test Category', 'product_cat' );
		wp_set_post_terms( $product->get_id(), array( $category['term_id'] ), 'product_cat' );

		$routes     = new \Automattic\WooCommerce\StoreApi\RoutesController( new \Automattic\WooCommerce\StoreApi\SchemaController( $this->mock_extend ) );
		$controller = $routes->get( 'product-collection-data' );
		$schema     = $controller->get_item_schema();

		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );
		$request->set_param( 'calculate_price_range', true );
		$request->set_param(
			'calculate_attribute_counts',
			array(
				array(
					'taxonomy'   => 'pa_size',
					'query_type' => 'and',
				),
			)
		);
		$request->set_param( 'calculate_rating_counts', true );
		$request->set_param(
			'calculate_taxonomy_counts',
			array( 'product_cat' )
		);
		$response = rest_get_server()->dispatch( $request );
		$validate = new ValidateSchema( $schema );

		$diff = $validate->get_diff_from_object( $response->get_data() );
		$this->assertEmpty( $diff, print_r( $diff, true ) );
	}
}
