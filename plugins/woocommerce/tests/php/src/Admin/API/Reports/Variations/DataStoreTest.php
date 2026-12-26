<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Variations;

use Automattic\WooCommerce\Admin\API\Reports\Variations\DataStore;
use Automattic\WooCommerce\Admin\API\Reports\Variations\Stats\DataStore as StatsDataStore;
use Automattic\WooCommerce\Tests\Admin\API\Reports\RefundedOrdersTestTrait;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Unit_Test_Case;

/**
 * Tests for Variations report DataStore.
 */
class DataStoreTest extends WC_Unit_Test_Case {

	use RefundedOrdersTestTrait;

	/**
	 * @testdox Refunds lower a variation's items sold and net sales, but are not counted as orders in the table or in the summary above it.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $include_all_statuses Whether to exclude no statuses, which leaves the order stats table out of the query.
	 */
	public function test_refunds_are_not_counted_as_orders( bool $include_all_statuses ): void {
		if ( $include_all_statuses ) {
			add_filter( 'woocommerce_analytics_excluded_order_statuses', '__return_empty_array' );
		}

		$variation = $this->create_variation();
		$this->create_orders_with_refunds( $variation );

		$sut  = new DataStore();
		$data = $sut->get_data( $this->get_period_args() );
		$rows = array_column( $data->data, null, 'variation_id' );

		$this->assertArrayHasKey( $variation->get_id(), $rows );
		$row = $rows[ $variation->get_id() ];
		$this->assertSame( 5, $row['items_sold'], 'The refunded units should be taken off.' );
		$this->assertSame( 75.0, $row['net_revenue'], 'The refunded amounts should be taken off.' );
		$this->assertSame( 4, $row['orders_count'], 'The four orders should count once each, and their two refunds not at all.' );

		$stats = new StatsDataStore();
		$args  = array_merge( $this->get_period_args(), array( 'variation_includes' => array( $variation->get_id() ) ) );
		$this->assertSame( 4, $stats->get_data( $args )->totals->orders_count, 'The summary should show the same number of orders as the table.' );
	}

	/**
	 * Create a variation priced at $25.
	 *
	 * @return WC_Product_Variation
	 */
	private function create_variation(): WC_Product_Variation {
		$product = new WC_Product_Variable();
		$product->set_name( 'Shirt' );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_regular_price( '25' );
		$variation->save();

		return $variation;
	}
}
