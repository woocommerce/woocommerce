<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports\Categories;

use Automattic\WooCommerce\Admin\API\Reports\Categories\DataStore;
use Automattic\WooCommerce\Tests\Admin\API\Reports\RefundedOrdersTestTrait;
use WC_Product_Simple;
use WC_Unit_Test_Case;

/**
 * Tests for Categories report DataStore.
 */
class DataStoreTest extends WC_Unit_Test_Case {

	use RefundedOrdersTestTrait;

	/**
	 * @testdox Refunds lower a category's items sold and net sales, but are not counted as orders.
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

		$category = wp_insert_term( 'Refunded category', 'product_cat' );
		$product  = new WC_Product_Simple();
		$product->set_name( 'Shirt' );
		$product->set_regular_price( '25' );
		$product->set_category_ids( array( $category['term_id'] ) );
		$product->save();
		$this->create_orders_with_refunds( $product );

		$sut  = new DataStore();
		$data = $sut->get_data( array_merge( $this->get_period_args(), array( 'orderby' => 'category_id' ) ) );
		$rows = array_column( $data->data, null, 'category_id' );

		$this->assertArrayHasKey( $category['term_id'], $rows );
		$row = $rows[ $category['term_id'] ];
		$this->assertSame( 5, $row['items_sold'], 'The refunded units should be taken off.' );
		$this->assertSame( 75.0, $row['net_revenue'], 'The refunded amounts should be taken off.' );
		$this->assertSame( 4, $row['orders_count'], 'The four orders should count once each, and their two refunds not at all.' );
	}
}
