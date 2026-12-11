<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Schedulers;

use Automattic\WooCommerce\Admin\ReportsSync;
use Automattic\WooCommerce\Internal\Admin\Schedulers\OrdersScheduler;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Taxes\DataStore as TaxesDataStore;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Analytics;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\LoggerSpyTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Unit_Test_Case;

/**
 * OrdersScheduler Test.
 *
 * @class OrdersSchedulerTest
 */
class OrdersSchedulerTest extends WC_Unit_Test_Case {
	use LoggerSpyTrait;

	/**
	 * Option holding the position a skip-existing import has claimed up to.
	 */
	private const CURSOR_OPTION = 'woocommerce_admin_import_orders_cursor';

	/**
	 * Set up the test environment.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'yes' );
	}

	/**
	 * Hook the import filter that keeps child orders out of Analytics, for the active order storage.
	 */
	private function exclude_child_orders_from_import(): void {
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			function ( $clauses, $table_alias ) {
				$clauses[] = OrderUtil::custom_orders_table_usage_is_enabled()
					? "NOT ( {$table_alias}.type = 'shop_order' AND {$table_alias}.parent_order_id <> 0 )"
					: "NOT ( {$table_alias}.post_type = 'shop_order' AND {$table_alias}.post_parent <> 0 )";
				return $clauses;
			},
			10,
			2
		);
	}

	/**
	 * Hook the import filter to add one fixed condition.
	 *
	 * @param string $condition SQL condition.
	 * @return callable The filter callback, for tests that remove it before a retry.
	 */
	private function add_import_condition( string $condition ): callable {
		$callback = function ( $clauses ) use ( $condition ) {
			$clauses[] = $condition;
			return $clauses;
		};
		add_filter( 'woocommerce_analytics_orders_import_where_clauses', $callback );

		return $callback;
	}

	/**
	 * Refund 1 of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return int Refund ID.
	 */
	private function create_refund( int $order_id ): int {
		return wc_create_refund(
			array(
				'order_id' => $order_id,
				'amount'   => 1,
			)
		)->get_id();
	}

	/**
	 * Create a completed parent order, a completed child order pointing at it, and a refund of the parent.
	 *
	 * @return int[] Parent, child and refund IDs.
	 */
	private function create_parent_child_and_refund(): array {
		$parent = \WC_Helper_Order::create_order();
		$parent->set_status( OrderStatus::COMPLETED );
		$parent->save();

		$child = \WC_Helper_Order::create_order();
		$child->set_parent_id( $parent->get_id() );
		$child->set_status( OrderStatus::COMPLETED );
		$child->save();

		return array( $parent->get_id(), $child->get_id(), $this->create_refund( $parent->get_id() ) );
	}

	/**
	 * Order and refund IDs currently in the order stats table.
	 *
	 * @return int[]
	 */
	private function get_imported_order_ids(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( "SELECT order_id FROM {$wpdb->prefix}wc_order_stats" ) );
	}

	/**
	 * Status recorded for a record in the order stats table.
	 *
	 * @param int $order_id Order or refund ID.
	 * @return string|null
	 */
	private function get_imported_status( int $order_id ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order_id ) );
	}

	/**
	 * @testdox A refund inherits the exclusion of its parent order in every import path.
	 */
	public function test_refund_of_excluded_record_is_not_imported(): void {
		list( $parent_id, $child_id, $refund_id ) = $this->create_parent_child_and_refund();
		$child_refund_id                          = $this->create_refund( $child_id );
		$this->exclude_child_orders_from_import();

		$items = OrdersScheduler::get_items( 100, 1, false, true );
		$ids   = array_map( 'intval', $items->ids );
		$this->assertSame( $items->total, count( $ids ), 'The count and the page must agree.' );
		$this->assertNotContains( $child_refund_id, $ids, 'get_items() must leave out the refund of an excluded order.' );
		$this->assertContains( $refund_id, $ids, 'A refund of a kept order is still imported.' );
		$this->assertTrue( OrdersScheduler::is_excluded_from_import( $child_refund_id ), 'The per-record check must exclude the refund too.' );

		OrdersScheduler::import( $child_refund_id );
		$this->assertSame( -1, OrdersStatsDataStore::update( wc_get_order( $child_refund_id ) ), 'The stats data store must skip the refund.' );
		OrdersScheduler::process_pending_batch( '2000-01-01 00:00:00', 0 );

		$imported = $this->get_imported_order_ids();
		$this->assertNotContains( $child_refund_id, $imported, 'No import path may write the refund of an excluded order.' );
		$this->assertNotContains( $child_id, $imported, 'The excluded order stays out.' );
		$this->assertContains( $parent_id, $imported, 'The scheduled batch imports the kept order.' );
		$this->assertContains( $refund_id, $imported, 'The scheduled batch imports the refund of the kept order.' );
	}

	/**
	 * @testdox A refund is excluded along with an order whose conditions come out NULL.
	 */
	public function test_refund_of_order_with_null_condition_is_excluded(): void {
		$order     = \WC_Helper_Order::create_order();
		$refund_id = $this->create_refund( $order->get_id() );
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			function ( $clauses, $table_alias ) {
				// NULL for orders and true for refunds, like a comparison against an empty nullable column.
				$column    = OrderUtil::custom_orders_table_usage_is_enabled() ? 'type' : 'post_type';
				$clauses[] = "IF( {$table_alias}.{$column} = 'shop_order', NULL, 1 )";
				return $clauses;
			},
			10,
			2
		);

		$this->assertTrue( OrdersScheduler::is_excluded_from_import( $order->get_id() ), 'A NULL condition excludes the order.' );
		$this->assertTrue( OrdersScheduler::is_excluded_from_import( $refund_id ), 'The refund inherits the exclusion of its order.' );
		$this->assertNotContains( $refund_id, array_map( 'intval', OrdersScheduler::get_items( 100, 1, false, true )->ids ), 'get_items() agrees with the per-record check.' );
	}

	/**
	 * @testdox A "skip existing" import that pages one record at a time finishes with excluded refunds present.
	 */
	public function test_skip_existing_import_finishes_with_excluded_refunds(): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		$this->create_refund( $child_id );
		$this->exclude_child_orders_from_import();

		// Read page 1 every round, so a counted record that never lands would come back every round.
		$rounds = 0;
		do {
			$items = OrdersScheduler::get_items( 1, 1, false, true );
			foreach ( $items->ids as $id ) {
				OrdersScheduler::import( (int) $id );
			}
			++$rounds;
		} while ( $items->ids && $rounds < 10 );

		$this->assertSame( 0, OrdersScheduler::get_items( 1, 1, false, true )->total, 'Every counted record was imported.' );
	}

	/**
	 * @testdox A record imported before a condition excluded it keeps syncing through the scheduled batch.
	 */
	public function test_record_imported_before_exclusion_keeps_syncing(): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		OrdersScheduler::import( $child_id );
		$this->assertSame( OrderInternalStatus::COMPLETED, $this->get_imported_status( $child_id ), 'The child is imported before the condition exists.' );
		$this->exclude_child_orders_from_import();

		$child = wc_get_order( $child_id );
		$child->set_status( OrderStatus::CANCELLED );
		$child->save();
		OrdersScheduler::process_pending_batch( '2000-01-01 00:00:00', 0 );

		$this->assertFalse( OrdersScheduler::is_excluded_from_import( $child_id ), 'A record Analytics holds is never excluded.' );
		$this->assertSame( OrderInternalStatus::CANCELLED, $this->get_imported_status( $child_id ), 'The status change reaches the held stats row.' );
	}

	/**
	 * @testdox A new refund of an excluded order that Analytics holds is imported, so its sale is not overstated.
	 */
	public function test_new_refund_of_held_excluded_record_is_imported(): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		OrdersScheduler::import( $child_id );
		$this->exclude_child_orders_from_import();

		$child_refund_id = $this->create_refund( $child_id );

		$this->assertFalse( OrdersScheduler::is_excluded_from_import( $child_refund_id ), 'A refund of a held order is not excluded.' );
		$this->assertContains( $child_refund_id, array_map( 'intval', OrdersScheduler::get_items( 100, 1, false, true )->ids ), 'get_items() counts it.' );

		OrdersScheduler::import( $child_refund_id );

		$this->assertContains( $child_refund_id, $this->get_imported_order_ids(), 'import() writes the new refund of the held order.' );
	}

	/**
	 * @testdox A record with no row in the orders table is not excluded.
	 */
	public function test_is_excluded_from_import_ignores_missing_record(): void {
		$this->add_import_condition( '0' );

		$this->assertFalse( OrdersScheduler::is_excluded_from_import( 999999999 ), 'With no row to evaluate, the conditions cannot exclude the record.' );
	}

	/**
	 * @testdox get_items() logs the error when the import conditions make the count query fail.
	 */
	public function test_get_items_logs_failed_count_query(): void {
		global $wpdb;
		$this->create_parent_child_and_refund();
		$this->add_import_condition( 'no_such_column_for_this_test = 1' );

		$suppress = $wpdb->suppress_errors();
		$items    = OrdersScheduler::get_items( 100, 1, false, true );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 0, $items->total, 'A failed count reads as nothing to import.' );
		$this->assertSame( array(), $items->ids );
		$this->assertLogged( 'error', 'Could not count the orders to import' );
		$this->assertCount( 1, $this->get_logs_by_level( 'error' ), 'Only the failed count is logged, not the page query it skipped.' );
	}

	/**
	 * @testdox get_items() applies the import conditions filter to both the count and the IDs.
	 */
	public function test_get_items_honors_import_where_clauses_filter(): void {
		list( $parent_id, $child_id, $refund_id ) = $this->create_parent_child_and_refund();

		$unfiltered = OrdersScheduler::get_items( 100, 1, false, true );
		$this->exclude_child_orders_from_import();
		$filtered = OrdersScheduler::get_items( 100, 1, false, true );

		$unfiltered_ids = array_map( 'intval', $unfiltered->ids );
		$filtered_ids   = array_map( 'intval', $filtered->ids );

		$this->assertContains( $child_id, $unfiltered_ids, 'Without the filter the child order is imported as before.' );
		$this->assertSame( $unfiltered->total - 1, $filtered->total, 'The count drops by the excluded child order.' );
		$this->assertNotContains( $child_id, $filtered_ids );
		$this->assertContains( $parent_id, $filtered_ids );
		$this->assertContains( $refund_id, $filtered_ids, 'A refund keeps its order in the parent column and must survive a child-order condition.' );
	}

	/**
	 * @testdox import() skips a record the import conditions filter excludes and imports the rest.
	 */
	public function test_import_skips_record_excluded_by_import_where_clauses_filter(): void {
		list( $parent_id, $child_id, $refund_id ) = $this->create_parent_child_and_refund();
		$this->exclude_child_orders_from_import();

		OrdersScheduler::import( $child_id );
		OrdersScheduler::import( $parent_id );

		$imported = $this->get_imported_order_ids();
		$this->assertNotContains( $child_id, $imported, 'The excluded child order is not imported.' );
		$this->assertContains( $parent_id, $imported, 'The kept parent order is imported.' );
		$this->assertContains( $refund_id, $imported, 'Importing the parent also syncs its refund.' );
	}

	/**
	 * @testdox The scheduled import batch skips a record the import conditions filter excludes.
	 */
	public function test_process_pending_batch_skips_excluded_record(): void {
		list( $parent_id, $child_id ) = $this->create_parent_child_and_refund();
		$this->exclude_child_orders_from_import();

		OrdersScheduler::process_pending_batch( '2000-01-01 00:00:00', 0 );

		$imported = $this->get_imported_order_ids();
		$this->assertContains( $parent_id, $imported );
		$this->assertNotContains( $child_id, $imported );
	}

	/**
	 * @testdox The stats data store refuses a record the import conditions filter excludes.
	 */
	public function test_stats_data_store_update_skips_excluded_record(): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		$this->exclude_child_orders_from_import();

		$result = OrdersStatsDataStore::update( wc_get_order( $child_id ) );

		$this->assertSame( -1, $result, 'update() reports an excluded record as skipped (-1), not failed.' );
		$this->assertNotContains( $child_id, $this->get_imported_order_ids() );
	}

	/**
	 * @testdox An excluded record is dropped from the failed imports list instead of being retried forever.
	 */
	public function test_import_clears_failed_entry_for_excluded_record(): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		OrdersScheduler::record_failed_order_import( $child_id );
		$this->exclude_child_orders_from_import();

		OrdersScheduler::import( $child_id );

		$this->assertNotContains( $child_id, OrdersScheduler::get_failed_order_imports()['ids'] );
	}

	/**
	 * @testdox A filter return that is not an array of strings is ignored.
	 * @testWith [false]
	 *           [[42, "  ", null]]
	 *
	 * @param mixed $invalid_return Value the filter returns.
	 */
	public function test_import_where_clauses_filter_ignores_invalid_return( $invalid_return ): void {
		list( , $child_id ) = $this->create_parent_child_and_refund();
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			function () use ( $invalid_return ) {
				return $invalid_return;
			}
		);

		$this->assertContains( $child_id, array_map( 'intval', OrdersScheduler::get_items( 100, 1, false, true )->ids ), 'get_items() ignores the return.' );
		$this->assertFalse( OrdersScheduler::is_excluded_from_import( $child_id ), 'The per-record check ignores the return.' );
	}

	/**
	 * @testdox A '0' condition excludes every record instead of being dropped as empty.
	 */
	public function test_import_where_clauses_filter_keeps_zero_condition(): void {
		list( $parent_id ) = $this->create_parent_child_and_refund();
		$this->add_import_condition( '0' );

		$items = OrdersScheduler::get_items( 100, 1, false, true );

		$this->assertSame( 0, $items->total, 'get_items() must count nothing.' );
		$this->assertSame( array(), $items->ids );
		$this->assertTrue( OrdersScheduler::is_excluded_from_import( $parent_id ), 'The per-record check must exclude too.' );
	}

	/**
	 * @testdox A condition with a literal percent sign, such as a LIKE pattern, survives the prepared queries.
	 */
	public function test_import_where_clauses_filter_allows_like_patterns(): void {
		list( $parent_id, $child_id, $refund_id ) = $this->create_parent_child_and_refund();
		add_filter(
			'woocommerce_analytics_orders_import_where_clauses',
			function ( $clauses, $table_alias ) {
				$column    = OrderUtil::custom_orders_table_usage_is_enabled() ? 'type' : 'post_type';
				$clauses[] = "{$table_alias}.{$column} NOT LIKE '%shop_order_refund'"; // Starts with %s, which prepare() would read as a placeholder.
				return $clauses;
			},
			10,
			2
		);

		$items = OrdersScheduler::get_items( 100, 1, false, true );

		$ids = array_map( 'intval', $items->ids );
		$this->assertSame( $items->total, count( $ids ), 'The count and the page must agree.' );
		$this->assertContains( $parent_id, $ids );
		$this->assertContains( $child_id, $ids );
		$this->assertNotContains( $refund_id, $ids, 'The LIKE condition excludes refunds in the prepared page query.' );
		$this->assertTrue( OrdersScheduler::is_excluded_from_import( $refund_id ), 'The LIKE condition excludes refunds in the prepared probe.' );
		$this->assertFalse( OrdersScheduler::is_excluded_from_import( $parent_id ) );

		OrdersScheduler::process_pending_batch( '2000-01-01 00:00:00', 0 );
		$imported = $this->get_imported_order_ids();
		$this->assertContains( $parent_id, $imported, 'The prepared cursor query keeps the parent.' );
		$this->assertNotContains( $refund_id, $imported, 'The prepared cursor query applies the LIKE condition.' );
	}

	/**
	 * @testdox A failing exclusion check logs the error, imports nothing and keeps the record on the failed list.
	 */
	public function test_failed_exclusion_check_skips_import_and_keeps_record_for_retry(): void {
		global $wpdb;
		list( , $child_id ) = $this->create_parent_child_and_refund();
		$callback           = $this->add_import_condition( 'no_such_column_for_this_test = 1' );

		$suppress = $wpdb->suppress_errors();
		$excluded = OrdersScheduler::is_excluded_from_import( $child_id );
		OrdersScheduler::import( $child_id );
		$updated = OrdersStatsDataStore::update( wc_get_order( $child_id ) );
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'woocommerce_analytics_orders_import_where_clauses', $callback );

		$this->assertNull( $excluded, 'A failed check is neither an exclusion nor a pass.' );
		$this->assertLogged( 'error', "Could not check whether record #{$child_id} is excluded from the import" );
		$this->assertFalse( $updated, 'The stats data store reports a failed sync and writes nothing.' );
		$this->assertNotContains( $child_id, $this->get_imported_order_ids() );
		$this->assertContains( $child_id, OrdersScheduler::get_failed_order_imports()['ids'], 'The record stays on the list Analytics settings retries.' );

		// Once the condition is fixed, the retry imports the record.
		OrdersScheduler::import( $child_id );
		$this->assertContains( $child_id, $this->get_imported_order_ids() );
		$this->assertNotContains( $child_id, OrdersScheduler::get_failed_order_imports()['ids'] );
	}

	/**
	 * @testdox The scheduled batch leaves the cursor unchanged when the import conditions make the query fail.
	 */
	public function test_process_pending_batch_keeps_cursor_when_filtered_query_fails(): void {
		global $wpdb;
		list( $parent_id ) = $this->create_parent_child_and_refund();
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION, 0, false );
		$callback = $this->add_import_condition( 'no_such_column_for_this_test = 1' );

		$suppress = $wpdb->suppress_errors();
		OrdersScheduler::process_pending_batch();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'woocommerce_analytics_orders_import_where_clauses', $callback );

		$this->assertSame( '2000-01-01 00:00:00', get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ), 'The cursor must not move past orders the failed query never returned.' );
		$this->assertNotContains( $parent_id, $this->get_imported_order_ids() );

		// Once the condition is gone, the same cursor picks the orders up.
		OrdersScheduler::process_pending_batch();
		$this->assertContains( $parent_id, $this->get_imported_order_ids() );
	}

	/**
	 * Test that batch processor is scheduled when called.
	 */
	public function test_batch_processor_scheduled() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		OrdersScheduler::schedule_recurring_batch_processor();

		// Verify the recurring action is scheduled.
		$this->assertTrue(
			$this->is_batch_processor_scheduled(),
			'Batch processor should be scheduled'
		);
	}

	/**
	 * Test that batch processor is not scheduled twice.
	 */
	public function test_batch_processor_not_scheduled_twice() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );

		// Schedule first time.
		OrdersScheduler::schedule_recurring_batch_processor();
		// Try to schedule again.
		OrdersScheduler::schedule_recurring_batch_processor();

		// Verify it's still the same scheduled time (not rescheduled).
		$second_scheduled = as_get_scheduled_actions(
			array(
				'hook'     => $action_hook,
				'args'     => array(),
				'group'    => OrdersScheduler::$group,
				'status'   => 'pending',
				'per_page' => 1,
			),
			ARRAY_A
		);
		$this->assertCount( 1, $second_scheduled, 'Batch processor should be scheduled once' );
	}

	/**
	 * Test that import interval filter is applied.
	 */
	public function test_import_interval_filter_is_applied() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		$custom_interval = 6 * HOUR_IN_SECONDS;
		$filter_called   = false;
		add_filter(
			'woocommerce_analytics_import_interval',
			function () use ( $custom_interval, &$filter_called ) {
				$filter_called = true;
				return $custom_interval;
			}
		);

		// This will trigger the filter.
		OrdersScheduler::schedule_recurring_batch_processor();

		// Verify filter was applied.
		$this->assertTrue(
			$filter_called,
			'Import interval filter should be applied when scheduling batch processor'
		);
	}

	/**
	 * Filter values that cannot be used as an import interval.
	 *
	 * @return array[]
	 */
	public function invalid_import_interval_provider(): array {
		return array(
			'null'               => array( null ),
			'non-numeric string' => array( 'abc' ),
			'zero'               => array( 0 ),
			'negative'           => array( -5 ),
			'below one second'   => array( 0.5 ),
			'infinite'           => array( INF ),
		);
	}

	/**
	 * Test that an invalid import interval from the filter falls back to the 12 hour default.
	 *
	 * @dataProvider invalid_import_interval_provider
	 *
	 * @param mixed $value The filter return value.
	 */
	public function test_invalid_import_interval_falls_back_to_default( $value ) {
		$this->clear_scheduled_batch_processor();
		$this->setExpectedIncorrectUsage( OrdersScheduler::class . '::get_import_interval' );

		$filter = fn() => $value;
		add_filter( 'woocommerce_analytics_import_interval', $filter );

		$interval = OrdersScheduler::get_import_interval();
		OrdersScheduler::schedule_recurring_batch_processor();

		remove_filter( 'woocommerce_analytics_import_interval', $filter );

		$this->assertSame( 12 * HOUR_IN_SECONDS, $interval, 'An invalid import interval should fall back to 12 hours' );
		$this->assertTrue(
			$this->is_batch_processor_scheduled(),
			'An invalid import interval should still schedule the batch processor'
		);
	}

	/**
	 * Test that a numeric string from the filter is returned as an integer.
	 */
	public function test_numeric_string_import_interval_is_cast_to_int() {
		$filter = fn() => '3600';
		add_filter( 'woocommerce_analytics_import_interval', $filter );

		$interval = OrdersScheduler::get_import_interval();

		remove_filter( 'woocommerce_analytics_import_interval', $filter );

		$this->assertSame( 3600, $interval );
	}

	/**
	 * Test that handle_scheduled_import_option_change unschedules batch processor when switching to immediate import.
	 */
	public function test_handle_scheduled_import_option_change_unschedules_batch_when_disabling_scheduled() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		// Schedule the batch processor first.
		OrdersScheduler::schedule_recurring_batch_processor();
		$this->assertTrue(
			$this->is_batch_processor_scheduled(),
			'Batch processor should be scheduled initially'
		);

		// Switch from scheduled import ('yes') to immediate import ('no').
		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );

		// Verify the batch processor is unscheduled.
		$this->assertFalse(
			$this->is_batch_processor_scheduled(),
			'Batch processor should be unscheduled when switching to immediate import'
		);
	}

	/**
	 * Test that handle_scheduled_import_option_change schedules batch processor when switching to scheduled import.
	 */
	public function test_handle_scheduled_import_option_change_schedules_batch_when_enabling_scheduled() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		// Switch from immediate import ('no') to scheduled import ('yes').
		OrdersScheduler::handle_scheduled_import_option_change( 'no', 'yes' );

		// Verify the batch processor is scheduled.
		$this->assertTrue(
			$this->is_batch_processor_scheduled(),
			'Batch processor should be scheduled when switching from immediate import to scheduled import'
		);

		// Verify the last processed date is set to approximately 1 minute ago.
		$last_date = get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION );
		$this->assertNotFalse(
			$last_date,
			'Last processed date should be set when switching to scheduled import'
		);

		$expected_timestamp = time() - MINUTE_IN_SECONDS;
		$actual_timestamp   = strtotime( $last_date );

		$this->assertEqualsWithDelta(
			$expected_timestamp,
			$actual_timestamp,
			5,
			'Last processed date should be approximately 1 minute ago'
		);

		// Verify the last processed order ID is reset to 0.
		$last_id = get_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION );
		$this->assertEquals(
			0,
			$last_id,
			'Last processed order ID should be reset to 0'
		);
	}

	/**
	 * @testdox Switching back to scheduled import while the catch-up batch is pending still schedules the recurring import.
	 */
	public function test_switching_back_to_scheduled_while_catchup_batch_is_pending_schedules_recurring_import(): void {
		$this->clear_scheduled_batch_processor();
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );

		OrdersScheduler::schedule_recurring_batch_processor();
		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
		$this->assertCount( 1, $this->get_pending_one_off_batches(), 'The catch-up batch should still be pending when switching back' );

		OrdersScheduler::handle_scheduled_import_option_change( 'no', 'yes' );

		$this->assertTrue(
			$this->is_batch_processor_scheduled(),
			'The recurring import should be scheduled even though the catch-up batch is pending'
		);
		$this->assertEqualsWithDelta(
			time() + OrdersScheduler::get_import_interval(),
			as_next_scheduled_action( $action_hook, array(), OrdersScheduler::$group ),
			5,
			'The recurring import should first run one interval later, after the catch-up batch'
		);
	}

	/**
	 * @testdox Switching back to scheduled import while the catch-up batch is pending imports each order once.
	 */
	public function test_switching_back_to_scheduled_while_catchup_batch_is_pending_imports_each_order_once(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		// Importing commits outside the test transaction, so batch actions from other tests can still be pending.
		\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		add_filter(
			'woocommerce_analytics_regenerate_batch_size',
			function ( $size, $name, $action ) {
				unset( $name );
				return 'process_pending_batch' === $action ? 2 : $size;
			},
			10,
			3
		);
		$import_counts = array();
		add_action(
			'woocommerce_order_scheduler_after_import_order',
			function ( $order_id ) use ( &$import_counts ) {
				$import_counts[ $order_id ] = ( $import_counts[ $order_id ] ?? 0 ) + 1;
			}
		);

		try {
			OrdersScheduler::schedule_recurring_batch_processor();
			OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
			OrdersScheduler::handle_scheduled_import_option_change( 'no', 'yes' );
			$order_ids = array();
			for ( $i = 0; $i < 5; $i++ ) {
				$order_ids[] = wc_create_order()->get_id();
			}
			as_unschedule_all_actions( OrdersScheduler::get_action( 'import' ), null, OrdersScheduler::$group );
			$import_counts = array();

			$this->run_due_actions( $action_hook, time() + 10 );

			foreach ( $order_ids as $order_id ) {
				$this->assertSame( 1, $import_counts[ $order_id ] ?? 0, "Order {$order_id} should be imported exactly once" );
			}
		} finally {
			\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		}
	}

	/**
	 * @testdox Switching back to scheduled import while the catch-up batch is running imports each order once.
	 */
	public function test_switching_back_to_scheduled_while_catchup_batch_is_running_imports_each_order_once(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		add_filter(
			'woocommerce_analytics_regenerate_batch_size',
			function ( $size, $name, $action ) {
				unset( $name );
				return 'process_pending_batch' === $action ? 2 : $size;
			},
			10,
			3
		);
		$import_counts = array();
		add_action(
			'woocommerce_order_scheduler_after_import_order',
			function ( $order_id ) use ( &$import_counts ) {
				$import_counts[ $order_id ] = ( $import_counts[ $order_id ] ?? 0 ) + 1;
				if ( 1 === array_sum( $import_counts ) ) {
					OrdersScheduler::handle_scheduled_import_option_change( 'no', 'yes' );
				}
			}
		);

		try {
			OrdersScheduler::schedule_recurring_batch_processor();
			OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
			$order_ids = array();
			for ( $i = 0; $i < 5; $i++ ) {
				$order_ids[] = wc_create_order()->get_id();
			}
			as_unschedule_all_actions( OrdersScheduler::get_action( 'import' ), null, OrdersScheduler::$group );
			$import_counts = array();

			$this->run_due_actions( $action_hook, time() + 10 );

			foreach ( $order_ids as $order_id ) {
				$this->assertSame( 1, $import_counts[ $order_id ] ?? 0, "Order {$order_id} should be imported exactly once" );
			}
			$this->assertTrue( as_has_scheduled_action( $action_hook, array(), OrdersScheduler::$group ), 'The recurring import should still be scheduled after switching back' );
		} finally {
			\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		}
	}

	/**
	 * Run pending actions for a hook in Action Scheduler's order, including the ones they queue, until none is due.
	 *
	 * @param string $hook Action hook.
	 * @param int    $now  Timestamp treated as the current time.
	 */
	private function run_due_actions( string $hook, int $now ): void {
		for ( $guard = 0; $guard < 50; $guard++ ) {
			$ids = as_get_scheduled_actions(
				array(
					'hook'         => $hook,
					'group'        => OrdersScheduler::$group,
					'status'       => \ActionScheduler_Store::STATUS_PENDING,
					'date'         => gmdate( 'Y-m-d H:i:s', $now ),
					'date_compare' => '<=',
					'orderby'      => 'date',
					'order'        => 'ASC',
					'per_page'     => 1,
				),
				'ids'
			);
			if ( empty( $ids ) ) {
				return;
			}
			\ActionScheduler::runner()->process_action( (int) reset( $ids ), 'PHPUnit' );
		}
		$this->fail( 'Batch actions kept queueing more actions' );
	}

	/**
	 * @testdox The catch-up batch imports orders changed before the switch, even when switching back to scheduled resets the cursor first.
	 */
	public function test_catchup_batch_imports_orders_changed_before_a_quick_switch_back(): void {
		global $wpdb;
		$this->clear_scheduled_batch_processor();
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION, 0, false );

		$order = \WC_Helper_Order::create_order();
		$order->save();
		$changed_at = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( "{$wpdb->prefix}wc_orders", array( 'date_updated_gmt' => $changed_at ), array( 'id' => $order->get_id() ) );
		} else {
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $changed_at ), array( 'ID' => $order->get_id() ) );
		}
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );

		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
		OrdersScheduler::handle_scheduled_import_option_change( 'no', 'yes' );

		$catch_up = $this->get_pending_one_off_batches();
		$this->assertCount( 1, $catch_up, 'The catch-up batch should still be pending when switching back' );

		OrdersScheduler::process_pending_batch( ...reset( $catch_up )->get_args() );

		$this->assertContains( $order->get_id(), $this->get_imported_order_ids() );
	}

	/**
	 * @testdox The catch-up batch imports orders changed before the switch even while an order import is queued.
	 */
	public function test_catchup_batch_imports_orders_while_an_order_import_is_queued(): void {
		global $wpdb;
		$this->clear_scheduled_batch_processor();
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION, 0, false );
		$order = \WC_Helper_Order::create_order();
		$order->save();
		$wpdb->delete( "{$wpdb->prefix}wc_order_stats", array( 'order_id' => $order->get_id() ) );

		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
		as_schedule_single_action( time() + 5, OrdersScheduler::get_action( 'import' ), array( 123 ), OrdersScheduler::$group );

		\ActionScheduler::runner()->process_action( array_key_first( $this->get_pending_one_off_batches() ) );

		$this->assertContains( $order->get_id(), $this->get_imported_order_ids() );
	}

	/**
	 * @testdox The catch-up batch is retried a minute later with the same cursor while an order import is running, instead of being dropped.
	 */
	public function test_catchup_batch_is_retried_while_an_order_import_is_running(): void {
		$this->clear_scheduled_batch_processor();
		delete_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION );
		delete_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION );

		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
		$import_id = as_schedule_single_action( time(), OrdersScheduler::get_action( 'import' ), array( 123 ), OrdersScheduler::$group );
		\ActionScheduler::store()->log_execution( $import_id );
		$catch_up_id   = array_key_first( $this->get_pending_one_off_batches() );
		$catch_up_args = $this->get_pending_one_off_batches()[ $catch_up_id ]->get_args();
		$this->assertEqualsWithDelta( time() - DAY_IN_SECONDS, strtotime( $catch_up_args[0] ), 10, 'With no cursor saved, the catch-up batch should start 24 hours back' );
		$this->assertSame( 0, $catch_up_args[1] );

		\ActionScheduler::runner()->process_action( $catch_up_id );

		$retries = $this->get_pending_one_off_batches();
		$this->assertCount( 1, $retries, 'The skipped catch-up batch should be scheduled again' );
		$retry = reset( $retries );
		$this->assertSame( $catch_up_args, $retry->get_args() );
		$this->assertGreaterThanOrEqual( time() + 50, $retry->get_schedule()->get_date()->getTimestamp() );
	}

	/**
	 * @testdox A catch-up batch whose retry cannot be scheduled logs an error naming the cursor, instead of claiming it will retry.
	 */
	public function test_catchup_batch_logs_an_error_when_its_retry_cannot_be_scheduled(): void {
		$this->clear_scheduled_batch_processor();
		$import_id = as_schedule_single_action( time(), OrdersScheduler::get_action( 'import' ), array( 123 ), OrdersScheduler::$group );
		\ActionScheduler::store()->log_execution( $import_id );
		add_filter( 'pre_as_schedule_single_action', fn() => 0 );
		$logs   = array();
		$logger = $this->createMock( \WC_Logger_Interface::class );
		foreach ( array( 'info', 'error' ) as $level ) {
			$logger->method( $level )->willReturnCallback(
				function ( $message ) use ( &$logs, $level ) {
					$logs[] = "{$level}: {$message}";
				}
			);
		}
		add_filter( 'woocommerce_logging_class', fn() => $logger );

		OrdersScheduler::process_pending_batch( '2026-01-01 00:00:00', 42 );

		$this->assertSame( array( 'error: Could not schedule a retry of the batch. Orders after 2026-01-01 00:00:00 (ID: 42) were not imported.' ), $logs );
	}

	/**
	 * @testdox A switch to immediate import that lands while an empty batch saves the cursor never pairs the new cursor date with the old order ID.
	 */
	public function test_catchup_cursor_never_pairs_new_date_with_old_id(): void {
		$this->clear_scheduled_batch_processor();
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ), false );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION, 42, false );
		$switch_to_immediate = function () use ( &$switch_to_immediate ) {
			remove_action( 'update_option_' . OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, $switch_to_immediate );
			OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'no' );
		};
		add_action( 'update_option_' . OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, $switch_to_immediate );

		OrdersScheduler::process_pending_batch();

		$catch_up = $this->get_pending_one_off_batches();
		$this->assertCount( 1, $catch_up );
		$args = reset( $catch_up )->get_args();
		$this->assertSame( get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ), $args[0] );
		$this->assertSame( 0, $args[1], 'The catch-up batch should not carry the order ID from the previous cursor' );
	}

	/**
	 * @testdox The recurring import just stops when an order import is queued; it runs again on its own schedule.
	 */
	public function test_recurring_import_is_not_retried_when_an_order_import_is_queued(): void {
		$this->clear_scheduled_batch_processor();
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		as_schedule_single_action( time() + 5, OrdersScheduler::get_action( 'import' ), array( 123 ), OrdersScheduler::$group );

		OrdersScheduler::process_pending_batch();

		$this->assertSame( '2000-01-01 00:00:00', get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ), 'The recurring import should not run while an import is queued' );
		$this->assertCount( 0, $this->get_pending_one_off_batches() );
	}

	/**
	 * @testdox The recurring import skips its run while a continuation batch is pending, so each order is imported once.
	 */
	public function test_recurring_import_skips_while_a_continuation_batch_is_pending(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		// Importing commits outside the test transaction, so batch actions from other tests can still be pending.
		\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		add_filter(
			'woocommerce_analytics_regenerate_batch_size',
			function ( $size, $name, $action ) {
				unset( $name );
				return 'process_pending_batch' === $action ? 2 : $size;
			},
			10,
			3
		);
		$import_counts = array();
		add_action(
			'woocommerce_order_scheduler_after_import_order',
			function ( $order_id ) use ( &$import_counts ) {
				$import_counts[ $order_id ] = ( $import_counts[ $order_id ] ?? 0 ) + 1;
			}
		);

		try {
			update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ), false );
			update_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION, 0, false );
			$order_ids = array();
			for ( $i = 0; $i < 3; $i++ ) {
				$order_ids[] = wc_create_order()->get_id();
			}
			as_unschedule_all_actions( OrdersScheduler::get_action( 'import' ), null, OrdersScheduler::$group );
			$import_counts = array();

			OrdersScheduler::process_pending_batch();
			$this->assertCount( 1, $this->get_pending_one_off_batches(), 'The first run should queue a continuation batch' );
			OrdersScheduler::process_pending_batch();
			$this->run_due_actions( $action_hook, time() + 10 );

			foreach ( $order_ids as $order_id ) {
				$this->assertSame( 1, $import_counts[ $order_id ] ?? 0, "Order {$order_id} should be imported exactly once" );
			}
		} finally {
			\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		}
	}

	/**
	 * @testdox The recurring import skips its run while a catch-up or continuation batch is running.
	 */
	public function test_recurring_import_skips_while_a_one_off_batch_is_running(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		$action_id = as_schedule_single_action( time(), $action_hook, array( '2000-01-01 00:00:00', 0 ), OrdersScheduler::$group );
		\ActionScheduler::store()->log_execution( $action_id );

		try {
			OrdersScheduler::process_pending_batch();

			$this->assertSame( '2000-01-01 00:00:00', get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ), 'The recurring import should not run while a one-off batch is running' );
		} finally {
			\ActionScheduler::store()->mark_complete( $action_id );
		}
	}

	/**
	 * @testdox A catch-up batch queued by an older version, with no cursor in its args, still runs instead of skipping itself.
	 */
	public function test_catchup_batch_queued_without_a_cursor_still_runs(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		\ActionScheduler::store()->cancel_actions_by_hook( $action_hook );
		update_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION, '2000-01-01 00:00:00', false );
		$action_id = as_schedule_single_action( time(), $action_hook, array( null, null ), OrdersScheduler::$group );
		\ActionScheduler::store()->log_execution( $action_id );

		try {
			OrdersScheduler::process_pending_batch( null, null );

			$this->assertNotSame( '2000-01-01 00:00:00', get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ), 'The catch-up batch should run and move the cursor' );
		} finally {
			\ActionScheduler::store()->mark_complete( $action_id );
		}
	}

	/**
	 * Test that handle_scheduled_import_option_change does nothing for other transitions.
	 */
	public function test_handle_scheduled_import_option_change_ignores_other_transitions() {
		// Clear any existing scheduled actions.
		$this->clear_scheduled_batch_processor();

		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );

		// Test transition from 'no' to 'no' (no change - stays immediate import).
		OrdersScheduler::handle_scheduled_import_option_change( 'no', 'no' );
		$this->assertFalse(
			$this->is_batch_processor_scheduled(),
			'Batch processor should not be scheduled when option stays as immediate import'
		);

		// Test transition from 'yes' to 'yes' (no change - stays scheduled import).
		OrdersScheduler::schedule_recurring_batch_processor();
		$scheduled_time = as_next_scheduled_action( $action_hook );
		OrdersScheduler::handle_scheduled_import_option_change( 'yes', 'yes' );
		$this->assertEquals(
			$scheduled_time,
			as_next_scheduled_action( $action_hook ),
			'Batch processor should remain scheduled when option stays as scheduled import'
		);
	}

	/**
	 * @testdox The recurring order import is unscheduled right away when Analytics is turned off.
	 */
	public function test_recurring_order_import_is_unscheduled_when_analytics_is_turned_off(): void {
		$this->clear_scheduled_batch_processor();

		update_option( Analytics::TOGGLE_OPTION_NAME, 'yes' );
		OrdersScheduler::init();
		OrdersScheduler::schedule_recurring_batch_processor();
		$this->assertTrue( $this->is_batch_processor_scheduled(), 'The batch import should be scheduled while Analytics is on.' );

		update_option( Analytics::TOGGLE_OPTION_NAME, 'no' );

		$this->assertFalse( $this->is_batch_processor_scheduled(), 'Turning Analytics off should not wait for the daily check.' );
	}

	/**
	 * @testdox The recurring order import is unscheduled right away when Analytics is turned off for the first time.
	 */
	public function test_recurring_order_import_is_unscheduled_when_analytics_is_first_saved_as_off(): void {
		$this->clear_scheduled_batch_processor();

		// A missing option means Analytics is on, and saving it adds the option instead of updating it.
		delete_option( Analytics::TOGGLE_OPTION_NAME );
		OrdersScheduler::init();
		OrdersScheduler::schedule_recurring_batch_processor();
		$this->assertTrue( $this->is_batch_processor_scheduled(), 'The batch import should be scheduled while Analytics is on.' );

		update_option( Analytics::TOGGLE_OPTION_NAME, 'no' );

		$this->assertFalse( $this->is_batch_processor_scheduled(), 'Turning Analytics off the first time should not wait for the daily check.' );
	}

	/**
	 * @testdox Should identify order with _wcpay_mode test as a test order.
	 */
	public function test_is_test_order_with_wcpay_test_mode(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$this->assertTrue( OrdersScheduler::is_test_order( $order ) );
	}

	/**
	 * @testdox Should not identify a normal order as a test order.
	 */
	public function test_is_test_order_with_normal_order(): void {
		$order = \WC_Helper_Order::create_order();

		$this->assertFalse( OrdersScheduler::is_test_order( $order ) );
	}

	/**
	 * @testdox Should not identify an order with _wcpay_mode live as a test order.
	 */
	public function test_is_test_order_with_wcpay_live_mode(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'live' );
		$order->save();

		$this->assertFalse( OrdersScheduler::is_test_order( $order ) );
	}

	/**
	 * @testdox Should identify a refund of a test order as a test order.
	 */
	public function test_is_test_order_with_refund_of_test_order(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			)
		);

		$this->assertTrue( OrdersScheduler::is_test_order( $refund ) );
	}

	/**
	 * @testdox Should not identify a refund of a normal order as a test order.
	 */
	public function test_is_test_order_with_refund_of_normal_order(): void {
		$order = \WC_Helper_Order::create_order();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			)
		);

		$this->assertFalse( OrdersScheduler::is_test_order( $refund ) );
	}

	/**
	 * @testdox Should allow the woocommerce_analytics_is_test_order filter to mark a normal order as a test order.
	 */
	public function test_is_test_order_filter_can_override(): void {
		$order = \WC_Helper_Order::create_order();

		// Order has no _wcpay_mode meta, so default is false.
		$this->assertFalse( OrdersScheduler::is_test_order( $order ) );

		// Override via filter to mark it as test.
		add_filter( 'woocommerce_analytics_is_test_order', '__return_true' );

		$this->assertTrue( OrdersScheduler::is_test_order( $order ) );
	}

	/**
	 * @testdox Should allow the woocommerce_analytics_is_test_order filter to include a test order in analytics.
	 */
	public function test_is_test_order_filter_can_allow_test_order(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		// Default is true because _wcpay_mode is 'test'.
		$this->assertTrue( OrdersScheduler::is_test_order( $order ) );

		// Override via filter to allow it.
		add_filter( 'woocommerce_analytics_is_test_order', '__return_false' );

		$this->assertFalse( OrdersScheduler::is_test_order( $order ) );
	}

	/**
	 * @testdox Should return false for a refund whose parent order has been deleted.
	 */
	public function test_is_test_order_with_orphaned_refund(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			)
		);

		// Delete the parent order to create an orphaned refund.
		$order->delete( true );

		$this->assertFalse( OrdersScheduler::is_test_order( $refund ) );
	}

	/**
	 * @testdox Should pass the parent order to the filter when checking a refund.
	 */
	public function test_is_test_order_filter_receives_parent_order_for_refund(): void {
		$order = \WC_Helper_Order::create_order();
		$order->save();

		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			)
		);

		$received_order  = null;
		$filter_callback = function ( $is_test, $filter_order ) use ( &$received_order ) {
			$received_order = $filter_order;
			return $is_test;
		};
		add_filter( 'woocommerce_analytics_is_test_order', $filter_callback, 10, 2 );

		OrdersScheduler::is_test_order( $refund );

		$this->assertNotNull( $received_order );
		$this->assertEquals( $order->get_id(), $received_order->get_id() );
	}

	/**
	 * @testdox Should return -1 from DataStore update when given a test order.
	 */
	public function test_datastore_update_skips_test_order(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$result = OrdersStatsDataStore::update( $order );

		$this->assertSame( -1, $result );
	}

	/**
	 * @testdox Should return -1 from DataStore sync_order when given a test order ID.
	 */
	public function test_datastore_sync_order_skips_test_order(): void {
		$order = \WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_mode', 'test' );
		$order->save();

		$result = OrdersStatsDataStore::sync_order( $order->get_id() );

		$this->assertSame( -1, $result );
	}

	/**
	 * @testdox process_pending_batch skips a failing order and advances the cursor past it.
	 */
	public function test_process_pending_batch_skips_failing_order_and_advances_cursor(): void {
		global $wpdb;
		// Anchor the cursor just before test orders so existing DB orders are excluded.
		$cursor_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}wc_orders" );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();

		$cursor_date     = '2000-01-01 00:00:00';
		$throwing_filter = function ( $is_test, $checked_order ) use ( $order ) {
			if ( $checked_order instanceof \WC_Abstract_Order && $checked_order->get_id() === $order->get_id() ) {
				throw new \DivisionByZeroError( 'Division by zero' );
			}

			return $is_test;
		};

		OrdersScheduler::clear_queued_actions();
		add_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10, 2 );
		OrdersScheduler::process_pending_batch( $cursor_date, $cursor_id );
		remove_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10 );

		// Cursor must advance past the failing order so it is not retried on the next run.
		$this->assertSame( $order->get_id(), (int) get_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION ) );
		$this->assertNotSame( $cursor_date, get_option( OrdersScheduler::LAST_PROCESSED_ORDER_DATE_OPTION ) );
	}

	/**
	 * @testdox process_pending_batch advances the cursor to the last-processed order when a later order fails.
	 */
	public function test_process_pending_batch_cursor_reflects_last_processed_order_on_partial_failure(): void {
		global $wpdb;
		// Anchor the cursor just before test orders so existing DB orders are excluded.
		$cursor_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}wc_orders" );

		// Both orders get the same timestamp in tests; ordering falls back to id ASC,
		// so order_a (lower ID) is processed before order_b.
		$order_a = \WC_Helper_Order::create_order();
		$order_a->set_status( 'completed' );
		$order_a->save();

		$order_b = \WC_Helper_Order::create_order();
		$order_b->set_status( 'completed' );
		$order_b->save();

		$cursor_date     = '2000-01-01 00:00:00';
		$throwing_filter = function ( $is_test, $checked_order ) use ( $order_b ) {
			if ( $checked_order instanceof \WC_Abstract_Order && $checked_order->get_id() === $order_b->get_id() ) {
				throw new \DivisionByZeroError( 'Division by zero' );
			}

			return $is_test;
		};

		OrdersScheduler::clear_queued_actions();
		add_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10, 2 );
		OrdersScheduler::process_pending_batch( $cursor_date, $cursor_id );
		remove_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10 );

		// Cursor should be at order_b (the last order processed, even though it failed),
		// not at order_a or at the initial position.
		$this->assertSame( $order_b->get_id(), (int) get_option( OrdersScheduler::LAST_PROCESSED_ORDER_ID_OPTION ) );
	}

	/**
	 * @testdox is_scheduled_import_enabled falls back to legacy option when new option is absent.
	 */
	public function test_is_scheduled_import_enabled_falls_back_to_legacy_option(): void {
		// Simulate a pre-10.5.0 store that opted into scheduled imports (legacy 'no' = not immediate = scheduled).
		delete_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION );
		update_option( OrdersScheduler::LEGACY_IMMEDIATE_IMPORT_OPTION, 'no' );

		$reflection = new \ReflectionClass( OrdersScheduler::class );
		$method     = $reflection->getMethod( 'is_scheduled_import_enabled' );
		$method->setAccessible( true );

		$this->assertTrue(
			$method->invoke( null ),
			'Legacy option "no" (not immediate) should be interpreted as scheduled import enabled'
		);
	}

	/**
	 * @testdox is_scheduled_import_enabled falls back to legacy option 'yes' correctly.
	 */
	public function test_is_scheduled_import_enabled_falls_back_to_legacy_option_yes(): void {
		// Simulate a pre-10.5.0 store with default immediate import (legacy 'yes' = immediate = not scheduled).
		delete_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION );
		update_option( OrdersScheduler::LEGACY_IMMEDIATE_IMPORT_OPTION, 'yes' );

		$reflection = new \ReflectionClass( OrdersScheduler::class );
		$method     = $reflection->getMethod( 'is_scheduled_import_enabled' );
		$method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( null ),
			'Legacy option "yes" (immediate) should be interpreted as scheduled import disabled'
		);
	}

	/**
	 * @testdox is_scheduled_import_enabled prefers new option over legacy option when they conflict.
	 */
	public function test_is_scheduled_import_enabled_prefers_new_option(): void {
		// New option says "not scheduled", legacy says "scheduled" (inverted 'no' = scheduled).
		// If the new option takes precedence, result should be false.
		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );
		update_option( OrdersScheduler::LEGACY_IMMEDIATE_IMPORT_OPTION, 'no' );

		$reflection = new \ReflectionClass( OrdersScheduler::class );
		$method     = $reflection->getMethod( 'is_scheduled_import_enabled' );
		$method->setAccessible( true );

		$this->assertFalse(
			$method->invoke( null ),
			'New option "no" should take precedence over legacy option "no" (which would mean scheduled)'
		);
	}

	/**
	 * @testdox Trashing an order schedules an import that syncs the trash status to wp_wc_order_stats.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/44371
	 */
	public function test_trash_order_schedules_import_that_syncs_status_to_order_stats(): void {
		global $wpdb;

		// Immediate import mode: trash/untrash schedule a per-order import action.
		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		// Create and import a completed order.
		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );

		// Verify the order stats row has wc-completed status.
		$status_before = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$order_id
			)
		);
		$this->assertSame( 'wc-completed', $status_before );

		// Trash the order. Note: delete() sets the object's ID to 0, so we use $order_id.
		$order->delete( false );

		// The trash hook should have scheduled an import for this order.
		$this->assertTrue(
			as_has_scheduled_action( OrdersScheduler::get_action( 'import' ), array( $order_id ), OrdersScheduler::$group ),
			'Trashing an order should schedule a wc-admin_import_orders action.'
		);

		\WC_Helper_Queue::run_all_pending( OrdersScheduler::$group );

		// Verify the order stats row now has wc-trash status.
		$status_after = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$order_id
			)
		);
		$this->assertSame( 'wc-trash', $status_after );
	}

	/**
	 * @testdox Untrashing an order schedules an import that restores the status in wp_wc_order_stats.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/44371
	 */
	public function test_untrash_order_schedules_import_that_restores_status_in_order_stats(): void {
		global $wpdb;

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		// Create, complete, import, then trash an order and sync the trash status.
		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );
		$order->delete( false );
		\WC_Helper_Queue::run_all_pending( OrdersScheduler::$group );

		// Verify the order is trashed in stats.
		// Note: delete() sets the object's ID to 0, so we use $order_id.
		$status_trashed = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$order_id
			)
		);
		$this->assertSame( 'wc-trash', $status_trashed );

		// Untrash the order — reload since delete() cleared the in-memory ID.
		// WC_Data_Store proxies via __call, so method_exists() can't detect
		// untrash_order; route by the authoritative storage mode instead.
		$order = wc_get_order( $order_id );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$order->get_data_store()->untrash_order( $order );
		} else {
			wp_untrash_post( $order_id );
		}

		// The untrash hook schedules an import, which runs only after the
		// restored status has been persisted.
		\WC_Helper_Queue::run_all_pending( OrdersScheduler::$group );

		// Verify the order stats row is restored.
		$status_restored = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$order_id
			)
		);
		$this->assertSame( 'wc-completed', $status_restored );
	}

	/**
	 * @testdox Untrashing syncs the restored status even when action scheduling runs synchronously.
	 *
	 * woocommerce_untrash_order fires before the restored status is saved, so an inline
	 * import recorded wc-trash — and nothing corrected it, since the data store
	 * suppresses woocommerce_update_order for trash transitions.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/44371
	 */
	public function test_untrash_syncs_restored_status_when_action_scheduling_is_synchronous(): void {
		global $wpdb;

		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Only HPOS fires the untrash hook before persisting; the CPT path is covered via untrashed_post.' );
		}

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		// Force schedule_action() down its synchronous fallback.
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );

		$read_status = static function ( $id ) use ( $wpdb ) {
			return $wpdb->get_var(
				$wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );

		// Trash. woocommerce_trash_order fires after the status is persisted, so the
		// synchronous import records it correctly without any queue run.
		$order->delete( false );
		$this->assertSame( 'wc-trash', $read_status( $order_id ), 'Trashing should sync wc-trash synchronously.' );

		// Restore. Note delete() cleared the in-memory ID, so reload first.
		$order = wc_get_order( $order_id );
		$order->get_data_store()->untrash_order( $order );

		// Deliberately no queue run: the import already ran inline, and it must have
		// seen the restored status rather than the trashed one.
		$this->assertSame(
			'wc-completed',
			$read_status( $order_id ),
			'Untrashing should sync the restored status, not wc-trash, on the synchronous path.'
		);
	}

	/**
	 * @testdox maybe_schedule_import_on_untrash ignores transitions that are not restores.
	 */
	public function test_maybe_schedule_import_on_untrash_ignores_non_trash_transitions(): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'The status-transition listener is HPOS-only; CPT restores are covered by untrashed_post.' );
		}

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();

		$this->clear_scheduled_import( $order->get_id() );

		OrdersScheduler::maybe_schedule_import_on_untrash( $order->get_id(), 'pending' );

		$this->assertFalse(
			$this->is_import_scheduled( $order->get_id() ),
			'A transition that does not come from trash should not schedule an import.'
		);

		OrdersScheduler::maybe_schedule_import_on_untrash( $order->get_id(), 'trash' );

		$this->assertTrue(
			$this->is_import_scheduled( $order->get_id() ),
			'A transition out of trash should schedule an import.'
		);

		$this->clear_scheduled_import( $order->get_id() );
	}

	/**
	 * @testdox Under CPT, trashing and restoring each schedule exactly one import.
	 *
	 * CPT emits both the post hook and the Woo-side signal per operation, so acting on
	 * both would import twice and fire the public post-import hook twice.
	 */
	public function test_cpt_trash_and_untrash_each_schedule_a_single_import(): void {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Test requires CPT to be the authoritative store.' );
		}

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		// Run inline so each import is observable. Must precede the fixture: otherwise
		// saving queues a real action and has_existing_jobs() suppresses what we count.
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );

		$imports  = 0;
		$callback = function ( $imported_id ) use ( &$imports, $order_id ) {
			if ( (int) $imported_id === $order_id ) {
				++$imports;
			}
		};
		add_action( 'woocommerce_order_scheduler_after_import_order', $callback );

		$order->delete( false );
		$this->assertSame( 1, $imports, 'Trashing a CPT order should schedule exactly one import.' );

		$imports = 0;
		wp_untrash_post( $order_id );
		$this->assertSame( 1, $imports, 'Restoring a CPT order should schedule exactly one import.' );
	}

	/**
	 * @testdox Under CPT, restoring syncs the status even when scheduling runs synchronously.
	 *
	 * Companion to the HPOS synchronous-untrash test: once the status-transition
	 * listener is HPOS-only, CPT restores depend entirely on untrashed_post, which
	 * fires after wp_untrash_post() has persisted the restored status.
	 */
	public function test_cpt_untrash_syncs_restored_status_when_scheduling_is_synchronous(): void {
		global $wpdb;

		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Test requires CPT to be the authoritative store.' );
		}

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );

		$read_status = static function ( $id ) use ( $wpdb ) {
			return $wpdb->get_var(
				$wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id )
			);
		};

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );

		$order->delete( false );
		$this->assertSame( 'wc-trash', $read_status( $order_id ), 'Trashing should sync wc-trash synchronously under CPT.' );

		wp_untrash_post( $order_id );
		$this->assertSame(
			'wc-completed',
			$read_status( $order_id ),
			'Restoring should sync the restored status under CPT on the synchronous path.'
		);
	}

	/**
	 * @testdox maybe_schedule_import_on_post_trash_change is a no-op when HPOS is the authoritative store.
	 *
	 * When HPOS is active the woocommerce_trash_order/woocommerce_untrash_order hooks
	 * already schedule the import. The trashed_post/untrashed_post hooks then fire for
	 * the same order, so this handler must early-return to avoid a redundant import.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/44371
	 */
	public function test_maybe_schedule_import_on_post_trash_change_skips_when_hpos_active(): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Test requires HPOS to be the authoritative store.' );
		}

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		$order    = \WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		// Creating the order schedules an import of its own; clear the queue so
		// the assertion below isolates this handler.
		\WC_Helper_Queue::cancel_all_pending();

		OrdersScheduler::maybe_schedule_import_on_post_trash_change( $order_id );

		$this->assertFalse(
			as_has_scheduled_action( OrdersScheduler::get_action( 'import' ), array( $order_id ), OrdersScheduler::$group ),
			'maybe_schedule_import_on_post_trash_change should not schedule an import when HPOS is the authoritative store.'
		);
	}

	/**
	 * @testdox process_pending_batch picks up trashed orders and syncs wc-trash to wp_wc_order_stats.
	 *
	 * In scheduled import mode no per-order action is created on trash; the batch
	 * cursor query must include trashed orders so the transition is synced.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/44371
	 */
	public function test_process_pending_batch_picks_up_trashed_order(): void {
		global $wpdb;

		// Scheduled import mode is set in setUp().
		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();
		OrdersScheduler::import( $order_id );

		// Trash the order. Note: delete() sets the object's ID to 0, so we use $order_id.
		$order->delete( false );

		OrdersScheduler::process_pending_batch( '2020-01-01 00:00:00', 0 );

		$status_after = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
				$order_id
			)
		);
		$this->assertSame( 'wc-trash', $status_after );
	}

	/**
	 * @testdox A trashed order that was never imported does not create an analytics customer.
	 *
	 * An order created and trashed between batch runs reaches import() for the first
	 * time while trashed, and the stats sync creates a wc_customer_lookup row as a side
	 * effect. Reports join wc_order_stats and hide the order, but Analytics > Customers
	 * counts the lookup table directly, so the customer would linger with no orders.
	 *
	 * @see https://github.com/woocommerce/woocommerce/pull/64157
	 */
	public function test_never_imported_trashed_order_does_not_create_customer(): void {
		global $wpdb;

		// Scheduled import mode is set in setUp().
		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->set_billing_email( 'ghost-64157@example.com' );
		$order->save();
		$order_id = $order->get_id();

		$customers_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" );

		$new_customer_fired = 0;
		$callback           = function () use ( &$new_customer_fired ) {
			++$new_customer_fired;
		};
		add_action( 'woocommerce_analytics_new_customer', $callback );

		// Trash without ever importing, then let the batch pick it up.
		$order->delete( false );
		OrdersScheduler::process_pending_batch( '2020-01-01 00:00:00', 0 );

		remove_action( 'woocommerce_analytics_new_customer', $callback );

		$customers_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" );

		$this->assertSame( 0, $new_customer_fired, 'Importing a never-imported trashed order should not create an analytics customer.' );
		$this->assertSame( $customers_before, $customers_after, 'The customer lookup table should be unchanged.' );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order_id ) ),
			'A never-imported trashed order should not gain a stats row.'
		);
	}

	/**
	 * @testdox Trashing a partially imported order does not add an analytics customer.
	 *
	 * A missing stats row does not prove the record was never imported. Skipping is
	 * still right: import() only creates and updates, so it would not clear the remnant.
	 */
	public function test_trashing_partially_imported_order_adds_no_customer(): void {
		global $wpdb;

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->set_billing_email( 'partial-64157@example.com' );
		$order->save();
		$order_id = $order->get_id();

		// Import fully, then simulate a partial import by dropping only the stats row.
		OrdersScheduler::import( $order_id );
		$wpdb->delete( $wpdb->prefix . 'wc_order_stats', array( 'order_id' => $order_id ) );

		$customers_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" );

		$new_customer_fired = 0;
		$callback           = function () use ( &$new_customer_fired ) {
			++$new_customer_fired;
		};
		add_action( 'woocommerce_analytics_new_customer', $callback );

		$order->delete( false );
		OrdersScheduler::import( $order_id );

		remove_action( 'woocommerce_analytics_new_customer', $callback );

		$this->assertSame( 0, $new_customer_fired, 'Trashing a partially imported order should not create another analytics customer.' );
		$this->assertSame(
			$customers_before,
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_customer_lookup" ),
			'The customer lookup table should be unchanged.'
		);
	}

	/**
	 * @testdox A trashed order that was never imported is imported normally once restored.
	 */
	public function test_never_imported_trashed_order_imports_after_restore(): void {
		global $wpdb;

		update_option( OrdersScheduler::SCHEDULED_IMPORT_OPTION, 'no' );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();

		// Trash without importing; the skip guard should leave no stats row.
		$order->delete( false );
		OrdersScheduler::import( $order_id );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order_id ) ),
			'The trashed, never-imported order should have been skipped.'
		);

		// Restore it: the status is no longer trash, so it imports as usual.
		$order = wc_get_order( $order_id );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$order->get_data_store()->untrash_order( $order );
		} else {
			wp_untrash_post( $order_id );
		}
		OrdersScheduler::import( $order_id );

		$this->assertSame(
			'wc-completed',
			$wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order_id ) ),
			'A restored order should import normally.'
		);
	}

	/**
	 * @testdox get_failed_order_imports normalizes malformed or legacy option values.
	 */
	public function test_get_failed_order_imports_normalizes_malformed_option(): void {
		// A scalar value (e.g. from a corrupted or manually edited option).
		update_option( OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION, 'yes', false );
		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array(), $failed['ids'] );
		$this->assertSame( 0, $failed['overflow'] );

		// An array missing the 'ids' key, with a non-int overflow.
		update_option( OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION, array( 'overflow' => '4' ), false );
		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array(), $failed['ids'] );
		$this->assertSame( 4, $failed['overflow'] );

		// 'ids' set to a non-array value.
		update_option(
			OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION,
			array(
				'ids'      => 'not-an-array',
				'overflow' => 1,
			),
			false
		);
		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array(), $failed['ids'] );
		$this->assertSame( 1, $failed['overflow'] );
	}

	/**
	 * @testdox record_failed_order_import stores deduplicated order IDs.
	 */
	public function test_record_failed_order_import_dedupes(): void {
		OrdersScheduler::record_failed_order_import( 11 );
		OrdersScheduler::record_failed_order_import( 22 );
		OrdersScheduler::record_failed_order_import( 11 );

		$failed = OrdersScheduler::get_failed_order_imports();

		$this->assertSame( array( 11, 22 ), $failed['ids'] );
		$this->assertSame( 0, $failed['overflow'] );
	}

	/**
	 * @testdox record_failed_order_import ignores invalid order IDs.
	 */
	public function test_record_failed_order_import_ignores_invalid_ids(): void {
		OrdersScheduler::record_failed_order_import( 0 );

		$failed = OrdersScheduler::get_failed_order_imports();

		$this->assertSame( array(), $failed['ids'] );
	}

	/**
	 * @testdox record_failed_order_import drops the oldest ID and counts overflow when the cap is reached.
	 */
	public function test_record_failed_order_import_caps_list_and_counts_overflow(): void {
		update_option(
			OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION,
			array(
				'ids'      => range( 1, 1000 ),
				'overflow' => 2,
			),
			false
		);

		OrdersScheduler::record_failed_order_import( 1001 );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertCount( 1000, $failed['ids'], 'List should stay at the cap' );
		$this->assertNotContains( 1, $failed['ids'], 'Oldest ID should be dropped' );
		$this->assertContains( 1001, $failed['ids'], 'New ID should be recorded' );
		$this->assertSame( 3, $failed['overflow'] );
	}

	/**
	 * @testdox clear_failed_order_import removes a recorded ID.
	 */
	public function test_clear_failed_order_import_removes_id(): void {
		OrdersScheduler::record_failed_order_import( 11 );
		OrdersScheduler::record_failed_order_import( 22 );

		OrdersScheduler::clear_failed_order_import( 11 );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array( 22 ), $failed['ids'] );
	}

	/**
	 * @testdox clear_failed_order_import deletes the option when nothing is left.
	 */
	public function test_clear_failed_order_import_deletes_option_when_empty(): void {
		OrdersScheduler::record_failed_order_import( 11 );

		OrdersScheduler::clear_failed_order_import( 11 );

		$this->assertFalse( get_option( OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION ) );
	}

	/**
	 * @testdox reset_failed_order_imports_overflow resets the counter but keeps stored IDs.
	 */
	public function test_reset_failed_order_imports_overflow(): void {
		update_option(
			OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION,
			array(
				'ids'      => array( 5 ),
				'overflow' => 7,
			),
			false
		);

		OrdersScheduler::reset_failed_order_imports_overflow();

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array( 5 ), $failed['ids'] );
		$this->assertSame( 0, $failed['overflow'] );
	}

	/**
	 * @testdox clear_failed_order_import preserves the option when overflow is non-zero after clearing all IDs.
	 */
	public function test_clear_failed_order_import_keeps_option_when_overflow_remains(): void {
		update_option(
			OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION,
			array(
				'ids'      => array( 11 ),
				'overflow' => 3,
			),
			false
		);

		OrdersScheduler::clear_failed_order_import( 11 );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertSame( array(), $failed['ids'] );
		$this->assertSame( 3, $failed['overflow'] );
	}

	/**
	 * @testdox reset_failed_order_imports_overflow deletes the option when IDs are empty after reset.
	 */
	public function test_reset_failed_order_imports_overflow_deletes_option_when_ids_empty(): void {
		update_option(
			OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION,
			array(
				'ids'      => array(),
				'overflow' => 5,
			),
			false
		);

		OrdersScheduler::reset_failed_order_imports_overflow();

		$this->assertFalse( get_option( OrdersScheduler::FAILED_ORDER_IMPORTS_OPTION ) );
	}

	/**
	 * @testdox process_pending_batch records the ID of an order that fails to import.
	 */
	public function test_process_pending_batch_records_failed_order(): void {
		global $wpdb;
		// Anchor the cursor just before test orders so existing DB orders are excluded.
		$cursor_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}wc_orders" );

		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();

		$throwing_filter = function ( $is_test, $checked_order ) use ( $order ) {
			if ( $checked_order instanceof \WC_Abstract_Order && $checked_order->get_id() === $order->get_id() ) {
				throw new \DivisionByZeroError( 'Division by zero' );
			}

			return $is_test;
		};

		OrdersScheduler::clear_queued_actions();
		add_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10, 2 );
		OrdersScheduler::process_pending_batch( '2000-01-01 00:00:00', $cursor_id );
		remove_filter( 'woocommerce_analytics_is_test_order', $throwing_filter, 10 );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertContains( $order->get_id(), $failed['ids'] );
	}

	/**
	 * @testdox import clears the failed record for an order that imports successfully.
	 */
	public function test_import_clears_failed_order_on_success(): void {
		$order = \WC_Helper_Order::create_order();
		$order->set_status( 'completed' );
		$order->save();

		OrdersScheduler::record_failed_order_import( $order->get_id() );

		OrdersScheduler::import( $order->get_id() );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertNotContains( $order->get_id(), $failed['ids'] );
	}

	/**
	 * @testdox import keeps the failed record of an order whose $table rows could not be written.
	 * @testWith ["stats"]
	 *           ["taxes"]
	 *
	 * @param string $table Lookup table whose write fails.
	 */
	public function test_import_keeps_failed_order_when_a_sync_does_not_land( string $table ): void {
		global $wpdb;

		$tax_item = new \WC_Order_Item_Tax();
		$tax_item->set_name( 'US-CA-STATE-TAX-1' );
		$tax_item->set_rate_id( 1 );
		$tax_item->set_rate_percent( 0 );
		$tax_item->set_tax_total( 6.0 );
		$tax_item->set_shipping_tax_total( 0 );

		$order = \WC_Helper_Order::create_order();
		$order->add_item( $tax_item );
		$order->set_status( 'completed' );
		$order->save();

		OrdersScheduler::record_failed_order_import( $order->get_id() );

		$suppress = $wpdb->suppress_errors( true );
		$restore  = $this->break_next_write( 'stats' === $table ? OrdersStatsDataStore::get_db_table_name() : TaxesDataStore::get_db_table_name() );
		OrdersScheduler::import( $order->get_id() );
		$restore();
		$wpdb->suppress_errors( $suppress );

		$failed = OrdersScheduler::get_failed_order_imports();
		$this->assertContains( $order->get_id(), $failed['ids'], 'A retry whose sync failed again should stay on the failed imports list.' );
	}

	/**
	 * @testdox A skip-existing historical import imports every real order, past older test orders and an earlier run's claims.
	 * @testWith [3, false]
	 *           [1, true]
	 *
	 * @param int  $test_order_count Number of test orders created before the three real ones.
	 * @param bool $earlier_run      Whether an earlier run claimed every order before Analytics data was deleted.
	 */
	public function test_skip_existing_import_imports_every_real_order( int $test_order_count, bool $earlier_run ): void {
		global $wpdb;

		$timestamp = strtotime( '2000-01-01 00:00:00' );
		for ( $i = 0; $i < $test_order_count; $i++ ) {
			$this->create_dated_order( $timestamp++, true );
		}
		$real_order_ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$real_order_ids[] = $this->create_dated_order( $timestamp++, false );
		}
		$this->set_import_batch_size( 2 );
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );
		if ( $earlier_run ) {
			ReportsSync::regenerate_report_data( false, true );
			$wpdb->query( 'DELETE FROM ' . OrdersStatsDataStore::get_db_table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Trusted table name.
		}

		$this->assertNotWPError( ReportsSync::regenerate_report_data( false, true ), 'The import should start.' );

		$this->assertSame( array(), array_values( array_diff( $real_order_ids, $this->get_imported_order_ids() ) ), 'Every real order should have an order stats row after the import.' );
	}

	/**
	 * @testdox A skip-existing batch continues after the last claimed order, even when this process cached an older position.
	 */
	public function test_skip_existing_batch_reads_claim_position_from_database(): void {
		global $wpdb;

		$timestamp = strtotime( '2000-01-01 00:00:00' );
		$this->create_dated_order( $timestamp++, false );
		$this->create_dated_order( $timestamp++, true );
		$last_id = $this->create_dated_order( $timestamp, false );
		$this->set_import_batch_size( 1 );
		ReportsSync::reset_import_stats( false, true );
		$select = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::CURSOR_OPTION );

		OrdersScheduler::import_batch( 1, false, true );
		$first_claim = $wpdb->get_var( $select ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		OrdersScheduler::import_batch( 2, false, true );
		// As a runner that last saw the first claim would, while another runner claimed the test order.
		wp_cache_set( self::CURSOR_OPTION, $first_claim, 'options' );
		OrdersScheduler::import_batch( 3, false, true );

		$this->assertContains( $last_id, $this->get_imported_order_ids(), 'The third batch should claim the order after the test order.' );
	}

	/**
	 * @testdox A batch does not claim orders that other batches claimed between its read and its claim ($with_earlier_claim).
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $with_earlier_claim Whether a batch claimed orders before, so the claims update the stored position rather than add it.
	 */
	public function test_concurrent_skip_existing_batches_claim_different_orders( bool $with_earlier_claim ): void {
		$timestamp = strtotime( '2000-01-01 00:00:00' );
		$order_ids = array();
		for ( $i = 0; $i < ( $with_earlier_claim ? 8 : 6 ); $i++ ) {
			$order_ids[] = $this->create_dated_order( $timestamp++, false );
		}
		$this->set_import_batch_size( 2 );
		ReportsSync::reset_import_stats( false, true );
		if ( $with_earlier_claim ) {
			OrdersScheduler::import_batch( 1, false, true );
		}

		// Two other batches claim and import four orders, including the two this batch read.
		$other_ran = false;
		add_filter(
			'query',
			function ( $query ) use ( &$other_ran ) {
				if ( ! $other_ran && preg_match( '/^\s*(INSERT|UPDATE)\b/i', $query ) && false !== strpos( $query, self::CURSOR_OPTION ) ) {
					$other_ran = true;
					OrdersScheduler::import_batch( 2, false, true );
					OrdersScheduler::import_batch( 3, false, true );
				}
				return $query;
			}
		);
		OrdersScheduler::import_batch( 4, false, true );

		$this->assertTrue( $other_ran, 'The other batches should run during this one.' );
		$this->assertSame( array(), array_values( array_diff( $order_ids, $this->get_imported_order_ids() ) ), 'Together, the batches should import every order.' );
	}

	/**
	 * @testdox A skip-existing import continues past an order whose creation date is missing.
	 */
	public function test_skip_existing_import_continues_past_order_without_creation_date(): void {
		global $wpdb;

		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'Only the HPOS orders table allows a missing creation date.' );
		}

		$timestamp      = strtotime( '2000-01-01 00:00:00' );
		$real_order_ids = array( $this->create_dated_order( $timestamp++, false ), $this->create_dated_order( $timestamp, false ) );
		$undated_id     = $this->create_dated_order( $timestamp, false );
		$wpdb->update( OrdersTableDataStore::get_orders_table_name(), array( 'date_created_gmt' => null ), array( 'id' => $undated_id ) );
		$this->set_import_batch_size( 1 );
		add_filter( 'woocommerce_analytics_disable_action_scheduling', '__return_true' );

		$this->assertNotWPError( ReportsSync::regenerate_report_data( false, true ), 'The import should start.' );

		$this->assertSame( array(), array_values( array_diff( $real_order_ids, $this->get_imported_order_ids() ) ), 'The orders with an earlier ID and a creation date should be imported.' );
	}

	/**
	 * @testdox A skip-existing batch logs a warning and imports nothing when other batches keep claiming first.
	 */
	public function test_skip_existing_batch_logs_when_every_claim_is_lost(): void {
		global $wpdb;

		$order_id = $this->create_dated_order( strtotime( '2000-01-01 00:00:00' ), false );
		ReportsSync::reset_import_stats( false, true );
		$lost_claim = "UPDATE {$wpdb->options} SET option_value = option_value WHERE 1 = 0";
		add_filter(
			'query',
			function ( $query ) use ( $lost_claim ) {
				// Every claim matches no row, as when another batch moved the position first.
				return preg_match( '/^\s*(INSERT|UPDATE)\b/i', $query ) && false !== strpos( $query, self::CURSOR_OPTION ) ? $lost_claim : $query;
			}
		);

		OrdersScheduler::import_batch( 1, false, true );

		$this->assertNotContains( $order_id, $this->get_imported_order_ids(), 'A batch that claimed nothing should import nothing.' );
		$this->assertLogged( 'warning', 'Could not claim the next orders to import' );
	}

	/**
	 * Set the batch size of analytics imports.
	 *
	 * @param int $size Batch size.
	 */
	private function set_import_batch_size( int $size ): void {
		add_filter(
			'woocommerce_analytics_regenerate_batch_size',
			function ( $batch_size, $name, $action ) use ( $size ) {
				unset( $name ); // Avoid parameter not used PHPCS errors.
				return 'import' === $action ? $size : $batch_size;
			},
			10,
			3
		);
	}

	/**
	 * Create an order with a set creation date.
	 *
	 * @param int  $timestamp Creation date.
	 * @param bool $is_test   Whether to mark it as a WooPayments test order.
	 * @return int Order ID.
	 */
	private function create_dated_order( int $timestamp, bool $is_test ): int {
		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( $timestamp );
		if ( $is_test ) {
			$order->update_meta_data( '_wcpay_mode', 'test' );
		}
		$order->save();
		return $order->get_id();
	}

	/**
	 * Make the next write to a lookup table fail, the way a database error would.
	 *
	 * @param string $table_name Lookup table name.
	 * @return callable Restores normal writes.
	 */
	private function break_next_write( string $table_name ): callable {
		$broken = false;

		$filter = function ( $query ) use ( &$broken, $table_name ) {
			if ( $broken || ! preg_match( '/^REPLACE INTO `?' . preg_quote( $table_name, '/' ) . '`? /', $query ) ) {
				return $query;
			}

			$broken = true;

			// A table that does not exist, so the write fails the way a database error would.
			return "REPLACE INTO `{$table_name}_missing` (order_id) VALUES (1)";
		};

		add_filter( 'query', $filter );

		return function () use ( $filter ) {
			remove_filter( 'query', $filter );
		};
	}

	/**
	 * Clear any scheduled batch processor actions.
	 *
	 * @return void
	 */
	private function clear_scheduled_batch_processor(): void {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $action_hook, array(), OrdersScheduler::$group );
		}
	}

	/**
	 * Pending batch actions other than the recurring import: the catch-up and continuation batches.
	 *
	 * @return \ActionScheduler_Action[] Keyed by action ID.
	 */
	private function get_pending_one_off_batches(): array {
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => OrdersScheduler::get_action( 'process_pending_batch' ),
				'status' => \ActionScheduler_Store::STATUS_PENDING,
				'group'  => OrdersScheduler::$group,
			)
		);

		return array_filter( $actions, fn( $action ) => array() !== $action->get_args() );
	}

	/**
	 * Check if the batch processor action is scheduled.
	 *
	 * @return bool
	 */
	private function is_batch_processor_scheduled(): bool {
		$action_hook = OrdersScheduler::get_action( 'process_pending_batch' );
		return function_exists( 'as_has_scheduled_action' ) ? as_has_scheduled_action( $action_hook, array(), OrdersScheduler::$group ) : (bool) as_next_scheduled_action( $action_hook, array(), OrdersScheduler::$group );
	}

	/**
	 * Clear any scheduled single-order import actions for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	private function clear_scheduled_import( int $order_id ): void {
		$action_hook = OrdersScheduler::get_action( 'import' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $action_hook, array( $order_id ), OrdersScheduler::$group );
		}
	}

	/**
	 * Check whether a single-order import action is scheduled for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function is_import_scheduled( int $order_id ): bool {
		$action_hook = OrdersScheduler::get_action( 'import' );
		return function_exists( 'as_has_scheduled_action' )
			? as_has_scheduled_action( $action_hook, array( $order_id ), OrdersScheduler::$group )
			: (bool) as_next_scheduled_action( $action_hook, array( $order_id ), OrdersScheduler::$group );
	}
}
