<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\LocationStockRestApiHooks;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosBackorderSetting;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\POSIntegration;
use Automattic\WooCommerce\Internal\ProductFeed\Integrations\POSCatalog\ProductMapper;
use WC_Helper_Product;
use WC_REST_Unit_Test_Case;

/**
 * Tests for the location_stock field in REST responses and the POS catalog.
 */
class LocationStockRestApiHooksTest extends WC_REST_Unit_Test_Case {

	private const OLD_DATE = '2020-01-01 00:00:00';

	/**
	 * The System Under Test.
	 *
	 * @var LocationStockRestApiHooks
	 */
	private $sut;

	/**
	 * Inventory service.
	 *
	 * @var ProductInventoryService
	 */
	private $inventory;

	/**
	 * Default POS location id.
	 *
	 * @var int
	 */
	private $location_id;

	/**
	 * Create the tables outside the per-test transaction.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		wc_get_container()->get( LocationsController::class )->register();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		wc_get_container()->get( PosLocationSeeder::class )->maybe_seed();

		// The SUT remembers the POS location, which is different in each test, so use a new one.
		$this->remove_hooks( wc_get_container()->get( LocationStockRestApiHooks::class ) );
		$this->reset_container_resolutions();
		$this->sut = wc_get_container()->get( LocationStockRestApiHooks::class );
		$this->sut->register();
		$this->unregister_field();
		$this->sut->register_field();

		$this->inventory   = wc_get_container()->get( ProductInventoryService::class );
		$this->location_id = wc_get_container()->get( LocationsController::class )->get_default_location_id( LocationCapability::POS );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			$this->unregister_field();
			$this->reset_container_resolutions();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox A simple product shows its POS stock, backorders setting and low stock amount, separate from web stock.
	 */
	public function test_simple_product(): void {
		$product = $this->create_simple_product( 20 );
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 5.0 );
		$this->inventory->set_low_stock_amount( $product->get_id(), $this->location_id, 2.0 );
		$this->set_pos_backorders( $product->get_id(), false );

		$data = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();

		$this->assertSame( 20, $data['stock_quantity'], 'Top-level stock should be web stock' );
		$this->assertSame(
			array(
				array(
					'id'               => $this->location_id,
					'capabilities'     => array( LocationCapability::POS ),
					'name'             => $data['location_stock'][0]['name'],
					'quantity'         => 5,
					'stock_status'     => 'instock',
					'backorders'       => 'no',
					'low_stock_amount' => 2,
				),
			),
			$data['location_stock']
		);
	}

	/**
	 * @testdox A later response in the same request shows a POS stock change made after an earlier response.
	 */
	public function test_later_response_shows_new_stock(): void {
		$product = $this->create_simple_product( 20 );
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 5.0 );
		$this->do_rest_get_request( 'products/' . $product->get_id() );

		$this->inventory->set_stock( $product->get_id(), $this->location_id, 4.0 );
		$data = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();

		$this->assertSame( 4, $data['location_stock'][0]['quantity'] );
	}

	/**
	 * @testdox The POS stock status comes from the POS stock, not the product's stock status.
	 */
	public function test_stock_status_comes_from_pos_stock(): void {
		$product = $this->create_simple_product( 20 );

		$data = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();

		$this->assertSame( 'instock', $data['stock_status'] );
		$this->assertSame( 0, $data['location_stock'][0]['quantity'] );
		$this->assertSame( 'outofstock', $data['location_stock'][0]['stock_status'] );
		$this->assertSame( 'yes', $data['location_stock'][0]['backorders'], 'POS backorders are allowed by default' );
		$this->assertNull( $data['location_stock'][0]['low_stock_amount'] );
	}

	/**
	 * @testdox A variation with its own stock shows its own POS stock and setting.
	 */
	public function test_variation_with_own_stock(): void {
		list( $parent, , $own_stock ) = $this->create_variable_product();
		$this->inventory->set_stock( $parent->get_id(), $this->location_id, 9.0 );
		$this->inventory->set_stock( $own_stock->get_id(), $this->location_id, 3.0 );
		$this->set_pos_backorders( $own_stock->get_id(), false );

		$data = $this->do_rest_get_request( "products/{$parent->get_id()}/variations/{$own_stock->get_id()}" )->get_data();

		$this->assertSame( 3, $data['location_stock'][0]['quantity'] );
		$this->assertSame( 'no', $data['location_stock'][0]['backorders'] );
	}

	/**
	 * @testdox A variation that uses its parent's stock shows the parent's POS stock and backorders setting.
	 */
	public function test_variation_using_parent_stock(): void {
		list( $parent, $uses_parent, $own_stock ) = $this->create_variable_product();
		$this->inventory->set_stock( $parent->get_id(), $this->location_id, 9.0 );
		$this->inventory->set_stock( $uses_parent->get_id(), $this->location_id, 1.0 );
		$this->set_pos_backorders( $parent->get_id(), false );
		$this->set_pos_backorders( $own_stock->get_id(), true );

		$data = $this->do_rest_get_request( "products/{$parent->get_id()}/variations/{$uses_parent->get_id()}" )->get_data();

		$this->assertSame( 9, $data['location_stock'][0]['quantity'] );
		$this->assertSame( 'no', $data['location_stock'][0]['backorders'] );
	}

	/**
	 * @testdox A product with no POS stock count has an empty list.
	 * @testWith ["store stock management off"]
	 *           ["product stock management off"]
	 *           ["downloadable product"]
	 *           ["no POS location"]
	 *
	 * @param string $scenario Why the product has no POS stock count.
	 */
	public function test_untracked_product_has_empty_list( string $scenario ): void {
		$product = $this->create_simple_product( 5 );
		switch ( $scenario ) {
			case 'store stock management off':
				update_option( 'woocommerce_manage_stock', 'no' );
				break;
			case 'product stock management off':
				$product->set_manage_stock( false );
				$product->save();
				break;
			case 'downloadable product':
				$product->set_downloadable( true );
				$product->save();
				break;
			case 'no POS location':
				delete_option( LocationsController::DEFAULT_LOCATIONS_OPTION );
				break;
		}

		$data = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();

		$this->assertSame( array(), $data['location_stock'] );
	}

	/**
	 * @testdox A failed stock or location read gives null and logs an error, and the rest of the response is kept.
	 * @testWith ["wc_product_inventory"]
	 *           ["wc_location_capabilities"]
	 *
	 * @param string $table Table whose query fails.
	 */
	public function test_failed_read_gives_null( string $table ): void {
		global $wpdb;
		$product = $this->create_simple_product( 20 );
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 5.0 );
		$break = function ( $query ) use ( $wpdb, $table ) {
			return false !== strpos( $query, $wpdb->prefix . $table ) ? 'SELECT * FROM table_that_does_not_exist' : $query;
		};
		add_filter( 'query', $break );

		$data = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();

		remove_filter( 'query', $break );
		$this->assertArrayHasKey( 'location_stock', $data );
		$this->assertNull( $data['location_stock'] );
		$this->assertSame( 20, $data['stock_quantity'] );
	}

	/**
	 * @testdox With the feature off, responses and the schema have no location_stock.
	 */
	public function test_feature_off(): void {
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );
		$this->unregister_field();
		$this->sut->register_field();
		$product = $this->create_simple_product( 20 );

		$data   = $this->do_rest_get_request( 'products/' . $product->get_id() )->get_data();
		$schema = $this->server->dispatch( new \WP_REST_Request( 'OPTIONS', '/wc/v3/products' ) )->get_data()['schema'];

		$this->assertArrayNotHasKey( 'location_stock', $data );
		$this->assertArrayNotHasKey( 'location_stock', $schema['properties'] );
	}

	/**
	 * @testdox The schema of products and variations describes location_stock as read-only.
	 */
	public function test_schema(): void {
		foreach ( array( '/wc/v3/products', '/wc/v3/products/1/variations' ) as $route ) {
			$schema = $this->server->dispatch( new \WP_REST_Request( 'OPTIONS', $route ) )->get_data()['schema'];
			$this->assertTrue( $schema['properties']['location_stock']['readonly'], $route );
			$this->assertSame( array( 'yes', 'no' ), $schema['properties']['location_stock']['items']['properties']['backorders']['enum'], $route );
		}
	}

	/**
	 * @testdox A list reads the stock of its whole page with one query, whatever the page size.
	 */
	public function test_list_reads_stock_once_per_page(): void {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->create_simple_product( 1 );
		}
		list( $parent ) = $this->create_variable_product( 4 );

		$this->assertSame( 1, $this->count_inventory_queries( 'products', array( 'per_page' => 1 ) ) );
		$this->assertSame( 1, $this->count_inventory_queries( 'products', array( 'per_page' => 6 ) ) );
		$this->assertSame( 1, $this->count_inventory_queries( "products/{$parent->get_id()}/variations", array( 'per_page' => 5 ) ) );
		$this->assertSame(
			$this->count_location_queries( 'products', array( 'per_page' => 1 ) ),
			$this->count_location_queries( 'products', array( 'per_page' => 6 ) ),
			'Location queries should not grow with the page size'
		);
	}

	/**
	 * @testdox The field runs the same number of queries for a list, whatever the page size.
	 */
	public function test_field_adds_fixed_number_of_queries(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->create_simple_product( 1 );
		}
		list( $parent ) = $this->create_variable_product( 5 );

		foreach ( array( 'products', "products/{$parent->get_id()}/variations" ) as $route ) {
			// Two items, so that the variations page includes one that uses its parent's stock.
			$two = $this->count_added_queries( $route, 2 );
			$this->assertGreaterThan( 0, $two, $route );
			$this->assertSame( $two, $this->count_added_queries( $route, 6 ), $route );
		}
	}

	/**
	 * @testdox The stock is not read when _fields does not include location_stock.
	 */
	public function test_fields_without_location_stock_skip_reads(): void {
		$this->create_simple_product( 1 );

		$this->assertSame( 0, $this->count_inventory_queries( 'products', array( '_fields' => 'id,stock_quantity' ) ) );
		$this->assertSame( 1, $this->count_inventory_queries( 'products', array( '_fields' => 'id,location_stock' ) ) );
	}

	/**
	 * @testdox After a POS stock change, modified_after returns the changed product and variations with the new stock.
	 */
	public function test_modified_after_returns_changed_items(): void {
		$product                                  = $this->create_simple_product( 20 );
		list( $parent, $uses_parent, $own_stock ) = $this->create_variable_product();
		$other                                    = $this->create_simple_product( 20 );
		foreach ( array( $product, $parent, $uses_parent, $own_stock, $other ) as $item ) {
			$this->set_old_date( $item->get_id() );
		}

		$this->inventory->set_stock( $product->get_id(), $this->location_id, 4.0 );
		$this->inventory->set_stock( $parent->get_id(), $this->location_id, 7.0 );

		$query     = array( 'modified_after' => '2021-01-01T00:00:00' );
		$products  = $this->do_rest_get_request( 'products', $query )->get_data();
		$variation = $this->do_rest_get_request( "products/{$parent->get_id()}/variations", $query )->get_data();

		$this->assertEqualsCanonicalizing( array( $product->get_id(), $parent->get_id() ), wp_list_pluck( $products, 'id' ) );
		$this->assertSame( array( $uses_parent->get_id() ), wp_list_pluck( $variation, 'id' ) );
		$this->assertSame( 7, $variation[0]['location_stock'][0]['quantity'] );
	}

	/**
	 * @testdox The POS catalog includes location_stock without rest_api_init, and reads each batch with one query.
	 */
	public function test_catalog_includes_location_stock(): void {
		$this->unregister_field();
		list( $parent, $uses_parent ) = $this->create_variable_product( 3 );
		$simple                       = $this->create_simple_product( 1 );
		$this->inventory->set_stock( $parent->get_id(), $this->location_id, 8.0 );
		$this->inventory->set_stock( $simple->get_id(), $this->location_id, 2.0 );

		$queries = $this->count_queries_matching( 'wc_product_inventory', fn() => $this->map_catalog( null ) );
		$rows    = $this->map_catalog( null );

		$this->assertSame( 1, $queries );
		$by_id = array_column( wp_list_pluck( $rows, 'data' ), 'location_stock', 'id' );
		$this->assertSame( 8, $by_id[ $uses_parent->get_id() ][0]['quantity'] );
		$this->assertSame( 2, $by_id[ $simple->get_id() ][0]['quantity'] );
	}

	/**
	 * @testdox The POS catalog skips location_stock and its query when _product_fields does not include it.
	 */
	public function test_catalog_respects_fields(): void {
		$this->create_simple_product( 1 );

		$queries = $this->count_queries_matching( 'wc_product_inventory', fn() => $this->map_catalog( 'id,name' ) );
		$rows    = $this->map_catalog( 'id,name' );

		$this->assertSame( 0, $queries );
		$this->assertArrayNotHasKey( 'location_stock', $rows[0]['data'] );
	}

	/**
	 * Build POS catalog rows as ProductWalker does: the feed arguments filter, one product query, then the mapper.
	 *
	 * @param string|null $fields Product and variation fields, or null for all.
	 * @return array[] Mapped rows.
	 */
	private function map_catalog( ?string $fields ): array {
		$integration = wc_get_container()->get( POSIntegration::class );
		/** This filter is documented in src/Internal/ProductFeed/Feed/ProductWalker.php */
		$args   = apply_filters( 'woocommerce_product_feed_args', $integration->get_product_feed_query_args(), $integration );
		$result = wc_get_products(
			array_merge(
				$args,
				array(
					'limit'    => 100,
					'paginate' => true,
				)
			)
		);

		$mapper = new ProductMapper();
		$mapper->init();
		$mapper->set_fields( $fields );
		$mapper->set_variation_fields( $fields );
		return array_map( array( $mapper, 'map_product' ), $result->products );
	}

	/**
	 * Count the queries that LocationStockRestApiHooks runs during a REST list request, with empty caches.
	 *
	 * @param string $route    Route under /wc/v3/.
	 * @param int    $per_page Page size.
	 */
	private function count_added_queries( string $route, int $per_page ): int {
		$this->reset_location();
		wp_cache_flush();
		$count   = 0;
		$capture = function ( $query ) use ( &$count ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- Finds the queries the SUT runs.
			if ( false !== strpos( wp_debug_backtrace_summary(), 'MultiLocationInventory\\LocationStockRestApiHooks->' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$this->do_rest_get_request( $route, array( 'per_page' => $per_page ) );
		} finally {
			remove_filter( 'query', $capture );
		}
		return $count;
	}

	/**
	 * Count the stock queries of a REST GET request.
	 *
	 * @param string $route        Route under /wc/v3/.
	 * @param array  $query_params Query parameters.
	 */
	private function count_inventory_queries( string $route, array $query_params ): int {
		return $this->count_queries_matching( 'wc_product_inventory', fn() => $this->do_rest_get_request( $route, $query_params ) );
	}

	/**
	 * Count the location queries of a REST GET request.
	 *
	 * @param string $route        Route under /wc/v3/.
	 * @param array  $query_params Query parameters.
	 */
	private function count_location_queries( string $route, array $query_params ): int {
		$this->reset_location();
		return $this->count_queries_matching( 'wc_location', fn() => $this->do_rest_get_request( $route, $query_params ) );
	}

	/**
	 * Count the queries that mention a table while a callback runs.
	 *
	 * @param string   $table    Table name without the prefix.
	 * @param callable $callback Callback.
	 */
	private function count_queries_matching( string $table, callable $callback ): int {
		global $wpdb;
		$count   = 0;
		$capture = function ( $query ) use ( &$count, $wpdb, $table ) {
			if ( false !== strpos( $query, $wpdb->prefix . $table ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$callback();
		} finally {
			remove_filter( 'query', $capture );
		}
		return $count;
	}

	/**
	 * Make the SUT look the location up again, as it does at the start of each request.
	 */
	private function reset_location(): void {
		$this->remove_hooks( $this->sut );
		$this->reset_container_resolutions();
		$this->sut = wc_get_container()->get( LocationStockRestApiHooks::class );
		$this->sut->register();
		$this->sut->register_field();
	}

	/**
	 * Create a simple product that manages its stock.
	 *
	 * @param int $web_stock Web stock quantity.
	 */
	private function create_simple_product( int $web_stock ): \WC_Product {
		return WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => $web_stock,
			)
		);
	}

	/**
	 * Create a variable product that manages stock, with variations that use its stock and one with its own.
	 *
	 * @param int $variations_using_parent Number of variations that use the parent's stock.
	 * @return \WC_Product[] The parent, the first variation that uses its stock, then the variation with its own stock.
	 */
	private function create_variable_product( int $variations_using_parent = 1 ): array {
		$parent = new \WC_Product_Variable();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 10 );
		$parent->save();

		$variations = array();
		for ( $i = 0; $i < $variations_using_parent; $i++ ) {
			$variations[] = WC_Helper_Product::create_product_variation_object( $parent->get_id(), "uses-parent-$i", 5, array() );
		}
		$own_stock = WC_Helper_Product::create_product_variation_object( $parent->get_id(), 'own-stock', 5, array() );
		$own_stock->set_manage_stock( true );
		$own_stock->set_stock_quantity( 3 );
		$own_stock->save();

		return array( $parent, $variations[0], $own_stock );
	}

	/**
	 * Save the POS backorders setting of a product.
	 *
	 * @param int  $product_id Product id.
	 * @param bool $allowed    Whether POS backorders are allowed.
	 */
	private function set_pos_backorders( int $product_id, bool $allowed ): void {
		$product = wc_get_product( $product_id );
		wc_get_container()->get( PosBackorderSetting::class )->set_allowed( $product, $allowed );
		$product->save_meta_data();
	}

	/**
	 * Set a fixed modified date in the past.
	 *
	 * @param int $post_id Post id.
	 */
	private function set_old_date( int $post_id ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => self::OLD_DATE,
				'post_modified_gmt' => self::OLD_DATE,
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * Remove the hooks of an instance, so that only the SUT handles them.
	 *
	 * @param LocationStockRestApiHooks $instance Instance whose hooks to remove.
	 */
	private function remove_hooks( LocationStockRestApiHooks $instance ): void {
		remove_action( 'rest_api_init', array( $instance, 'register_field' ) );
		remove_filter( 'woocommerce_rest_product_object_query', array( $instance, 'handle_rest_object_query' ) );
		remove_filter( 'woocommerce_rest_product_variation_object_query', array( $instance, 'handle_rest_object_query' ) );
		remove_filter( 'woocommerce_rest_query_vars', array( $instance, 'handle_woocommerce_rest_query_vars' ) );
		remove_filter( 'the_posts', array( $instance, 'handle_the_posts' ) );
		remove_filter( 'woocommerce_product_feed_args', array( $instance, 'handle_woocommerce_product_feed_args' ) );
		remove_filter( 'woocommerce_product_object_query', array( $instance, 'handle_woocommerce_product_object_query' ) );
	}

	/**
	 * Remove the field, which register_rest_field() keeps in a global for the whole run.
	 */
	private function unregister_field(): void {
		global $wp_rest_additional_fields;
		unset( $wp_rest_additional_fields['product'][ LocationStockRestApiHooks::FIELD_NAME ], $wp_rest_additional_fields['product_variation'][ LocationStockRestApiHooks::FIELD_NAME ] );
	}
}
