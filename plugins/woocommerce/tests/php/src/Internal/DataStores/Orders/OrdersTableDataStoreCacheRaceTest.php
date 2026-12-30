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
	 * The object cache in place before a test swapped it.
	 *
	 * @var \WP_Object_Cache|null
	 */
	private $original_object_cache;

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
				$cache->set_in_shared_cache( WPCacheEngine::get_cache_prefix( 'orders_data' ) . 'version_' . $order_id, 'changed-by-another-request', 'orders_data' );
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

	/**
	 * Replace the object cache with one that keeps a per-request copy of the values it reads,
	 * like persistent object cache drop-ins do.
	 *
	 * @return RequestLocalObjectCache The cache now in use.
	 */
	private function use_request_local_object_cache(): RequestLocalObjectCache {
		$this->original_object_cache = $GLOBALS['wp_object_cache'];
		$cache                       = new RequestLocalObjectCache();
		$GLOBALS['wp_object_cache']  = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		return $cache;
	}
}

/**
 * Object cache that keeps a copy of each value it reads for the rest of the request, like
 * persistent object cache drop-ins. A read with $force = true goes to the shared cache.
 *
 * phpcs:disable Squiz.Classes.ClassFileName.NoMatch
 * phpcs:disable SlevomatCodingStandard.Files.TypeNameMatchesFileName.NoMatchBetweenTypeNameAndFileName
 * phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound
 */
class RequestLocalObjectCache extends \WP_Object_Cache {

	/**
	 * Values read during this request, keyed by group and key.
	 *
	 * @var array
	 */
	private $local = array();

	/**
	 * Get a value, from the request-local copy unless $force is true.
	 *
	 * @param int|string $key   The key.
	 * @param string     $group The group.
	 * @param bool       $force Whether to read from the shared cache.
	 * @param bool|null  $found Whether the key was found.
	 *
	 * @return mixed The value, or false.
	 */
	public function get( $key, $group = 'default', $force = false, &$found = null ) {
		$group = empty( $group ) ? 'default' : $group;
		if ( ! $force && isset( $this->local[ $group ] ) && array_key_exists( $key, $this->local[ $group ] ) ) {
			$found = true;
			return $this->local[ $group ][ $key ];
		}

		$value = parent::get( $key, $group, $force, $found );
		if ( $found ) {
			$this->local[ $group ][ $key ] = $value;
		}

		return $value;
	}

	/**
	 * Get several values.
	 *
	 * @param array  $keys  The keys.
	 * @param string $group The group.
	 * @param bool   $force Whether to read from the shared cache.
	 *
	 * @return array The values keyed by key, false for keys not found.
	 */
	public function get_multiple( $keys, $group = 'default', $force = false ) {
		$values = array();
		foreach ( $keys as $key ) {
			$values[ $key ] = $this->get( $key, $group, $force );
		}

		return $values;
	}

	/**
	 * Set a value in the shared cache and the request-local copy.
	 *
	 * @param int|string $key    The key.
	 * @param mixed      $data   The value.
	 * @param string     $group  The group.
	 * @param int        $expire Expiration in seconds.
	 *
	 * @return bool Whether the value was set.
	 */
	public function set( $key, $data, $group = 'default', $expire = 0 ) {
		$group                         = empty( $group ) ? 'default' : $group;
		$this->local[ $group ][ $key ] = $data;

		return parent::set( $key, $data, $group, $expire );
	}

	/**
	 * Delete a value from the shared cache and the request-local copy.
	 *
	 * @param int|string $key        The key.
	 * @param string     $group      The group.
	 * @param bool       $deprecated Unused.
	 *
	 * @return bool Whether the value was deleted.
	 */
	public function delete( $key, $group = 'default', $deprecated = false ) {
		$group = empty( $group ) ? 'default' : $group;
		unset( $this->local[ $group ][ $key ] );

		return parent::delete( $key, $group, $deprecated );
	}

	/**
	 * Set a value in the shared cache only, as another request would.
	 *
	 * @param int|string $key   The key.
	 * @param mixed      $data  The value.
	 * @param string     $group The group.
	 */
	public function set_in_shared_cache( $key, $data, string $group ): void {
		parent::set( $key, $data, $group );
	}
}
// phpcs:enable
