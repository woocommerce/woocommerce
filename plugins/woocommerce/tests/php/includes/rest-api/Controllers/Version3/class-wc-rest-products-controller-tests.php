<?php

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductStockStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;
use Automattic\WooCommerce\Tests\Helpers\MetaDataAssertionTrait;

/**
 * class WC_REST_Products_Controller_Tests.
 * Product Controller tests for V3 REST API.
 */
class WC_REST_Products_Controller_Tests extends WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;
	use MetaDataAssertionTrait;

	/**
	 * REST server used to dispatch product requests.
	 *
	 * @var WP_REST_Server
	 */
	protected $server;

	/**
	 * Products controller registered on the test server.
	 *
	 * @var WC_REST_Products_Controller
	 */
	protected $endpoint;

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	protected $user;

	/**
	 * Administrator fixture user ID.
	 *
	 * @var int
	 */
	protected static $fixture_user;

	/**
	 * Runs after each test.
	 */
	public function tearDown(): void {
		parent::tearDown();
		$this->clear_rest_server();
		unset( $this->server, $this->endpoint );
	}

	/**
	 * @var WC_Product_Simple[]
	 */
	protected static $products = array();

	/**
	 * Create class fixtures for tests.
	 *
	 * @param WP_UnitTest_Factory $factory WordPress unit test factory.
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::enable_direct_product_attribute_lookup_updates();
		self::$fixture_user = $factory->user->create( array( 'role' => 'administrator' ) );

		self::$products[] = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Pancake',
				'sku'  => 'pancake-1',
			)
		);
		self::$products[] = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Waffle 1',
				'sku'  => 'pancake-2',
			)
		);
		self::$products[] = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'French Toast',
				'sku'  => 'waffle-2',
			)
		);
		self::$products[] = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Waffle 3',
				'sku'  => 'waffle-3',
			)
		);

		foreach ( self::$products as $product ) {
			$product->add_meta_data( 'test1', 'test1', true );
			$product->add_meta_data( 'test2', 'test2', true );
			$product->save();
		}
		self::disable_direct_product_attribute_lookup_updates();
	}

	/**
	 * Clean up products after tests.
	 *
	 * @return void
	 */
	public static function wpTearDownAfterClass() {
		self::enable_direct_product_attribute_lookup_updates();
		foreach ( self::$products as $product ) {
			WC_Helper_Product::delete_product( $product->get_id() );
		}
		self::disable_direct_product_attribute_lookup_updates();
	}

	/**
	 * Get the IDs of the products owned by this test class.
	 *
	 * @return int[]
	 */
	private function get_fixture_product_ids(): array {
		return array_map(
			static function ( $product ) {
				return $product->get_id();
			},
			self::$products
		);
	}

	/**
	 * Create products whose sortable properties have independent orders.
	 *
	 * @return array{first: WC_Product_Simple, second: WC_Product_Simple, third: WC_Product_Simple, fourth: WC_Product_Simple, pending: WC_Product_Simple, variable: WC_Product_Variable} Products keyed by creation order.
	 */
	private function create_ordering_products(): array {
		$definitions = array(
			'first'   => array(
				'name'           => 'Ordering Delta',
				'slug'           => 'ordering-charlie',
				'date_created'   => '2024-01-03 12:00:00',
				'price'          => '40',
				'total_sales'    => 3,
				'average_rating' => 4.0,
				'rating_counts'  => array( 4 => 3 ),
			),
			'second'  => array(
				'name'           => 'Ordering Alpha',
				'slug'           => 'ordering-bravo',
				'date_created'   => '2024-01-01 12:00:00',
				'price'          => '20',
				'total_sales'    => 2,
				'average_rating' => 2.0,
				'rating_counts'  => array( 2 => 2 ),
			),
			'third'   => array(
				'name'           => 'Ordering Charlie',
				'slug'           => 'ordering-delta',
				'date_created'   => '2024-01-06 12:00:00',
				'price'          => '10',
				'total_sales'    => 1,
				'average_rating' => 3.0,
				'rating_counts'  => array( 3 => 1 ),
			),
			'fourth'  => array(
				'name'           => 'Ordering Bravo',
				'slug'           => 'ordering-alpha',
				'date_created'   => '2024-01-02 12:00:00',
				'price'          => '30',
				'total_sales'    => 4,
				'average_rating' => 1.0,
				'rating_counts'  => array( 1 => 4 ),
			),
			'pending' => array(
				'name'           => 'Ordering Echo',
				'date_created'   => '2024-01-04 12:00:00',
				'price'          => '25',
				'total_sales'    => 5,
				'average_rating' => 0.0,
				'rating_counts'  => array(),
				'status'         => ProductStatus::PENDING,
			),
		);
		$products    = array();

		foreach ( $definitions as $key => $definition ) {
			$props = array(
				'name'          => $definition['name'],
				'regular_price' => $definition['price'],
				'price'         => $definition['price'],
			);
			if ( isset( $definition['slug'] ) ) {
				$props['slug'] = $definition['slug'];
			}
			if ( isset( $definition['status'] ) ) {
				$props['status'] = $definition['status'];
			}
			$product = WC_Helper_Product::create_simple_product( false, $props );
			$product->set_date_created( $definition['date_created'] );
			$product->set_total_sales( $definition['total_sales'] );
			$product->set_average_rating( $definition['average_rating'] );
			$product->set_rating_counts( $definition['rating_counts'] );
			$product->set_review_count( array_sum( $definition['rating_counts'] ) );
			$product->save();
			$products[ $key ] = $product;
		}

		$variable = new WC_Product_Variable();
		$variable->set_name( 'Ordering Foxtrot' );
		$variable->set_slug( 'ordering-echo' );
		$variable->set_date_created( '2024-01-05 12:00:00' );
		$variable->set_total_sales( 6 );
		$variable->set_average_rating( 5.0 );
		$variable->set_rating_counts( array( 5 => 6 ) );
		$variable->set_review_count( 6 );
		$variable->save();
		WC_Helper_Product::create_product_variation_object( $variable->get_id(), 'ORDERING LOW', 5, array() );
		WC_Helper_Product::create_product_variation_object( $variable->get_id(), 'ORDERING HIGH', 50, array() );
		WC_Product_Variable::sync( $variable->get_id() );
		$products['variable'] = wc_get_product( $variable->get_id() );

		return $products;
	}

	/**
	 * Dispatch a product collection request and assert exact IDs.
	 *
	 * @param array<string,mixed> $query_params Query parameters for the collection request.
	 * @param int[]               $expected_ids Product IDs in the expected response order.
	 * @param string              $description  Assertion context.
	 * @return WP_REST_Response
	 */
	private function assert_product_collection( array $query_params, array $expected_ids, string $description ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params( $query_params );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), "$description should return HTTP 200." );
		$this->assertSame( $expected_ids, array_map( 'absint', wp_list_pluck( $response->get_data(), 'id' ) ), "$description should return the exact expected product IDs." );

		return $response;
	}

	/**
	 * Setup our test server, endpoints, and user info.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->endpoint = new WC_REST_Products_Controller();
		$this->server   = $this->create_rest_server_with_routes(
			array( array( $this->endpoint, 'register_routes' ) ),
			true
		);
		$this->user     = self::$fixture_user;
		wp_set_current_user( $this->user );
	}

	/**
	 * @testdox Products can be filtered by a non-Latin tax class given as its name.
	 *
	 * The filter is registered only when taxes are enabled, so the server is rebuilt here.
	 */
	public function test_products_can_be_filtered_by_a_non_latin_tax_class_name(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$slug = WC_Tax::create_tax_class( 'Εσόδων' )['slug'];

		$this->clear_rest_server();
		$server = $this->create_rest_server_with_routes(
			array( array( new WC_REST_Products_Controller(), 'register_routes' ) ),
			true
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_class( $slug );
		$product->save();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params( array( 'tax_class' => 'Εσόδων' ) );
		$response = $server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status(), 'The class name should be accepted as a filter.' );
		$this->assertSame(
			array( $product->get_id() ),
			wp_list_pluck( $response->get_data(), 'id' ),
			'Only the product in that tax class should be returned.'
		);
	}

	/**
	 * Get all expected fields.
	 *
	 * @param bool $with_cogs_enabled True to get the fields expected when the Cost of Goods Sold feature is enabled.
	 */
	public function get_expected_response_fields( bool $with_cogs_enabled ) {
		$fields = array(
			'id',
			'name',
			'slug',
			'permalink',
			'date_created',
			'date_created_gmt',
			'date_modified',
			'date_modified_gmt',
			'type',
			'status',
			'featured',
			'catalog_visibility',
			'description',
			'short_description',
			'sku',
			'mpn',
			'global_unique_id',
			'price',
			'regular_price',
			'sale_price',
			'date_on_sale_from',
			'date_on_sale_from_gmt',
			'date_on_sale_to',
			'date_on_sale_to_gmt',
			'price_html',
			'on_sale',
			'purchasable',
			'total_sales',
			'virtual',
			'downloadable',
			'downloads',
			'download_limit',
			'download_expiry',
			'external_url',
			'button_text',
			'tax_status',
			'tax_class',
			'manage_stock',
			'stock_quantity',
			'stock_status',
			'backorders',
			'backorders_allowed',
			'backordered',
			'low_stock_amount',
			'sold_individually',
			'weight',
			'dimensions',
			'shipping_required',
			'shipping_taxable',
			'shipping_class',
			'shipping_class_id',
			'reviews_allowed',
			'average_rating',
			'rating_count',
			'related_ids',
			'upsell_ids',
			'cross_sell_ids',
			'parent_id',
			'purchase_note',
			'categories',
			'tags',
			'brands',
			'images',
			'has_options',
			'attributes',
			'default_attributes',
			'variations',
			'grouped_products',
			'menu_order',
			'meta_data',
			'post_password',
			'customs_commodity_code',
			'customs_country_of_origin',
			'customs_description',
		);

		if ( $with_cogs_enabled ) {
			$fields[] = 'cost_of_goods_sold';
		}

		return $fields;
	}

	/**
	 * Test that all expected response fields are present.
	 * Note: This has fields hardcoded intentionally instead of fetching from schema to test for any bugs in schema result. Add new fields manually when added to schema.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $with_cogs_enabled True test with the Cost of Goods Sold feature enabled.
	 */
	public function test_product_api_get_all_fields( bool $with_cogs_enabled ) {
		if ( $with_cogs_enabled ) {
			$this->enable_cogs_feature();
		}

		$expected_response_fields = $this->get_expected_response_fields( $with_cogs_enabled );

		$product  = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() ) );

		$this->assertEquals( 200, $response->get_status() );

		$response_fields = array_keys( $response->get_data() );

		// phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_print_r
		$this->assertEmpty( array_diff( $expected_response_fields, $response_fields ), 'These fields were expected but not present in API response: ' . print_r( array_diff( $expected_response_fields, $response_fields ), true ) );

		$this->assertEmpty( array_diff( $response_fields, $expected_response_fields ), 'These fields were not expected in the API response: ' . print_r( array_diff( $response_fields, $expected_response_fields ), true ) );
		// phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_print_r
	}

	/**
	 * Test that `get_product_data` function works without silent `request` parameter as it used to.
	 * TODO: Fix the underlying design issue when DI gets available.
	 */
	public function test_get_product_data_should_work_without_request_param() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();
		// Workaround to call protected method.
		$call_product_data_wrapper = function () use ( $product ) {
			return $this->get_product_data( $product );
		};
		$response                  = $call_product_data_wrapper->call( new WC_REST_Products_Controller() );
		$this->assertArrayHasKey( 'id', $response );
	}

	/**
	 * Test that all fields are returned when requested one by one.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $with_cogs_enabled True test with the Cost of Goods Sold feature enabled.
	 */
	public function test_products_get_each_field_one_by_one( bool $with_cogs_enabled ) {
		if ( $with_cogs_enabled ) {
			$this->enable_cogs_feature();
		}

		$expected_response_fields = $this->get_expected_response_fields( $with_cogs_enabled );
		$product                  = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();

		foreach ( $expected_response_fields as $field ) {
			$request = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() );
			$request->set_param( '_fields', $field );
			$response = $this->server->dispatch( $request );
			$this->assertEquals( 200, $response->get_status() );
			$response_fields = array_keys( $response->get_data() );

			$this->assertContains( $field, $response_fields, "Field $field was expected but not present in product API response." );
		}
	}

	/**
	 * Test that the `search` parameter does partial matching in the product name, but not the SKU.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_param_only() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search'  => 'waffle',
				'order'   => 'asc',
				'orderby' => 'id',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 2, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], 'Waffle 1' );
		$this->assertEquals( $response_products[0]['sku'], 'pancake-2' );
		$this->assertEquals( $response_products[1]['name'], 'Waffle 3' );
		$this->assertEquals( $response_products[1]['sku'], 'waffle-3' );
	}

	/**
	 * @testdox Products can be ordered by stock quantity with unmanaged products last.
	 */
	public function test_products_can_be_ordered_by_stock_quantity(): void {
		$low_stock_product       = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 2,
			)
		);
		$high_stock_product      = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 8,
			)
		);
		$unmanaged_stock_product = WC_Helper_Product::create_simple_product();
		$product_ids             = array(
			$low_stock_product->get_id(),
			$high_stock_product->get_id(),
			$unmanaged_stock_product->get_id(),
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include'  => $product_ids,
				'orderby'  => 'stock_quantity',
				'order'    => 'asc',
				'per_page' => count( $product_ids ),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'The ascending request should be accepted.' );
		$this->assertSame(
			array(
				$low_stock_product->get_id(),
				$high_stock_product->get_id(),
				$unmanaged_stock_product->get_id(),
			),
			wp_list_pluck( $response->get_data(), 'id' ),
			'Products should be ordered by ascending stock quantity with unmanaged stock last.'
		);

		$request->set_param( 'order', 'desc' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), 'The descending request should be accepted.' );
		$this->assertSame(
			array(
				$high_stock_product->get_id(),
				$low_stock_product->get_id(),
				$unmanaged_stock_product->get_id(),
			),
			wp_list_pluck( $response->get_data(), 'id' ),
			'Products should be ordered by descending stock quantity with unmanaged stock last.'
		);
		$this->assertFalse( has_filter( 'posts_clauses', array( WC()->query, 'order_by_stock_quantity_asc_post_clauses' ) ), 'The ascending ordering filter should be removed after the request.' );
		$this->assertFalse( has_filter( 'posts_clauses', array( WC()->query, 'order_by_stock_quantity_desc_post_clauses' ) ), 'The descending ordering filter should be removed after the request.' );
	}

	/**
	 * @testdox The on_sale parameter combines with include and exclude.
	 */
	public function test_products_filter_by_on_sale_with_include_and_exclude(): void {
		$on_sale_product   = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$excluded_product  = WC_Helper_Product::create_simple_product( true, array( 'sale_price' => 5 ) );
		$regular_product   = WC_Helper_Product::create_simple_product();
		$included_products = array( $on_sale_product->get_id(), $regular_product->get_id() );

		delete_transient( 'wc_products_onsale' );

		$cases = array(
			'on_sale=true with include'  => array(
				'params'   => array(
					'on_sale' => true,
					'include' => $included_products,
				),
				'expected' => array( $on_sale_product->get_id() ),
			),
			'on_sale=false with include' => array(
				'params'   => array(
					'on_sale' => false,
					'include' => $included_products,
				),
				'expected' => array( $regular_product->get_id() ),
			),
			'on_sale=true with exclude'  => array(
				'params'   => array(
					'on_sale' => true,
					'exclude' => array( $excluded_product->get_id() ),
				),
				'expected' => array( $on_sale_product->get_id() ),
			),
		);

		foreach ( $cases as $name => $case ) {
			$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
			$request->set_query_params( $case['params'] );

			$response = $this->server->dispatch( $request );

			$this->assertSame( 200, $response->get_status(), $name );
			$this->assertSame( $case['expected'], wp_list_pluck( $response->get_data(), 'id' ), $name );
		}
	}

	/**
	 * @testdox The min_price and max_price parameters filter products by price without a deprecation notice.
	 *
	 * @testWith [{"min_price": "30"}, ["expensive"]]
	 *           [{"max_price": "30"}, ["cheap"]]
	 *           [{"min_price": "15", "max_price": "25"}, ["cheap"]]
	 *           [{"min_price": "60"}, []]
	 *           [{"min_price": "30", "max_price": ""}, ["expensive"]]
	 *
	 * @param array    $params   Price filter query params.
	 * @param string[] $expected Keys of the products expected in the response.
	 */
	public function test_products_filter_by_min_and_max_price( array $params, array $expected ): void {
		$products = array(
			'cheap'     => WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 20 ) ),
			'expensive' => WC_Helper_Product::create_simple_product( true, array( 'regular_price' => 50 ) ),
		);

		$product_ids = array_map(
			static function ( WC_Product $product ): int {
				return $product->get_id();
			},
			$products
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array_merge(
				$params,
				array(
					'include' => array_values( $product_ids ),
					'orderby' => 'id',
					'order'   => 'asc',
				)
			)
		);
		$response = $this->server->dispatch( $request );

		$expected_ids = array_map(
			static function ( string $key ) use ( $product_ids ): int {
				return $product_ids[ $key ];
			},
			$expected
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected_ids, wp_list_pluck( $response->get_data(), 'id' ), 'Price filter returned the wrong products' );
	}

	/**
	 * Test that the `search_sku` parameter does partial matching in the product SKU, but not the name.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_sku_param_only() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_sku' => 'waffle',
				'order'      => 'asc',
				'orderby'    => 'id',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 2, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], 'French Toast' );
		$this->assertEquals( $response_products[0]['sku'], 'waffle-2' );
		$this->assertEquals( $response_products[1]['name'], 'Waffle 3' );
		$this->assertEquals( $response_products[1]['sku'], 'waffle-3' );
	}

	/**
	 * Test that using the `search` and `search_sku` parameters together only matches when both match.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_and_search_sku_param() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search'     => 'waffle',
				'search_sku' => 'waffle',
				'order'      => 'asc',
				'orderby'    => 'id',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], 'Waffle 3' );
		$this->assertEquals( $response_products[0]['sku'], 'waffle-3' );
	}

	/**
	 * Test that the `search_sku` parameter does nothing when product SKUs are disabled.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_sku_when_skus_disabled() {
		add_filter( 'wc_product_sku_enabled', '__return_false' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search'     => 'waffle',
				'search_sku' => 'waffle',
				'order'      => 'asc',
				'orderby'    => 'id',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 2, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], 'Waffle 1' );
		$this->assertEquals( $response_products[0]['sku'], 'pancake-2' );
		$this->assertEquals( $response_products[1]['name'], 'Waffle 3' );
		$this->assertEquals( $response_products[1]['sku'], 'waffle-3' );
	}

	/**
	 * Test that the products endpoint can filter by global_unique_id.
	 *
	 * @return void
	 */
	public function test_products_query_by_global_unique_id_param() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Waffle 6',
				'sku'              => 'waffle-6',
				'global_unique_id' => '6',
			)
		);
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'global_unique_id' => '6',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], 'Waffle 6' );
	}

	/**
	 * Test that the products endpoint can filter by global_unique_id and also return matched variations.
	 *
	 * @return void
	 */
	public function test_products_query_by_global_unique_id_param_for_variations() {
		$parent_product = WC_Helper_Product::create_variation_product();
		$variation      = $parent_product->get_available_variations()[0];
		$variation      = wc_get_product( $variation['variation_id'] );
		$unique_id      = $parent_product->get_id() . '-1';
		$variation->set_global_unique_id( $unique_id );
		$variation->save();
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'global_unique_id' => $unique_id,
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $response_products[0]['name'], $variation->get_name() );
	}

	/**
	 * Test that the `include_meta` param filters the `meta_data` prop correctly.
	 */
	public function test_collection_param_include_meta() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'include_meta', 'test1' );
		$request->set_param( 'include', $this->get_fixture_product_ids() );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( count( self::$products ), $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$this->assertEquals( 1, count( $order['meta_data'] ) );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the `include_meta` param is skipped when empty.
	 */
	public function test_collection_param_include_meta_empty() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'include_meta', '' );
		$request->set_param( 'include', $this->get_fixture_product_ids() );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( count( self::$products ), $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
			$this->assertContains( 'test2', $meta_keys );
		}
	}

	/**
	 * Test that the `exclude_meta` param filters the `meta_data` prop correctly.
	 */
	public function test_collection_param_exclude_meta() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'exclude_meta', 'test1' );
		$request->set_param( 'include', $this->get_fixture_product_ids() );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( count( self::$products ), $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test2', $meta_keys );
			$this->assertNotContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the `include_meta` param overrides the `exclude_meta` param.
	 */
	public function test_collection_param_include_meta_override() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'include_meta', 'test1' );
		$request->set_param( 'exclude_meta', 'test1' );
		$request->set_param( 'include', $this->get_fixture_product_ids() );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertCount( count( self::$products ), $response_data );

		foreach ( $response_data as $order ) {
			$this->assertArrayHasKey( 'meta_data', $order );
			$this->assertEquals( 1, count( $order['meta_data'] ) );
			$meta_keys = array_map(
				function ( $meta_item ) {
					return $meta_item->get_data()['key'];
				},
				$order['meta_data']
			);
			$this->assertContains( 'test1', $meta_keys );
		}
	}

	/**
	 * Test that the meta_data property contains an array, and not an object, after being filtered.
	 */
	public function test_collection_param_include_meta_returns_array() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'include_meta', 'test2' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data       = $this->server->response_to_data( $response, false );
		$encoded_data_string = wp_json_encode( $response_data );
		$decoded_data_object = json_decode( $encoded_data_string, false ); // Ensure object instead of associative array.

		$this->assertIsArray( $decoded_data_object[0]->meta_data );
	}

	/**
	 * @testdox Product collection ordering returns exact core-field orders through the V3 route.
	 */
	public function test_collection_orderby_core_fields(): void {
		$products = $this->create_ordering_products();
		$first    = $products['first']->get_id();
		$second   = $products['second']->get_id();
		$third    = $products['third']->get_id();
		$fourth   = $products['fourth']->get_id();
		$pending  = $products['pending']->get_id();
		$variable = $products['variable']->get_id();
		$all      = array( $first, $second, $third, $fourth, $pending, $variable );

		$base_query = array(
			'include'  => $all,
			'per_page' => count( $all ),
		);
		$ascending  = $base_query + array( 'order' => 'asc' );
		$descending = $base_query + array( 'order' => 'desc' );

		$this->assert_product_collection( $base_query, array( $third, $variable, $pending, $first, $fourth, $second ), 'Default date DESC ordering' );
		$this->assert_product_collection( $ascending + array( 'orderby' => 'date' ), array( $second, $fourth, $first, $pending, $variable, $third ), 'Date ASC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'date' ), array( $third, $variable, $pending, $first, $fourth, $second ), 'Date DESC ordering' );
		$this->assert_product_collection( $ascending + array( 'orderby' => 'id' ), array( $first, $second, $third, $fourth, $pending, $variable ), 'ID ASC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'id' ), array( $variable, $pending, $fourth, $third, $second, $first ), 'ID DESC ordering' );
		$this->assert_product_collection( $ascending + array( 'orderby' => 'title' ), array( $second, $fourth, $third, $first, $pending, $variable ), 'Title ASC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'title' ), array( $variable, $pending, $first, $third, $fourth, $second ), 'Title DESC ordering' );
		$this->assert_product_collection( $ascending + array( 'orderby' => 'slug' ), array( $pending, $fourth, $second, $first, $third, $variable ), 'Slug ASC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'slug' ), array( $variable, $third, $first, $second, $fourth, $pending ), 'Slug DESC ordering' );
	}

	/**
	 * @testdox Product collection ordering returns exact lookup-field orders through the V3 route.
	 */
	public function test_collection_orderby_lookup_fields(): void {
		$products = $this->create_ordering_products();
		$first    = $products['first']->get_id();
		$second   = $products['second']->get_id();
		$third    = $products['third']->get_id();
		$fourth   = $products['fourth']->get_id();
		$pending  = $products['pending']->get_id();
		$variable = $products['variable']->get_id();
		$all      = array( $first, $second, $third, $fourth, $pending, $variable );

		$base_query = array(
			'include'  => $all,
			'per_page' => count( $all ),
		);
		$ascending  = $base_query + array( 'order' => 'asc' );
		$descending = $base_query + array( 'order' => 'desc' );

		$this->assert_product_collection( $ascending + array( 'orderby' => 'price' ), array( $variable, $third, $second, $pending, $fourth, $first ), 'Price ASC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'price' ), array( $variable, $first, $fourth, $pending, $second, $third ), 'Price DESC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'rating' ), array( $variable, $first, $third, $second, $fourth, $pending ), 'Rating DESC ordering' );
		$this->assert_product_collection( $descending + array( 'orderby' => 'popularity' ), array( $variable, $pending, $fourth, $first, $second, $third ), 'Popularity DESC ordering' );
	}

	/**
	 * @testdox Product collection include ordering preserves request order regardless of the order parameter.
	 */
	public function test_collection_orderby_include_order(): void {
		$products     = $this->create_ordering_products();
		$included_ids = array(
			$products['pending']->get_id(),
			$products['fourth']->get_id(),
			$products['first']->get_id(),
			$products['variable']->get_id(),
			$products['third']->get_id(),
			$products['second']->get_id(),
		);

		$base_query = array(
			'include'  => $included_ids,
			'per_page' => count( $included_ids ),
			'orderby'  => 'include',
		);

		$this->assert_product_collection( $base_query + array( 'order' => 'asc' ), $included_ids, 'Include ASC ordering' );
		$this->assert_product_collection( $base_query + array( 'order' => 'desc' ), $included_ids, 'Include DESC ordering' );
	}

	/**
	 * @testdox Product collection pagination returns exact pages, totals, and offset precedence through the V3 route.
	 */
	public function test_collection_pagination_contract(): void {
		$product_ids = array();
		foreach ( range( 1, 11 ) as $index ) {
			$product_ids[] = WC_Helper_Product::create_simple_product( true, array( 'name' => "Pagination {$index}" ) )->get_id();
		}

		$base_query = array(
			'include' => $product_ids,
			'orderby' => 'id',
			'order'   => 'asc',
		);
		$paged      = function ( int $page, ?int $offset = null ) use ( $base_query ): array {
			$query = array_merge(
				$base_query,
				array(
					'per_page' => 4,
					'page'     => $page,
				)
			);
			if ( null !== $offset ) {
				$query['offset'] = $offset;
			}
			return $query;
		};

		$response = $this->assert_product_collection( $base_query, array_slice( $product_ids, 0, 10 ), 'Default pagination' );
		$this->assertSame( '11', (string) $response->get_headers()['X-WP-Total'], 'The default total header should count all eleven fixtures.' );
		$this->assertSame( '2', (string) $response->get_headers()['X-WP-TotalPages'], 'The default total-pages header should reflect the ten-item default.' );

		$this->assert_product_collection( $paged( 1 ), array_slice( $product_ids, 0, 4 ), 'Pagination page one' );
		$this->assert_product_collection( $paged( 2 ), array_slice( $product_ids, 4, 4 ), 'Pagination page two' );
		$this->assert_product_collection( $paged( 2, 5 ), array_slice( $product_ids, 5, 4 ), 'Pagination with an explicit offset' );
		$this->assert_product_collection( $paged( 3 ), array_slice( $product_ids, 8 ), 'Pagination final page' );

		$response = $this->assert_product_collection( $paged( 4 ), array(), 'Pagination beyond the result set' );
		$this->assertSame( '11', (string) $response->get_headers()['X-WP-Total'], 'An empty later page should retain the total header.' );
		$this->assertSame( '3', (string) $response->get_headers()['X-WP-TotalPages'], 'An empty later page should retain the total-pages header.' );
	}

	/**
	 * @testdox Product collection identity filters return exact products through the V3 route.
	 */
	public function test_collection_identity_filters(): void {
		$target = WC_Helper_Product::create_simple_product(
			true,
			array(
				'slug' => 'identity-target',
				'sku'  => 'identity-target-sku',
			)
		);
		$other  = WC_Helper_Product::create_simple_product( true, array( 'sku' => 'identity-other-sku' ) );
		$parent = WC_Helper_Product::create_simple_product( true, array( 'sku' => 'identity-parent-sku' ) );
		$child  = WC_Helper_Product::create_simple_product( true, array( 'sku' => 'identity-child-sku' ) );
		$child->set_parent_id( $parent->get_id() );
		$child->save();

		$all        = array( $target->get_id(), $other->get_id(), $parent->get_id(), $child->get_id() );
		$base_query = array(
			'include'  => $all,
			'per_page' => count( $all ),
			'orderby'  => 'id',
			'order'    => 'asc',
		);

		$included = array( $target->get_id(), $child->get_id() );
		$this->assert_product_collection( array_merge( $base_query, array( 'include' => $included ) ), $included, 'Include filtering' );

		// Exclude only applies without include, so constrain the cohort by SKU instead.
		$excluded      = array( $other->get_id(), $parent->get_id() );
		$exclude_query = array_merge(
			$base_query,
			array(
				'exclude' => $excluded,
				'sku'     => 'identity-target-sku,identity-other-sku,identity-parent-sku,identity-child-sku',
			)
		);
		unset( $exclude_query['include'] );
		$this->assert_product_collection( $exclude_query, array_values( array_diff( $all, $excluded ) ), 'Exclude filtering' );

		$this->assert_product_collection( array_merge( $base_query, array( 'slug' => 'identity-target' ) ), array( $target->get_id() ), 'Slug filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'slug' => 'identity-missing' ) ), array(), 'Unmatched slug filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'sku' => 'identity-other-sku' ) ), array( $other->get_id() ), 'SKU filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'sku' => 'identity-missing-sku' ) ), array(), 'Unmatched SKU filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'parent' => array( $parent->get_id() ) ) ), array( $child->get_id() ), 'Parent filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'parent_exclude' => array( $parent->get_id() ) ) ), array_values( array_diff( $all, array( $child->get_id() ) ) ), 'Parent exclusion filtering' );
	}

	/**
	 * @testdox Product collection state filters return exact sale, price, pending, and stock-state matches through the V3 route.
	 */
	public function test_collection_product_state_filters(): void {
		$simple = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'          => 'State filter simple',
				'regular_price' => '10',
				'price'         => '10',
			)
		);

		$external = new WC_Product_External();
		$external->set_name( 'State filter external' );
		$external->set_regular_price( '20' );
		$external->set_sale_price( '15' );
		$external->set_price( '15' );
		$external->save();

		$out_of_stock = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '60',
				'price'         => '60',
				'stock_status'  => ProductStockStatus::OUT_OF_STOCK,
			)
		);
		$backorder    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'regular_price' => '50',
				'price'         => '50',
				'stock_status'  => ProductStockStatus::ON_BACKORDER,
			)
		);
		$pending      = WC_Helper_Product::create_simple_product( true, array( 'status' => ProductStatus::PENDING ) );

		$variable = new WC_Product_Variable();
		$variable->set_name( 'Variable price range' );
		$variable->save();
		WC_Helper_Product::create_product_variation_object( $variable->get_id(), 'STATE LOW', 30, array() );
		WC_Helper_Product::create_product_variation_object( $variable->get_id(), 'STATE HIGH', 40, array() );
		WC_Product_Variable::sync( $variable->get_id() );

		$all        = array( $simple->get_id(), $external->get_id(), $out_of_stock->get_id(), $backorder->get_id(), $pending->get_id(), $variable->get_id() );
		$base_query = array(
			'include'  => $all,
			'per_page' => count( $all ),
			'orderby'  => 'id',
			'order'    => 'asc',
			'status'   => ProductStatus::PUBLISH,
		);

		// The on_sale filter merges its IDs into include rather than intersecting, so constrain by search instead.
		$sale_query = array(
			'search'  => 'State filter',
			'orderby' => 'id',
			'order'   => 'asc',
			'status'  => ProductStatus::PUBLISH,
		);
		$this->assert_product_collection( array_merge( $sale_query, array( 'on_sale' => true ) ), array( $external->get_id() ), 'On-sale product filtering' );
		$this->assert_product_collection( array_merge( $sale_query, array( 'on_sale' => false ) ), array( $simple->get_id() ), 'Non-sale product filtering' );

		$this->assert_product_collection(
			array_merge(
				$base_query,
				array(
					'min_price' => '15',
					'max_price' => '30',
				)
			),
			array( $external->get_id(), $variable->get_id() ),
			'Inclusive price filtering'
		);

		$this->assert_product_collection( array_merge( $base_query, array( 'status' => ProductStatus::PENDING ) ), array( $pending->get_id() ), 'Pending status filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'stock_status' => ProductStockStatus::OUT_OF_STOCK ) ), array( $out_of_stock->get_id() ), 'Out-of-stock filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'stock_status' => ProductStockStatus::ON_BACKORDER ) ), array( $backorder->get_id() ), 'On-backorder filtering' );
	}

	/**
	 * @testdox Product collection category filtering includes descendant categories and tax class filtering matches exactly through the V3 route.
	 */
	public function test_collection_taxonomy_filters(): void {
		$parent_category  = wp_insert_term( 'Taxonomy parent', 'product_cat' )['term_id'];
		$child_category   = wp_insert_term( 'Taxonomy child', 'product_cat', array( 'parent' => $parent_category ) )['term_id'];
		$sibling_category = wp_insert_term( 'Taxonomy sibling', 'product_cat' )['term_id'];
		$tax_class_slug   = WC_Tax::create_tax_class( 'Taxonomy tax' )['slug'];

		$in_child   = WC_Helper_Product::create_simple_product( true, array( 'category_ids' => array( $child_category ) ) );
		$in_sibling = WC_Helper_Product::create_simple_product( true, array( 'category_ids' => array( $sibling_category ) ) );
		$taxed      = WC_Helper_Product::create_simple_product( true, array( 'tax_class' => $tax_class_slug ) );
		$untouched  = WC_Helper_Product::create_simple_product();

		$all        = array( $in_child->get_id(), $in_sibling->get_id(), $taxed->get_id(), $untouched->get_id() );
		$base_query = array(
			'include'  => $all,
			'per_page' => count( $all ),
			'orderby'  => 'id',
			'order'    => 'asc',
		);

		$this->assert_product_collection( array_merge( $base_query, array( 'category' => (string) $parent_category ) ), array( $in_child->get_id() ), 'Parent category descendant filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'category' => (string) $child_category ) ), array( $in_child->get_id() ), 'Child category filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'category' => (string) $sibling_category ) ), array( $in_sibling->get_id() ), 'Sibling category filtering' );
		$this->assert_product_collection( array_merge( $base_query, array( 'tax_class' => $tax_class_slug ) ), array( $taxed->get_id() ), 'Tax class filtering' );
	}

	/**
	 * Test that the `include_status` parameter correctly filters products by a single status.
	 */
	public function test_collection_filter_with_single_include_status() {
		$draft_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'   => 'Draft Product',
				'status' => ProductStatus::DRAFT,
			)
		);

		WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'   => 'Pending Product',
				'status' => ProductStatus::PENDING,
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( ProductStatus::DRAFT ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertCount( 1, $response_products );
		$this->assertEquals( $draft_product->get_id(), $response_products[0]['id'] );
		$this->assertEquals( ProductStatus::DRAFT, $response_products[0]['status'] );
	}

	/**
	 * Test that the `include_status` parameter correctly filters products by multiple statuses.
	 *
	 * @return void
	 */
	public function test_collection_filter_with_multiple_include_status() {
		WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'   => 'Draft Product',
				'status' => ProductStatus::DRAFT,
			)
		);

		WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'   => 'Pending Product',
				'status' => ProductStatus::PENDING,
			)
		);

		WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'   => 'Private Product',
				'status' => ProductStatus::PRIVATE,
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( ProductStatus::DRAFT, ProductStatus::PENDING ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertCount( 2, $response_products );

		$statuses = array_map(
			function ( $product ) {
				return $product['status'];
			},
			$response_products
		);

		$this->assertContains( ProductStatus::DRAFT, $statuses );
		$this->assertContains( ProductStatus::PENDING, $statuses );
		$this->assertNotContains( ProductStatus::PRIVATE, $statuses );
	}

	/**
	 * Test that the `include_status` parameter correctly handles invalid status values.
	 */
	public function test_collection_filter_with_invalid_include_status() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( 'invalid_status' ),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test that the `include_status` parameter with any status returns all products.
	 */
	public function test_collection_filter_with_include_status_any() {
		$all_statuses = get_post_statuses();
		foreach ( $all_statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( 'any' ),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$statuses = array_unique(
			array_map(
				function ( $product ) {
					return $product['status'];
				},
				$response_products
			)
		);
		$this->assertCount( 4, $statuses );
		$this->assertEqualsCanonicalizing(
			array_keys( $all_statuses ),
			$statuses
		);
	}

	/**
	 * Test that `exclude_status` parameter correctly excludes a single status.
	 */
	public function test_products_filter_with_single_exclude_status() {
		$all_statuses = get_post_statuses();
		foreach ( $all_statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_status' => array( ProductStatus::DRAFT ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$statuses = array_unique( array_column( $data, 'status' ) );

		$this->assertNotContains( ProductStatus::DRAFT, $statuses );
	}

	/**
	 * Test that `exclude_status` parameter correctly excludes multiple statuses.
	 */
	public function test_products_filter_with_multiple_exclude_status() {
		$all_statuses = get_post_statuses();
		foreach ( $all_statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_status' => array( ProductStatus::DRAFT, ProductStatus::PRIVATE ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$statuses = array_unique( array_column( $data, 'status' ) );

		$this->assertEqualsCanonicalizing(
			array( ProductStatus::PUBLISH, ProductStatus::PENDING ),
			$statuses
		);

		$this->assertNotContains( ProductStatus::DRAFT, $statuses );
		$this->assertNotContains( ProductStatus::PRIVATE, $statuses );
	}

	/**
	 * Test that empty `exclude_status` parameter returns all products.
	 */
	public function test_products_filter_with_empty_exclude_status() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_status' => array(),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$statuses = array_unique( array_column( $data, 'status' ) );

		$this->assertEqualsCanonicalizing(
			array_keys( get_post_statuses() ),
			$statuses
		);
	}

	/**
	 * Test that `exclude_status` parameter validation handles invalid values.
	 */
	public function test_products_filter_with_valid_invalid_exclude_status() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_status' => array( ProductStatus::DRAFT, 'invalid_status' ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
		$data = $response->get_data();
	}

	/**
	 * Test that `exclude_status` with all statuses returns empty.
	 */
	public function test_products_filter_exclude_status_with_all_statuses_returns_empty() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_status' => array_keys( $statuses ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEmpty( $response->get_data() );
	}

	/**
	 * Test that `exclude_status` parameter takes precedence over `include_status`.
	 */
	public function test_products_filter_exclude_status_precedence_over_include() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( ProductStatus::DRAFT, ProductStatus::PRIVATE ),
				'exclude_status' => array( ProductStatus::PRIVATE ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$statuses = array_unique( array_column( $response->get_data(), 'status' ) );

		$this->assertContains( ProductStatus::DRAFT, $statuses );
		$this->assertNotContains( ProductStatus::PRIVATE, $statuses );
	}

	/**
	 * Test that `exclude_status` works correctly when `include_status` is 'any'.
	 */
	public function test_products_filter_exclude_status_with_include_any() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( 'any' ),
				'exclude_status' => array( ProductStatus::PRIVATE, ProductStatus::DRAFT ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$statuses = array_unique( array_column( $response->get_data(), 'status' ) );

		$this->assertEqualsCanonicalizing(
			array( ProductStatus::PUBLISH, ProductStatus::PENDING ),
			$statuses
		);
		$this->assertNotContains( ProductStatus::PRIVATE, $statuses );
		$this->assertNotContains( ProductStatus::DRAFT, $statuses );
	}

	/**
	 * Test that `exclude_status` works correctly with specific `include_status` values.
	 */
	public function test_products_filter_exclude_status_with_specific_includes() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_status' => array( ProductStatus::DRAFT, ProductStatus::PENDING, ProductStatus::PRIVATE ),
				'exclude_status' => array( ProductStatus::PRIVATE, ProductStatus::DRAFT ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$statuses = array_unique( array_column( $response->get_data(), 'status' ) );

		$this->assertEqualsCanonicalizing( array( ProductStatus::PENDING ), $statuses );
		$this->assertNotContains( ProductStatus::PRIVATE, $statuses );
		$this->assertNotContains( ProductStatus::DRAFT, $statuses );
		$this->assertNotContains( ProductStatus::PUBLISH, $statuses );
	}

	/**
	 * Test that `exclude_status` works correctly with the 'status' parameter.
	 */
	public function test_products_filter_exclude_status_with_status_param() {
		$statuses = get_post_statuses();
		foreach ( $statuses as $status => $label ) {
			WC_Helper_Product::create_simple_product(
				true,
				array(
					'name'   => "$label Product",
					'status' => $status,
				)
			);
		}

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'status'         => ProductStatus::DRAFT,
				'exclude_status' => array( ProductStatus::DRAFT ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEmpty( $data, 'Should return no products when status is excluded' );
	}

	/**
	 * Test that the `include_types` parameter filters products by a single type.
	 */
	public function test_collection_filter_with_include_types() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_types' => array( ProductType::GROUPED ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertCount( 1, $response_products );
		$this->assertEquals( ProductType::GROUPED, $response_products[0]['type'] );
	}

	/**
	 * Test that the `include_types` parameter filters products by multiple types.
	 */
	public function test_collection_filter_with_multiple_include_types() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_types' => array( ProductType::EXTERNAL, ProductType::GROUPED ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_products = $response->get_data();
		$this->assertCount( 2, $response_products );

		$product_types = wp_list_pluck( $response_products, 'type' );
		$this->assertEqualsCanonicalizing( array( ProductType::EXTERNAL, ProductType::GROUPED ), $product_types );
	}

	/**
	 * Test that the `include_types` parameter handles invalid status values.
	 */
	public function test_collection_filter_with_invalid_include_types() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_types' => array( 'invalid_type' ),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Create one product of each parent product type for type-filter tests.
	 */
	private function create_products_for_type_filtering(): void {
		WC_Helper_Product::create_simple_product();

		$variable = new WC_Product_Variable();
		$variable->set_name( 'Variable product' );
		$variable->save();

		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Grouped product' );
		$grouped->save();

		WC_Helper_Product::create_external_product();
	}

	/**
	 * Test that `exclude_types` parameter correctly excludes a single type.
	 */
	public function test_products_filter_with_single_exclude_types() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_types' => array( ProductType::SIMPLE ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$types = array_unique( array_column( $data, 'type' ) );

		$this->assertNotContains( ProductType::SIMPLE, $types );
	}

	/**
	 * Test that `exclude_types` parameter correctly excludes multiple types.
	 */
	public function test_products_filter_with_multiple_exclude_types() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_types' => array( ProductType::SIMPLE, ProductType::GROUPED ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$types = array_unique( wp_list_pluck( $data, 'type' ) );

		$this->assertEqualsCanonicalizing(
			array( ProductType::VARIABLE, ProductType::EXTERNAL ),
			$types
		);

		$this->assertNotContains( ProductType::SIMPLE, $types );
		$this->assertNotContains( ProductType::GROUPED, $types );
	}

	/**
	 * Test that empty `exclude_types` parameter returns all products.
	 */
	public function test_products_filter_with_empty_exclude_types() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_types' => array(),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();

		$types = array_unique( wp_list_pluck( $data, 'type' ) );

		$this->assertEqualsCanonicalizing(
			array_keys( wc_get_product_types() ),
			$types
		);
	}

	/**
	 * Test that `exclude_types` parameter validation handles invalid values.
	 */
	public function test_products_filter_with_invalid_exclude_types() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_types' => array( ProductType::SIMPLE, 'invalid_type' ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test that `exclude_types` with all types returns empty result.
	 */
	public function test_products_filter_exclude_types_with_all_types_returns_empty() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'exclude_types' => array_keys( wc_get_product_types() ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEmpty( $response->get_data() );
	}

	/**
	 * Test that `exclude_types` parameter takes precedence over `include_types`.
	 */
	public function test_products_filter_exclude_types_precedence_over_include() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'include_types' => array( ProductType::SIMPLE, ProductType::GROUPED ),
				'exclude_types' => array( ProductType::GROUPED ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$types = array_unique( wp_list_pluck( $response->get_data(), 'type' ) );

		$this->assertContains( ProductType::SIMPLE, $types );
		$this->assertNotContains( ProductType::GROUPED, $types );
		$this->assertEquals( 1, count( $types ) );
	}

	/**
	 * Test that `exclude_types` works correctly with the `type` param.
	 */
	public function test_products_filter_exclude_types_with_type_param() {
		$this->create_products_for_type_filtering();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'type'          => ProductType::SIMPLE,
				'exclude_types' => array( ProductType::SIMPLE ),
			)
		);

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEmpty( $data, 'Should return no products when type is excluded' );
	}

	/**
	 * Test `downloadable` filter returns only downloadable products.
	 */
	public function test_downloadable_filter_returns_only_downloadable_products() {
		WC_Helper_Product::create_simple_product( true, array( 'downloadable' => true ) );
		WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'downloadable', true );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		foreach ( $products as $product ) {
			$this->assertTrue( $product['downloadable'] );
		}
	}

	/**
	 * Test `downloadable` filter returns only non-downloadable products when is false.
	 */
	public function test_downloadable_filter_returns_only_non_downloadable_products() {
		WC_Helper_Product::create_simple_product( true, array( 'downloadable' => true ) );
		WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'downloadable', false );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		foreach ( $products as $product ) {
			$this->assertFalse( $product['downloadable'] );
		}
	}

	/**
	 * Test invalid downloadable parameter type returns error.
	 */
	public function test_downloadable_filter_with_invalid_param() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'downloadable', 'invalid' );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Test `virtual` filter returns only virtual products.
	 */
	public function test_virtual_filter_returns_only_virtual_products() {
		WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) );
		WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'virtual', true );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		foreach ( $products as $product ) {
			$this->assertTrue( $product['virtual'] );
		}
	}

	/**
	 * Test `virtual` filter returns only non-virtual products when is false.
	 */
	public function test_virtual_filter_returns_only_non_virtual_products() {
		WC_Helper_Product::create_simple_product( true, array( 'virtual' => true ) );
		WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'virtual', false );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		foreach ( $products as $product ) {
			$this->assertFalse( $product['virtual'] );
		}
	}

	/**
	 * Test invalid virtual parameter type returns error.
	 */
	public function test_virtual_filter_with_invalid_param() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'virtual', 'invalid' );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Test the duplicate product endpoint with simple products.
	 */
	public function test_duplicate_simple_product() {
		$product    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Carrot Cake',
				'sku'  => 'carrot-cake-1',
			)
		);
		$product_id = $product->get_id();

		$request  = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product_id . '/duplicate' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertArrayHasKey( 'id', $response_data );
		$this->assertNotEquals( $product, $response_data['id'] );

		$duplicated_product = wc_get_product( $response_data['id'] );
		$this->assertEquals( $product->get_name() . ' (Copy)', $duplicated_product->get_name() );
		$this->assertEquals( ProductStatus::DRAFT, $duplicated_product->get_status() );
	}

	/**
	 * Test the duplicate product endpoint with variable products.
	 */
	public function test_duplicate_variable_product() {
		$variable_product = WC_Helper_Product::create_variation_product();
		$product_id       = $variable_product->get_id();

		$request  = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product_id . '/duplicate' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertArrayHasKey( 'id', $response_data );
		$this->assertNotEquals( $product_id, $response_data['id'] );

		$duplicated_product = wc_get_product( $response_data['id'] );
		$this->assertEquals( $variable_product->get_name() . ' (Copy)', $duplicated_product->get_name() );
		$this->assertTrue( $duplicated_product->is_type( ProductType::VARIABLE ) );
	}

	/**
	 * Test the duplicate product endpoint with extra args to also update the product.
	 */
	public function test_duplicate_product_with_extra_args() {
		$product    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Tiramisu Cake',
				'sku'  => 'tiramisu-cake-1',
			)
		);
		$product_id = $product->get_id();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product_id . '/duplicate' );
		$request->set_param( 'sku', 'new-sku' );
		$request->set_param(
			'meta_data',
			array(
				array(
					'key'   => 'test',
					'value' => 'test',
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertArrayHasKey( 'id', $response_data );
		$this->assertNotEquals( $product_id, $response_data['id'] );

		$duplicated_product = wc_get_product( $response_data['id'] );
		$this->assertEquals( 'new-sku', $duplicated_product->get_sku() );
		$this->assertEquals( 'test', $duplicated_product->get_meta( 'test', true ) );
	}

	/**
	 * @testdox Should keep an MPN sent with the duplicate request on the copy while keeping the original's MPN.
	 */
	public function test_duplicate_product_keeps_mpn_from_request() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_mpn( 'ORIGINAL-MPN' );
		$product->save();
		$product_id = $product->get_id();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product_id . '/duplicate' );
		$request->set_param( 'mpn', 'NEW-MPN' );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status(), 'The duplicate request should succeed.' );

		$response_data = $response->get_data();
		$this->assertArrayHasKey( 'id', $response_data, 'The response should include the duplicated product ID.' );

		$this->assertSame( 'NEW-MPN', wc_get_product( $response_data['id'] )->get_mpn( 'edit' ), 'The duplicated product should keep the MPN sent with the request.' );
		$this->assertSame( 'ORIGINAL-MPN', wc_get_product( $product_id )->get_mpn( 'edit' ), 'The original product should keep its MPN.' );
	}

	/**
	 * Test the duplicate product endpoint with to update product's name and stock management.
	 */
	public function test_duplicate_product_with_extra_args_name_stock_management() {
		$product    = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Blueberry Cake',
				'sku'  => 'blueberry-cake-1',
			)
		);
		$product_id = $product->get_id();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product_id . '/duplicate' );
		$request->set_param( 'name', 'new-name' );
		$request->set_param( 'manage_stock', true );
		$request->set_param( 'stock_quantity', 10 );
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$response_data = $response->get_data();
		$this->assertArrayHasKey( 'id', $response_data );
		$this->assertNotEquals( $product_id, $response_data['id'] );

		$duplicated_product = wc_get_product( $response_data['id'] );
		$this->assertEquals( 'new-name (Copy)', $duplicated_product->get_name() );
		$this->assertTrue( $duplicated_product->get_manage_stock() );
		$this->assertEquals( 10, $duplicated_product->get_stock_quantity() );
	}

	/**
	 * @testdox The product GET endpoint returns the expected Cost of Goods information for a simple product.
	 */
	public function test_cogs_values_received_for_simple_product() {
		$this->enable_cogs_feature();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_cogs_value( 12.34 );
		$product->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() ) );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();

		$expected = array(
			'values'      => array(
				array(
					'defined_value'   => 12.34,
					'effective_value' => 12.34,
				),
			),
			'total_value' => 12.34,
		);

		$this->assertEquals( $expected, $data['cost_of_goods_sold'] );
	}

	/**
	 * @testdox The product GET endpoint returns the expected Cost of Goods information for a variation.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $set_additive_flag Value of the "additive" flag to use.
	 */
	public function test_cogs_values_received_for_variation_product( bool $set_additive_flag ) {
		$this->enable_cogs_feature();

		$parent_product = WC_Helper_Product::create_variation_product();
		$parent_product->set_cogs_value( 12.34 );
		$parent_product->save();

		$variation = wc_get_product( $parent_product->get_children()[0] );
		$variation->set_cogs_value( 56.78 );
		$variation->set_cogs_value_is_additive( $set_additive_flag );
		$variation->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products/' . $variation->get_id() ) );
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();

		$expected_total_value = $set_additive_flag ? 12.34 + 56.78 : 56.78;
		$expected             = array(
			'values'                    => array(
				array(
					'defined_value'   => 56.78,
					'effective_value' => 56.78,
				),
			),
			'defined_value_is_additive' => $set_additive_flag,
			'total_value'               => $expected_total_value,
		);

		$this->assertEquals( $expected, $data['cost_of_goods_sold'] );
	}

	/**
	 * @testdox The product POST endpoint properly updates the Cost of Goods information for a product.
	 */
	public function test_set_cogs_value_for_simple_product_via_post_request() {
		$this->enable_cogs_feature();

		$product = WC_Helper_Product::create_simple_product();
		$this->assertEquals( 0, $product->get_cogs_value() );

		$request_body = array(
			'cost_of_goods_sold' => array(
				'values' => array(
					array(
						'defined_value' => 12.34,
					),
					array(
						'defined_value' => 56.78,
					),
				),
			),
		);

		$this->update_product_via_post_request( $product, $request_body );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 12.34 + 56.78, $product->get_cogs_value() );
	}

	/**
	 * @testdox The product POST endpoint properly cleans up orphaned images when product creation fails.
	 */
	public function test_create_product_with_duplicate_sku_trashed_original_cleans_up_images() {
		// The manual override is needed because of the way we dispatch the REST request.
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';
		$original_product_sku   = 'DUPLICATE_SKU_TEST_TRASHED';
		// This image `src` is used in other product API tests, using here for consistency.
		$shared_image_src = 'http://cldup.com/Dr1Bczxq4q.png';
		// The failed request below exercises upload processing; setup only needs a valid image attachment.
		$original_attachment_id = self::factory()->attachment->create(
			array(
				'file'           => WC_Unit_Tests_Bootstrap::instance()->tests_dir . '/data/Dr1Bczxq4q.png',
				'post_mime_type' => 'image/png',
			)
		);

		// 1. Create the original product with its image.
		$request_original_product = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request_original_product->set_body_params(
			array(
				'name'          => 'Original Trashed Product',
				'sku'           => $original_product_sku,
				'type'          => 'simple',
				'regular_price' => '10',
				'images'        => array(
					array(
						'id' => $original_attachment_id,
					),
				),
			)
		);
		$response_original_product = $this->server->dispatch( $request_original_product );

		$this->assertEquals( 201, $response_original_product->get_status(), 'Failed to create the initial product with an image.' );

		$original_product_data = $response_original_product->get_data();
		$original_product_id   = $original_product_data['id'];

		// 2. Move the original product to trash.
		wp_trash_post( $original_product_id );

		$attachments_before_failed_attempt = count(
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'numberposts' => -1,
				)
			)
		);

		// 3. Attempt to create a new product with the same SKU and another image.
		$create_request_for_failure = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$create_request_for_failure->set_body_params(
			array(
				'name'          => 'New Product Attempt That Fails',
				'sku'           => $original_product_sku, // Duplicate SKU.
				'type'          => 'simple',
				'regular_price' => '20',
				'images'        => array(
					array(
						'src' => $shared_image_src,
						'alt' => 'New Image To Be Cleaned Up',
					),
				),
			)
		);
		$failed_creation_response      = $this->server->dispatch( $create_request_for_failure );
		$failed_creation_response_data = $failed_creation_response->get_data();

		$this->assertEquals( 400, $failed_creation_response->get_status(), 'Product creation attempt with duplicate SKU should return HTTP 400.' );
		$this->assertEquals( 'woocommerce_rest_product_not_created', $failed_creation_response_data['code'] );

		$attachments_after_failed_attempt = count(
			get_posts(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'numberposts' => -1,
				)
			)
		);

		$this->assertEquals( $attachments_before_failed_attempt, $attachments_after_failed_attempt, 'Number of attachments should remain unchanged after the failed product creation attempt, indicating cleanup of the second image.' );
		$this->assertNotNull( get_post( $original_attachment_id ), 'Original attachment for the initially created product should still exist.' );

		wp_delete_post( $original_product_id, true );
		wp_delete_attachment( $original_attachment_id, true );
	}

	/**
	 * Test that the `search_fields` parameter works with single field.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_fields_single_field() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Blue Shirt',
				'sku'              => 'SHIRT-123',
				'global_unique_id' => '987654321',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'name' ),
				'search'        => 'Blue',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( 'Blue Shirt', $response_products[0]['name'] );
	}

	/**
	 * Test that the `search_fields` parameter works with multiple fields.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_fields_multiple_fields() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Red Scarf',
				'sku'              => 'SCARF-456',
				'global_unique_id' => '123456789',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'name', 'sku', 'global_unique_id' ),
				'search'        => 'SCARF',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( 'Red Scarf', $response_products[0]['name'] );
	}

	/**
	 * Test that the `search_fields` parameter supports cross-field matching.
	 *
	 * @return void
	 */
	public function test_products_search_supports_cross_field_matching() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Winter Scarf',
				'sku'              => 'SCARF-W-789',
				'global_unique_id' => '987654321',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'name', 'sku', 'global_unique_id' ),
				'search'        => 'Winter 987',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $test_product->get_id(), $response_products[0]['id'] );
	}

	/**
	 * Test that the `search_fields` parameter takes precedence over other search parameters.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_fields_parameter_precedence() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Blue Shirt',
				'sku'              => 'SHIRT-BLUE',
				'global_unique_id' => '111222333',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields'      => array( 'name' ),
				'search'             => 'Blue',
				'search_name_or_sku' => 'nonexistent',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( 'Blue Shirt', $response_products[0]['name'] );
	}

	/**
	 * Test that the `search_fields` parameter validates allowed fields.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_fields_invalid_field() {
		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'invalid_field' ),
				'search'        => 'test',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test that the `search_fields` parameter works with partial matching.
	 *
	 * @return void
	 */
	public function test_products_search_with_search_fields_partial_matching() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'             => 'Premium Wool Scarf',
				'sku'              => 'SCARF-W-PREMIUM',
				'global_unique_id' => '9876543210123',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'global_unique_id' ),
				'search'        => '987',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( 'Premium Wool Scarf', $response_products[0]['name'] );
	}

	/**
	 * Test that the `search_fields` parameter works with description field.
	 *
	 * @return void
	 */
	public function test_products_search_with_description_field() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'        => 'Blue Widget',
				'description' => 'A premium quality winter scarf made from wool.',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'description' ),
				'search'        => 'winter wool',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $test_product->get_id(), $response_products[0]['id'] );
	}

	/**
	 * Test that the `search_fields` parameter works with short_description field.
	 *
	 * @return void
	 */
	public function test_products_search_with_short_description_field() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'              => 'Green Gadget',
				'short_description' => 'Perfect for summer activities.',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'short_description' ),
				'search'        => 'summer activities',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $test_product->get_id(), $response_products[0]['id'] );
	}

	/**
	 * Test that the `search_fields` parameter works with mixed content fields.
	 *
	 * @return void
	 */
	public function test_products_search_with_mixed_content_fields() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name'              => 'Red Tool',
				'description'       => 'Essential tool for professionals.',
				'short_description' => 'High quality craftsmanship.',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_fields' => array( 'description', 'short_description' ),
				'search'        => 'quality professionals',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( $test_product->get_id(), $response_products[0]['id'] );
	}

	/**
	 * Test that backward compatibility is maintained with existing search parameters.
	 *
	 * @return void
	 */
	public function test_products_search_backward_compatibility() {
		$test_product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'name' => 'Classic Shirt',
				'sku'  => 'SHIRT-CLASSIC',
			)
		);

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_query_params(
			array(
				'search_name_or_sku' => 'Classic',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
		$response_products = $response->get_data();

		$this->assertEquals( 1, count( $response_products ) );
		$this->assertEquals( 'Classic Shirt', $response_products[0]['name'] );
	}

	/**
	 * Perform a REST POST request to update a product.
	 *
	 * @param WC_Product $product The product to update.
	 * @param array      $request_body Data to be sent (JSON-encoded) as the body of the request.
	 */
	private function update_product_via_post_request( WC_Product $product, array $request_body ) {
		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $request_body ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * @testdox Should sanitize external product button text.
	 */
	public function test_update_external_product_sanitizes_button_text(): void {
		$shop_manager = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		wp_set_current_user( $shop_manager );

		$product = WC_Helper_Product::create_external_product();
		$this->update_product_via_post_request(
			$product,
			array(
				'button_text' => 'Buy now<style>.hidden { display: none; }</style>',
			)
		);

		$updated_product = wc_get_product( $product->get_id() );

		$this->assertSame( 'Buy now', $updated_product->get_button_text(), 'HTML should be removed from the button text.' );

		$product->delete( true );
	}

	/**
	 * Test that batch create operations update term counts correctly.
	 *
	 * Verifies that when creating products via batch operations, the term counts
	 * are properly updated when hide out of stock is disabled.
	 */
	public function test_batch_create_updates_term_counts() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'no' );
		$term         = wp_insert_term( 'BatchTestCategory', 'product_cat' );
		$term_id      = $term['term_id'];
		$count_before = (int) get_term_meta( $term_id, 'product_count_product_cat', true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'name'         => 'Batch Product 1',
						'type'         => 'simple',
						'status'       => 'publish',
						'stock_status' => 'instock',
						'categories'   => array( array( 'id' => $term_id ) ),
					),
				),
			)
		);
		$this->server->dispatch( $request );

		$count_after = (int) get_term_meta( $term_id, 'product_count_product_cat', true );
		$this->assertEquals( $count_before + 1, $count_after, 'Batch create should update term count.' );
	}

	/**
	 * Test that batch create obeys hide out of stock setting.
	 *
	 * Verifies that when creating out of stock products via batch operations,
	 * the term counts are not increased when hide out of stock is enabled.
	 */
	public function test_batch_create_out_of_stock_obeys_hide_setting() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$term         = wp_insert_term( 'BatchTestCategory', 'product_cat' );
		$term_id      = $term['term_id'];
		$count_before = (int) get_term_meta( $term_id, 'product_count_product_cat', true );

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'name'         => 'Batch Product 2',
						'type'         => 'simple',
						'status'       => 'publish',
						'stock_status' => 'outofstock',
						'categories'   => array( array( 'id' => $term_id ) ),
					),
				),
			)
		);
		$this->server->dispatch( $request );

		$count_after = (int) get_term_meta( $term_id, 'product_count_product_cat', true );
		$this->assertEquals( $count_before, $count_after, 'Out-of-stock products should not increment count with hide setting ON.' );
	}

	/**
	 * Test that batch update of stock status affects term counts.
	 *
	 * Verifies that updating product stock status via batch operations properly
	 * decrements term counts when hide out of stock is enabled.
	 */
	public function test_batch_update_stock_status_affects_term_counts() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$term    = wp_insert_term( 'BatchTestCategory', 'product_cat' );
		$term_id = $term['term_id'];
		wp_set_object_terms( $product->get_id(), $term_id, 'product_cat' );
		update_post_meta( $product->get_id(), '_stock_status', 'instock' );

		$count_before = (int) get_term_meta( $term_id, 'product_count_product_cat', true );

		$update_request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$update_request->set_body_params(
			array(
				'update' => array(
					array(
						'id'           => $product->get_id(),
						'stock_status' => 'outofstock',
					),
				),
			)
		);
		$this->server->dispatch( $update_request );

		$count_after = (int) get_term_meta( $term_id, 'product_count_product_cat', true );
		$this->assertEquals( $count_before - 1, $count_after, 'Term count should decrease after hiding from catalog.' );
	}

	/**
	 * Test that batch update of product status affects term counts.
	 *
	 * Verifies that updating product status via batch operations properly
	 * decrements term counts when products are changed to draft status.
	 */
	public function test_batch_update_status_affects_term_counts() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$term    = wp_insert_term( 'BatchTestCategory', 'product_cat' );
		$term_id = $term['term_id'];
		wp_set_object_terms( $product->get_id(), $term_id, 'product_cat' );
		update_post_meta( $product->get_id(), '_stock_status', 'instock' );

		$count_before = (int) get_term_meta( $term_id, 'product_count_product_cat', true );

		$update_request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$update_request->set_body_params(
			array(
				'update' => array(
					array(
						'id'     => $product->get_id(),
						'status' => 'draft',
					),
				),
			)
		);
		$this->server->dispatch( $update_request );

		$count_after = (int) get_term_meta( $term_id, 'product_count_product_cat', true );
		$this->assertEquals( $count_before - 1, $count_after, 'Term count should decrease after hiding from catalog.' );
	}

	/**
	 * Test that batch delete operations update term counts.
	 *
	 * Verifies that when deleting products via batch operations, the term counts
	 * are properly decremented immediately.
	 */
	public function test_batch_delete_product_updates_term_counts() {
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$term    = wp_insert_term( 'BatchTestCategory', 'product_cat' );
		$term_id = $term['term_id'];
		wp_set_object_terms( $product->get_id(), $term_id, 'product_cat' );
		update_post_meta( $product->get_id(), '_stock_status', 'instock' );

		$count_before = (int) get_term_meta( $term_id, 'product_count_product_cat', true );

		$delete_request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$delete_request->set_body_params( array( 'delete' => array( $product->get_id() ) ) );
		$this->server->dispatch( $delete_request );

		$count_after = (int) get_term_meta( $term_id, 'product_count_product_cat', true );
		$this->assertEquals( $count_before - 1, $count_after, 'Batch delete should decrement term count immediately.' );
	}

	/**
	 * Test `pos_products_only` filter returns only POS-visible products when true.
	 */
	public function test_pos_products_only_true_returns_only_pos_visible_products() {
		$visible_product = WC_Helper_Product::create_simple_product();
		$hidden_product  = WC_Helper_Product::create_simple_product();

		// Mark the hidden product as hidden from POS.
		wp_set_object_terms( $hidden_product->get_id(), 'pos-hidden', 'pos_product_visibility' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'pos_products_only', true );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$product_ids = wp_list_pluck( $products, 'id' );
		$this->assertContains( $visible_product->get_id(), $product_ids );
		$this->assertNotContains( $hidden_product->get_id(), $product_ids );
	}

	/**
	 * Test `pos_products_only` filter returns all products when false.
	 */
	public function test_pos_products_only_false_returns_all_products() {
		$visible_product = WC_Helper_Product::create_simple_product();
		$hidden_product  = WC_Helper_Product::create_simple_product();

		// Mark the hidden product as hidden from POS.
		wp_set_object_terms( $hidden_product->get_id(), 'pos-hidden', 'pos_product_visibility' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		$request->set_param( 'pos_products_only', false );

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$product_ids = wp_list_pluck( $products, 'id' );
		$this->assertContains( $visible_product->get_id(), $product_ids );
		$this->assertContains( $hidden_product->get_id(), $product_ids );
	}

	/**
	 * Test that omitting `pos_products_only` filter returns all products regardless of visibility in POS.
	 */
	public function test_pos_products_only_omitted_returns_all_products() {
		$visible_product = WC_Helper_Product::create_simple_product();
		$hidden_product  = WC_Helper_Product::create_simple_product();

		// Mark the hidden product as hidden from POS.
		wp_set_object_terms( $hidden_product->get_id(), 'pos-hidden', 'pos_product_visibility' );

		$request = new WP_REST_Request( 'GET', '/wc/v3/products' );
		// Do not set pos_products_only parameter.

		$response = $this->server->dispatch( $request );
		$products = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$product_ids = wp_list_pluck( $products, 'id' );
		$this->assertContains( $visible_product->get_id(), $product_ids );
		$this->assertContains( $hidden_product->get_id(), $product_ids );
	}

	/**
	 * @testdox Updating a product with incomplete meta_data entries does not cause errors.
	 */
	public function test_update_meta_data_with_incomplete_entries(): void {
		$product = WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'meta_data' => $this->get_incomplete_meta_data_input() ) ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$this->assert_incomplete_meta_data_handled_correctly( wc_get_product( $product->get_id() ) );
	}

	/**
	 * @testdox Updating a product using a variation ID and a type param returns an error response instead of a fatal error.
	 */
	public function test_update_with_variation_id_and_type_returns_error_response(): void {
		$variable_product = WC_Helper_Product::create_variation_product();
		$variation_id     = $variable_product->get_children()[0];

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $variation_id );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status(), 'Variations should be handled by the variations endpoint.' );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'] );
	}

	/**
	 * @testdox Updating a product can still change its product type.
	 */
	public function test_update_can_change_product_type(): void {
		$product = WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_body_params( array( 'type' => 'variable' ) );

		$response        = $this->server->dispatch( $request );
		$updated_product = wc_get_product( $product->get_id() );

		$this->assertSame( 200, $response->get_status(), 'Valid product type changes should continue to succeed.' );
		$this->assertInstanceOf( WC_Product_Variable::class, $updated_product );
	}

	/**
	 * @testdox Product preparation allows an extension-backed product whose ID collides with a variation post.
	 */
	public function test_prepare_object_allows_extension_product_when_id_collides_with_variation_post(): void {
		$variable_product = WC_Helper_Product::create_variation_product();
		$product_id       = $variable_product->get_children()[0];

		$custom_data_store           = new class() extends WC_Product_Data_Store_CPT {
			/**
			 * Number of products read through the extension data store.
			 *
			 * @var int
			 */
			public $read_count = 0;

			/**
			 * Mark the extension-backed product as read without loading the colliding WordPress post.
			 *
			 * @param WC_Product $product Product being read.
			 */
			public function read( &$product ) {
				++$this->read_count;
				$product->set_object_read( true );
			}
		};
		$register_custom_data_store  = static function ( $data_stores ) use ( $custom_data_store ) {
			$data_stores['product-simple'] = $custom_data_store;
			return $data_stores;
		};
		$resolve_custom_product_type = static function ( $product_type, $queried_product_id ) use ( $product_id ) {
			return $product_id === $queried_product_id ? ProductType::SIMPLE : $product_type;
		};
		add_filter( 'woocommerce_data_stores', $register_custom_data_store );
		add_filter( 'woocommerce_product_type_query', $resolve_custom_product_type, 10, 2 );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product_id );
		$request->set_url_params( array( 'id' => $product_id ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$result = $this->invoke_prepare( $request, false );

		$this->assertInstanceOf( WC_Product_Simple::class, $result );
		$this->assertSame( $product_id, $result->get_id() );
		$this->assertSame( 'product_variation', get_post_type( $product_id ) );
		$this->assertSame( 1, $custom_data_store->read_count, 'Product type detection should not construct the product twice.' );
	}

	/**
	 * Invoke the protected prepare_object_for_database() on the endpoint under test.
	 *
	 * @param WP_REST_Request $request  Request object.
	 * @param bool            $creating Whether the request creates a new product.
	 * @return mixed
	 */
	private function invoke_prepare( WP_REST_Request $request, bool $creating ) {
		$prepare_method = new ReflectionMethod( $this->endpoint, 'prepare_object_for_database' );
		$prepare_method->setAccessible( true );

		return $prepare_method->invoke( $this->endpoint, $request, $creating );
	}

	/**
	 * @testdox Updating a product that no longer exists with a type param returns an error response instead of a fatal error.
	 */
	public function test_prepare_object_returns_error_when_product_deleted_with_type(): void {
		$product = WC_Helper_Product::create_simple_product();
		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_url_params( array( 'id' => $product->get_id() ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		// Simulate a concurrent deletion between the update_item() guard and preparation.
		wp_delete_post( $product->get_id(), true );

		$result = $this->invoke_prepare( $request, false );

		$this->assertWPError( $result );
		$this->assertEquals( 'woocommerce_rest_invalid_product_id', $result->get_error_code() );
	}

	/**
	 * @testdox Construction failures on the create path are rethrown instead of misreported as an invalid product ID.
	 */
	public function test_prepare_object_rethrows_create_path_store_failure(): void {
		$request = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$break_store = function ( $stores ) {
			$stores['product'] = 'WC_Nonexistent_Data_Store';
			return $stores;
		};
		add_filter( 'woocommerce_data_stores', $break_store );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid data store.' );

		$this->invoke_prepare( $request, true );
	}

	/**
	 * @testdox Duplicating a product preserves the error code of a typed data exception thrown during preparation.
	 */
	public function test_duplicate_preserves_data_exception_error_code(): void {
		$product = WC_Helper_Product::create_simple_product();

		// The route guard is served from the warm product instance cache, so the only
		// read on this route happens inside the preparation construction.
		$throw_data_exception = function ( $product_id ) use ( $product ) {
			if ( $product->get_id() === $product_id ) {
				throw new WC_Data_Exception( 'custom_duplicate_block', 'Simulated typed failure.', 409 );
			}
		};
		add_action( 'woocommerce_product_read', $throw_data_exception );

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $product->get_id() . '/duplicate' );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 409, $response->get_status(), 'A typed exception should keep its own HTTP status on the duplicate route' );
		$this->assertEquals( 'custom_duplicate_block', $response->get_data()['code'] );
	}

	/**
	 * @testdox A non-scalar type value in a batch item is rejected instead of silently rewriting the product type.
	 */
	public function test_batch_update_with_array_type_is_rejected(): void {
		$variable_product = WC_Helper_Product::create_variation_product();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'update' => array(
						array(
							'id'   => $variable_product->get_id(),
							'type' => array( 'simple' ),
							'name' => 'Renamed via array-type batch',
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'error', $data['update'][0], 'A non-scalar type must be rejected, not coerced' );
		$this->assertEquals( 'woocommerce_rest_invalid_product_type', $data['update'][0]['error']['code'] );
		$this->assertInstanceOf( WC_Product_Variable::class, wc_get_product( $variable_product->get_id() ), 'The product type must not be rewritten' );
	}

	/**
	 * @testdox Typed exceptions from extension-backed product stores are rethrown instead of becoming a 404.
	 */
	public function test_prepare_object_rethrows_typed_exception_for_extension_backed_product(): void {
		$typed_store = new class() extends WC_Product_Data_Store_CPT {
			/**
			 * Simulate an extension backend that is temporarily unavailable.
			 *
			 * @param WC_Product $product Product being read.
			 * @throws WC_Data_Exception Always, with a typed error code and status.
			 */
			public function read( &$product ) {
				throw new WC_Data_Exception( 'ext_backend_unavailable', 'Backend unavailable.', 503 );
			}
		};
		$register    = static function ( $data_stores ) use ( $typed_store ) {
			$data_stores['product-simple'] = $typed_store;
			return $data_stores;
		};
		add_filter( 'woocommerce_data_stores', $register );

		// Extension-backed product: the ID does not correspond to any WordPress post.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/999999991' );
		$request->set_url_params( array( 'id' => 999999991 ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$this->expectException( WC_Data_Exception::class );
		$this->expectExceptionMessage( 'Backend unavailable.' );

		$this->invoke_prepare( $request, false );
	}

	/**
	 * @testdox Generic exceptions from extension-backed product stores are rethrown instead of becoming a 404.
	 */
	public function test_prepare_object_rethrows_generic_exception_for_extension_backed_product(): void {
		$failing_store = new class() extends WC_Product_Data_Store_CPT {
			/**
			 * Simulate a transient failure in an extension backend that stores products outside wp_posts.
			 *
			 * @param WC_Product $product Product being read.
			 * @throws RuntimeException Always, simulating a temporary outage.
			 */
			public function read( &$product ) {
				throw new RuntimeException( 'Remote backend timeout.' );
			}
		};
		$register      = static function ( $data_stores ) use ( $failing_store ) {
			$data_stores['product-simple'] = $failing_store;
			return $data_stores;
		};
		add_filter( 'woocommerce_data_stores', $register );

		// Extension-backed product: the ID has no corresponding WordPress post.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/999999992' );
		$request->set_url_params( array( 'id' => 999999992 ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Remote backend timeout.' );

		$this->invoke_prepare( $request, false );
	}

	/**
	 * @testdox An extension store reusing the core invalid-product message is rethrown instead of becoming a 404.
	 */
	public function test_prepare_object_rethrows_extension_exception_reusing_core_message(): void {
		$mimicking_store = new class() extends WC_Product_Data_Store_CPT {
			/**
			 * Simulate an extension store that reuses the core failure message for its own failures.
			 *
			 * @param WC_Product $product Product being read.
			 * @throws RuntimeException Always, with the core store's message text.
			 */
			public function read( &$product ) {
				throw new RuntimeException( 'Invalid product.' );
			}
		};
		$register        = static function ( $data_stores ) use ( $mimicking_store ) {
			$data_stores['product-simple'] = $mimicking_store;
			return $data_stores;
		};
		add_filter( 'woocommerce_data_stores', $register );

		// Extension-backed product: the ID has no corresponding WordPress post.
		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/999999993' );
		$request->set_url_params( array( 'id' => 999999993 ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$this->expectException( RuntimeException::class );

		$this->invoke_prepare( $request, false );
	}

	/**
	 * @testdox The invalid-product error keeps one code but distinguishes variation targets in its message.
	 */
	public function test_invalid_product_id_error_distinguishes_variations_in_message(): void {
		$error_method = new ReflectionMethod( $this->endpoint, 'get_invalid_product_id_error' );
		$error_method->setAccessible( true );

		$variation_error = $error_method->invoke( $this->endpoint, true );
		$generic_error   = $error_method->invoke( $this->endpoint, false );

		$this->assertEquals( 'woocommerce_rest_invalid_product_id', $variation_error->get_error_code() );
		$this->assertEquals( 'woocommerce_rest_invalid_product_id', $generic_error->get_error_code() );
		$this->assertStringContainsString( 'variations', $variation_error->get_error_message() );
		$this->assertStringNotContainsString( 'variations', $generic_error->get_error_message() );
	}

	/**
	 * @testdox A falsy type value in a batch item preserves the stored product type instead of causing a fatal error.
	 */
	public function test_batch_update_with_falsy_type_preserves_stored_type(): void {
		$variable_product = WC_Helper_Product::create_variation_product();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'update' => array(
						array(
							'id'   => $variable_product->get_id(),
							'type' => '',
							'name' => 'Renamed via falsy-type batch',
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'error', $data['update'][0], 'A falsy type should not fail the item' );
		$this->assertEquals( 'Renamed via falsy-type batch', $data['update'][0]['name'] );
		$this->assertInstanceOf( WC_Product_Variable::class, wc_get_product( $variable_product->get_id() ), 'The stored product type must be preserved' );
	}

	/**
	 * @testdox A stored type whose class is registered only through woocommerce_product_class keeps that class.
	 */
	public function test_falsy_type_preserves_filter_registered_product_class(): void {
		$product = WC_Helper_Product::create_simple_product();

		add_filter(
			'woocommerce_product_type_query',
			static function ( $override, $product_id ) use ( $product ) {
				return $product->get_id() === $product_id ? 'acme-widget' : $override;
			},
			10,
			2
		);
		add_filter(
			'woocommerce_product_class',
			static function ( $classname, $product_type ) {
				return 'acme-widget' === $product_type ? WC_Product_Grouped::class : $classname;
			},
			10,
			2
		);

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_url_params( array( 'id' => $product->get_id() ) );
		$request->set_body_params( array( 'type' => '' ) );

		$result = $this->invoke_prepare( $request, false );

		$this->assertInstanceOf( WC_Product_Grouped::class, $result, 'The filter-registered class must win over the WC_Product_Simple fallback' );
	}

	/**
	 * @testdox A non-string stored product type falls back to a simple product instead of causing a fatal error.
	 */
	public function test_non_string_stored_product_type_does_not_fatal(): void {
		$product = WC_Helper_Product::create_simple_product();

		add_filter(
			'woocommerce_product_type_query',
			static function ( $override, $product_id ) use ( $product ) {
				return $product->get_id() === $product_id ? array( ProductType::SIMPLE ) : $override;
			},
			10,
			2
		);

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_url_params( array( 'id' => $product->get_id() ) );
		$request->set_body_params( array( 'type' => '' ) );

		$result = $this->invoke_prepare( $request, false );

		$this->assertInstanceOf( WC_Product_Simple::class, $result );
		$this->assertSame( $product->get_id(), $result->get_id() );
	}

	/**
	 * @testdox Product constructor exceptions are rethrown when the product still exists.
	 */
	public function test_prepare_object_rethrows_unexpected_constructor_exception(): void {
		$product = WC_Helper_Product::create_simple_product();
		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_url_params( array( 'id' => $product->get_id() ) );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$throw_exception = function ( $product_id ) use ( $product ) {
			if ( $product->get_id() === $product_id ) {
				throw new Exception( 'Simulated unexpected read failure.' );
			}
		};
		add_action( 'woocommerce_product_read', $throw_exception );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Simulated unexpected read failure.' );

		$this->invoke_prepare( $request, false );
	}

	/**
	 * @testdox Duplicating a product using a variation ID and a type param returns an error response instead of a fatal error.
	 */
	public function test_duplicate_with_variation_id_and_type_returns_error_response(): void {
		$variable_product = WC_Helper_Product::create_variation_product();
		$variation_id     = $variable_product->get_children()[0];

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $variation_id . '/duplicate' );
		$request->set_body_params( array( 'type' => 'simple' ) );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status(), 'Variations should be handled by the variations endpoint.' );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'] );
	}

	/**
	 * @testdox Duplicating a product using a variation ID returns the variation endpoint error instead of an empty product.
	 */
	public function test_duplicate_with_variation_id_returns_error_response(): void {
		$variable_product = WC_Helper_Product::create_variation_product();
		$variation_id     = $variable_product->get_children()[0];

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/' . $variation_id . '/duplicate' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 404, $response->get_status(), 'Duplicating a variation should return the variations endpoint error.' );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'] );
	}

	/**
	 * @testdox Batch updates continue processing valid products when a variation is rejected.
	 */
	public function test_batch_update_handles_variation_error_per_item(): void {
		$product          = WC_Helper_Product::create_simple_product();
		$variable_product = WC_Helper_Product::create_variation_product();
		$variation_id     = $variable_product->get_children()[0];

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'   => $variation_id,
						'type' => 'simple',
					),
					array(
						'id'   => $product->get_id(),
						'name' => 'Updated in batch',
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_product_id', $data['update'][0]['error']['code'] );
		$this->assertSame( 'Updated in batch', $data['update'][1]['name'] );
		$this->assertSame( 'Updated in batch', wc_get_product( $product->get_id() )->get_name() );
	}

	/**
	 * @testdox Creating a product normalizes customs values.
	 */
	public function test_create_product_normalizes_customs_values(): void {
		$request = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request->set_body_params(
			array(
				'name'                      => 'Coffee',
				'customs_commodity_code'    => '0901.21.0010',
				'customs_country_of_origin' => ' br ',
				'customs_description'       => ' Roasted  coffee ',
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status(), 'Valid customs values should create the product.' );
		$data = $response->get_data();
		$this->assertSame( '0901210010', $data['customs_commodity_code'], 'The commodity code should be stored without punctuation.' );
		$this->assertSame( 'BR', $data['customs_country_of_origin'], 'The country of origin should be trimmed and uppercased.' );
		$this->assertSame( 'Roasted coffee', $data['customs_description'], 'The customs description should have its whitespace normalized.' );
	}

	/**
	 * @testdox Product customs values honor the request context.
	 */
	public function test_product_customs_values_use_request_context(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_customs_commodity_code( '090121' );
		$product->save();
		$filter = static function () {
			return '999999';
		};
		add_filter( 'woocommerce_product_get_customs_commodity_code', $filter );

		$view = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() ) )->get_data();
		$edit = new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() );
		$edit->set_param( 'context', 'edit' );
		$edit = $this->server->dispatch( $edit )->get_data();

		$this->assertSame( '999999', $view['customs_commodity_code'], 'The view context should return the filtered value.' );
		$this->assertSame( '090121', $edit['customs_commodity_code'], 'The edit context should return the stored value.' );
	}

	/**
	 * @testdox Omitted product customs fields are preserved while null clears them.
	 */
	public function test_update_product_preserves_and_clears_customs_values(): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_customs_commodity_code( '090121' );
		$product->set_customs_country_of_origin( 'BR' );
		$product->set_customs_description( 'Coffee' );
		$product->save();
		$id = $product->get_id();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $id );
		$request->set_body_params( array( 'menu_order' => 3 ) );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'An update without customs fields should succeed.' );
		$this->assertSame( '090121', $response->get_data()['customs_commodity_code'], 'Omitted customs fields should be preserved.' );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $id );
		$request->set_body_params(
			array(
				'customs_commodity_code'    => null,
				'customs_country_of_origin' => null,
				'customs_description'       => null,
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), 'Clearing customs fields should succeed.' );
		foreach ( array( 'customs_commodity_code', 'customs_country_of_origin', 'customs_description' ) as $field ) {
			$this->assertNull( $response->get_data()[ $field ], "The $field field should be cleared." );
			$this->assertFalse( metadata_exists( 'post', $id, '_' . $field ), "The $field meta should be deleted." );
		}
	}

	/**
	 * @testdox Invalid product customs input rejects the request without saving other changes.
	 * @testWith ["customs_commodity_code", "0901A10010"]
	 * @param string $field Invalid field.
	 * @param string $value Invalid value.
	 */
	public function test_update_product_rejects_invalid_customs_values( string $field, string $value ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_menu_order( 2 );
		$product->save();
		$id = $product->get_id();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $id );
		$request->set_body_params(
			array(
				'menu_order'                => 7,
				'customs_country_of_origin' => 'BR',
				$field                      => $value,
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'Invalid customs input should return a 400 response.' );
		$this->assertSame( 'woocommerce_product_invalid_' . $field, $response->get_data()['code'], 'The error code should name the invalid field.' );
		$this->assertSame( 2, wc_get_product( $id )->get_menu_order(), 'Other product changes should not be saved.' );
		$this->assertFalse( metadata_exists( 'post', $id, '_customs_country_of_origin' ), 'Valid customs values in the same request should not be saved.' );
	}

	/**
	 * @testdox Non-string JSON customs values are rejected.
	 */
	public function test_update_product_rejects_non_string_customs_value(): void {
		$product = WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $product->get_id() );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'customs_commodity_code' => 90121000 ) ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status(), 'A numeric commodity code should be rejected.' );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], 'Schema validation should reject the non-string value.' );
		$this->assertFalse( metadata_exists( 'post', $product->get_id(), '_customs_commodity_code' ), 'A rejected commodity code should not be stored.' );
	}

	/**
	 * @testdox The featured image is returned only once when it is also part of the product gallery.
	 */
	public function test_get_product_does_not_duplicate_featured_image_in_gallery(): void {
		$image_file  = WC_Unit_Tests_Bootstrap::instance()->tests_dir . '/data/Dr1Bczxq4q.png';
		$featured_id = self::factory()->attachment->create_upload_object( $image_file );
		$gallery_id  = self::factory()->attachment->create_upload_object( $image_file );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $featured_id );
		$product->set_gallery_image_ids( array( $featured_id, $gallery_id ) );
		$product->save();

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products/' . $product->get_id() ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array( $featured_id, $gallery_id ),
			wp_list_pluck( $response->get_data()['images'], 'id' ),
			'The featured image should be listed first and only once.'
		);
	}

	/**
	 * @testdox Creating and updating a product keeps backslashes and quotes in its name and descriptions.
	 */
	public function test_create_and_update_product_keep_backslashes_in_post_fields(): void {
		$fields         = array(
			'name'              => 'Cable 1\\2" it\'s',
			'description'       => 'Path C:\\temp',
			'short_description' => 'Short C:\\temp',
		);
		$updated_fields = array(
			'name'              => 'Cable 3\\4" it\'s',
			'description'       => 'Path D:\\temp',
			'short_description' => 'Short D:\\temp',
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request->set_body_params( $fields );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assert_post_fields_keep_backslashes( $response->get_data(), $fields );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $response->get_data()['id'] );
		$request->set_body_params( $updated_fields );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_post_fields_keep_backslashes( $response->get_data(), $updated_fields );
	}

	/**
	 * Assert a product response and its stored post keep the given name and descriptions.
	 *
	 * @param array $data   Product response data.
	 * @param array $fields Expected name, description and short description.
	 */
	private function assert_post_fields_keep_backslashes( array $data, array $fields ): void {
		$post = get_post( $data['id'] );
		$this->assertSame( $fields['name'], $data['name'], 'The response name should keep its backslash and quotes.' );
		$this->assertSame( $fields['name'], $post->post_title, 'The stored name should keep its backslash and quotes.' );
		$this->assertSame( $fields['description'], $post->post_content, 'The stored description should keep its backslash.' );
		$this->assertSame( $fields['short_description'], $post->post_excerpt, 'The stored short description should keep its backslash.' );
	}

	/**
	 * @testdox Global attribute terms can be set by ID, so terms that share a name are not mixed up.
	 */
	public function test_create_product_with_attribute_term_ids(): void {
		list( $attribute, , $second_term_id ) = $this->create_attribute_with_duplicate_term_names();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request->set_body_params(
			array(
				'name'       => 'Trousers',
				'attributes' => array(
					array(
						'id'       => $attribute['attribute_id'],
						'term_ids' => array( $second_term_id ),
						'options'  => array( 'Green' ),
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 201, $response->get_status() );
		$terms = wc_get_product_terms( $response->get_data()['id'], $attribute['attribute_taxonomy'], array( 'fields' => 'slugs' ) );
		$this->assertSame( array( 'trousers-green' ), $terms );
	}

	/**
	 * @testdox An unknown attribute term ID is rejected instead of clearing the product's terms.
	 */
	public function test_create_product_with_unknown_attribute_term_id_fails(): void {
		list( $attribute ) = $this->create_attribute_with_duplicate_term_names();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products' );
		$request->set_body_params(
			array(
				'name'       => 'Trousers',
				'attributes' => array(
					array(
						'id'       => $attribute['attribute_id'],
						'term_ids' => array( PHP_INT_MAX ),
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_attribute_term_id', $response->get_data()['code'] );
	}

	/**
	 * @testdox An invalid attribute term ID is rejected instead of selecting a different term.
	 * @testWith ["negative"]
	 *           ["fractional"]
	 *           ["scalar"]
	 *           ["null"]
	 *           ["unknown_attribute"]
	 *           ["missing_attribute"]
	 *
	 * @param string $scenario Invalid term-ID payload to submit.
	 */
	public function test_batch_update_product_rejects_negative_attribute_term_id( string $scenario ): void {
		list( $attribute, $first_term_id, $second_term_id ) = $this->create_attribute_with_duplicate_term_names();
		$taxonomy = $attribute['attribute_taxonomy'];

		$product_attribute = new WC_Product_Attribute();
		$product_attribute->set_id( $attribute['attribute_id'] );
		$product_attribute->set_name( $taxonomy );
		$product_attribute->set_options( array( $second_term_id ) );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_attributes( array( $product_attribute ) );
		$product->save();

		$unknown_term = 'unknown_attribute' === $scenario ? $this->factory->term->create( array( 'taxonomy' => 'product_cat' ) ) : 0;
		$term_ids     = array(
			'negative'          => array( -$first_term_id ),
			'fractional'        => array( $first_term_id + 0.5 ),
			'scalar'            => $first_term_id,
			'null'              => null,
			'unknown_attribute' => array( $unknown_term ),
			'missing_attribute' => array( $first_term_id ),
		)[ $scenario ];

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'         => $product->get_id(),
						'attributes' => array(
							array(
								'id'       => 'unknown_attribute' === $scenario ? PHP_INT_MAX : ( 'missing_attribute' === $scenario ? 0 : $attribute['attribute_id'] ),
								'name'     => 'Color',
								'term_ids' => $term_ids,
							),
						),
					),
				),
			)
		);
		$data = $this->server->dispatch( $request )->get_data();

		$this->assertSame( 'woocommerce_rest_invalid_attribute_term_id', $data['update'][0]['error']['code'] ?? null, 'The invalid term ID should be rejected.' );
		$this->assertSame( array( $second_term_id ), wc_get_product_terms( $product->get_id(), $taxonomy, array( 'fields' => 'ids' ) ), 'The product terms should not change.' );
	}

	/**
	 * @testdox Non-array attributes are skipped while valid attributes and other batch items are saved.
	 * @testWith [null]
	 *           [false]
	 *           [42]
	 *           ["invalid"]
	 *
	 * @param mixed $invalid_attribute Non-array attribute entry.
	 */
	public function test_batch_update_skips_non_array_attribute( $invalid_attribute ): void {
		list( $attribute, $term_id, $second_term_id ) = $this->create_attribute_with_duplicate_term_names();

		$product_attribute = new WC_Product_Attribute();
		$product_attribute->set_id( $attribute['attribute_id'] );
		$product_attribute->set_name( $attribute['attribute_taxonomy'] );
		$product_attribute->set_options( array( $term_id ) );

		$before  = WC_Helper_Product::create_simple_product();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_attributes( array( $product_attribute ) );
		$product->save();
		$after = WC_Helper_Product::create_simple_product();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'   => $before->get_id(),
						'name' => 'Updated before invalid item',
					),
					array(
						'id'         => $product->get_id(),
						'name'       => 'Updated with valid attributes',
						'attributes' => array(
							$invalid_attribute,
							array(
								'id'       => $attribute['attribute_id'],
								'term_ids' => array( $second_term_id ),
							),
							array(
								'name'    => 'Probe color',
								'options' => array( 'Green' ),
							),
						),
					),
					array(
						'id'   => $after->get_id(),
						'name' => 'Updated after invalid item',
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 3, $data['update'] );
		$this->assertSame( $before->get_id(), $data['update'][0]['id'] );
		$this->assertArrayNotHasKey( 'error', $data['update'][1], 'The malformed attribute should not reject the product update.' );
		$this->assertSame( $product->get_id(), $data['update'][1]['id'] );
		$this->assertSame( array( 'Green' ), $data['update'][1]['attributes'][1]['options'] );
		$this->assertSame( $after->get_id(), $data['update'][2]['id'] );
		$this->assertSame( 'Updated before invalid item', wc_get_product( $before->get_id() )->get_name() );
		$saved_product = wc_get_product( $product->get_id() );
		$this->assertSame( 'Updated with valid attributes', $saved_product->get_name() );
		$this->assertSame( array( 'Green' ), $saved_product->get_attributes()['probe-color']->get_options(), 'The valid custom attribute should be persisted.' );
		$this->assertSame( array( $second_term_id ), wc_get_product_terms( $product->get_id(), $attribute['attribute_taxonomy'], array( 'fields' => 'ids' ) ), 'The valid global attribute term ID should be persisted.' );
		$this->assertSame( 'Updated after invalid item', wc_get_product( $after->get_id() )->get_name() );
	}

	/**
	 * @testdox Non-array attributes leave existing attributes unchanged, while an empty array clears them.
	 * @testWith [null]
	 *           [false]
	 *           [true]
	 *           [42]
	 *           ["invalid"]
	 *           [[]]
	 *
	 * @param mixed $attributes Attributes payload.
	 */
	public function test_batch_update_handles_non_array_attributes( $attributes ): void {
		$attribute = new WC_Product_Attribute();
		$attribute->set_name( 'Color' );
		$attribute->set_options( array( 'Green' ) );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_attributes( array( $attribute ) );
		$product->save();

		$request = new WP_REST_Request( 'POST', '/wc/v3/products/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'         => $product->get_id(),
						'name'       => 'Updated product',
						'attributes' => $attributes,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'error', $data['update'][0], 'The attributes payload should not reject the update.' );
		$saved_product = wc_get_product( $product->get_id() );
		$this->assertSame( 'Updated product', $saved_product->get_name(), 'Other product fields should still be updated.' );
		if ( is_array( $attributes ) ) {
			$this->assertSame( array(), $saved_product->get_attributes(), 'An empty array should still clear attributes.' );
		} else {
			$this->assertCount( 1, $saved_product->get_attributes(), 'Non-array input should preserve existing attributes.' );
			$this->assertSame( array( 'Green' ), $saved_product->get_attributes()['color']->get_options() );
		}
	}

	/**
	 * Creates a global attribute with two terms that share the name "Green" but have different slugs.
	 *
	 * @return array{0: array, 1: int, 2: int} Attribute data, first term ID, second term ID.
	 */
	private function create_attribute_with_duplicate_term_names(): array {
		$attribute = WC_Helper_Product::create_attribute( 'color', array() );
		$first     = wp_insert_term( 'Green', $attribute['attribute_taxonomy'], array( 'slug' => 'shirts-green' ) );
		$second    = wp_insert_term( 'Green', $attribute['attribute_taxonomy'], array( 'slug' => 'trousers-green' ) );

		return array( $attribute, $first['term_id'], $second['term_id'] );
	}
}
