<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Coupons\Stats;

use Automattic\WooCommerce\Admin\API\Reports\Coupons\Stats\DataStore as CouponsStatsDataStore;
use DateTimeImmutable;
use WC_Helper_Reports;
use WC_Unit_Test_Case;

/**
 * Tests for the Coupons Stats data store.
 */
class DataStoreTest extends WC_Unit_Test_Case {

	/**
	 * Don't cache report data during these tests.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'woocommerce_analytics_report_should_use_cache', '__return_false' );
	}

	/**
	 * @testdox Ascending amount pagination uses the remapped interval limit and returns zero-filled rows.
	 */
	public function test_ascending_amount_page_uses_remapped_interval_limit(): void {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		$start = new DateTimeImmutable( '2021-01-01 00:00:00' );
		for ( $day_offset = 0; $day_offset < 20; $day_offset++ ) {
			$order_id = 910001 + $day_offset;
			$date     = $start->modify( "+{$day_offset} days" )->setTime( 12, 0 )->format( 'Y-m-d H:i:s' );
			$wpdb->insert(
				$wpdb->prefix . 'wc_order_coupon_lookup',
				array(
					'order_id'        => $order_id,
					'coupon_id'       => 1,
					'date_created'    => $date,
					'discount_amount' => 20 - $day_offset,
				)
			);
			$wpdb->insert(
				$wpdb->prefix . 'wc_order_stats',
				array(
					'order_id'         => $order_id,
					'parent_id'        => 0,
					'date_created'     => $date,
					'date_created_gmt' => $date,
					'date_paid'        => $date,
					'date_completed'   => $date,
					'status'           => 'wc-completed',
					'customer_id'      => 1,
				)
			);
		}

		$data_store = new CouponsStatsDataStore();
		$data       = json_decode(
			wp_json_encode(
				$data_store->get_data(
					array(
						'after'    => '2021-01-01 00:00:00',
						'before'   => '2021-01-30 23:59:59',
						'interval' => 'day',
						'orderby'  => 'amount',
						'order'    => 'asc',
						'page'     => 2,
						'per_page' => 5,
					)
				)
			),
			true
		);

		$this->assertSame(
			array( '2021-01-26', '2021-01-27', '2021-01-28', '2021-01-29', '2021-01-30' ),
			wp_list_pluck( $data['intervals'], 'interval' )
		);
		$this->assertSame(
			array( 0, 0, 0, 0, 0 ),
			array_map(
				static function ( $interval ) {
					return $interval['subtotals']['amount'];
				},
				$data['intervals']
			)
		);
	}
}
