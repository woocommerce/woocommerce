<?php
/**
 * Reports Revenue Stats REST API Test
 *
 * @package WooCommerce\Admin\Tests\API
 * @since 3.5.0
 */

/**
 * Class WC_Admin_Tests_API_Reports_Revenue_Stats
 */
class WC_Admin_Tests_API_Reports_Revenue_Stats extends WC_REST_Unit_Test_Case {

	/**
	 * Endpoints.
	 *
	 * @var string
	 */
	protected $endpoint = '/wc-analytics/reports/revenue/stats';

	/**
	 * Orders
	 *
	 * @var array
	 */
	protected $orders = array();

	/**
	 * Setup test reports revenue data.
	 *
	 * @since 3.5.0
	 */
	public function setUp(): void {
		parent::setUp();

		$this->user = $this->factory->user->create(
			array(
				'role' => 'administrator',
			)
		);
	}

	/**
	 * Test route registration.
	 *
	 * @since 3.5.0
	 */
	public function test_register_routes() {
		// This namespace may be lazy loaded, so we make a discovery request to trigger loading for this test.
		$this->server->dispatch( new WP_REST_Request( 'GET', '/' ) );
		$routes = $this->server->get_routes();

		$this->assertArrayHasKey( $this->endpoint, $routes );
	}

	/**
	 * Test getting reports.
	 *
	 * @since 3.5.0
	 */
	public function test_get_reports() {
		wp_set_current_user( $this->user );

		// @todo update after report interface is done.
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', $this->endpoint ) );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 2, count( $data ) ); // @todo Update results after implement report interface.
		// $this->assertEquals( array(), $reports ); // @todo Update results after implement report interface.
	}

	/**
	 * Test getting reports without valid permissions.
	 *
	 * @since 3.5.0
	 */
	public function test_get_reports_without_permission() {
		wp_set_current_user( 0 );
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', $this->endpoint ) );
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test reports schema.
	 *
	 * @since 3.5.0
	 */
	public function test_reports_schema() {
		wp_set_current_user( $this->user );

		$request    = new WP_REST_Request( 'OPTIONS', $this->endpoint );
		$response   = $this->server->dispatch( $request );
		$data       = $response->get_data();
		$properties = $data['schema']['properties'];

		$this->assertEquals( 2, count( $properties ) );
		$this->assertArrayHasKey( 'totals', $properties );
		$this->assertArrayHasKey( 'intervals', $properties );

		$totals = $properties['totals']['properties'];
		$this->assertEquals( 12, count( $totals ) );
		$this->assertArrayHasKey( 'gross_sales', $totals );
		$this->assertArrayHasKey( 'total_sales', $totals );
		$this->assertArrayHasKey( 'net_revenue', $totals );
		$this->assertArrayHasKey( 'coupons', $totals );
		$this->assertArrayHasKey( 'coupons_count', $totals );
		$this->assertArrayHasKey( 'shipping', $totals );
		$this->assertArrayHasKey( 'taxes', $totals );
		$this->assertArrayHasKey( 'refunds', $totals );
		$this->assertArrayHasKey( 'orders_count', $totals );
		$this->assertArrayHasKey( 'num_items_sold', $totals );
		$this->assertArrayHasKey( 'products', $totals );
		$this->assertArrayHasKey( 'segments', $totals );

		$intervals = $properties['intervals']['items']['properties'];
		$this->assertEquals( 6, count( $intervals ) );
		$this->assertArrayHasKey( 'interval', $intervals );
		$this->assertArrayHasKey( 'date_start', $intervals );
		$this->assertArrayHasKey( 'date_start_gmt', $intervals );
		$this->assertArrayHasKey( 'date_end', $intervals );
		$this->assertArrayHasKey( 'date_end_gmt', $intervals );
		$this->assertArrayHasKey( 'subtotals', $intervals );

		$subtotals = $properties['intervals']['items']['properties']['subtotals']['properties'];
		$this->assertEquals( 11, count( $subtotals ) );
		$this->assertArrayHasKey( 'gross_sales', $subtotals );
		$this->assertArrayHasKey( 'total_sales', $subtotals );
		$this->assertArrayHasKey( 'net_revenue', $subtotals );
		$this->assertArrayHasKey( 'coupons', $subtotals );
		$this->assertArrayHasKey( 'coupons_count', $subtotals );
		$this->assertArrayHasKey( 'shipping', $subtotals );
		$this->assertArrayHasKey( 'taxes', $subtotals );
		$this->assertArrayHasKey( 'refunds', $subtotals );
		$this->assertArrayHasKey( 'orders_count', $subtotals );
		$this->assertArrayHasKey( 'num_items_sold', $subtotals );
		$this->assertArrayHasKey( 'segments', $subtotals );
	}

	/**
	 * Test sending an invalid `date_type` parameter to fetch revenue stats.
	 */
	public function test_it_returns_400_error_when_date_type_param_is_invalid() {
		// Given.
		wp_set_current_user( $this->user );
		$request = new WP_REST_Request( 'GET', $this->endpoint );
		$request->set_query_params(
			array(
				'date_type' => 'random_type',
			)
		);

		// When.
		$response = rest_do_request( $request );

		// Then.
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test sending a valid `date_type` parameter to fetch revenue stats.
	 */
	public function test_it_returns_200_when_date_type_param_is_valid() {
		// Given.
		wp_set_current_user( $this->user );
		$allowed_values = array( 'date_paid', 'date_created', 'date_completed' );

		foreach ( $allowed_values as $allowed_value ) {
			$request = new WP_REST_Request( 'GET', $this->endpoint );
			$request->set_query_params(
				array(
					'date_type' => $allowed_value,
				)
			);

			// When.
			$response = rest_do_request( $request );
			$data     = $response->get_data();

			// Then.
			$this->assertEquals( 200, $response->get_status() );
			$this->assertEquals( 2, count( $data ) );
		}
	}

	/**
	 * @testdox Should return the product segments of the intervals on a later page.
	 *
	 * The segment query pages over interval and product rows, so its offset has to skip the rows of every
	 * product in the earlier intervals, not one row per interval.
	 */
	public function test_get_reports_segments_on_a_later_page() {
		WC_Helper_Reports::reset_stats_dbs();
		wp_set_current_user( $this->user );

		$product_a = WC_Helper_Product::create_simple_product();
		$product_b = WC_Helper_Product::create_simple_product();
		$day_one   = strtotime( 'midnight -10 days' );

		// Both products sell on each of four days.
		for ( $day = 0; $day < 4; $day++ ) {
			foreach ( array( $product_a, $product_b ) as $product ) {
				$order = WC_Helper_Order::create_order( 1, $product );
				$date  = $day_one + $day * DAY_IN_SECONDS + HOUR_IN_SECONDS;
				$order->set_date_created( $date );
				$order->set_date_paid( $date );
				$order->set_date_completed( $date );
				$order->set_status( Automattic\WooCommerce\Enums\OrderStatus::COMPLETED );
				$order->save();
			}
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$request = new WP_REST_Request( 'GET', $this->endpoint );
		$request->set_query_params(
			array(
				'after'     => gmdate( 'Y-m-d 00:00:00', $day_one ),
				'before'    => gmdate( 'Y-m-d 23:59:59', $day_one + 3 * DAY_IN_SECONDS ),
				'interval'  => 'day',
				'order'     => 'asc',
				'per_page'  => 2,
				'page'      => 2,
				'segmentby' => 'product',
			)
		);

		$response = $this->server->dispatch( $request );
		$reports  = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 2, $reports['intervals'] );

		foreach ( $reports['intervals'] as $interval ) {
			$segments = wp_list_pluck( $interval['subtotals']->segments, 'subtotals', 'segment_id' );

			$this->assertEquals( 1, $segments[ $product_a->get_id() ]['orders_count'], "Product A had one order on {$interval['interval']}." );
			$this->assertEquals( 1, $segments[ $product_b->get_id() ]['orders_count'], "Product B had one order on {$interval['interval']}." );
		}
	}

	/**
	 * @testdox Should read only the page's intervals for segments when the page's days are not adjacent.
	 */
	public function test_get_reports_segments_for_a_page_of_nonadjacent_intervals() {
		WC_Helper_Reports::reset_stats_dbs();
		wp_set_current_user( $this->user );

		$product = WC_Helper_Product::create_simple_product();
		$day_one = strtotime( 'midnight -10 days' );
		$days    = array();

		// Days one and four get two orders each and days two and three one, so ordering by orders puts days one and four on page 1.
		foreach ( array( 2, 1, 1, 2 ) as $day => $orders ) {
			$days[] = gmdate( 'Y-m-d', $day_one + $day * DAY_IN_SECONDS );
			for ( $i = 0; $i < $orders; $i++ ) {
				$order = WC_Helper_Order::create_order( 1, $product );
				$date  = $day_one + $day * DAY_IN_SECONDS + HOUR_IN_SECONDS;
				$order->set_date_created( $date );
				$order->set_date_paid( $date );
				$order->set_date_completed( $date );
				$order->set_status( Automattic\WooCommerce\Enums\OrderStatus::COMPLETED );
				$order->save();
			}
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$request = new WP_REST_Request( 'GET', $this->endpoint );
		$request->set_query_params(
			array(
				'after'     => gmdate( 'Y-m-d 00:00:00', $day_one ),
				'before'    => gmdate( 'Y-m-d 23:59:59', $day_one + 3 * DAY_IN_SECONDS ),
				'interval'  => 'day',
				'orderby'   => 'orders_count',
				'order'     => 'desc',
				'per_page'  => 2,
				'page'      => 1,
				'segmentby' => 'product',
			)
		);

		$segment_queries = array();
		$capture         = function ( $query ) use ( &$segment_queries ) {
			$group_by = strpos( $query, 'GROUP BY' );
			if ( false !== $group_by && 0 === strpos( ltrim( substr( $query, $group_by + 8 ) ), 'time_interval,' ) ) {
				$segment_queries[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $capture );
		$response = $this->server->dispatch( $request );
		remove_filter( 'query', $capture );
		$reports = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEqualsCanonicalizing( array( $days[0], $days[3] ), wp_list_pluck( $reports['intervals'], 'interval' ) );
		foreach ( $reports['intervals'] as $interval ) {
			$segments = wp_list_pluck( $interval['subtotals']->segments, 'subtotals', 'segment_id' );
			$this->assertEquals( 2, $segments[ $product->get_id() ]['orders_count'], "Two orders on {$interval['interval']}." );
		}

		// The segment queries read days one and four only, not the days between them.
		$this->assertNotEmpty( $segment_queries );
		foreach ( $segment_queries as $query ) {
			$this->assertStringContainsString( "'{$days[0]}'", $query );
			$this->assertStringContainsString( "'{$days[3]}'", $query );
			$this->assertStringNotContainsString( "'{$days[1]}'", $query );
			$this->assertStringNotContainsString( "'{$days[2]}'", $query );
		}
	}
}
