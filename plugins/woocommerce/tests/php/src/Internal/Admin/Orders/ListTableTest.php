<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Admin\Orders;

use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\Admin\Orders\ListTable;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

/**
 * Tests related to order list table in admin.
 */
class ListTableTest extends \WC_Unit_Test_Case {

	/**
	 * @var ListTable
	 */
	private $sut;

	/**
	 * Previous HPOS state.
	 *
	 * @var bool
	 */
	private static bool $hpos_prev_state;

	/**
	 * Set up class fixtures.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		self::$hpos_prev_state = OrderUtil::custom_orders_table_usage_is_enabled();
		OrderHelper::create_order_custom_table_if_not_exist();

		// Only around the storage switch: a hook added here stays for the whole run when this class runs first.
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		if ( ! self::$hpos_prev_state ) {
			OrderHelper::toggle_cot_feature_and_usage( true );
		}
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
	}

	/**
	 * Tear down class fixtures.
	 */
	public static function tearDownAfterClass(): void {
		self::clear_hpos_orders();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() !== self::$hpos_prev_state ) {
			OrderHelper::toggle_cot_feature_and_usage( self::$hpos_prev_state );
		}
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		parent::tearDownAfterClass();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut      = new ListTable();
		$set_order_type = function ( $order_type ) {
			$this->order_type = $order_type;
		};
		$set_order_type->call( $this->sut, 'shop_order' );
	}

	/**
	 * Helper method to call protected get_and_maybe_update_months_filter_cache.
	 *
	 * @param ListTable $sut ListTable instance.
	 *
	 * @return array YearMonth Array.
	 */
	public function call_get_months_filter_options( ListTable $sut ) {
		$callable = function () {
			return $this->get_months_filter_options();
		};
		return $callable->call( $sut );
	}

	/**
	 * @testdox The months filter options are filled out for every month between the oldest order and the current month.
	 */
	public function test_get_months_filter_options() {
		$start_date     = new \WC_DateTime( '2020-03-01 00:00:00' );
		$current_date   = new \WC_DateTime();
		$expected_count = $this->get_months_count( $start_date, $current_date );

		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( $start_date );
		$order->save();

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertCount( $expected_count, $year_months );
		$this->assertEquals( gmdate( 'Y', time() ), $year_months[0]->year );
		$this->assertEquals( gmdate( 'n', time() ), $year_months[0]->month );
		$this->assertEquals( 2020, end( $year_months )->year );
		$this->assertEquals( 3, end( $year_months )->month );
	}

	/**
	 * @testdox The months filter options works as expected when there are no orders.
	 */
	public function test_get_months_filter_options_no_orders() {
		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertCount( 1, $year_months );
		$this->assertEquals( gmdate( 'Y', time() ), $year_months[0]->year );
		$this->assertEquals( gmdate( 'n', time() ), $year_months[0]->month );
	}

	/**
	 * @testdox The available months options don't take into account trashed orders.
	 */
	public function test_get_months_filter_options_skip_trash() {
		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( new \WC_DateTime( '2025-01-02 00:00:00' ) );
		$order->set_status( OrderStatus::TRASH );
		$order->save();

		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( new \WC_DateTime( '2025-02-02 00:00:00' ) );
		$order->save();

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertEquals( 2025, end( $year_months )->year );
		$this->assertEquals( 2, end( $year_months )->month );
	}

	/**
	 * @testdox The oldest month is still found when an order has no creation date.
	 */
	public function test_get_months_filter_options_ignores_null_creation_date(): void {
		global $wpdb;

		$order = wc_create_order();
		$order->set_date_created( new \WC_DateTime( '2025-01-02 00:00:00' ) );
		$order->save();

		$order = wc_create_order();
		$order->set_date_created( new \WC_DateTime( '2025-03-02 00:00:00' ) );
		$order->save();

		// The data store always sets a creation date, so only a direct write can leave it NULL.
		$undated_order = wc_create_order();
		$wpdb->update(
			OrdersTableDataStore::get_orders_table_name(),
			array( 'date_created_gmt' => null ),
			array( 'id' => $undated_order->get_id() )
		);

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertEquals( 2025, end( $year_months )->year, 'The oldest dated order should set the first year' );
		$this->assertEquals( 1, end( $year_months )->month, 'The oldest dated order should set the first month' );
	}

	/**
	 * @testdox The months filter options works as expected with only one month.
	 */
	public function test_get_months_filter_options_single_month() {
		\WC_Helper_Order::create_order();

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertCount( 1, $year_months );
		$this->assertEquals( gmdate( 'Y', time() ), $year_months[0]->year );
		$this->assertEquals( gmdate( 'n', time() ), $year_months[0]->month );
	}

	/**
	 * @testdox The available months options are based on the site's timezone, rather than UTC/GMT.
	 */
	public function test_get_months_filter_options_timezone_edge() {
		update_option( 'gmt_offset', '-5' );

		$date  = new \WC_DateTime( '2024-12-31 22:00:00', wp_timezone() ); // 2025-01-01 01:00:00 in UTC.
		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( $date );
		$order->save();

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertEquals( 2024, end( $year_months )->year );
		$this->assertEquals( 12, end( $year_months )->month );
	}

	/**
	 * @testdox The months filter options works as expected when all orders have a future date.
	 *
	 * When all orders have a future date, the month options range should go from the current date to
	 * the order date farthest in the future.
	 */
	public function test_get_months_filter_options_only_future_orders() {
		$current_date   = new \WC_DateTime( 'now', new \DateTimeZone( 'UTC' ) );
		$start_date     = new \WC_DateTime( '+ 1 years', new \DateTimeZone( 'UTC' ) );
		$end_date       = new \WC_DateTime( '+ 2 years', new \DateTimeZone( 'UTC' ) );
		$expected_count = $this->get_months_count( $current_date, $end_date );

		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( $start_date );
		$order->save();

		$order = \WC_Helper_Order::create_order();
		$order->set_date_created( $end_date );
		$order->save();

		$year_months = $this->call_get_months_filter_options( $this->sut );

		$this->assertCount( $expected_count, $year_months );
		$this->assertEquals( $end_date->format( 'Y' ), $year_months[0]->year );
		$this->assertEquals( $end_date->format( 'n' ), $year_months[0]->month );
		$this->assertEquals( gmdate( 'Y', time() ), end( $year_months )->year );
		$this->assertEquals( gmdate( 'n', time() ), end( $year_months )->month );
	}

	/**
	 * Get the total number of year-month items there should be between two dates.
	 *
	 * Note that this is different from calculating the elapsed time between the two dates. For this we instead care
	 * about which year-months from the calendar are present.
	 *
	 * @param \DateTime $start The start of the date range.
	 * @param \DateTime $end   The end of the date range.
	 *
	 * @return int
	 */
	private function get_months_count( \DateTime $start, \DateTime $end ): int {
		$start_year  = (int) $start->format( 'Y' );
		$start_month = (int) $start->format( 'n' );
		$end_year    = (int) $end->format( 'Y' );
		$end_month   = (int) $end->format( 'n' );

		$months_from_years = ( $end_year - $start_year ) * 12;
		$start_month_diff  = $start_month - 1;

		return $months_from_years - $start_month_diff + $end_month;
	}

	/**
	 * @testdox When filtering by created_via, only orders with that specific value should be shown.
	 */
	public function test_filtering_by_created_via_shows_only_matching_orders() {
		$order1 = \WC_Helper_Order::create_order();
		$order1->set_created_via( 'rest-api' );
		$order1->save();

		$order2 = \WC_Helper_Order::create_order();
		$order2->set_created_via( 'pos-rest-api' );
		$order2->save();

		$_GET['_created_via'] = 'rest-api';

		$this->sut->prepare_items();

		$get_items = function () {
			return $this->items;
		};

		$filtered_items = $get_items->call( $this->sut );

		$this->assertCount( 1, $filtered_items ); // Only one order should be shown.
		$this->assertEquals( 'rest-api', $filtered_items[0]->get_created_via() );
		$this->assertEquals( $order1->get_id(), $filtered_items[0]->get_id() );
	}

	/**
	 * @testdox When the created_via filter is empty, all orders should be shown.
	 */
	public function test_filtering_by_created_via_shows_all_orders_when_no_filter() {
		$order1 = \WC_Helper_Order::create_order();
		$order1->set_created_via( 'rest-api' );
		$order1->save();

		$order2 = \WC_Helper_Order::create_order();
		$order2->set_created_via( 'pos-rest-api' );
		$order2->save();

		unset( $_GET['_created_via'] );

		$this->sut->prepare_items();

		$get_items = function () {
			return $this->items;
		};

		$filtered_items = $get_items->call( $this->sut );

		$this->assertCount( 2, $filtered_items ); // Both orders should be shown.
	}

	/**
	 * Helper to read the order query args prepared by the list table.
	 *
	 * @return array
	 */
	private function get_order_query_args(): array {
		$getter = function () {
			return $this->order_query_args;
		};

		return $getter->call( $this->sut );
	}

	/**
	 * @testdox Submitting the search form with an empty search term keeps the cached-count fast path.
	 */
	public function test_empty_search_term_uses_cached_count_fast_path(): void {
		\WC_Helper_Order::create_order();

		$_REQUEST['s']             = '';
		$_REQUEST['search-filter'] = 'all';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		unset( $_REQUEST['s'], $_REQUEST['search-filter'] );

		$this->assertArrayNotHasKey( 's', $query_args, 'An empty search term should not be added to the query args' );
		$this->assertArrayNotHasKey( 'search_filter', $query_args, 'The search filter should not be added without a search term' );
		$this->assertTrue( $query_args['no_found_rows'] ?? false, 'An empty search should use cached order counts instead of a COUNT query' );
	}

	/**
	 * @testdox Searching with a term applies the selected search filter and uses a real results count.
	 */
	public function test_search_term_sets_search_filter_and_counts_results(): void {
		\WC_Helper_Order::create_order();

		$_REQUEST['s']             = 'some-term';
		$_REQUEST['search-filter'] = 'order_id';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		unset( $_REQUEST['s'], $_REQUEST['search-filter'] );

		$this->assertSame( 'some-term', $query_args['s'] ?? null, 'The search term should be added to the query args' );
		$this->assertSame( 'order_id', $query_args['search_filter'] ?? null, 'The selected search filter should be applied' );
		$this->assertArrayNotHasKey( 'no_found_rows', $query_args, 'Searches should count their actual results' );
	}

	/**
	 * @testdox When a filter modifies the query args via woocommerce_order_list_table_prepare_items_query_args, the cache fast path is not used.
	 */
	public function test_filter_modifying_query_args_disables_no_found_rows(): void {
		\WC_Helper_Order::create_order();

		$called = false;

		$callback = function ( $args ) use ( &$called ) {
			$called               = true;
			$args['meta_query'][] = array(
				'key'     => 'my_custom_meta_key',
				'value'   => 'any_value',
				'compare' => '=',
			);
			return $args;
		};
		add_filter( 'woocommerce_order_list_table_prepare_items_query_args', $callback );

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		remove_filter( 'woocommerce_order_list_table_prepare_items_query_args', $callback );

		$this->assertTrue( $called, 'The filter should have been invoked' );
		$this->assertArrayNotHasKey( 'no_found_rows', $query_args, 'When a filter modifies the query args, the cache fast path should not be used' );
	}

	/**
	 * @testdox Without any filter modifying the query args, the cache fast path is still used.
	 */
	public function test_basic_query_still_uses_no_found_rows(): void {
		\WC_Helper_Order::create_order();

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		$this->assertTrue( $query_args['no_found_rows'] ?? false, 'A basic query should use the cache fast path' );
	}

	/**
	 * Create two paid orders with all date props set to the given dates.
	 *
	 * @param string $date1 Date for the first order.
	 * @param string $date2 Date for the second order.
	 *
	 * @return \WC_Order[]
	 */
	private function create_orders_dated( string $date1, string $date2 ): array {
		$orders = array();

		foreach ( array( $date1, $date2 ) as $date ) {
			$order = \WC_Helper_Order::create_order();
			$order->set_date_created( $date );
			$order->set_date_paid( $date );
			$order->set_date_completed( $date );
			$order->save();
			$orders[] = $order;
		}

		return $orders;
	}

	/**
	 * @testdox Filtering by a specific day and order_date_type=date_paid (as Analytics revenue links do) shows only orders paid that day.
	 */
	public function test_filtering_by_day_and_date_paid_shows_only_matching_orders(): void {
		list( $order1, ) = $this->create_orders_dated( '2023-10-25 10:00:00', '2023-09-01 10:00:00' );

		$_GET['m']               = '20231025';
		$_GET['order_date_type'] = 'date_paid';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		$get_items = function () {
			return $this->items;
		};
		$items     = $get_items->call( $this->sut );

		unset( $_GET['m'], $_GET['order_date_type'] );

		$this->assertSame( '2023-10-25...2023-10-25', $query_args['date_paid'] ?? null, 'A day-granularity filter should query the full day on date_paid' );
		$this->assertCount( 1, $items, 'Only the order paid on the selected day should be shown' );
		$this->assertEquals( $order1->get_id(), $items[0]->get_id() );
	}

	/**
	 * @testdox Filtering by a specific day without order_date_type filters on date_created.
	 */
	public function test_filtering_by_day_defaults_to_date_created(): void {
		list( $order1, ) = $this->create_orders_dated( '2023-10-25 10:00:00', '2023-09-01 10:00:00' );

		$_GET['m'] = '20231025';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		$get_items = function () {
			return $this->items;
		};
		$items     = $get_items->call( $this->sut );

		unset( $_GET['m'] );

		$this->assertSame( '2023-10-25...2023-10-25', $query_args['date_created'] ?? null, 'A day-granularity filter should default to date_created' );
		$this->assertCount( 1, $items, 'Only the order created on the selected day should be shown' );
		$this->assertEquals( $order1->get_id(), $items[0]->get_id() );
	}

	/**
	 * @testdox Filtering by month keeps working and honors order_date_type.
	 */
	public function test_filtering_by_month_honors_order_date_type(): void {
		list( $order1, ) = $this->create_orders_dated( '2023-10-25 10:00:00', '2023-09-01 10:00:00' );

		$_GET['m']               = '202310';
		$_GET['order_date_type'] = 'date_completed';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		$get_items = function () {
			return $this->items;
		};
		$items     = $get_items->call( $this->sut );

		unset( $_GET['m'], $_GET['order_date_type'] );

		$this->assertSame( '2023-10-01...2023-10-31', $query_args['date_completed'] ?? null, 'A month-granularity filter should query the full month on the requested date type' );
		$this->assertCount( 1, $items, 'Only the order completed in the selected month should be shown' );
		$this->assertEquals( $order1->get_id(), $items[0]->get_id() );
	}

	/**
	 * @testdox An unrecognized order_date_type falls back to filtering on date_created.
	 */
	public function test_filtering_with_invalid_order_date_type_falls_back_to_date_created(): void {
		$this->create_orders_dated( '2023-10-25 10:00:00', '2023-09-01 10:00:00' );

		$_GET['m']               = '20231025';
		$_GET['order_date_type'] = 'date_hacked';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		unset( $_GET['m'], $_GET['order_date_type'] );

		$this->assertSame( '2023-10-25...2023-10-25', $query_args['date_created'] ?? null, 'Unknown date types should fall back to date_created' );
		$this->assertArrayNotHasKey( 'date_hacked', $query_args, 'Unknown date types should never reach the query args' );
	}

	/**
	 * @testdox An invalid date value in the m query arg is ignored.
	 */
	public function test_filtering_with_invalid_date_is_ignored(): void {
		$this->create_orders_dated( '2023-10-25 10:00:00', '2023-09-01 10:00:00' );

		$_GET['m'] = '20231399';

		$this->sut->prepare_items();
		$query_args = $this->get_order_query_args();

		$get_items = function () {
			return $this->items;
		};
		$items     = $get_items->call( $this->sut );

		unset( $_GET['m'] );

		$this->assertArrayNotHasKey( 'date_created', $query_args, 'An invalid date should not produce a date filter' );
		$this->assertCount( 2, $items, 'An invalid date filter should be ignored and all orders shown' );
	}

	/**
	 * @testdox Quotes in an order status label cannot break out of the status column tooltip attribute.
	 */
	public function test_render_order_status_column_escapes_tooltip_attribute(): void {
		$order = \WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$filter = function ( $labels ) {
			$labels[ OrderStatus::PROCESSING ] = 'Paid" onmouseover="alert(1)';
			return $labels;
		};
		add_filter( 'woocommerce_get_order_status_labels', $filter );

		ob_start();
		$this->sut->render_order_status_column( $order );
		$output = ob_get_clean();

		remove_filter( 'woocommerce_get_order_status_labels', $filter );

		$this->assertStringContainsString( 'data-tip="Paid&quot; onmouseover=&quot;alert(1)"', $output );
		$this->assertStringNotContainsString( 'onmouseover="', $output );
	}

	/**
	 * @testdox Ordering by date also orders by ID, so orders created at the same time keep a stable order.
	 * @testWith [{}]
	 *           [{"orderby": "date"}]
	 * @param array $get_params $_GET values to simulate.
	 */
	public function test_ordering_by_date_also_orders_by_id( array $get_params ): void {
		foreach ( $get_params as $key => $value ) {
			$_GET[ $key ] = $value;
		}

		$this->sut->prepare_items();

		$this->assertSame( 'date ID', $this->get_order_query_args()['orderby'] );
	}

	/**
	 * @testdox Bulk trash, delete and restore skip orders that no longer exist and process the rest.
	 * @dataProvider provider_bulk_actions_with_missing_orders
	 *
	 * @param string   $action           Bulk action to run: 'trash', 'delete' or 'untrash'.
	 * @param string[] $selection        'missing' or 'valid' for each selected order, in processing order.
	 * @param int      $expected_changed Number of orders the action should report as changed.
	 */
	public function test_bulk_actions_skip_missing_orders( string $action, array $selection, int $expected_changed ): void {
		$ids       = array();
		$valid_ids = array();

		foreach ( $selection as $type ) {
			$order = wc_create_order( array( 'status' => OrderStatus::PROCESSING ) );
			$id    = $order->get_id();
			$ids[] = $id;

			if ( 'trash' !== $action ) {
				$order->delete( false );
			}

			if ( 'missing' === $type ) {
				wc_get_order( $id )->delete( true );
			} else {
				$valid_ids[] = $id;
			}
		}

		$changed = $this->run_bulk_action( $action, $ids );

		$this->assertSame( $expected_changed, $changed, 'Only the orders that still exist should be counted' );

		foreach ( $valid_ids as $id ) {
			$order = wc_get_order( $id );

			if ( 'delete' === $action ) {
				$this->assertFalse( $order, 'Every existing order should be permanently deleted' );
			} else {
				$expected_status = 'trash' === $action ? OrderStatus::TRASH : OrderStatus::PROCESSING;
				$this->assertSame( $expected_status, $order->get_status(), 'Every existing order should get the new status' );
			}
		}
	}

	/**
	 * Data provider for test_bulk_actions_skip_missing_orders.
	 *
	 * @return array
	 */
	public function provider_bulk_actions_with_missing_orders(): array {
		$selections = array(
			'missing only'              => array( array( 'missing' ), 0 ),
			'missing between two valid' => array( array( 'valid', 'missing', 'valid' ), 2 ),
			'all valid'                 => array( array( 'valid', 'valid' ), 2 ),
		);

		$cases = array();
		foreach ( array( 'trash', 'delete', 'untrash' ) as $action ) {
			foreach ( $selections as $name => $selection ) {
				$cases[ "$action, $name" ] = array_merge( array( $action ), $selection );
			}
		}

		return $cases;
	}

	/**
	 * @testdox Bulk trash does not count an order that a callback permanently deletes while it is being trashed.
	 */
	public function test_bulk_trash_handles_order_deleted_by_trash_callback(): void {
		$deleted_id = wc_create_order()->get_id();
		$valid_id   = wc_create_order()->get_id();

		add_action(
			'woocommerce_trash_order',
			function ( $order_id ) use ( $deleted_id ) {
				if ( $deleted_id === $order_id ) {
					wc_get_order( $order_id )->delete( true );
				}
			}
		);

		$changed = $this->run_bulk_action( 'trash', array( $deleted_id, $valid_id ) );

		$this->assertSame( 1, $changed, 'Only the order that ends up in the trash should be counted' );
		$this->assertFalse( wc_get_order( $deleted_id ), 'The callback should have deleted the first order' );
		$this->assertSame( OrderStatus::TRASH, wc_get_order( $valid_id )->get_status(), 'The next order should still be trashed' );
	}

	/**
	 * @testdox Bulk delete does not count an order whose deletion a callback blocks.
	 */
	public function test_bulk_delete_skips_order_kept_by_callback(): void {
		$kept_id    = wc_create_order()->get_id();
		$deleted_id = wc_create_order()->get_id();

		add_filter(
			'woocommerce_pre_delete_order',
			function ( $check, $order ) use ( $kept_id ) {
				return $kept_id === $order->get_id() ? false : $check;
			},
			10,
			2
		);

		$changed = $this->run_bulk_action( 'delete', array( $kept_id, $deleted_id ) );

		$this->assertSame( 1, $changed, 'Only the order that was deleted should be counted' );
		$this->assertInstanceOf( WC_Order::class, wc_get_order( $kept_id ), 'The callback should have kept the first order' );
		$this->assertFalse( wc_get_order( $deleted_id ), 'The second order should be deleted' );
	}

	/**
	 * Helper to run the private handlers of the trash, delete and untrash bulk actions.
	 *
	 * @param string $action Bulk action to run: 'trash', 'delete' or 'untrash'.
	 * @param int[]  $ids    Order IDs, in processing order.
	 *
	 * @return int Number of orders changed.
	 */
	private function run_bulk_action( string $action, array $ids ): int {
		$runner = function () use ( $action, $ids ) {
			return 'untrash' === $action ? $this->do_untrash( $ids ) : $this->do_delete( $ids, 'delete' === $action );
		};

		return $runner->call( $this->sut );
	}
}
