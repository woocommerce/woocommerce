<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Products\Stats;

use WC_REST_Unit_Test_Case;
use WP_REST_Request;

/**
 * Tests for the Products Stats report controller.
 */
class ControllerTest extends WC_REST_Unit_Test_Case {

	/**
	 * @testdox A metric-sorted report with an excessive number of intervals returns a controlled error.
	 */
	public function test_metric_sorted_wide_range_returns_controlled_error(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wc-analytics/reports/products/stats' );
		$request->set_query_params(
			array(
				'after'    => '0293-11-09T04:15:39Z',
				'before'   => '2293-12-25T05:54:42Z',
				'interval' => 'hour',
				'orderby'  => 'items_sold',
				'order'    => 'asc',
				'per_page' => 97,
				'page'     => 673,
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_analytics_report_intervals_exceeded', $response->get_data()['code'] ?? null );
	}

	/**
	 * @testdox A metric-sorted report within the interval limit returns the requested page.
	 */
	public function test_metric_sorted_normal_range_returns_requested_page(): void {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wc-analytics/reports/products/stats' );
		$request->set_query_params(
			array(
				'after'    => '2026-01-01T00:00:00Z',
				'before'   => '2026-03-31T23:59:59Z',
				'interval' => 'day',
				'orderby'  => 'net_revenue',
				'order'    => 'desc',
				'per_page' => 10,
				'page'     => 1,
			)
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 10, $response->get_data()['intervals'] ?? array() );
	}
}
