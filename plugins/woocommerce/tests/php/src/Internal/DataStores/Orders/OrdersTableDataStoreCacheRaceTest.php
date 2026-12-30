<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\DataStores\Orders;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta;
use Automattic\WooCommerce\RestApi\UnitTests\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Tests for HPOS data caching when an order is written while it is being read.
 *
 * A read selects the order from the database and then stores it in the cache. If a write and its
 * cache invalidation land between the two, the read must not leave its outdated copy in the cache.
 *
 * The tests run the write's invalidation from the `query` filter while the read's SELECT is about
 * to run, and change the row in the database right after the read, without invalidating the cache.
 * This puts the outdated copy in the cache in the same order as the race between two requests.
 */
class OrdersTableDataStoreCacheRaceTest extends \HposTestCase {
	use HPOSToggleTrait;

	/**
	 * Ensure permanent HPOS tables exist before per-test transactions start.
	 */
	public static function wpSetUpBeforeClass(): void {
		self::setup_cot_tables();
	}

	/**
	 * The System Under Test.
	 *
	 * @var OrdersTableDataStore
	 */
	private $sut;

	/**
	 * Whether COT was enabled before the test.
	 *
	 * @var bool
	 */
	private $cot_state;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->toggle_cot_feature_and_usage( true );
		$this->cot_state = OrderUtil::custom_orders_table_usage_is_enabled();
		update_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, 'yes' );

		$container = wc_get_container();
		$container->reset_all_resolved();
		$this->sut = $container->get( OrdersTableDataStore::class );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		$this->toggle_cot_feature_and_usage( $this->cot_state );
		$this->clean_up_cot_setup();
		delete_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION );

		parent::tearDown();
	}

	/**
	 * @testdox A read that overlaps an order write does not leave the outdated order data in the cache.
	 */
	public function test_read_overlapping_a_write_does_not_cache_outdated_order_data(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id     = $order->get_id();
		$orders_table = OrdersTableDataStore::get_orders_table_name();

		$this->sut->clear_cached_data( array( $order_id ) );

		$this->run_on_next_select(
			$orders_table,
			function () use ( $order_id ) {
				$this->sut->clear_cached_data( array( $order_id ) );
			}
		);

		$this->read_order_data( $order_id );

		// The write's database change, which the read above did not see.
		$wpdb->update( $orders_table, array( 'status' => 'wc-processing' ), array( 'id' => $order_id ) );

		$order_data = $this->read_order_data( $order_id );

		$this->assertSame( 'wc-processing', $order_data[ $order_id ]->status, 'The second read should not return the order data cached by the overlapping read.' );
	}

	/**
	 * @testdox A read that does not overlap a write still caches the order data.
	 */
	public function test_read_without_overlapping_write_caches_order_data(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id = $order->get_id();

		$this->sut->clear_cached_data( array( $order_id ) );
		$this->read_order_data( $order_id );

		$queries_before = $wpdb->num_queries;
		$order_data     = $this->read_order_data( $order_id );

		$this->assertSame( 'wc-on-hold', $order_data[ $order_id ]->status );
		$this->assertSame( $queries_before, $wpdb->num_queries, 'The second read should be served from the cache.' );
	}

	/**
	 * @testdox A read that overlaps a meta data write does not leave the outdated meta data in the cache.
	 */
	public function test_read_overlapping_a_write_does_not_cache_outdated_meta_data(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->update_meta_data( '_payment_confirmed', 'no' );
		$order->save();
		$order_id   = $order->get_id();
		$meta_table = OrdersTableDataStore::get_meta_table_name();
		$meta_store = wc_get_container()->get( OrdersTableDataStoreMeta::class );

		$meta_store->clear_cached_data( array( $order_id ) );

		$this->run_on_next_select(
			$meta_table,
			function () use ( $meta_store, $order_id ) {
				$meta_store->clear_cached_data( array( $order_id ) );
			}
		);

		$meta_store->get_meta_data_for_object_ids( array( $order_id ) );

		// The write's database change, which the read above did not see.
		$wpdb->update(
			$meta_table,
			array( 'meta_value' => 'yes' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'order_id' => $order_id,
				'meta_key' => '_payment_confirmed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			)
		);

		$meta_data = $meta_store->get_meta_data_for_object_ids( array( $order_id ) );
		$values    = wp_list_pluck( $meta_data[ $order_id ], 'meta_value', 'meta_key' );

		$this->assertSame( 'yes', $values['_payment_confirmed'], 'The second read should not return the meta data cached by the overlapping read.' );
	}

	/**
	 * Read the raw order data through the data store.
	 *
	 * @param int $order_id The order ID.
	 *
	 * @return \stdClass[] The raw order data keyed by the order ID.
	 */
	private function read_order_data( int $order_id ): array {
		$call_protected = function ( $ids ) {
			return $this->get_order_data_for_ids( $ids );
		};

		return $call_protected->call( $this->sut, array( $order_id ) );
	}

	/**
	 * Run a callback once, right before the next SELECT on the given table is sent to the database.
	 *
	 * @param string   $table    The table name.
	 * @param callable $callback The callback.
	 */
	private function run_on_next_select( string $table, callable $callback ): void {
		$filter = function ( $query ) use ( $table, $callback, &$filter ) {
			if ( 0 === stripos( ltrim( $query ), 'SELECT' ) && false !== strpos( $query, $table ) ) {
				remove_filter( 'query', $filter );
				$callback();
			}

			return $query;
		};

		add_filter( 'query', $filter );
	}
}
