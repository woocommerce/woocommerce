<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Orders\Stats;

use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use DateTimeImmutable;
use WC_Helper_Reports;
use WC_Unit_Test_Case;

/**
 * Tests exact zero-fill ordering when database rows contain nonpositive metrics.
 */
class DataStoreExactZeroFillTest extends WC_Unit_Test_Case {

	/**
	 * Don't cache report data during these tests.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'woocommerce_analytics_report_should_use_cache', '__return_false' );
	}

	/**
	 * @testdox Exact zero-fill assembly paginates populated rows even when no missing-row fill is otherwise needed.
	 */
	public function test_exact_zero_fill_paginates_populated_rows(): void {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		$start  = new DateTimeImmutable( '2021-01-01 00:00:00' );
		$values = array( 40, 30, 20, 0 );

		foreach ( $values as $day_offset => $net_revenue ) {
			$date = $start->modify( "+{$day_offset} days" )->setTime( 12, 0 )->format( 'Y-m-d H:i:s' );
			$wpdb->insert(
				$wpdb->prefix . 'wc_order_stats',
				array(
					'order_id'           => 900001 + $day_offset,
					'parent_id'          => 0,
					'date_created'       => $date,
					'date_created_gmt'   => $date,
					'date_paid'          => $date,
					'date_completed'     => $date,
					'num_items_sold'     => 1,
					'total_sales'        => $net_revenue,
					'tax_total'          => 0,
					'shipping_total'     => 0,
					'net_total'          => $net_revenue,
					'returning_customer' => 0,
					'status'             => 'wc-completed',
					'customer_id'        => 1,
					'payment_method'     => 'cod',
				)
			);
		}

		$data_store = new OrdersStatsDataStore();
		$data       = json_decode(
			wp_json_encode(
				$data_store->get_data(
					array(
						'after'    => '2021-01-01 00:00:00',
						'before'   => '2021-01-06 23:59:59',
						'interval' => 'day',
						'orderby'  => 'net_revenue',
						'order'    => 'desc',
						'page'     => 1,
						'per_page' => 2,
					)
				)
			),
			true
		);

		$this->assertCount( 2, $data['intervals'] );
		$this->assertSame(
			array( 40, 30 ),
			array_map(
				static function ( $interval ) {
					return $interval['subtotals']['net_revenue'];
				},
				$data['intervals']
			)
		);
	}
}
