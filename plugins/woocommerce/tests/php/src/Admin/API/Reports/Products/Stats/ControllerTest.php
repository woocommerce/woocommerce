<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Products\Stats;

use Automattic\WooCommerce\Admin\API\Reports\DataStore;
use Automattic\WooCommerce\Admin\API\Reports\TimeInterval;
use DateTimeImmutable;
use ReflectionClass;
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
		$response = $this->do_products_stats_request(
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

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 10, $response->get_data()['intervals'] ?? array() );
	}

	/**
	 * @testdox The metric-sorted interval safety cap allows counts up to the cap and rejects one above it.
	 */
	public function test_metric_sorted_interval_cap_boundary(): void {
		$cap   = ( new ReflectionClass( DataStore::class ) )->getConstant( 'MAX_STATS_INTERVAL_COUNT' );
		$after = new DateTimeImmutable( '2020-01-01T00:00:00+00:00' );

		foreach (
			array(
				$cap - 1 => 200,
				$cap     => 200,
				$cap + 1 => 400,
			) as $interval_count => $expected_status
		) {
			$before   = $this->hour_range_end( $after, $interval_count );
			$response = $this->do_products_stats_request(
				array(
					'after'    => $this->format_datetime( $after ),
					'before'   => $this->format_datetime( $before ),
					'interval' => 'hour',
					'orderby'  => 'items_sold',
					'order'    => 'asc',
					'per_page' => 1,
					'page'     => 1,
				)
			);

			$this->assertSame( $expected_status, $response->get_status(), "Unexpected status for {$interval_count} intervals." );

			if ( 200 === $expected_status ) {
				$this->assertCount( 1, $response->get_data()['intervals'] ?? array() );
				$this->assertSame( $interval_count, (int) $response->get_headers()['X-WP-Total'] );
				$this->assertSame( $interval_count, (int) $response->get_headers()['X-WP-TotalPages'] );
			} else {
				$this->assertSame( 'woocommerce_analytics_report_intervals_exceeded', $response->get_data()['code'] ?? null );
			}
		}
	}

	/**
	 * @testdox A metric-sorted long range returns a small page without materializing every interval.
	 */
	public function test_metric_sorted_long_range_returns_small_page(): void {
		$after  = new DateTimeImmutable( '1996-01-01T00:00:00+00:00' );
		$before = new DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );

		$response = $this->do_products_stats_request(
			array(
				'after'    => $this->format_datetime( $after ),
				'before'   => $this->format_datetime( $before ),
				'interval' => 'hour',
				'orderby'  => 'net_revenue',
				'order'    => 'desc',
				'per_page' => 5,
				'page'     => 7,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 5, $response->get_data()['intervals'] ?? array() );

		$total = TimeInterval::intervals_between( $after, $before, 'hour' );
		$this->assertSame( $total, (int) $response->get_headers()['X-WP-Total'] );
		$this->assertSame( (int) ceil( $total / 5 ), (int) $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * Issue a Products Stats REST request as an administrator.
	 *
	 * @param array $params Query parameters.
	 * @return \WP_REST_Response
	 */
	private function do_products_stats_request( array $params ) {
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		$request = new WP_REST_Request( 'GET', '/wc-analytics/reports/products/stats' );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Get the end of a range containing a number of whole hourly intervals.
	 *
	 * @param DateTimeImmutable $after          Range start.
	 * @param int               $interval_count Number of hourly intervals.
	 * @return DateTimeImmutable
	 */
	private function hour_range_end( DateTimeImmutable $after, int $interval_count ): DateTimeImmutable {
		return $after->modify( '+' . ( $interval_count - 1 ) . ' hours' )->modify( '+3599 seconds' );
	}

	/**
	 * Format a datetime for the REST API.
	 *
	 * @param DateTimeImmutable $datetime Datetime to format.
	 * @return string
	 */
	private function format_datetime( DateTimeImmutable $datetime ): string {
		return $datetime->format( 'Y-m-d\\TH:i:sP' );
	}
}
