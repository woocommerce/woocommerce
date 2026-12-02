<?php
/**
 * Reports product stats tests.
 *
 * @package WooCommerce\Admin\Tests\Orders
 * @todo Finish up unit testing to verify bug-free product reports.
 */

use Automattic\WooCommerce\Admin\API\Reports\GenericQuery;
use Automattic\WooCommerce\Admin\API\Reports\Products\DataStore as ProductsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Products\Stats\DataStore as ProductsStatsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\TimeInterval;
use Automattic\WooCommerce\Admin\ReportCSVExporter;
use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Reports product stats tests class
 *
 * @package WooCommerce\Admin\Tests\Orders
 * @todo Finish up unit testing to verify bug-free product reports.
 */
class WC_Admin_Tests_Reports_Products extends WC_Unit_Test_Case {
	/**
	 * Setup test case.
	 */
	public function setUp(): void {
		parent::setUp();

		// Force new logic of full refund in analytics/products.
		delete_option( 'woocommerce_analytics_uses_old_full_refund_data' );
	}

	/**
	 * Tear down test case.
	 */
	public function tearDown(): void {
		// Clean in case any test changes options.
		delete_option( 'woocommerce_analytics_uses_old_full_refund_data' );
		parent::tearDown();
	}

	/**
	 * Test the calculations and querying works correctly for the base case of 1 product.
	 *
	 * @since 3.5.0
	 */
	public function test_populate_and_query() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		// Test retrieving the stats through the data store.
		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0, // $25 * 4.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Test the ordering of results by product name
	 *
	 * @since 3.5.0
	 */
	public function test_order_by_product_name() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'A Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$product_2 = new WC_Product_Simple();
		$product_2->set_name( 'B Test Product' );
		$product_2->set_regular_price( 20 );
		$product_2->save();

		$date_created   = time();
		$date_created_2 = $date_created + 5;

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->set_date_created( $date_created );
		$order->save();

		$order_2 = WC_Helper_Order::create_order( 1, $product_2 );
		$order_2->set_status( OrderStatus::COMPLETED );
		$order_2->set_shipping_total( 10 );
		$order_2->set_discount_total( 20 );
		$order_2->set_discount_tax( 0 );
		$order_2->set_cart_tax( 5 );
		$order_2->set_shipping_tax( 2 );
		$order_2->set_total( 77 ); // $20x4 products + $10 shipping - $20 discount + $7 tax.
		$order_2->set_date_created( $date_created_2 );
		$order_2->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order_2->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		// Test retrieving the stats through the data store, default order by date/time desc.
		$args = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 2,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product_2->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 80.0, // $20 * 4.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
				1 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0, // $25 * 4.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the data store, order by product name asc.
		$args = array(
			'after'    => $start_time,
			'before'   => $end_time,
			'order_by' => 'product_name',
			'order'    => 'asc',
		);

		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 2,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0, // $25 * 4.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
				1 => array(
					'product_id'    => $product_2->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 80.0, // $20 * 4.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Test the extended info.
	 *
	 * @since 3.5.0
	 */
	public function test_extended_info() {
		WC_Helper_Reports::reset_stats_dbs();
		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 25 );
		$product->set_low_stock_amount( 5 );
		$product->save();

		$term = wp_insert_term( 'Test Category', 'product_cat' );
		wp_set_object_terms( $product->get_id(), $term['term_id'], 'product_cat' );

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'         => $start_time,
			'before'        => $end_time,
			'extended_info' => 1,
		);
		// Test retrieving the stats through the data store.
		$data = $data_store->get_data( $args );
		// Get updated product data.
		$product       = wc_get_product( $product->get_id() );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0, // $25 * 4.
					'orders_count'  => 1,
					'extended_info' => array(
						'name'             => $product->get_name(),
						'image'            => $product->get_image(),
						'permalink'        => $product->get_permalink(),
						'price'            => (float) $product->get_price(),
						'stock_status'     => $product->get_stock_status(),
						'stock_quantity'   => $product->get_stock_quantity(),
						'manage_stock'     => $product->get_manage_stock(),
						'low_stock_amount' => $product->get_low_stock_amount(),
						'category_ids'     => array_values( $product->get_category_ids() ),
						'sku'              => $product->get_sku(),
					),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );
	}

	/**
	 * Test variable products extended info.
	 *
	 * @since 3.5.0
	 */
	public function test_variable_product_extended_info() {
		WC_Helper_Reports::reset_stats_dbs();
		// Populate all of the data.
		$product = new WC_Product_Variable();
		$product->set_name( 'Test Product' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 25 );
		$product->set_low_stock_amount( 5 );
		$product->save();

		$variation = new WC_Product_Variation();
		$variation->set_name( 'Test Variation' );
		$variation->set_parent_id( $product->get_id() );
		$variation->set_attributes( array( 'pa_color' => 'green' ) );
		$variation->set_sku( 'test-sku' );
		$variation->set_regular_price( 25 );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 25 );
		$variation->set_low_stock_amount( 5 );
		$variation->save();

		$term = wp_insert_term( 'Test Category', 'product_cat' );
		wp_set_object_terms( $product->get_id(), $term['term_id'], 'product_cat' );

		$order = WC_Helper_Order::create_order( 1, $variation );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'         => $start_time,
			'before'        => $end_time,
			'extended_info' => 1,
		);
		// Test retrieving the stats through the data store.
		$data = $data_store->get_data( $args );
		// Get updated product data.
		$product       = wc_get_product( $product->get_id() );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0, // $25 * 4.
					'orders_count'  => 1,
					'extended_info' => array(
						'name'             => $product->get_name(),
						'image'            => $product->get_image(),
						'permalink'        => $product->get_permalink(),
						'price'            => (float) $product->get_price(),
						'stock_status'     => $product->get_stock_status(),
						'stock_quantity'   => $product->get_stock_quantity(),
						'manage_stock'     => $product->get_manage_stock(),
						'low_stock_amount' => $product->get_low_stock_amount(),
						'category_ids'     => array_values( $product->get_category_ids() ),
						'sku'              => $product->get_sku(),
						'variations'       => $product->get_children(),
					),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );
	}

	/**
	 * Tests that line item (partial) refunds are reflected in product stats.
	 */
	public function test_populate_and_partial_refund() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		// Add a partial refund to the order.
		foreach ( $order->get_items() as  $item_key => $item_values ) {
			$item_data = $item_values->get_data();
			$refund    = wc_create_refund(
				array(
					'amount'     => 12,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_data['id'] => array(
							'qty'          => 1,
							'refund_total' => 10,
						),
					),
				)
			);
			break;
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		// Test retrieving the stats through the data store.
		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 3,
					'net_revenue'   => 90.0, // $25 * 4 - $10 refund.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Partial refunds made before an order is set to Refunded.
	 *
	 * Each line is a quantity and a total. Each refund is a line index, a quantity and a total.
	 *
	 * @return array[]
	 */
	public function provide_partial_refunds_then_full_refund() {
		return array(
			'one unit of a line'                   => array(
				array( array( 4, 100 ) ),
				array( array( 0, 1, 25 ) ),
			),
			'one of two lines of the same product' => array(
				array( array( 4, 100 ), array( 1, 25 ) ),
				array( array( 1, 1, 25 ) ),
			),
			'two refunds of an uneven unit price'  => array(
				array( array( 3, 29 ) ),
				array( array( 0, 1, 29 / 3 ), array( 0, 1, 29 / 3 ) ),
			),
		);
	}

	/**
	 * Tests that a full refund after partial refunds counts only what the partial refunds left.
	 *
	 * @dataProvider provide_partial_refunds_then_full_refund
	 *
	 * @param array $lines   Order lines as quantity and total.
	 * @param array $refunds Partial refunds as line index, quantity and total.
	 */
	public function test_populate_partial_refunds_then_full_refund( $lines, $refunds ) {
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = new WC_Order();
		$items = array();
		foreach ( $lines as $line ) {
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( $line[0] );
			$item->set_subtotal( $line[1] );
			$item->set_total( $line[1] );
			$order->add_item( $item );
			$items[] = $item;
		}
		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals( false );
		$order->save();

		foreach ( $refunds as $refund ) {
			wc_create_refund(
				array(
					'amount'     => round( $refund[2], 2 ),
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$items[ $refund[0] ]->get_id() => array(
							'qty'          => $refund[1],
							'refund_total' => $refund[2],
						),
					),
				)
			);
		}
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$data       = ( new ProductsDataStore() )->get_data(
			array(
				'after'  => $start_time,
				'before' => $end_time,
			)
		);

		$this->assertSame( 0, (int) $data->data[0]['items_sold'] );
		$this->assertEquals( 0.0, $data->data[0]['net_revenue'] );
	}

	/**
	 * Tests that a full refund after fractional partial refunds leaves the line at zero units.
	 *
	 * Lookup rows store the quantity as a whole number, so two refunds of half a unit store zero units each.
	 */
	public function test_populate_fractional_partial_refunds_then_full_refund() {
		global $wpdb;
		WC_Helper_Reports::reset_stats_dbs();

		// Allow decimal quantities as a decimal stock setup does.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$product = new WC_Product_Simple();
			$product->set_name( 'Test Product' );
			$product->set_regular_price( 25 );
			$product->save();

			$order = new WC_Order();
			$item  = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_quantity( 4 );
			$item->set_subtotal( 100 );
			$item->set_total( 100 );
			$order->add_item( $item );
			$order->set_status( OrderStatus::COMPLETED );
			$order->calculate_totals( false );
			$order->save();

			for ( $i = 0; $i < 2; $i++ ) {
				wc_create_refund(
					array(
						'amount'     => 12.5,
						'order_id'   => $order->get_id(),
						'line_items' => array(
							$item->get_id() => array(
								'qty'          => 0.5,
								'refund_total' => 12.5,
							),
						),
					)
				);
			}
			WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

			$order = wc_get_order( $order->get_id() );
			$order->set_status( OrderStatus::REFUNDED );
			$order->save();
			WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

			$units = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT SUM( product_qty ) FROM %i WHERE product_id = %d',
					$wpdb->prefix . 'wc_order_product_lookup',
					$product->get_id()
				)
			);
			$this->assertSame( 0, $units );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
	}

	/**
	 * Tests that re-syncing a full refund removes an earlier row for a line that has nothing left to refund.
	 */
	public function test_resync_full_refund_removes_row_for_line_with_nothing_left() {
		global $wpdb;
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order  = WC_Helper_Order::create_order( 1, $product );
		$second = new WC_Order_Item_Product();
		$second->set_product( $product );
		$second->set_quantity( 1 );
		$second->set_subtotal( 25 );
		$second->set_total( 25 );
		$order->add_item( $second );
		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals();
		$order->save();

		wc_create_refund(
			array(
				'amount'     => 25,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$second->get_id() => array(
						'qty'          => 1,
						'refund_total' => 25,
					),
				),
			)
		);
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$order = wc_get_order( $order->get_id() );
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$full_refund = null;
		foreach ( wc_get_order( $order->get_id() )->get_refunds() as $refund ) {
			if ( 'full' === $refund->get_meta( '_refund_type' ) ) {
				$full_refund = $refund;
			}
		}
		$table = $wpdb->prefix . 'wc_order_product_lookup';

		// A row for the already refunded line, as an earlier calculation could have written it.
		$wpdb->insert(
			$table,
			array(
				'order_item_id'         => $second->get_id(),
				'order_id'              => $full_refund->get_id(),
				'product_id'            => $product->get_id(),
				'variation_id'          => 0,
				'customer_id'           => 0,
				'date_created'          => $full_refund->get_date_created()->date( 'Y-m-d H:i:s' ),
				'product_qty'           => -1,
				'product_net_revenue'   => -25,
				'product_gross_revenue' => -25,
				'coupon_amount'         => 0,
				'tax_amount'            => 0,
				'shipping_amount'       => 0,
				'shipping_tax_amount'   => 0,
			)
		);

		ProductsDataStore::sync_order_products( $full_refund->get_id() );

		$rows = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE order_id = %d AND order_item_id = %d',
				$table,
				$full_refund->get_id(),
				$second->get_id()
			)
		);
		$this->assertSame( 0, $rows );
	}

	/**
	 * Creates a completed order with a 10% tax on its lines and its shipping.
	 *
	 * @param array $lines    Unit price and quantity of each line.
	 * @param float $shipping Shipping cost before tax.
	 * @return array The order, its product line items, its shipping item and the tax rate ID.
	 */
	private function create_order_with_tax_and_shipping( array $lines, float $shipping ): array {
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '10',
				'tax_rate_name'     => 'tax',
				'tax_rate_order'    => '0',
				'tax_rate_shipping' => '1',
			)
		);

		$order = new WC_Order();
		foreach ( $lines as $line ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Test Product' );
			$product->set_regular_price( $line[0] );
			$product->save();
			$order->add_product( $product, $line[1] );
		}
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_method_id( 'flat_rate' );
		$shipping_item->set_total( $shipping );
		$order->add_item( $shipping_item );
		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals( true );
		$order->save();

		return array( $order, array_values( $order->get_items() ), $shipping_item, $rate_id );
	}

	/**
	 * Sets an order to Refunded and returns the sums of its product lookup rows, refunds included.
	 *
	 * @param WC_Order $order The order.
	 * @return array Sums of tax, shipping and shipping tax, keyed by product ID.
	 */
	private function refund_order_and_sum_product_rows( WC_Order $order ): array {
		global $wpdb;

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );
		$order = wc_get_order( $order->get_id() );
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();
		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT lookup.product_id, SUM( lookup.tax_amount ) AS tax, SUM( lookup.shipping_amount ) AS shipping, SUM( lookup.shipping_tax_amount ) AS shipping_tax
				FROM %i AS lookup
				INNER JOIN %i AS stats ON stats.order_id = lookup.order_id
				WHERE stats.order_id = %d OR stats.parent_id = %d
				GROUP BY lookup.product_id',
				$wpdb->prefix . 'wc_order_product_lookup',
				$wpdb->prefix . 'wc_order_stats',
				$order->get_id(),
				$order->get_id()
			),
			OBJECT_K
		);

		return array_map( 'get_object_vars', $rows );
	}

	/**
	 * @testdox A full refund after a partial refund of one unit takes only the tax and shipping the line has left.
	 */
	public function test_full_refund_after_partial_refund_takes_remaining_tax_and_shipping() {
		WC_Helper_Reports::reset_stats_dbs();
		list( $order, $items, , $rate_id ) = $this->create_order_with_tax_and_shipping( array( array( 25, 4 ) ), 10 );

		wc_create_refund(
			array(
				'amount'     => 27.5,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$items[0]->get_id() => array(
						'qty'          => 1,
						'refund_total' => 25,
						'refund_tax'   => array( $rate_id => 2.5 ),
					),
				),
			)
		);

		$sums = $this->refund_order_and_sum_product_rows( $order );

		$product_sums = $sums[ $items[0]->get_product_id() ];
		$this->assertEqualsWithDelta( 0, $product_sums['tax'], 0.000001, 'The line tax should net to zero.' );
		$this->assertEqualsWithDelta( 0, $product_sums['shipping'], 0.000001, 'The line shipping should net to zero.' );
		$this->assertEqualsWithDelta( 0, $product_sums['shipping_tax'], 0.000001, 'The line shipping tax should net to zero.' );
	}

	/**
	 * @testdox A full refund after a partial refund with shipping takes only the shipping and shipping tax the order has left.
	 */
	public function test_full_refund_after_partial_refund_with_shipping_takes_remaining_shipping() {
		WC_Helper_Reports::reset_stats_dbs();
		list( $order, $items, $shipping_item, $rate_id ) = $this->create_order_with_tax_and_shipping( array( array( 25, 4 ), array( 10, 2 ) ), 12 );

		wc_create_refund(
			array(
				'amount'     => 34.1,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$items[0]->get_id()      => array(
						'qty'          => 1,
						'refund_total' => 25,
						'refund_tax'   => array( $rate_id => 2.5 ),
					),
					$shipping_item->get_id() => array(
						'qty'          => 0,
						'refund_total' => 6,
						'refund_tax'   => array( $rate_id => 0.6 ),
					),
				),
			)
		);

		$sums = $this->refund_order_and_sum_product_rows( $order );

		$this->assertEqualsWithDelta( 0, array_sum( array_column( $sums, 'tax' ) ), 0.000001, 'The order tax should net to zero.' );
		$this->assertEqualsWithDelta( 0, array_sum( array_column( $sums, 'shipping' ) ), 0.000001, 'The order shipping should net to zero.' );
		$this->assertEqualsWithDelta( 0, array_sum( array_column( $sums, 'shipping_tax' ) ), 0.000001, 'The order shipping tax should net to zero.' );
	}

	/**
	 * @testdox Should not throw DivisionByZeroError when syncing a monetary-only refund (qty 0) with float quantities.
	 *
	 * Reproduces WOOPLUG-6639. When a store uses decimal/float stock amounts (e.g. WCPOS),
	 * a monetary-only partial refund creates a refund line item with qty 0. The refund's
	 * get_item_count() then returns float 0.0, which the strict `0 === $order_items` guard
	 * in OrderTraits::get_item_shipping_amount() does not catch, causing a Division by zero.
	 */
	public function test_sync_monetary_only_refund_with_float_quantities() {
		WC_Helper_Reports::reset_stats_dbs();

		// Simulate a decimal-quantity setup (e.g. WCPOS), which swaps WooCommerce's default
		// intval coercion for floatval so that stock amounts become floats. Removing intval first
		// makes the float coercion deterministic rather than relying on same-priority filter order.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		// Use try/finally so the filters are always restored to WooCommerce's default, even if an
		// assertion fails or sync_order_products() throws (the regression this test guards against),
		// to avoid leaking the float coercion into later tests.
		try {
			$product = new WC_Product_Simple();
			$product->set_name( 'Test Product' );
			$product->set_regular_price( 25 );
			$product->save();

			$order = WC_Helper_Order::create_order( 1, $product );
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_shipping_total( 10 );
			$order->set_total( 35 );
			$order->save();

			// Monetary-only refund: refund an amount against the line item without refunding any quantity.
			$refund = null;
			foreach ( $order->get_items() as $item_id => $item ) {
				$refund = wc_create_refund(
					array(
						'amount'     => 5,
						'order_id'   => $order->get_id(),
						'line_items' => array(
							$item_id => array(
								'qty'          => 0,
								'refund_total' => 5,
							),
						),
					)
				);
				break;
			}

			$this->assertNotWPError( $refund, 'Refund creation should succeed' );

			$data_store = new ProductsDataStore();
			$result     = $data_store->sync_order_products( $refund->get_id() );

			$this->assertTrue( $result, 'Syncing the refund should complete without a Division by zero error' );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			// Restore WooCommerce's default coercion for later tests.
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
	}

	/**
	 * Tests that full refunds are reflected in product stats.
	 *
	 * The full refunds here are the ones that change the order status to refunded.
	 * The refund type will be full but there will not be refund order line items.
	 */
	public function test_populate_and_full_refund() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::REFUNDED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		// Test retrieving the stats through the data store.
		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 0,
					'net_revenue'   => 0.0,
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Tests that line items that are all refunded are reflected in product stats.
	 *
	 * This is the case when all line items in an order are refunded each by 100%.
	 * The refund type will be full and there will be refund order line items.
	 */
	public function test_populate_and_refund_all_items_in_an_order() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		// Add a partial refund to the order.
		// This partial refund will refund all items in the order.
		foreach ( $order->get_items() as  $item_key => $item_values ) {
			$item_data = $item_values->get_data();
			$refund    = wc_create_refund(
				array(
					'amount'     => 97,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_data['id'] => array(
							'qty'          => 4,
							'refund_total' => 100,
						),
					),
				)
			);
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		// Test retrieving the stats through the data store.
		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 0,
					'net_revenue'   => 0.0, // $25 * 4 - $100 refund.
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Tests that shipping fee refunds are reflected in product stats.
	 * Shipping fee refund is a partial refund without line items.
	 */
	public function test_populate_and_shipping_fee_refund() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		// Add a partial refund without line items to the order.
		// Shipping fee refund is a partial refund without line items.
		foreach ( $order->get_items() as  $item_key => $item_values ) {
			$item_data = $item_values->get_data();
			$refund    = wc_create_refund(
				array(
					'amount'   => 10,
					'order_id' => $order->get_id(),
				)
			);
			break;
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'  => $start_time,
			'before' => $end_time,
		);

		// Test retrieving the stats through the data store.
		$data          = $data_store->get_data( $args );
		$expected_data = (object) array(
			'total'   => 1,
			'pages'   => 1,
			'page_no' => 1,
			'data'    => array(
				0 => array(
					'product_id'    => $product->get_id(),
					'items_sold'    => 4,
					'net_revenue'   => 100.0,
					'orders_count'  => 1,
					'extended_info' => new ArrayObject(),
				),
			),
		);
		$this->assertEquals( $expected_data, $data );

		// Test retrieving the stats through the generic query class.
		$query = new GenericQuery( $args, 'products' );
		$this->assertEquals( $expected_data, $query->get_data() );
	}

	/**
	 * Test that filters get properly parsed for CSV exports.
	 * See: https://github.com/woocommerce/woocommerce-admin/issues/5503.
	 *
	 * @since 3.5.0
	 */
	public function test_report_export_arguments() {
		WC_Helper_Reports::reset_stats_dbs();

		// Populate all of the data.
		$product = new WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_shipping_total( 10 );
		$order->set_discount_total( 20 );
		$order->set_discount_tax( 0 );
		$order->set_cart_tax( 5 );
		$order->set_shipping_tax( 2 );
		$order->set_total( 97 ); // $25x4 products + $10 shipping - $20 discount + $7 tax.
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$term = wp_insert_term( 'Unused Category', 'product_cat' );

		$data_store = new ProductsDataStore();
		$start_time = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() );
		$end_time   = gmdate( 'Y-m-d H:00:00', $order->get_date_created()->getOffsetTimestamp() + HOUR_IN_SECONDS );
		$args       = array(
			'after'             => $start_time,
			'before'            => $end_time,
			'category_includes' => array( $term['term_id'] ),
		);

		// Test retrieving the stats through the data store.
		$data = $data_store->get_data( $args );

		$expected_data = (object) array(
			'total'   => 0,
			'pages'   => 0,
			'page_no' => 1,
			'data'    => array(),
		);
		$this->assertEquals( $expected_data, $data );

		// Ensures the report params get mapped and sanitized for exports.
		do_action( 'rest_api_init' );

		$args = array(
			'after'      => $start_time,
			'before'     => $end_time,
			'categories' => $term['term_id'],
		);

		$expected_csv  = chr( 239 ) . chr( 187 ) . chr( 191 );
		$expected_csv .= '"Product title",SKU,"Items sold","N. Revenue",Orders,Category,Variations,Status,Stock';
		$expected_csv .= PHP_EOL;

		$export = new ReportCSVExporter( 'products', $args );
		$export->generate_file();
		if ( method_exists( $export, 'get_headers_row_file' ) ) {
			$actual_csv = $export->get_headers_row_file() . $export->get_file();
		} else {
			$actual_csv = $export->get_file();
		}

		$this->assertEquals( 100, $export->get_percent_complete() );
		$this->assertEquals( 0, $export->get_total_exported() );
		$this->assertEquals( $expected_csv, $actual_csv );
	}

	/**
	 * @testdox Should report nothing when the category and product filters have no product in common.
	 *
	 * An empty intersection was indistinguishable from an absent product filter, so both filters
	 * were dropped and the report covered every product instead of none.
	 */
	public function test_disjoint_category_and_product_filters() {
		WC_Helper_Reports::reset_stats_dbs();

		$in_category = new WC_Product_Simple();
		$in_category->set_name( 'In Category' );
		$in_category->set_regular_price( 25 );
		$in_category->save();

		$outside = new WC_Product_Simple();
		$outside->set_name( 'Outside Category' );
		$outside->set_regular_price( 25 );
		$outside->save();

		$term = wp_insert_term( 'Filtered Category', 'product_cat' );
		wp_set_object_terms( $in_category->get_id(), array( $term['term_id'] ), 'product_cat' );

		foreach ( array( $in_category, $outside ) as $product ) {
			$order = WC_Helper_Order::create_order( 1, $product );
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_total( 100 );
			$order->save();
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$data_store = new ProductsDataStore();
		$args       = array(
			'after'             => '2000-01-01 00:00:00',
			'before'            => '2100-01-01 00:00:00',
			'category_includes' => array( $term['term_id'] ),
			'product_includes'  => array( $outside->get_id() ),
		);

		$data = $data_store->get_data( $args );

		$this->assertEquals( 0, $data->total, 'A product filter that excludes every product in the category should report nothing' );
		$this->assertSame( array(), $data->data );

		$args['product_includes'] = array( $in_category->get_id() );

		$data = $data_store->get_data( $args );

		$this->assertEquals( 1, $data->total );
		$this->assertEquals( $in_category->get_id(), $data->data[0]['product_id'] );
	}

	/**
	 * @testdox Should report nothing when a product filter is combined with an empty category.
	 */
	public function test_product_filter_with_an_empty_category() {
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Uncategorized Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_total( 100 );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$term = wp_insert_term( 'Empty Category', 'product_cat' );

		$data_store = new ProductsDataStore();
		$data       = $data_store->get_data(
			array(
				'after'             => '2000-01-01 00:00:00',
				'before'            => '2100-01-01 00:00:00',
				'category_includes' => array( $term['term_id'] ),
				'product_includes'  => array( $product->get_id() ),
			)
		);

		$this->assertEquals( 0, $data->total, 'An empty category should keep forcing an empty set once a product filter is added' );
		$this->assertSame( array(), $data->data );
	}

	/**
	 * @testdox Should not answer a search from the report cache.
	 *
	 * Which products a term matches is resolved while the report runs, and nothing invalidates the
	 * report cache when a product is renamed, so a cached response would keep the old matches.
	 */
	public function test_a_search_is_not_answered_from_the_report_cache() {
		WC_Helper_Reports::reset_stats_dbs();

		$matching = new WC_Product_Simple();
		$matching->set_name( 'Cached Widget' );
		$matching->set_regular_price( 25 );
		$matching->save();

		$renamed = new WC_Product_Simple();
		$renamed->set_name( 'Cached Gadget' );
		$renamed->set_regular_price( 25 );
		$renamed->save();

		foreach ( array( $matching, $renamed ) as $product ) {
			$order = WC_Helper_Order::create_order( 1, $product );
			$order->set_status( OrderStatus::COMPLETED );
			$order->set_total( 100 );
			$order->save();
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$args = array(
			'after'  => '2000-01-01 00:00:00',
			'before' => '2100-01-01 00:00:00',
			'search' => array( 'Widget' ),
		);

		$data = ( new ProductsDataStore() )->get_data( $args );

		$this->assertEquals( 1, $data->total );
		$this->assertEquals( $matching->get_id(), $data->data[0]['product_id'] );

		$renamed->set_name( 'Renamed Widget' );
		$renamed->save();

		$data        = ( new ProductsDataStore() )->get_data( $args );
		$product_ids = wp_list_pluck( $data->data, 'product_id' );

		$this->assertEquals( 2, $data->total, 'A product renamed into the search term should show up right away' );
		$this->assertContains( $renamed->get_id(), $product_ids );

		$stats = ( new ProductsStatsDataStore() )->get_data( array_merge( $args, array( 'interval' => 'year' ) ) );

		$this->assertEquals( 2, $stats->totals->products_count, 'The stats endpoint should see the same matches' );
	}

	/**
	 * @testdox Should still run the cache opt out filter when the report carries a search.
	 *
	 * The parent implementation is what applies it, so returning before that runs would take the
	 * report out of the cache without telling the plugins listening.
	 */
	public function test_the_cache_opt_out_filter_runs_for_a_searched_report() {
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Filtered Widget' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_total( 100 );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$cache_keys = array();
		$record     = function ( $use_cache, $cache_key ) use ( &$cache_keys ) {
			$cache_keys[] = $cache_key;

			return $use_cache;
		};

		add_filter( 'woocommerce_analytics_report_should_use_cache', $record, 10, 2 );

		( new ProductsDataStore() )->get_data(
			array(
				'after'  => '2000-01-01 00:00:00',
				'before' => '2100-01-01 00:00:00',
				'search' => array( 'Widget' ),
			)
		);

		remove_filter( 'woocommerce_analytics_report_should_use_cache', $record, 10 );

		$this->assertSame( array( 'products' ), array_unique( $cache_keys ), 'A searched report should reach the filter under its own cache key' );
	}

	/**
	 * @testdox Should keep answering a report without a search from the cache.
	 */
	public function test_a_report_without_a_search_is_still_cached() {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Cached Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_total( 100 );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		$args = array(
			'after'  => '2000-01-01 00:00:00',
			'before' => '2100-01-01 00:00:00',
		);

		$data       = ( new ProductsDataStore() )->get_data( $args );
		$items_sold = $data->data[0]['items_sold'];

		// Change the report data behind the cache's back, so only a fresh query can see it.
		$wpdb->query( "UPDATE {$wpdb->prefix}wc_order_product_lookup SET product_qty = product_qty + 10" );

		$data = ( new ProductsDataStore() )->get_data( $args );

		$this->assertEquals( $items_sold, $data->data[0]['items_sold'], 'A report without a search should still be answered from the cache' );
	}

	/**
	 * @testdox Should not require a `search` argument from a caller that builds its own query arguments.
	 *
	 * `get_noncached_data()` is public, so an extension can call it with the arguments it put
	 * together before the search argument existed. Reading a key that is not there would warn.
	 */
	public function test_get_noncached_data_without_a_search_argument() {
		WC_Helper_Reports::reset_stats_dbs();

		$product = new WC_Product_Simple();
		$product->set_name( 'Direct Caller Product' );
		$product->set_regular_price( 25 );
		$product->save();

		$order = WC_Helper_Order::create_order( 1, $product );
		$order->set_status( OrderStatus::COMPLETED );
		$order->set_total( 100 );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// The defaults as they stood before `search` was added to them.
		$args = array(
			'per_page'          => 10,
			'page'              => 1,
			'order'             => 'DESC',
			'orderby'           => 'date',
			'before'            => new WC_DateTime( '2100-01-01 00:00:00' ),
			'after'             => new WC_DateTime( '2000-01-01 00:00:00' ),
			'fields'            => '*',
			'category_includes' => array(),
			'product_includes'  => array(),
			'extended_info'     => false,
		);

		$data = ( new ProductsDataStore() )->get_noncached_data( $args );

		$this->assertEquals( 1, $data->total );
		$this->assertEquals( $product->get_id(), $data->data[0]['product_id'] );

		$stats_data = (object) array(
			'totals'    => null,
			'intervals' => array(),
		);
		$stats      = ( new ProductsStatsDataStore() )->get_noncached_stats_data(
			array_merge( $args, array( 'interval' => 'year' ) ),
			array(
				'per_page' => 10,
				'offset'   => 0,
			),
			$stats_data,
			1
		);

		$this->assertEquals( 1, $stats->totals->products_count, 'The stats data store should take the same arguments' );
	}

	/**
	 * Tests the data stored in the wc_order_product_lookup table when a full refund is made.
	 *
	 * The full refunds here are the ones that change the order status to refunded.
	 * The refund type will be full but there will not be refund order line items.
	 */
	public function test_sync_order_products_full_refund() {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		// Enable Tax.
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Create a 10% tax rate.
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate'          => '10',
			'tax_rate_name'     => 'tax',
			'tax_rate_order'    => '0',
			'tax_rate_shipping' => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		// Create product 1 with price $25.
		$product_1 = new WC_Product_Simple();
		$product_1->set_name( 'Test Product 1' );
		$product_1->set_regular_price( 25 );
		$product_1->save();

		// Create product 2 with price $30.
		$product_2 = new WC_Product_Simple();
		$product_2->set_name( 'Test Product 2' );
		$product_2->set_regular_price( 30 );
		$product_2->save();

		// Create an order and add product_1 as the order item. The quantity is set to 4.
		$order = WC_Helper_Order::create_order( 1, $product_1 );

		// Add product_2 as the second order item. The quantity is set to 2.
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product_2,
				'quantity' => 2,
				'subtotal' => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
				'total'    => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
			)
		);
		$item->save();
		$order->add_item( $item );

		// Add a flat rate shipping method to the order. The shipping cost is $100.
		$rate          = new WC_Shipping_Rate( 'flat_rate_shipping', 'Flat rate shipping', '100', array(), 'flat_rate' );
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_props(
			array(
				'method_title' => $rate->label,
				'method_id'    => $rate->id,
				'total'        => wc_format_decimal( $rate->cost ),
				'taxes'        => $rate->taxes,
			)
		);
		foreach ( $rate->get_meta_data() as $key => $value ) {
			$shipping_item->add_meta_data( $key, $value, true );
		}
		// Remove existing shipping items that created by WC_Helper_Order::create_order.
		$order->remove_order_items( 'shipping' );
		$order->add_item( $shipping_item );

		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals( true );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Refund the order completely by changing the order status to refunded.
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Get the last order item from the order.
		$order_items   = $order->get_items();
		$order_item_id = end( $order_items )->get_id();

		// Get the refund order id.
		$refund_order_id = $order->get_refunds()[0]->get_id();

		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_item_id = %d AND order_id = %d",
				$order_item_id,
				$refund_order_id
			)
		);

		$this->assertEquals( '-2', $result[0]->product_qty );
		$this->assertEqualsWithDelta( -60.000000, $result[0]->product_net_revenue, 0.000001 );    // -($30 product_2 * 2).
		$this->assertEqualsWithDelta( -33.333333, $result[0]->shipping_amount, 0.000001 );        // -($100 shipping / 6 total items * 2 product_2 ).
		$this->assertEqualsWithDelta( -3.333333, $result[0]->shipping_tax_amount, 0.000001 );     // -($10 shipping tax / 6 total items * 2 product_2 ).
		$this->assertEqualsWithDelta( -6, $result[0]->tax_amount, 0.000001 );                     // -($30 product_2 * 10% tax * 2 quantity).
		$this->assertEquals( 0, $result[0]->coupon_amount );
		$this->assertEqualsWithDelta( -102.666667, $result[0]->product_gross_revenue, 0.000001 ); // product_net_revenue + shipping_amount + shipping_tax_amount + tax_amount.
	}

	/**
	 * Tests the data stored in the wc_order_product_lookup table when an order item is refunded then a full refund is made.
	 *
	 * The full refunds here are the ones that change the order status to refunded.
	 * The refund type will be full but there will not be refund order line items.
	 */
	public function test_sync_order_products_refund_one_product_then_full_refund() {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		// Enable Tax.
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Create a 10% tax rate.
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate'          => '10',
			'tax_rate_name'     => 'tax',
			'tax_rate_order'    => '0',
			'tax_rate_shipping' => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		// Create product 1 with price $25.
		$product_1 = new WC_Product_Simple();
		$product_1->set_name( 'Test Product 1' );
		$product_1->set_regular_price( 25 );
		$product_1->save();

		// Create product 2 with price $30.
		$product_2 = new WC_Product_Simple();
		$product_2->set_name( 'Test Product 2' );
		$product_2->set_regular_price( 30 );
		$product_2->save();

		// Create product 3 with price $40.
		$product_3 = new WC_Product_Simple();
		$product_3->set_name( 'Test Product 3' );
		$product_3->set_regular_price( 40 );
		$product_3->save();

		// Create an order and add product_1 as the order item. The quantity is set to 4.
		$order = WC_Helper_Order::create_order( 1, $product_1 );

		// Add product_2 as the second order item with quantity set to 2.
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product_2,
				'quantity' => 2,
				'subtotal' => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
				'total'    => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
			)
		);
		$item->save();
		$order->add_item( $item );

		// Add product_3 as the third order item with quantity set to 3.
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product_3,
				'quantity' => 3,
				'subtotal' => wc_get_price_excluding_tax( $product_3, array( 'qty' => 3 ) ),
				'total'    => wc_get_price_excluding_tax( $product_3, array( 'qty' => 3 ) ),
			)
		);
		$item->save();
		$order->add_item( $item );

		// Add a flat rate shipping method to the order. The shipping cost is $100.
		$rate          = new WC_Shipping_Rate( 'flat_rate_shipping', 'Flat rate shipping', '100', array(), 'flat_rate' );
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_props(
			array(
				'method_title' => $rate->label,
				'method_id'    => $rate->id,
				'total'        => wc_format_decimal( $rate->cost ),
				'taxes'        => $rate->taxes,
			)
		);
		foreach ( $rate->get_meta_data() as $key => $value ) {
			$shipping_item->add_meta_data( $key, $value, true );
		}
		// Remove existing shipping items that created by WC_Helper_Order::create_order.
		$order->remove_order_items( 'shipping' );
		$order->add_item( $shipping_item );

		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals( true );
		$order->save();

		// Refund the first order item completely.
		foreach ( $order->get_items() as  $item_key => $item_values ) {
			$item_data = $item_values->get_data();
			$refund    = wc_create_refund(
				array(
					'amount'     => 100,
					'order_id'   => $order->get_id(),
					'line_items' => array(
						$item_data['id'] => array(
							'qty'          => 4,
							'refund_total' => 100,
						),
					),
				)
			);
			break;
		}

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Refund the order completely by changing the order status to refunded.
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Get the last order item (product_3) from the order.
		$order_items   = $order->get_items();
		$order_item_id = end( $order_items )->get_id();

		// get_refunds() sorts newest first, so pick the full refund by its type rather than its position.
		$refund_order_id = 0;
		foreach ( wc_get_order( $order->get_id() )->get_refunds() as $refund ) {
			if ( 'full' === $refund->get_meta( '_refund_type' ) && ! $refund->get_items() ) {
				$refund_order_id = $refund->get_id();
			}
		}

		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_item_id = %d AND order_id = %d",
				$order_item_id,
				$refund_order_id
			)
		);

		$this->assertEquals( '-3', $result[0]->product_qty );
		$this->assertEquals( -120.000000, $result[0]->product_net_revenue ); // -($40 product_3 * 3).
		$this->assertEquals( -60.000000, $result[0]->shipping_amount );      // -($100 shipping / ( 9 total items - 4 refunded items ) * 3 product_3 ).
		$this->assertEquals( -6.000000, $result[0]->shipping_tax_amount );   // -($10 shipping tax / ( 9 total items - 4 refunded items ) * 3 product_3 ).
		$this->assertEquals( -12, $result[0]->tax_amount );                  // -($40 product_3 * 10% tax * 3 quantity ).
		$this->assertEquals( 0, $result[0]->coupon_amount );
		$this->assertEquals( -198, $result[0]->product_gross_revenue );      // product_net_revenue + shipping_amount + shipping_tax_amount + tax_amount.
	}

	/**
	 * Tests the data stored in the wc_order_product_lookup table when a full refund is made.
	 *
	 * The full refunds here are the ones that change the order status to refunded.
	 * The refund type will be full but there will not be refund order line items.
	 */
	public function test_sync_order_products_full_refund_compound_tax() {
		global $wpdb;

		WC_Helper_Reports::reset_stats_dbs();

		// Enable Tax.
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_calc_taxes', 'yes' );

		// Create a 10% tax rate for all countries.
		$tax_rate = array(
			'tax_rate_country'  => '',
			'tax_rate'          => '10',
			'tax_rate_name'     => 'tax',
			'tax_rate_shipping' => '1',
			'tax_rate_compound' => '1',
			'tax_rate_order'    => '1',
			'tax_rate_priority' => '1',
		);
		WC_Tax::_insert_tax_rate( $tax_rate );

		// Create a 5% tax rate for US.
		$us_tax_rate = array(
			'tax_rate_country'  => 'US',
			'tax_rate'          => '5',
			'tax_rate_name'     => 'US tax',
			'tax_rate_shipping' => '1',
			'tax_rate_compound' => '1',
			'tax_rate_order'    => '2',
			'tax_rate_priority' => '2',
		);
		WC_Tax::_insert_tax_rate( $us_tax_rate );

		// Create product 1 with price $25.
		$product_1 = new WC_Product_Simple();
		$product_1->set_name( 'Test Product 1' );
		$product_1->set_regular_price( 25 );
		$product_1->save();

		// Create product 2 with price $30.
		$product_2 = new WC_Product_Simple();
		$product_2->set_name( 'Test Product 2' );
		$product_2->set_regular_price( 30 );
		$product_2->save();

		// Create an order and add product_1 as the order item. The quantity is set to 4.
		$order = WC_Helper_Order::create_order( 1, $product_1 );

		// Add product_2 as the second order item. The quantity is set to 2.
		$item = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product_2,
				'quantity' => 2,
				'subtotal' => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
				'total'    => wc_get_price_excluding_tax( $product_2, array( 'qty' => 2 ) ),
			)
		);
		$item->save();
		$order->add_item( $item );

		// Add a flat rate shipping method to the order. The shipping cost is $100.
		$rate          = new WC_Shipping_Rate( 'flat_rate_shipping', 'Flat rate shipping', '100', array(), 'flat_rate' );
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_props(
			array(
				'method_title' => $rate->label,
				'method_id'    => $rate->id,
				'total'        => wc_format_decimal( $rate->cost ),
				'taxes'        => $rate->taxes,
			)
		);
		foreach ( $rate->get_meta_data() as $key => $value ) {
			$shipping_item->add_meta_data( $key, $value, true );
		}
		// Remove existing shipping items that created by WC_Helper_Order::create_order.
		$order->remove_order_items( 'shipping' );
		$order->add_item( $shipping_item );

		$order->set_status( OrderStatus::COMPLETED );
		$order->calculate_totals( true );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Refund the order completely by changing the order status to refunded.
		$order->set_status( OrderStatus::REFUNDED );
		$order->save();

		WC_Helper_Queue::run_all_pending( 'wc-admin-data' );

		// Get the last order item from the order.
		$order_items   = $order->get_items();
		$order_item_id = end( $order_items )->get_id();

		// Get the refund order id.
		$refund_order_id = $order->get_refunds()[0]->get_id();

		$result = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}wc_order_product_lookup WHERE order_item_id = %d AND order_id = %d",
				$order_item_id,
				$refund_order_id
			)
		);

		$this->assertEquals( '-2', $result[0]->product_qty );
		$this->assertEqualsWithDelta( -60.000000, $result[0]->product_net_revenue, 0.000001 ); // -($30 product_2 * 2).
		$this->assertEqualsWithDelta( -33.333333, $result[0]->shipping_amount, 0.000001 );     // -($100 shipping / 6 total items * 2 product_2 ).

		// 10% tax: $100 shipping * 0.1 = $10.
		// 5% compound tax: $100 shipping * 1.1 * 0.05 = $5.5.
		// -($10 + $5.5) / 6 total items * 2 product_2 = -$5.166667.
		$this->assertEqualsWithDelta( -5.166667, $result[0]->shipping_tax_amount, 0.000001 );

		// 10% tax: $30 product_2 * 0.1 = $3.
		// 5% compound tax: $30 product_2 * 1.1 * 0.05 = $1.65.
		// -($3 + $1.65) * 2 quantity = -$9.3.
		$this->assertEqualsWithDelta( -9.3, $result[0]->tax_amount, 0.000001 );

		$this->assertEquals( 0, $result[0]->coupon_amount );
		$this->assertEqualsWithDelta( -107.8, $result[0]->product_gross_revenue, 0.000001 ); // product_net_revenue + shipping_amount + shipping_tax_amount + tax_amount.
	}
}
