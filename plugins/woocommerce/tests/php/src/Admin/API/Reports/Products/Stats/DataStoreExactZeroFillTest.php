<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Products\Stats;

use Automattic\WooCommerce\Admin\API\Reports\Products\Stats\DataStore as ProductsStatsDataStore;
use WC_Helper_Reports;
use WC_Product_Simple;
use WC_Unit_Test_Case;

/**
 * Tests exact zero-fill behavior in the Products Stats DataStore.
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
	 * @testdox Exact zero-fill keeps a usable interval limit for product segments.
	 */
	public function test_exact_zero_fill_keeps_segments_for_reported_interval(): void {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Segmented product' );
		$product->set_regular_price( 10 );
		$product->save();

		foreach ( array( 60, -10 ) as $day_offset => $net_revenue ) {
			$date     = '2021-01-0' . ( $day_offset + 1 ) . ' 12:00:00';
			$order_id = 920001 + $day_offset;

			$wpdb->insert(
				$wpdb->prefix . 'wc_order_stats',
				array(
					'order_id'           => $order_id,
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
			$wpdb->insert(
				$wpdb->prefix . 'wc_order_product_lookup',
				array(
					'order_item_id'         => 930001 + $day_offset,
					'order_id'              => $order_id,
					'product_id'            => $product->get_id(),
					'variation_id'          => 0,
					'customer_id'           => 1,
					'date_created'          => $date,
					'product_qty'           => 1,
					'product_net_revenue'   => $net_revenue,
					'product_gross_revenue' => $net_revenue,
				)
			);
		}

		$data_store = new ProductsStatsDataStore();
		$data       = json_decode(
			wp_json_encode(
				$data_store->get_data(
					array(
						'after'     => '2021-01-01 00:00:00',
						'before'    => '2021-01-03 23:59:59',
						'interval'  => 'day',
						'orderby'   => 'net_revenue',
						'order'     => 'desc',
						'page'      => 1,
						'per_page'  => 1,
						'segmentby' => 'product',
					)
				)
			),
			true
		);

		$this->assertCount( 1, $data['intervals'] );
		$this->assertSame( 60, $data['intervals'][0]['subtotals']['net_revenue'] );
		$this->assertEquals( $product->get_id(), $data['intervals'][0]['subtotals']['segments'][0]['segment_id'] );
		$this->assertSame( 60, $data['intervals'][0]['subtotals']['segments'][0]['subtotals']['net_revenue'] );
	}
}
