<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\DataStores\Orders;

use Automattic\WooCommerce\Caching\WPCacheEngine;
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
	 * The object cache in place before a test swapped it.
	 *
	 * @var \WP_Object_Cache|null
	 */
	private $original_object_cache;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->cot_state = OrderUtil::custom_orders_table_usage_is_enabled();
		$this->toggle_cot_feature_and_usage( true );
		update_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, 'yes' );

		$container = wc_get_container();
		$container->reset_all_resolved();
		$this->sut = $container->get( OrdersTableDataStore::class );
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		if ( null !== $this->original_object_cache ) {
			$GLOBALS['wp_object_cache']  = $this->original_object_cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$this->original_object_cache = null;
		}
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
	 * @testdox A version changed by another request is detected when the cache keeps a per-request copy of values it read.
	 */
	public function test_read_detects_version_changed_by_another_request_with_request_local_cache(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id     = $order->get_id();
		$orders_table = OrdersTableDataStore::get_orders_table_name();

		$cache = $this->use_request_local_object_cache();

		// Gives the order a cache version, which the read below keeps a request-local copy of.
		$this->sut->clear_cached_data( array( $order_id ) );

		$this->run_on_next_select(
			$orders_table,
			function () use ( $cache, $order_id ) {
				// Another request bumps the version in the shared cache only.
				$cache->set_in_shared_cache( $this->get_version_key( 'orders_data', $order_id ), 'changed-by-another-request', 'orders_data' );
			}
		);

		$this->read_order_data( $order_id );

		$wpdb->update( $orders_table, array( 'status' => 'wc-processing' ), array( 'id' => $order_id ) );

		$order_data = $this->read_order_data( $order_id );

		$this->assertSame( 'wc-processing', $order_data[ $order_id ]->status, 'The version change made by another request should be seen through the request-local copy.' );
	}

	/**
	 * @testdox Clearing an order's cache also clears its meta data when the order data was not cached.
	 */
	public function test_clear_cached_data_clears_meta_data_when_order_data_is_not_cached(): void {
		$order = new \WC_Order();
		$order->update_meta_data( '_payment_confirmed', 'no' );
		$order->save();
		$order_id     = $order->get_id();
		$meta_store   = wc_get_container()->get( OrdersTableDataStoreMeta::class );
		$cache_engine = wc_get_container()->get( WPCacheEngine::class );

		$this->sut->clear_cached_data( array( $order_id ) );
		$meta_store->get_meta_data_for_object_ids( array( $order_id ) );
		$this->assertNotNull( $cache_engine->get_cached_object( (string) $order_id, 'orders_meta' ), 'Precondition: the meta data should be cached.' );
		$this->assertNull( $cache_engine->get_cached_object( (string) $order_id, 'orders_data' ), 'Precondition: the order data should not be cached.' );

		$this->sut->clear_cached_data( array( $order_id ) );

		$this->assertNull( $cache_engine->get_cached_object( (string) $order_id, 'orders_meta' ), 'The meta data cache entry should be cleared.' );
	}

	/**
	 * @testdox A list read keeps the orders that were not written and drops the one that was.
	 */
	public function test_list_read_drops_only_the_order_written_during_the_read(): void {
		global $wpdb;

		$written = new \WC_Order();
		$written->set_status( 'on-hold' );
		$written->save();
		$untouched = new \WC_Order();
		$untouched->set_status( 'on-hold' );
		$untouched->save();
		$written_id   = $written->get_id();
		$untouched_id = $untouched->get_id();
		$orders_table = OrdersTableDataStore::get_orders_table_name();
		$cache_engine = wc_get_container()->get( WPCacheEngine::class );

		$this->sut->clear_cached_data( array( $written_id, $untouched_id ) );

		$this->run_on_next_select(
			$orders_table,
			function () use ( $written_id ) {
				$this->sut->clear_cached_data( array( $written_id ) );
			}
		);

		$this->read_order_data( $written_id, $untouched_id );

		$this->assertNull( $cache_engine->get_cached_object( (string) $written_id, 'orders_data' ), 'The order written during the read should not stay cached.' );
		$this->assertNotNull( $cache_engine->get_cached_object( (string) $untouched_id, 'orders_data' ), 'The order not written during the read should stay cached.' );

		$wpdb->update( $orders_table, array( 'status' => 'wc-processing' ), array( 'id' => $written_id ) );
		$order_data = $this->read_order_data( $written_id );

		$this->assertSame( 'wc-processing', $order_data[ $written_id ]->status );
	}

	/**
	 * @testdox A meta data version changed by another request is detected when the cache keeps a per-request copy of values it read.
	 */
	public function test_meta_read_detects_version_changed_by_another_request_with_request_local_cache(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->update_meta_data( '_payment_confirmed', 'no' );
		$order->save();
		$order_id   = $order->get_id();
		$meta_table = OrdersTableDataStore::get_meta_table_name();
		$meta_store = wc_get_container()->get( OrdersTableDataStoreMeta::class );

		$cache = $this->use_request_local_object_cache();

		// Gives the meta data a cache version, which the read below keeps a request-local copy of.
		$meta_store->clear_cached_data( array( $order_id ) );

		$this->run_on_next_select(
			$meta_table,
			function () use ( $cache, $order_id ) {
				// Another request bumps the version in the shared cache only.
				$cache->set_in_shared_cache( $this->get_version_key( 'orders_meta', $order_id ), 'changed-by-another-request', 'orders_meta' );
			}
		);

		$meta_store->get_meta_data_for_object_ids( array( $order_id ) );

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

		$this->assertSame( 'yes', $values['_payment_confirmed'], 'The version change made by another request should be seen through the request-local copy.' );
	}

	/**
	 * @testdox Saving an order gives it a new cache version, so a read overlapping a real save drops its entry.
	 */
	public function test_saving_an_order_changes_its_cache_version(): void {
		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id = $order->get_id();

		$version_key = $this->get_version_key( 'orders_data', $order_id );
		$before      = wp_cache_get( $version_key, 'orders_data' );

		$order->set_status( 'processing' );
		$order->save();

		$after = wp_cache_get( $version_key, 'orders_data' );

		$this->assertNotFalse( $after, 'Saving the order should give it a cache version.' );
		$this->assertNotSame( $before, $after, 'Saving the order should change its cache version.' );
	}

	/**
	 * @testdox With HPOS data caching off, clearing an order's cache writes no cache versions.
	 */
	public function test_caching_disabled_writes_no_cache_versions(): void {
		update_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, 'no' );

		$order = new \WC_Order();
		$order->save();
		$order_id = $order->get_id();

		$this->sut->clear_cached_data( array( $order_id ) );

		$this->assertFalse( wp_cache_get( $this->get_version_key( 'orders_data', $order_id ), 'orders_data' ), 'No order data version should be written.' );
		$this->assertFalse( wp_cache_get( $this->get_version_key( 'orders_meta', $order_id ), 'orders_meta' ), 'No meta data version should be written.' );
	}

	/**
	 * @testdox A read of an order that has no cache version yet drops its entry when a write lands during the read.
	 */
	public function test_read_without_prior_version_does_not_cache_outdated_order_data(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id     = $order->get_id();
		$orders_table = OrdersTableDataStore::get_orders_table_name();

		// Most orders have no version: theirs expired or they were never written while cached.
		$this->sut->clear_cached_data( array( $order_id ) );
		$this->assertTrue( wp_cache_delete( $this->get_version_key( 'orders_data', $order_id ), 'orders_data' ), 'Precondition: the order should have had a cache version.' );

		$this->run_on_next_select(
			$orders_table,
			function () use ( $order_id ) {
				$this->sut->clear_cached_data( array( $order_id ) );
			}
		);

		$this->read_order_data( $order_id );

		$wpdb->update( $orders_table, array( 'status' => 'wc-processing' ), array( 'id' => $order_id ) );

		$order_data = $this->read_order_data( $order_id );

		$this->assertSame( 'wc-processing', $order_data[ $order_id ]->status, 'The second read should not return the order data cached by the overlapping read.' );
	}

	/**
	 * @testdox A read of an order that has no cache version and no overlapping write still caches the order data.
	 */
	public function test_read_without_version_or_overlapping_write_caches_order_data(): void {
		global $wpdb;

		$order = new \WC_Order();
		$order->set_status( 'on-hold' );
		$order->save();
		$order_id = $order->get_id();

		$this->sut->clear_cached_data( array( $order_id ) );
		$this->assertTrue( wp_cache_delete( $this->get_version_key( 'orders_data', $order_id ), 'orders_data' ), 'Precondition: the order should have had a cache version.' );
		$this->read_order_data( $order_id );

		$queries_before = $wpdb->num_queries;
		$order_data     = $this->read_order_data( $order_id );

		$this->assertSame( 'wc-on-hold', $order_data[ $order_id ]->status );
		$this->assertSame( $queries_before, $wpdb->num_queries, 'The second read should be served from the cache.' );
	}

	/**
	 * @testdox Clearing an order's cache changes its version before deleting its entries.
	 *
	 * A read that stores its entry between the two must see the new version, or it keeps an outdated entry.
	 */
	public function test_clear_cached_data_changes_version_before_deleting_entries(): void {
		$order = new \WC_Order();
		$order->save();
		$order_id = $order->get_id();

		$cache            = $this->use_request_local_object_cache();
		$data_version_key = $this->get_version_key( 'orders_data', $order_id );
		$meta_version_key = $this->get_version_key( 'orders_meta', $order_id );
		$data_entry_key   = WPCacheEngine::get_cache_prefix( 'orders_data' ) . $order_id;
		$meta_entry_key   = WPCacheEngine::get_cache_prefix( 'orders_meta' ) . $order_id;

		$cache->start_logging();
		$this->sut->clear_cached_data( array( $order_id ) );
		$log = $cache->get_log();

		$groups = array(
			'orders_data' => array( $data_version_key, $data_entry_key ),
			'orders_meta' => array( $meta_version_key, $meta_entry_key ),
		);
		foreach ( $groups as $group => $keys ) {
			$bump   = array_search( "set $group:{$keys[0]}", $log, true );
			$delete = array_search( "delete $group:{$keys[1]}", $log, true );

			$this->assertIsInt( $bump, "The $group version should change." );
			$this->assertIsInt( $delete, "The $group entry should be deleted." );
			$this->assertLessThan( $delete, $bump, "The $group version should change before the entry is deleted." );
		}
	}

	/**
	 * Get the cache key that holds the cache version of an order in a cache group.
	 *
	 * @param string $group    The cache group.
	 * @param int    $order_id The order ID.
	 *
	 * @return string The cache key, with the group prefix.
	 */
	private function get_version_key( string $group, int $order_id ): string {
		return WPCacheEngine::get_cache_prefix( $group ) . 'version_' . $order_id;
	}

	/**
	 * Read the raw order data through the data store.
	 *
	 * @param int ...$order_ids The order IDs.
	 *
	 * @return \stdClass[] The raw order data keyed by the order ID.
	 */
	private function read_order_data( int ...$order_ids ): array {
		$call_protected = function ( $ids ) {
			return $this->get_order_data_for_ids( $ids );
		};

		return $call_protected->call( $this->sut, $order_ids );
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

	/**
	 * Replace the object cache with one that keeps a per-request copy of the values it reads,
	 * like persistent object cache drop-ins do.
	 *
	 * @return \RequestLocalObjectCache The cache now in use.
	 */
	private function use_request_local_object_cache(): \RequestLocalObjectCache {
		$this->original_object_cache = $GLOBALS['wp_object_cache'];
		$cache                       = new \RequestLocalObjectCache();
		$GLOBALS['wp_object_cache']  = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return $cache;
	}
}
