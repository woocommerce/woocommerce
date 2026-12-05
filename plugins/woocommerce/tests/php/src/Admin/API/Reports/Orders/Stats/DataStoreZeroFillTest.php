<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Orders\Stats;

use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\TimeInterval;
use Automattic\WooCommerce\Enums\OrderStatus;
use DateTime;
use WC_Helper_Customer;
use WC_Helper_Order;
use WC_Helper_Queue;
use WC_Helper_Reports;
use WC_Helper_Shipping;
use WC_Product_Simple;

/**
 * Tests for zero-filling of empty intervals in the Orders Stats DataStore.
 *
 * A shared fixture is created once for the class: two orders in the current hour, three
 * in the previous hour (so ordering by orders_count differs from ordering by date), and
 * one order each in the previous day, week, month and year. Queries then cover windows of
 * the last 1, 6, 10 and 11 hours, so all intervals beyond the two busy hours must be
 * zero-filled, in the position the ordering demands.
 */
class DataStoreZeroFillTest extends OrdersStatsTestCase {

	const PRODUCT_PRICE        = 11;
	const ORDERS_THIS_HOUR     = 2;
	const ORDERS_PREVIOUS_HOUR = 3;

	/**
	 * Query start inside the hour the newest fixture order was created in.
	 *
	 * Keeps the seconds-of-minute part of the order time; the data store clamps the
	 * first interval's date_start to it.
	 *
	 * @var DateTime
	 */
	private static $current_hour_start;

	/**
	 * End of the hour the newest fixture order was created in.
	 *
	 * @var DateTime
	 */
	private static $current_hour_end;

	/**
	 * IDs of the fixture orders.
	 *
	 * @var array
	 */
	private static $fixture_order_ids = array();

	/**
	 * ID of the fixture product.
	 *
	 * @var int
	 */
	private static $fixture_product_id;

	/**
	 * Create the fixture orders once for the whole class.
	 *
	 * Besides the orders in the current and previous hour, one order each is created in
	 * the previous day, week, month and year, all outside every window these tests query.
	 */
	public static function wpSetUpBeforeClass(): void {
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( self::PRODUCT_PRICE );
		$product->save();
		self::$fixture_product_id = $product->get_id();

		$customer = WC_Helper_Customer::create_customer( 'cust_1', 'pwd_1', 'user_1@mail.com' );

		$newest_order_time = time();

		$order_times = array_merge(
			array(
				$newest_order_time - YEAR_IN_SECONDS,
				$newest_order_time - MONTH_IN_SECONDS,
				$newest_order_time - WEEK_IN_SECONDS,
				$newest_order_time - DAY_IN_SECONDS,
			),
			array_fill( 0, self::ORDERS_PREVIOUS_HOUR, $newest_order_time - HOUR_IN_SECONDS ),
			array_fill( 0, self::ORDERS_THIS_HOUR, $newest_order_time )
		);

		foreach ( $order_times as $order_time ) {
			$order = WC_Helper_Order::create_order( $customer->get_id(), $product );
			$order->set_date_created( $order_time );
			$order->set_date_paid( $order_time );
			$order->set_status( OrderStatus::COMPLETED );
			$order->calculate_totals();
			$order->save();

			self::$fixture_order_ids[] = $order->get_id();
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		self::$current_hour_start = new DateTime();
		self::$current_hour_start->setTimestamp( $newest_order_time - ( ( $newest_order_time % HOUR_IN_SECONDS ) - ( $newest_order_time % MINUTE_IN_SECONDS ) ) );

		self::$current_hour_end = new DateTime();
		self::$current_hour_end->setTimestamp( $newest_order_time + ( HOUR_IN_SECONDS - ( $newest_order_time % HOUR_IN_SECONDS ) ) - 1 );
	}

	/**
	 * Remove the persistent class fixture data.
	 */
	public static function wpTearDownAfterClass(): void {
		foreach ( self::$fixture_order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		self::$fixture_order_ids = array();

		// Delete the product through CRUD so its wc_product_meta_lookup row goes too.
		$product = wc_get_product( self::$fixture_product_id );
		if ( $product ) {
			$product->delete( true );
		}

		WC_Helper_Reports::reset_stats_dbs();
		WC_Helper_Shipping::delete_simple_flat_rate();
	}

	/**
	 * @testdox A single-hour window returns one interval, identically for both sort directions.
	 * @dataProvider orderby_variants
	 *
	 * @param string $orderby Report orderby argument.
	 */
	public function test_single_hour_window( string $orderby ): void {
		$expected_stats = array(
			'totals'    => $this->build_totals( self::ORDERS_THIS_HOUR, true ),
			'intervals' => array(
				$this->build_interval( self::$current_hour_start, self::$current_hour_end, self::ORDERS_THIS_HOUR ),
			),
			'total'     => 1,
			'pages'     => 1,
			'page_no'   => 1,
		);

		foreach ( array( 'desc', 'asc' ) as $order ) {
			$query_args = array(
				'after'    => self::$current_hour_start->format( TimeInterval::$sql_datetime_format ),
				'before'   => self::$current_hour_end->format( TimeInterval::$sql_datetime_format ),
				'interval' => 'hour',
				'orderby'  => $orderby,
				'order'    => $order,
			);
			$this->assert_report_data( $expected_stats, $query_args );
		}
	}

	/**
	 * @testdox A partial-page window zero-fills the empty hours in the position the ordering demands.
	 * @dataProvider orderby_variants
	 *
	 * @param string $orderby Report orderby argument.
	 */
	public function test_five_hour_window( string $orderby ): void {
		$this->assert_windowed_report( $orderby, 5 );
	}

	/**
	 * @testdox A window that exactly fills one page zero-fills the empty hours in the position the ordering demands.
	 * @dataProvider orderby_variants
	 *
	 * @param string $orderby Report orderby argument.
	 */
	public function test_nine_hour_window( string $orderby ): void {
		$this->assert_windowed_report( $orderby, 9 );
	}

	/**
	 * @testdox Zero-filled intervals paginate correctly in both sort directions.
	 * @dataProvider orderby_variants
	 *
	 * @param string $orderby Report orderby argument.
	 */
	public function test_pagination( string $orderby ): void {
		$hour_offset = 10;
		$per_page    = 10;
		$totals      = $this->build_totals( self::ORDERS_THIS_HOUR + self::ORDERS_PREVIOUS_HOUR, true );

		foreach ( array( 'desc', 'asc' ) as $order ) {
			$expected_intervals = $this->build_expected_intervals( $hour_offset, $orderby, $order );

			foreach ( array( 1, 2 ) as $page ) {
				$query_args = array(
					'after'    => $this->window_start( $hour_offset )->format( TimeInterval::$sql_datetime_format ),
					'before'   => self::$current_hour_end->format( TimeInterval::$sql_datetime_format ),
					'interval' => 'hour',
					'orderby'  => $orderby,
					'order'    => $order,
					'page'     => $page,
					'per_page' => $per_page,
				);

				$expected_stats = array(
					'totals'    => $totals,
					'intervals' => array_slice( $expected_intervals, ( $page - 1 ) * $per_page, $per_page ),
					'total'     => $hour_offset + 1,
					'pages'     => 2,
					'page_no'   => $page,
				);

				$this->assert_report_data( $expected_stats, $query_args );
			}
		}
	}

	/**
	 * @testdox A wide metric-sorted range materializes only the missing intervals on the requested page.
	 */
	public function test_wide_metric_sorted_range_materializes_only_requested_page(): void {
		$data_store = new class() extends OrdersStatsDataStore {
			/**
			 * Number of intervals present immediately after missing intervals are filled.
			 *
			 * @var int|null
			 */
			public $interval_count_before_sort;

			/**
			 * Capture the pre-pagination interval count.
			 *
			 * @param \stdClass $data       Report data.
			 * @param string    $sort_order Sort field.
			 * @param string    $sort_dir   Sort direction.
			 */
			protected function sort_intervals( &$data, $sort_order, $sort_dir ) {
				$this->interval_count_before_sort = count( $data->intervals );
				parent::sort_intervals( $data, $sort_order, $sort_dir );
			}
		};

		foreach ( array( 'desc', 'asc' ) as $order ) {
			$data_store->interval_count_before_sort = null;
			$data                                   = json_decode(
				wp_json_encode(
					$data_store->get_data(
						array(
							'after'    => '1996-01-01 00:00:00',
							'before'   => self::$current_hour_end->format( TimeInterval::$sql_datetime_format ),
							'interval' => 'hour',
							'orderby'  => 'net_revenue',
							'order'    => $order,
							'page'     => 7,
							'per_page' => 5,
						)
					)
				),
				true
			);

			$this->assertCount( 5, $data['intervals'], "Unexpected page size for {$order} ordering." );
			$this->assertSame( 5, $data_store->interval_count_before_sort, "Wide {$order} range materialized intervals outside the requested page." );
		}
	}

	/**
	 * @testdox Exact zero-fill ranking handles negative and zero-valued database rows.
	 */
	public function test_exact_zero_fill_ranking_handles_nonpositive_rows(): void {
		$data_store = new class() extends OrdersStatsDataStore {
			/**
			 * Expose the page-aware filler for a fixture data object.
			 *
			 * @param array     $db_intervals   Database interval IDs.
			 * @param \DateTime $start_datetime Range start.
			 * @param \DateTime $end_datetime   Range end.
			 * @param \stdClass $data           Report data.
			 * @param array     $page_context   Page context.
			 * @return \stdClass
			 */
			public function fill_page( $db_intervals, $start_datetime, $end_datetime, &$data, $page_context ) {
				return $this->fill_in_missing_intervals_for_page( $db_intervals, $start_datetime, $end_datetime, 'hour', $data, $page_context );
			}
		};

		$start = new DateTime( '2020-01-01 00:00:00' );
		$end   = new DateTime( '2020-01-01 03:59:59' );

		$negative_data = (object) array(
			'totals'    => (object) array( 'net_revenue' => -10 ),
			'intervals' => array(
				array(
					'time_interval'   => '2020-01-01 03',
					'net_revenue'     => -10,
					'datetime_anchor' => '2020-01-01 03:00:00',
				),
			),
		);
		$context       = array(
			'page_no'                 => 1,
			'per_page'                => 2,
			'db_interval_count'       => 1,
			'expected_interval_count' => 4,
			'orderby'                 => 'net_revenue',
			'order'                   => 'desc',
			'exact_zero_fill'         => true,
		);

		$data_store->fill_page( array( '2020-01-01 03' ), $start, $end, $negative_data, $context );
		$this->assertSame( array( '2020-01-01 00', '2020-01-01 01' ), wp_list_pluck( $negative_data->intervals, 'time_interval' ) );

		$negative_data->intervals = array(
			array(
				'time_interval'   => '2020-01-01 03',
				'net_revenue'     => -10,
				'datetime_anchor' => '2020-01-01 03:00:00',
			),
		);
		$context['order']         = 'asc';
		$data_store->fill_page( array( '2020-01-01 03' ), $start, $end, $negative_data, $context );
		$this->assertSame( array( '2020-01-01 03', '2020-01-01 00' ), wp_list_pluck( $negative_data->intervals, 'time_interval' ) );

		$zero_data = (object) array(
			'totals'    => (object) array( 'net_revenue' => 10 ),
			'intervals' => array(
				array(
					'time_interval'   => '2020-01-01 02',
					'net_revenue'     => 0,
					'datetime_anchor' => '2020-01-01 02:00:00',
				),
				array(
					'time_interval'   => '2020-01-01 03',
					'net_revenue'     => 10,
					'datetime_anchor' => '2020-01-01 03:00:00',
				),
			),
		);
		$context   = array(
			'page_no'                 => 2,
			'per_page'                => 2,
			'db_interval_count'       => 2,
			'expected_interval_count' => 4,
			'orderby'                 => 'net_revenue',
			'order'                   => 'desc',
			'exact_zero_fill'         => true,
		);

		$data_store->fill_page( array( '2020-01-01 02', '2020-01-01 03' ), $start, $end, $zero_data, $context );
		$this->assertSame( array( '2020-01-01 01', '2020-01-01 02' ), wp_list_pluck( $zero_data->intervals, 'time_interval' ) );
	}

	/**
	 * @testdox Negative net revenue rows rank after zero-filled intervals in descending order.
	 */
	public function test_negative_net_revenue_uses_exact_zero_fill_ranking(): void {
		global $wpdb;

		$order_ids = array_slice( self::$fixture_order_ids, -self::ORDERS_THIS_HOUR );
		$originals = array();
		foreach ( $order_ids as $order_id ) {
			$originals[ $order_id ] = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT net_total FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d",
					$order_id
				)
			);
		}

		try {
			foreach ( $order_ids as $order_id ) {
				$wpdb->update(
					$wpdb->prefix . 'wc_order_stats',
					array( 'net_total' => -10 ),
					array( 'order_id' => $order_id ),
					array( '%f' ),
					array( '%d' )
				);
			}

			$end = clone self::$current_hour_end;
			$end->modify( '+2 hours' );

			$first_zero_time = clone self::$current_hour_end;
			$first_zero_time->modify( '+1 second' );
			$second_zero_time = clone $first_zero_time;
			$second_zero_time->modify( '+1 hour' );

			$negative_time_id = TimeInterval::time_interval_id( 'hour', self::$current_hour_start );
			$first_zero_id    = TimeInterval::time_interval_id( 'hour', $first_zero_time );
			$second_zero_id   = TimeInterval::time_interval_id( 'hour', $second_zero_time );
			$data_store       = new OrdersStatsDataStore();

			foreach (
				array(
					'desc' => array( $first_zero_id, $second_zero_id ),
					'asc'  => array( $negative_time_id, $first_zero_id ),
				) as $order => $expected_time_ids
			) {
				$data = json_decode(
					wp_json_encode(
						$data_store->get_data(
							array(
								'after'    => self::$current_hour_start->format( TimeInterval::$sql_datetime_format ),
								'before'   => $end->format( TimeInterval::$sql_datetime_format ),
								'interval' => 'hour',
								'orderby'  => 'net_revenue',
								'order'    => $order,
								'page'     => 1,
								'per_page' => 2,
							)
						)
					),
					true
				);

				$this->assertSame( $expected_time_ids, wp_list_pluck( $data['intervals'], 'interval' ), "Unexpected {$order} ranking." );
			}
		} finally {
			foreach ( $originals as $order_id => $net_total ) {
				$wpdb->update(
					$wpdb->prefix . 'wc_order_stats',
					array( 'net_total' => $net_total ),
					array( 'order_id' => $order_id ),
					array( '%f' ),
					array( '%d' )
				);
			}
		}
	}

	/**
	 * @testdox Net-revenue ordering places zero-filled intervals on every expected page in both directions.
	 */
	public function test_net_revenue_zero_fill_pagination(): void {
		$hour_offset = 23;
		$per_page    = 10;
		$totals      = $this->build_totals( self::ORDERS_THIS_HOUR + self::ORDERS_PREVIOUS_HOUR, true );

		foreach ( array( 'desc', 'asc' ) as $order ) {
			$expected_intervals = $this->build_expected_intervals( $hour_offset, 'net_revenue', $order );

			foreach ( array( 1, 2, 3 ) as $page ) {
				$query_args = array(
					'after'    => $this->window_start( $hour_offset )->format( TimeInterval::$sql_datetime_format ),
					'before'   => self::$current_hour_end->format( TimeInterval::$sql_datetime_format ),
					'interval' => 'hour',
					'orderby'  => 'net_revenue',
					'order'    => $order,
					'page'     => $page,
					'per_page' => $per_page,
				);

				$expected_stats = array(
					'totals'    => $totals,
					'intervals' => array_slice( $expected_intervals, ( $page - 1 ) * $per_page, $per_page ),
					'total'     => $hour_offset + 1,
					'pages'     => 3,
					'page_no'   => $page,
				);

				$this->assert_report_data( $expected_stats, $query_args );
			}
		}
	}

	/**
	 * The orderby variants under test.
	 *
	 * @return array
	 */
	public function orderby_variants(): array {
		return array(
			'order by date'         => array( 'date' ),
			'order by orders_count' => array( 'orders_count' ),
			'order by net_revenue'  => array( 'net_revenue' ),
		);
	}

	/**
	 * Assert the report for an N-hour window, in both sort directions.
	 *
	 * @param string $orderby     Report orderby argument.
	 * @param int    $hour_offset Hours before the current hour's end the window starts at.
	 */
	private function assert_windowed_report( string $orderby, int $hour_offset ): void {
		$totals = $this->build_totals( self::ORDERS_THIS_HOUR + self::ORDERS_PREVIOUS_HOUR, true );

		foreach ( array( 'desc', 'asc' ) as $order ) {
			$query_args = array(
				'after'    => $this->window_start( $hour_offset )->format( TimeInterval::$sql_datetime_format ),
				'before'   => self::$current_hour_end->format( TimeInterval::$sql_datetime_format ),
				'interval' => 'hour',
				'orderby'  => $orderby,
				'order'    => $order,
			);

			$expected_stats = array(
				'totals'    => $totals,
				'intervals' => $this->build_expected_intervals( $hour_offset, $orderby, $order ),
				'total'     => $hour_offset + 1,
				'pages'     => 1,
				'page_no'   => 1,
			);

			$this->assert_report_data( $expected_stats, $query_args );
		}
	}

	/**
	 * The start of an N-hours-before-window-end query window.
	 *
	 * @param int $hour_offset Hours before the current hour's end the window starts at.
	 * @return DateTime
	 */
	private function window_start( int $hour_offset ): DateTime {
		$window_start = new DateTime();
		$window_start->setTimestamp( (int) self::$current_hour_end->format( 'U' ) - $hour_offset * HOUR_IN_SECONDS );

		return $window_start;
	}

	/**
	 * Build the expected intervals for an N-hour window in the requested ordering.
	 *
	 * Zero-filled intervals always sort among themselves by time ascending, so for
	 * orderby=orders_count the busy hours move to the front (desc) or back (asc) while
	 * the zero-filled block keeps its time-ascending order.
	 *
	 * @param int    $hour_offset Hours before the current hour's end the window starts at.
	 * @param string $orderby     Report orderby argument.
	 * @param string $order       'asc' or 'desc'.
	 * @return array
	 */
	private function build_expected_intervals( int $hour_offset, string $orderby, string $order ): array {
		$now_timestamp = (int) self::$current_hour_end->format( 'U' );

		// Time-descending: index 0 is the current hour, index $hour_offset the partial oldest hour.
		$intervals_by_recency = array();
		for ( $i = 0; $i <= $hour_offset; $i++ ) {
			if ( 0 === $i ) {
				$date_start = new DateTime( self::$current_hour_end->format( 'Y-m-d H:00:00' ) );
				$date_end   = self::$current_hour_end;
			} elseif ( $hour_offset === $i ) {
				$date_start = $this->window_start( $hour_offset );
				$date_end   = new DateTime( $date_start->format( 'Y-m-d H:59:59' ) );
			} else {
				$hour_anchor = new DateTime();
				$hour_anchor->setTimestamp( $now_timestamp - $i * HOUR_IN_SECONDS );
				$date_start = new DateTime( $hour_anchor->format( 'Y-m-d H:00:00' ) );
				$date_end   = new DateTime( $hour_anchor->format( 'Y-m-d H:59:59' ) );
			}

			if ( 0 === $i ) {
				$orders_count = self::ORDERS_THIS_HOUR;
			} elseif ( 1 === $i ) {
				$orders_count = self::ORDERS_PREVIOUS_HOUR;
			} else {
				$orders_count = 0;
			}

			$intervals_by_recency[] = $this->build_interval( $date_start, $date_end, $orders_count );
		}

		if ( 'date' === $orderby ) {
			return 'desc' === $order ? $intervals_by_recency : array_reverse( $intervals_by_recency );
		}

		// orderby=orders_count: previous hour (most orders) and current hour lead or trail
		// the time-ascending zero block, depending on direction.
		$busy_hours_by_count = array( $intervals_by_recency[1], $intervals_by_recency[0] );
		$zero_hours_by_time  = array_reverse( array_slice( $intervals_by_recency, 2 ) );

		return 'desc' === $order
			? array_merge( $busy_hours_by_count, $zero_hours_by_time )
			: array_merge( $zero_hours_by_time, array_reverse( $busy_hours_by_count ) );
	}

	/**
	 * Build one expected interval entry.
	 *
	 * @param DateTime $date_start   Interval start.
	 * @param DateTime $date_end     Interval end.
	 * @param int      $orders_count Orders inside the interval.
	 * @return array
	 */
	private function build_interval( DateTime $date_start, DateTime $date_end, int $orders_count ): array {
		return array(
			'interval'       => $date_start->format( 'Y-m-d H' ),
			'date_start'     => $date_start->format( 'Y-m-d H:i:s' ),
			'date_start_gmt' => $date_start->format( 'Y-m-d H:i:s' ),
			'date_end'       => $date_end->format( 'Y-m-d H:i:s' ),
			'date_end_gmt'   => $date_end->format( 'Y-m-d H:i:s' ),
			'subtotals'      => $this->build_totals( $orders_count, false ),
		);
	}

	/**
	 * Build a totals (or subtotals) block for a number of single-product orders.
	 *
	 * @param int  $orders_count     Orders included.
	 * @param bool $include_products Whether to include the totals-only 'products' key.
	 * @return array
	 */
	private function build_totals( int $orders_count, bool $include_products ): array {
		$num_items_sold = $orders_count * self::QTY_PER_PRODUCT;
		$shipping       = $orders_count * self::SHIPPING_AMOUNT;
		$net_revenue    = self::PRODUCT_PRICE * self::QTY_PER_PRODUCT * $orders_count;

		$totals = $this->expected_totals(
			array(
				'orders_count'        => $orders_count,
				'num_items_sold'      => $num_items_sold,
				'total_sales'         => $net_revenue + $shipping,
				'gross_sales'         => $net_revenue,
				'shipping'            => $shipping,
				'net_revenue'         => $net_revenue,
				'avg_items_per_order' => $orders_count ? $num_items_sold / $orders_count : 0,
				'avg_order_value'     => $orders_count ? $net_revenue / $orders_count : 0,
				'total_customers'     => $orders_count ? 1 : 0,
			)
		);

		if ( $include_products ) {
			$totals['products'] = 1;
		}

		return $totals;
	}
}
