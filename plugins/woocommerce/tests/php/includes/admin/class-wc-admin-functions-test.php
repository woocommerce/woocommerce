<?php
/**
 * Unit tests for the WC_Admin_Functions_Test class
 *
 * @package WooCommerce\Tests\Admin
 */

use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\CostOfGoodsSold\CogsAwareUnitTestSuiteTrait;

/**
 * Class WC_Admin_Functions_Test
 */
class WC_Admin_Functions_Test extends \WC_Unit_Test_Case {
	use CogsAwareUnitTestSuiteTrait;

	/**
	 * Load up the importer classes since they aren't loaded by default.
	 */
	public function setUp(): void {
		parent::setUp();

		$bootstrap = \WC_Unit_Tests_Bootstrap::instance();
		require_once $bootstrap->plugin_dir . '/includes/admin/wc-admin-functions.php';
	}

	/**
	 * Test wc_get_current_admin_url() function.
	 */
	public function test_wc_get_current_admin_url() {
		// Since REQUEST_URI is empty on unit tests it should return an empty string.
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			$this->assertEquals( '', wc_get_current_admin_url() );
		}

		// Test with REQUEST_URI.
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=wc-admin&foo=bar';
		$this->assertEquals( admin_url( 'admin.php?page=wc-admin&foo=bar' ), wc_get_current_admin_url() );

		// Test if nonce gets removed.
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=wc-admin&_wpnonce=xxxxxxxxxxxx';
		$this->assertEquals( admin_url( 'admin.php?page=wc-admin' ), wc_get_current_admin_url() );
	}

	/**
	 * Test adjust line item function when order does not have meta `_reduced_stock` already.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/27445.
	 */
	public function test_wc_maybe_adjust_line_item_product_stock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1000 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order_item_id = $order->add_product( $product, 10 );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 1000, $product->get_stock_quantity() );

		$order_item = new WC_Order_Item_Product( $order_item_id );
		wc_maybe_adjust_line_item_product_stock( $order_item );

		// Stocks should have been reduced now.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 990, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is deleted after a full refund with restock.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/27504.
	 */
	public function test_admin_delete_order_item_after_full_refund_restock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 10,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => true,
		);

		wc_create_refund( $args );

		$order->remove_item( $order_item_id );
		$order->save();

		$order_item->delete_meta_data( '_reduced_stock' );

		wc_maybe_adjust_line_item_product_stock( $order_item, 0 );

		$product = wc_get_product( $product->get_id() );

		// Stocks should have been increased back to original level.
		$this->assertEquals( 100, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is deleted after a full refund with no restock.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/27504.
	 */
	public function test_admin_delete_order_item_after_full_refund_no_restock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 10,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => false,
		);

		wc_create_refund( $args );

		$order->remove_item( $order_item_id );
		$order->save();

		wc_maybe_adjust_line_item_product_stock( $order_item, 0 );

		$product = wc_get_product( $product->get_id() );

		// Stocks should have been increased back to original level.
		$this->assertEquals( 100, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is deleted after a partial refund with restock.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/27504.
	 */
	public function test_admin_delete_order_item_after_partial_refund_restock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 5,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => true,
		);

		wc_create_refund( $args );

		$order->remove_item( $order_item_id );
		$order->save();

		$order_item->update_meta_data( '_reduced_stock', 5 );

		wc_maybe_adjust_line_item_product_stock( $order_item, 0 );

		$product = wc_get_product( $product->get_id() );

		// Stocks should have been increased back to original level.
		$this->assertEquals( 100, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is deleted after a partial refund with no restock.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/27504.
	 */
	public function test_admin_delete_order_item_after_partial_refund_no_restock() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 5,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => false,
		);

		wc_create_refund( $args );

		$order->remove_item( $order_item_id );
		$order->save();

		$order_item->update_meta_data( '_reduced_stock', 5 );

		wc_maybe_adjust_line_item_product_stock( $order_item, 0 );

		$product = wc_get_product( $product->get_id() );

		// Stocks should have been increased to original amount minus the partially refunded stock.
		$this->assertEquals( 95, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is refunded with restock and then update order.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/29502.
	 */
	public function test_admin_refund_with_restock_and_update_order() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();

		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 5,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => true,
		);

		wc_create_refund( $args );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );

		// Stocks should remain unchanged from after restocking via refund operation.
		$this->assertEquals( 95, $product->get_stock_quantity() );

		// Repeating steps above again to make sure nothing changes.
		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );

		// Stocks should remain unchanged from after restocking via refund operation.
		$this->assertEquals( 95, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function when order item is refunded without restock and then update order.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/29502.
	 */
	public function test_admin_refund_without_restock_and_update_order() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 100 );
		$product->set_price( 100 );
		$product->set_regular_price( 100 );
		$product->save();

		$order = WC_Helper_Order::create_order();

		$order->set_status( OrderStatus::ON_HOLD );
		$order_item_id = $order->add_product( $product, 10 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Stocks have not reduced yet.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 100, $product->get_stock_quantity() );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 90, $product->get_stock_quantity() );

		$args = array(
			'amount'         => 10,
			'order_id'       => $order->get_id(),
			'line_items'     => array(
				$order_item_id => array(
					'qty'          => 5,
					'refund_total' => 0,
				),
			),
			'refund_payment' => false,
			'restock_items'  => false,
		);

		wc_create_refund( $args );

		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );

		// Stocks should remain unchanged from the original order.
		$this->assertEquals( 90, $product->get_stock_quantity() );

		// Repeating steps above again to make sure nothing changes.
		wc_maybe_adjust_line_item_product_stock( $order_item );

		$product = wc_get_product( $product->get_id() );

		// Stocks should remain unchanged from the original order.
		$this->assertEquals( 90, $product->get_stock_quantity() );
	}

	/**
	 * Test adjust line item function that results in negative stock quantities.
	 * Ensures stock adjustments work correctly when inventory goes negative.
	 *
	 * Covers the scenario where:
	 * 1. Product starts with stock of 1
	 * 2. Order line item quantity is edited from 2 to 5 (increasing by 3)
	 * 3. Stock should go negative: 1 - 3 = -2
	 */
	public function test_wc_maybe_adjust_line_item_product_stock_negative_inventory() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->set_backorders( 'yes' );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order_item_id = $order->add_product( $product, 2 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Verify initial stock.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( 1, $product->get_stock_quantity() );

		// Actually reduce stock for this order item (simulating initial order processing).
		wc_maybe_adjust_line_item_product_stock( $order_item, 2 );

		// This should have made stock negative: 1 - 2 = -1.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -1, $product->get_stock_quantity(), 'Stock should be -1 after reducing by 2 from initial stock of 1' );

		// Now edit the order item quantity from 2 to 5 (increasing by 3).
		$order_item->set_quantity( 5 );
		$result = wc_maybe_adjust_line_item_product_stock( $order_item, 5 );

		// Verify the function returned expected change data.
		$this->assertIsArray( $result, 'Stock adjustment should return change data array' );
		$this->assertArrayHasKey( 'from', $result, 'Result should contain from value' );
		$this->assertArrayHasKey( 'to', $result, 'Result should contain to value' );

		// Verify stock was decreased by 3 more (from -1 to -4).
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -4, $product->get_stock_quantity(), 'Stock should be adjusted from -1 to -4 when increasing order quantity by 3' );

		// Verify the _reduced_stock meta was updated.
		$order_item = new WC_Order_Item_Product( $order_item_id );
		$this->assertEquals( 5, $order_item->get_meta( '_reduced_stock', true ), 'Reduced stock meta should be updated to new quantity' );
	}

	/**
	 * Test adjust line item function - decrease order quantity with already negative stock.
	 * Tests the scenario where we reduce order quantity and return stock to negative inventory.
	 */
	public function test_wc_maybe_adjust_line_item_product_stock_negative_inventory_decrease_quantity() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->set_backorders( 'yes' );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order_item_id = $order->add_product( $product, 5 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Actually reduce stock for this order item (simulating initial order processing).
		wc_maybe_adjust_line_item_product_stock( $order_item, 5 );

		// This should have made stock negative: 1 - 5 = -4.
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -4, $product->get_stock_quantity(), 'Stock should be -4 after reducing by 5 from initial stock of 1' );

		// Now edit the order item quantity from 5 to 3 (decreasing by 2).
		$order_item->set_quantity( 3 );
		$result = wc_maybe_adjust_line_item_product_stock( $order_item, 3 );

		// Verify the function returned expected change data.
		$this->assertIsArray( $result, 'Stock adjustment should return change data array' );

		// Verify stock was increased by 2 (from -4 to -2).
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -2, $product->get_stock_quantity(), 'Stock should be adjusted from -4 to -2 when decreasing order quantity by 2' );

		// Verify the _reduced_stock meta was updated.
		$order_item = new WC_Order_Item_Product( $order_item_id );
		$this->assertEquals( 3, $order_item->get_meta( '_reduced_stock', true ), 'Reduced stock meta should be updated to new quantity' );
	}

	/**
	 * Test adjust line item function when backorders are NOT enabled.
	 * Tests the scenario where stock adjustments are made when backorders are disabled.
	 * WooCommerce should still handle the stock adjustment calculations correctly.
	 */
	public function test_wc_maybe_adjust_line_item_product_stock_no_backorders() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1 );
		$product->set_backorders( 'no' );
		$product->save();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order_item_id = $order->add_product( $product, 2 );
		$order_item    = new WC_Order_Item_Product( $order_item_id );

		// Actually reduce stock for this order item (simulating initial order processing).
		wc_maybe_adjust_line_item_product_stock( $order_item, 2 );

		// This should have made stock negative: 1 - 2 = -1 (even with backorders disabled, stock can go negative).
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -1, $product->get_stock_quantity(), 'Stock should be -1 after reducing by 2 from initial stock of 1, even with backorders disabled' );

		// Now edit the order item quantity from 2 to 4 (increasing by 2).
		$order_item->set_quantity( 4 );
		$result = wc_maybe_adjust_line_item_product_stock( $order_item, 4 );

		// Verify the function returned expected change data.
		$this->assertIsArray( $result, 'Stock adjustment should return change data array' );

		// Verify stock was decreased by 2 more (from -1 to -3).
		$product = wc_get_product( $product->get_id() );
		$this->assertEquals( -3, $product->get_stock_quantity(), 'Stock should be adjusted from -1 to -3 when increasing order quantity by 2, regardless of backorder setting' );

		// Verify the _reduced_stock meta was updated.
		$order_item = new WC_Order_Item_Product( $order_item_id );
		$this->assertEquals( 4, $order_item->get_meta( '_reduced_stock', true ), 'Reduced stock meta should be updated to new quantity' );
	}

	/**
	 * @testdox Updating an order preserves historical costs only when the completed sale is unchanged.
	 *
	 * @dataProvider order_cost_update_provider
	 *
	 * @param string $status   Stored order status.
	 * @param string $quantity Submitted quantity.
	 * @param float  $expected Expected cost after saving.
	 */
	public function test_order_cost_on_admin_update( string $status, string $quantity, float $expected ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( $status );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		$product->set_cogs_value( 10 );
		$product->save();
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => $quantity ),
			)
		);

		$saved = new WC_Order( $order->get_id() );
		$item  = new WC_Order_Item_Product( $item_id );
		$this->assertSame( $expected, $saved->get_cogs_total_value() );
		$this->assertSame( $expected, $item->get_cogs_value() );
	}

	/**
	 * Order updates after the product cost changes from 8 to 10.
	 *
	 * @return array
	 */
	public static function order_cost_update_provider(): array {
		return array(
			'unchanged completed order'  => array( OrderStatus::COMPLETED, '5', 40.0 ),
			'quantity changed'           => array( OrderStatus::COMPLETED, '3', 30.0 ),
			'completing a pending order' => array( OrderStatus::PENDING, '5', 50.0 ),
		);
	}

	/**
	 * @testdox A transient failure loading the completed order cannot turn Update into a reprice.
	 */
	public function test_completed_order_initial_lookup_failure(): void {
		$this->enable_cogs_feature();
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order->add_product( $product, 5 );
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();
		wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
		$fail_once = static function () use ( &$fail_once ) {
			remove_filter( 'woocommerce_order_class', $fail_once );
			return 'MissingOrderClass';
		};
		add_filter( 'woocommerce_order_class', $fail_once );
		$errors = WC_Admin_Meta_Boxes::$meta_box_errors;
		try {
			$result = wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
			$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
			$this->assertFalse( $result );
			$this->assertCount( count( $errors ) + 1, WC_Admin_Meta_Boxes::$meta_box_errors );
		} finally {
			WC_Admin_Meta_Boxes::$meta_box_errors = $errors;
		}
	}

	/**
	 * @testdox A missing cost after a submitted configuration change is reported to the editor.
	 */
	public function test_completed_order_uncosted_configuration_change(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$meta_id = wc_add_order_item_meta( $item_id, 'Size', 'Medium' );
		add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
		// phpcs:disable WordPress.DB.SlowDBQuery -- Order editor form fields.
		$fields = array(
			'order_item_id' => array( $item_id ),
			'meta_key'      => array( $item_id => array( $meta_id => 'Size' ) ),
			'meta_value'    => array( $item_id => array( $meta_id => 'Large' ) ),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A product excluded from costs by a filter does not block edits to another line.
	 */
	public function test_edit_with_uncosted_product(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$other   = $order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) use ( $other ) {
				return $other === $item->get_id() ? null : $cost;
			},
			10,
			2
		);
		$order->calculate_totals();

		$fields = array(
			'order_item_id'  => array( $item_id ),
			'order_item_qty' => array( $item_id => '3' ),
		);
		$this->assertNotFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		$this->assertSame( 24.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A callback reading the parent after each filtered item save sees the latest line amounts.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, true]
	 *           [true, true]
	 *
	 * @param bool $delete  Whether the middle item is removed.
	 * @param bool $reindex Whether an extension reindexes the parent's item list.
	 */
	public function test_filtered_item_save_parent_subtotal( bool $delete, bool $reindex = false ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::PENDING ) );
		$first   = $order->add_product( $product, 1 );
		$middle  = $delete ? $order->add_product( $product, 1 ) : 0;
		$second  = $order->add_product( $product, 1 );
		$order->calculate_totals();
		add_filter( 'woocommerce_load_order_item_cogs_value', 'floatval' );
		if ( $reindex ) {
			add_filter( 'woocommerce_order_get_items', 'array_values' );
		}
		$totals = array();
		add_action(
			'woocommerce_update_order_item',
			static function ( $id, $item ) use ( &$totals ) {
				$totals[] = (float) $item->get_order()->get_subtotal();
			},
			10,
			2
		);
		$amounts = array(
			$first  => '15',
			$second => '20',
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_item_id'  => array_filter( array( $first, $middle, $second ) ),
				'order_item_qty' => $delete ? array( $middle => '0' ) : array(),
				'line_total'     => $amounts,
				'line_subtotal'  => $amounts,
			)
		);
		$this->assertSame( array( $delete ? 35.0 : 25.0, 35.0 ), array_slice( $totals, 0, 2 ) );
	}

	/**
	 * @testdox Resolving the parent for a filtered cost does not reload the order for every submitted row.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $completed Whether the order is completed or pending.
	 */
	public function test_filtered_item_save_parent_reads( bool $completed ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => $completed ? OrderStatus::COMPLETED : OrderStatus::PENDING ) );
		$ids     = array();
		for ( $i = 0; $i < 5; ++$i ) {
			$ids[] = $order->add_product( $product, 1 );
		}
		$order->calculate_totals();
		add_filter( 'woocommerce_load_order_item_cogs_value', 'floatval' );
		$reads = array();
		$loads = array();
		foreach ( array( array( $ids[0] ), $ids, $ids ) as $index => $rows ) {
			$before = did_filter( 'woocommerce_order_class' );
			$loaded = did_filter( 'woocommerce_load_order_item_cogs_value' );
			wc_save_order_items(
				$order->get_id(),
				array(
					'order_status'   => $completed ? OrderInternalStatus::COMPLETED : OrderInternalStatus::PENDING,
					'order_item_id'  => $rows,
					'order_item_qty' => 2 === $index ? array_fill_keys( array( $ids[1], $ids[3] ), '0' ) : array(),
				)
			);
			$loads[] = did_filter( 'woocommerce_load_order_item_cogs_value' ) - $loaded;
			$reads[] = did_filter( 'woocommerce_order_class' ) - $before;
		}
		$this->assertLessThanOrEqual( $reads[0], $reads[1] );
		$this->assertLessThanOrEqual( $loads[1], $loads[2] );
	}

	/**
	 * @testdox A cost filter does not add parent reads when stock changes or items are removed.
	 */
	public function test_filtered_stock_adjustment_parent_reads(): void {
		$this->enable_cogs_feature();
		$reads = array();
		// Product sales independently loads the parent on quantity changes. Compare identical edits.
		foreach ( array( false, true ) as $filtered ) {
			$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 100 );
			$product->save();
			$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
			$ids   = array();
			for ( $i = 0; $i < 5; ++$i ) {
				$ids[] = $order->add_product( $product );
			}
			$order->calculate_totals();
			if ( $filtered ) {
				add_filter( 'woocommerce_load_order_item_cogs_value', 'floatval' );
			}
			foreach ( array( array_fill_keys( $ids, '2' ), array_fill_keys( array( $ids[1], $ids[3] ), '0' ) ) as $qty ) {
				$before = did_filter( 'woocommerce_order_class' );
				wc_save_order_items(
					$order->get_id(),
					array(
						'order_status'   => OrderInternalStatus::COMPLETED,
						'order_item_id'  => array_keys( $qty ),
						'order_item_qty' => $qty,
					)
				);
				$reads[ (int) $filtered ][] = did_filter( 'woocommerce_order_class' ) - $before;
			}
			$this->assertSame( 94, wc_get_product( $product->get_id() )->get_stock_quantity() );
		}
		$this->assertSame( $reads[0], $reads[1] );
	}

	/**
	 * A failed calculation before the order write discards unsaved costs from the entire calculation.
	 *
	 * @testWith ["auto"]
	 *           ["before"]
	 *           ["after"]
	 *           ["success_first"]
	 *           ["late"]
	 *
	 * @param string $explicit When the callback asks for an explicit calculation.
	 */
	public function test_completed_order_late_cost_failure( string $explicit ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		add_action(
			in_array( $explicit, array( 'before', 'success_first', 'late' ), true ) ? 'woocommerce_order_before_calculate_totals' : 'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $product, $explicit ) {
				if ( 'success_first' === $explicit || 'late' === $explicit ) {
					$current->calculate_cogs_total_value();
				}
				$line = new WC_Order_Item_Product();
				$line->set_product( $product );
				$current->add_item( $line );
				if ( in_array( $explicit, array( 'before', 'after' ), true ) ) {
					$current->calculate_cogs_total_value();
				}
			},
			10,
			2
		);
		if ( 'late' === $explicit ) {
			add_action(
				'woocommerce_order_after_calculate_totals',
				static function ( $taxes, $current ) use ( $id ) {
					$current->get_items()[ $id ]->calculate_cogs_value();
					add_filter( 'woocommerce_calculated_order_cogs_value', '__return_null' );
				},
				10,
				2
			);
		}
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) use ( $explicit ) {
				if ( 'late' !== $explicit && ! $item->get_id() ) {
					throw new Exception( 'Cost unavailable.' );
				}
				return $cost;
			},
			10,
			2
		);
		$fields = array(
			'order_item_id'  => array( $id ),
			'order_item_qty' => array( $id => '3' ),
			'line_total'     => array( $id => '30' ),
		);
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 3, $saved->get_items()[ $id ]->get_quantity() );
		$this->assertSame( 40.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
	}

	/**
	 * A cost calculated directly on a cached item is still unsaved if the subsequent total fails.
	 */
	public function test_completed_order_direct_line_failure(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$product->set_cogs_value( 12 );
		$product->save();
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $id ) {
				$current->get_items()[ $id ]->calculate_cogs_value();
			},
			10,
			2
		);
		add_filter( 'woocommerce_calculated_order_cogs_value', '__return_null' );
		$this->assertFalse( $order->calculate_totals_for_editor() );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 40.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
	}

	/**
	 * A failed calculation leaves the recorded costs alone, including on a later unchanged save.
	 *
	 * @testWith ["line"]
	 *           ["order"]
	 *           ["invalid"]
	 *
	 * @param string $failure Calculation that fails.
	 */
	public function test_completed_order_cost_failure_preserves_saved_costs( string $failure ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$fields = array(
			'order_item_id'  => array( $id ),
			'order_item_qty' => array( $id => '3' ),
			'line_total'     => array( $id => '30' ),
		);
		$hook   = 'line' === $failure ? 'woocommerce_calculated_order_item_cogs_value' : 'woocommerce_calculated_order_cogs_value';
		$fail   = static function () use ( $failure ) {
			if ( 'invalid' === $failure ) {
				return null;
			}
			throw new Exception( 'Cost unavailable.' );
		};
		add_filter( $hook, $fail );
		try {
			$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		} finally {
			remove_filter( $hook, $fail );
		}
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 40.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
		$this->assertSame( 3, $saved->get_items()[ $id ]->get_quantity() );
		$this->assertEquals( 30, $saved->get_total() );

		wc_save_order_items( $order->get_id(), $fields, true );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 40.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );

		$saved->calculate_cogs_total_value();
		$saved->save();
		$this->assertSame( 24.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A failed order calculation does not save a transformed display cost back to the line.
	 */
	public function test_completed_order_failed_calculation_with_load_filter(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		add_filter( 'woocommerce_load_order_item_cogs_value', static fn( $cost ) => 2 * $cost );
		add_filter( 'woocommerce_calculated_order_cogs_value', '__return_null' );
		$fields = array(
			'order_item_id'  => array( $id ),
			'order_item_qty' => array( $id => '3' ),
		);
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		$this->assertEquals( 40, wc_get_order_item_meta( $id, '_cogs_value', true ) );
	}

	/**
	 * @testdox A callback can change the shipping price when the editor reads products and fees.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $enabled Whether to track costs.
	 */
	public function test_completed_order_shipping_price_callback( bool $enabled ): void {
		if ( $enabled ) {
			$this->enable_cogs_feature();
		}
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_total( 5 );
		$order->add_item( $shipping );
		$order->add_product( WC_Helper_Product::create_simple_product(), 5 );
		$order->calculate_totals();
		$price = static function ( $items, $current, $types ) use ( $shipping ) {
			if ( array( 'line_item', 'fee' ) === $types ) {
				$shipping->set_total( 10 );
				$shipping->save();
			}
			return $items;
		};
		add_filter( 'woocommerce_order_get_items', $price, 10, 3 );
		try {
			wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		} finally {
			remove_filter( 'woocommerce_order_get_items', $price );
		}
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 10.0, (float) $saved->get_shipping_total() );
		$this->assertSame( (float) $order->get_total() + 5, (float) $saved->get_total() );
	}

	/**
	 * @testdox A deleted product keeps its cost and a callback failure is reported when another line reprices.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *           [false, true]
	 *
	 * @param bool $deleted  Whether the product was deleted or its calculation failed.
	 * @param bool $filtered Whether an extension transforms costs on load.
	 */
	public function test_completed_order_reprice_with_unavailable_cost( bool $deleted, bool $filtered = false ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$other   = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->add_product( $other, 1 );
		$order->calculate_totals();
		$other->set_cogs_value( 10 );
		$other->save();
		if ( $filtered ) {
			add_filter(
				'woocommerce_load_order_item_cogs_value',
				static function ( $value ) {
					return 2 * $value;
				}
			);
		}
		if ( $deleted ) {
			$product->delete( true );
		} else {
			wc_create_refund(
				array(
					'order_id'   => $order->get_id(),
					'amount'     => 10,
					'line_items' => array(
						$item_id => array(
							'qty'          => 1,
							'refund_total' => 10,
						),
					),
				)
			);
			$other->set_cogs_value( 12 );
			$other->save();
			add_filter(
				'woocommerce_calculated_order_item_cogs_value',
				static function ( $cost, $item ) use ( $product ) {
					if ( $product->get_id() === $item->get_product_id() ) {
						throw new Exception( 'Missing cost.' );
					}
					return $cost;
				},
				10,
				2
			);
		}

		$fields = array(
			'order_status'   => OrderInternalStatus::COMPLETED,
			'order_item_id'  => array( $item_id ),
			'order_item_qty' => array( $item_id => '3' ),
		);
		$errors = WC_Admin_Meta_Boxes::$meta_box_errors;
		try {
			wc_save_order_items( $order->get_id(), $fields );
			$this->assertCount( count( $errors ) + ( $deleted ? 0 : 1 ), WC_Admin_Meta_Boxes::$meta_box_errors );
			$this->assertSame( $deleted ? 50.0 : 42.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
			wc_save_order_items( $order->get_id(), $fields );
			$this->assertSame( $deleted ? 50.0 : 42.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		} finally {
			WC_Admin_Meta_Boxes::$meta_box_errors = $errors;
		}
	}

	/**
	 * @testdox Saving a submitted quantity early still recalculates all product costs.
	 */
	public function test_completed_order_quantity_saved_before_rows(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 5 );
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$product->set_cogs_value( 10 );
		$product->save();
		add_action(
			'woocommerce_before_save_order_items',
			static function () use ( $item_id ) {
				$item = new WC_Order_Item_Product( $item_id );
				$item->set_quantity( 3 );
				$item->save();
			}
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => '3' ),
			)
		);
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Changing the shipping method removes a carrier adjustment. Editing shipping metadata reprices the products.
	 *
	 * @testWith [true]
	 *           [false]
	 *           [true, true]
	 *           [false, false, true]
	 *
	 * @param bool $late      Whether the method changes after totals.
	 * @param bool $copy      Whether a separate copy is saved.
	 * @param bool $field     Base the adjustment on a submitted shipping field.
	 */
	public function test_completed_order_shipping_method_adjustment( bool $late, bool $copy = false, bool $field = false ): void {
		$this->enable_cogs_feature();
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$item_id  = $order->add_product( $product, 1 );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$order->add_item( $shipping );
		$calls = 0;
		add_filter(
			'woocommerce_calculated_order_cogs_value',
			static function ( $cost, $current ) use ( &$calls, $field ) {
				++$calls;
				if ( $field ) {
					$methods = $current->get_shipping_methods();
					return 'Pickup' === reset( $methods )->get_meta( 'Delivery' ) ? $cost : $cost + 5;
				}
				return $current->has_shipping_method( 'flat_rate' ) ? $cost + 5 : $cost;
			},
			10,
			2
		);
		$order->calculate_totals();
		$this->assertSame( 13.0, $order->get_cogs_total_value() );
		$product->set_cogs_value( 12 );
		$product->save();
		$id     = $shipping->get_id();
		$fields = array(
			'order_status'          => OrderInternalStatus::COMPLETED,
			'shipping_method_id'    => array( $id ),
			'shipping_method'       => array( $id => 'flat_rate' ),
			'shipping_method_title' => array( $id => 'Delivery' ),
		);
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 1, $calls );
		if ( $late ) {
			add_action(
				'woocommerce_order_after_calculate_totals',
				static function ( $taxes, $current ) use ( $id, $copy ) {
					$item = $copy ? $current->get_item( $id ) : $current->get_shipping_methods()[ $id ];
					$item->set_method_id( 'local_pickup' );
					if ( $copy ) {
						$item->save();
					}
				},
				10,
				2
			);
		} elseif ( $field ) {
			// phpcs:disable WordPress.DB.SlowDBQuery -- Submitted shipping fields.
			$fields['meta_key'][ $id ]   = array( 'new-1' => 'Delivery' );
			$fields['meta_value'][ $id ] = array( 'new-1' => 'Pickup' );
			// phpcs:enable WordPress.DB.SlowDBQuery
		} else {
			$fields['shipping_method'][ $id ] = 'local_pickup';
		}
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( $field ? 12.0 : 8.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( $field ? 12.0 : 8.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( 2, $calls );
	}

	/**
	 * @testdox Renaming a fee updates a packaging cost without repricing products or reacting to formatting.
	 */
	public function test_completed_order_fee_adjustment(): void {
		$this->enable_cogs_feature();
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order->add_product( $product, 1 );
		$fee = new WC_Order_Item_Fee();
		$fee->set_name( 'Gift &amp; wrap' );
		$order->add_item( $fee );
		$calls = 0;
		add_filter(
			'woocommerce_calculated_order_cogs_value',
			static function ( $cost, $current ) use ( &$calls ) {
				++$calls;
				$fees = $current->get_fees();
				return 'Handling' === reset( $fees )->get_name() ? $cost : $cost + 5;
			},
			10,
			2
		);
		$order->calculate_totals();
		$this->assertSame( 13.0, $order->get_cogs_total_value() );
		$product->set_cogs_value( 12 );
		$product->save();
		$id     = $fee->get_id();
		$fields = array(
			'order_status'    => OrderInternalStatus::COMPLETED,
			'order_item_id'   => array( $id ),
			'order_item_name' => array( $id => 'Gift & wrap' ),
			'line_total'      => array( $id => 10 ),
		);
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 1, $calls );
		$fields['order_item_name'][ $id ] = 'Handling';
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 8.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$this->assertSame( 2, $calls );
	}

	/**
	 * Register a carrier with its own cost.
	 */
	private function create_costed_shipping_item(): WC_Order_Item_Shipping {
		$shipping = new class() extends WC_Order_Item_Shipping {
			/**
			 * Enable costs on this carrier.
			 */
			public function has_cogs(): bool {
				return true;
			}

			/**
			 * Return the cost for the selected method.
			 */
			protected function calculate_cogs_value_core(): ?float {
				return 'flat_rate' === $this->get_method_id() ? 8 : 4;
			}
		};
		add_filter(
			'woocommerce_get_order_item_classname',
			static function ( $classname ) use ( $shipping ) {
				return WC_Order_Item_Shipping::class === $classname ? get_class( $shipping ) : $classname;
			}
		);
		return $shipping;
	}

	/**
	 * @testdox An extension can price a carrier before adding it to the order during Update.
	 */
	public function test_editor_preattached_shipping_cost(): void {
		$this->enable_cogs_feature();
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_product( WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) ) );
		$order->calculate_totals();
		$shipping = $this->create_costed_shipping_item();
		$shipping->set_method_id( 'flat_rate' );
		add_action(
			'woocommerce_order_before_calculate_totals',
			static function ( $taxes, $current ) use ( $shipping ) {
				$adjust = static fn() => 5;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$shipping->calculate_cogs_value();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$current->add_item( $shipping );
			},
			10,
			2
		);

		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 13.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A carrier can reprice its shipping line after totals through either order item accessor.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $cached Whether the extension prices the cached shipping line.
	 */
	public function test_editor_late_shipping_cost( bool $cached ): void {
		$this->enable_cogs_feature();
		$shipping = $this->create_costed_shipping_item();
		$shipping->set_method_id( 'flat_rate' );
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$this->assertSame( 8.0, $order->get_cogs_total_value() );
		$id = $shipping->get_id();
		add_filter( 'woocommerce_calculated_order_item_cogs_value', static fn() => 10 );
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $id, $cached ) {
				$item = $cached ? $current->get_shipping_methods()[ $id ] : $current->get_item( $id );
				$item->calculate_cogs_value();
				if ( ! $cached ) {
					$item->save();
				}
			},
			10,
			2
		);

		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 10.0, $saved->get_shipping_methods()[ $id ]->get_cogs_value() );
		$this->assertSame( 10.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox A carrier changed after totals uses the cost of the final method.
	 */
	public function test_late_shipping_method_cost(): void {
		$this->enable_cogs_feature();
		$shipping = $this->create_costed_shipping_item();
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$shipping->set_method_id( 'flat_rate' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$this->assertSame( 8.0, $order->get_cogs_total_value() );
		$id = $shipping->get_id();
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $id ) {
				$current->get_shipping_methods()[ $id ]->set_method_id( 'local_pickup' );
			},
			10,
			2
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 'local_pickup', $saved->get_shipping_methods()[ $id ]->get_method_id() );
		$this->assertSame( 4.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox A carrier with its own cost recalculates when only the shipping method changes.
	 */
	public function test_completed_order_shipping_method_cost(): void {
		$this->enable_cogs_feature();
		$shipping = $this->create_costed_shipping_item();
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$product  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order->add_product( $product, 1 );
		$shipping->set_method_title( 'Local &amp; Express' );
		$shipping->set_method_id( 'flat_rate' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$this->assertSame( 16.0, $order->get_cogs_total_value() );
		$id = $shipping->get_id();
		$product->set_cogs_value( 12 );
		$product->save();
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'          => OrderInternalStatus::COMPLETED,
				'shipping_method_id'    => array( $id ),
				'shipping_method'       => array( $id => 'flat_rate' ),
				'shipping_method_title' => array( $id => 'Local & Express' ),
			)
		);
		$this->assertSame( 16.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
		$product->set_cogs_value( 8 );
		$product->save();
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'       => OrderInternalStatus::COMPLETED,
				'shipping_method_id' => array( $id ),
				'shipping_method'    => array( $id => 'local_pickup' ),
			)
		);
		$this->assertSame( 12.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		add_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
		$fields = array(
			'shipping_method_id' => array( $id ),
			'shipping_method'    => array( $id => 'flat_rate' ),
		);
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		$this->assertSame( 12.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		// phpcs:disable WordPress.DB.SlowDBQuery -- Submitted shipping fields.
		$fields['meta_key']   = array( $id => array( 'new-1' => 'Service' ) );
		$fields['meta_value'] = array( $id => array( 'new-1' => 'Express' ) );
		// phpcs:enable WordPress.DB.SlowDBQuery
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', '__return_null' );
		wc_save_order_items( $order->get_id(), array(), true );
		$this->assertSame( 12.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Changing the price of a fee with a custom cost recalculates that cost.
	 */
	public function test_completed_order_fee_cost(): void {
		$this->enable_cogs_feature();
		$fee = new class() extends WC_Order_Item_Fee {
			/**
			 * Enable costs for this fee.
			 */
			public function has_cogs(): bool {
				return true;
			}

			/**
			 * Return half of the fee.
			 */
			protected function calculate_cogs_value_core(): ?float {
				return (float) $this->get_total() / 2;
			}
		};
		add_filter(
			'woocommerce_get_order_item_classname',
			static function ( $classname ) use ( $fee ) {
				return WC_Order_Item_Fee::class === $classname ? get_class( $fee ) : $classname;
			}
		);
		$order = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$fee->set_total( '10' );
		$fee->set_amount( '10' );
		$order->add_item( $fee );
		$order->calculate_totals();
		$this->assertSame( 5.0, $order->get_cogs_total_value() );
		$id     = $fee->get_id();
		$fields = array(
			'order_item_id' => array( $id ),
			'line_total'    => array( $id => '14' ),
		);
		wc_save_order_items( $order->get_id(), $fields + array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 7.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		$fields['line_total'][ $id ] = '16';
		$fail                        = static function () {
			throw new Exception( 'Cannot calculate fee cost.' );
		};
		add_filter( 'woocommerce_calculated_order_item_cogs_value', $fail );
		$this->assertFalse( wc_save_order_items( $order->get_id(), $fields, true ) );
		remove_filter( 'woocommerce_calculated_order_item_cogs_value', $fail );
		wc_save_order_items( $order->get_id(), $fields, true );
		$this->assertSame( 7.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		add_action(
			'woocommerce_before_order_object_save',
			static function ( $current ) use ( $id ) {
				$current->get_fees()[ $id ]->set_total( '18' );
			}
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 9.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Browser formatting of an item field does not cause an unchanged order to be repriced.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, "界"]
	 *           [false, "é"]
	 *           [true, "é"]
	 *           [false, "\n"]
	 *
	 * @param bool   $interrupt Stop the first save during totals calculation.
	 * @param string $char      Multibyte character in a long key.
	 */
	public function test_order_cost_after_browser_formatting( bool $interrupt, string $char = '' ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$key     = "\n" === $char ? "Gift\nmessage" : ( $char ? str_repeat( $char, 130 ) : 'Size &amp; fit' );
		$meta_id = wc_add_order_item_meta( $id, $key, "\nSam" );
		$second  = wc_add_order_item_meta( $id, 'Second', "\nSecond" );
		$product->set_cogs_value( 14 );
		$product->save();

		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		$fields = array(
			'order_status'  => OrderInternalStatus::COMPLETED,
			'order_item_id' => array( $id ),
			'meta_key'      => array( $id => array( $meta_id => str_replace( "\n", '', html_entity_decode( $key ) ) ) ),
			'meta_value'    => array( $id => array( $meta_id => 'Sam' ) ),
		);

		$fields['meta_key'][ $id ][ $second ]   = 'Second';
		$fields['meta_value'][ $id ][ $second ] = 'Second';
		// phpcs:enable WordPress.DB.SlowDBQuery
		if ( $interrupt ) {
			$fail = static function () {
				throw new Exception( 'Interrupted totals.' );
			};
			add_action( 'woocommerce_order_before_calculate_totals', $fail );
			try {
				wc_save_order_items( $order->get_id(), $fields );
				$this->fail( 'The totals callback should interrupt the save.' );
			} catch ( Exception $e ) {
				$this->assertSame( 'Interrupted totals.', $e->getMessage() );
			} finally {
				remove_action( 'woocommerce_order_before_calculate_totals', $fail );
			}
		}
		wc_save_order_items( $order->get_id(), $fields );
		if ( 'é' === $char ) {
			$this->assertSame( "\nSam", wc_get_order_item_meta( $id, $key, true ) );
		} else {
			$this->assertSame( 'Sam', wc_get_order_item_meta( $id, substr( str_replace( "\n", '', html_entity_decode( $key ) ), 0, 255 ), true ) );
		}
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Recalculating taxes keeps literal backslashes in shipping field names.
	 */
	public function test_recalculate_preserves_shipping_field_name(): void {
		$order    = wc_create_order();
		$shipping = new WC_Order_Item_Shipping();
		$order->add_item( $shipping );
		$order->save();
		$id      = $shipping->get_id();
		$key     = 'Acme\\Pickup';
		$meta_id = wc_add_order_item_meta( $id, $key, 'Sam' );
		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		$fields = array(
			'shipping_method_id' => array( $id ),
			'meta_key'           => array( $id => array( $meta_id => $key ) ),
			'meta_value'         => array( $id => array( $meta_id => 'Alex' ) ),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		( new Automattic\WooCommerce\Internal\Orders\TaxesController() )->calc_line_taxes(
			array(
				'order_id' => $order->get_id(),
				'items'    => http_build_query( $fields ),
			)
		);
		$this->assertSame( 'Alex', wc_get_order_item_meta( $id, $key, true ) );
	}

	/**
	 * @testdox Shipping metadata triggers recalculation when changed or restored after deletion.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $deleted Whether another save removed the field.
	 */
	public function test_completed_order_shipping_metadata_edit( bool $deleted ): void {
		$this->enable_cogs_feature();
		$product  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$shipping = new WC_Order_Item_Shipping();
		$order->add_item( $shipping );
		$order->add_product( $product, 5 );
		$order->calculate_totals();
		$id      = $shipping->get_id();
		$meta_id = wc_add_order_item_meta( $id, "Recipient's name", 'Sam' );
		$product->set_cogs_value( 10 );
		$product->save();

		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		$fields = array(
			'order_status'       => OrderInternalStatus::COMPLETED,
			'shipping_method_id' => array( $id ),
			'meta_key'           => array( $id => array( $meta_id => wp_slash( "Recipient's name" ) ) ),
			'meta_value'         => array( $id => array( $meta_id => 'Sam' ) ),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		if ( $deleted ) {
			wc_delete_order_item_meta( $id, "Recipient's name" );
		}
		$fields['meta_value'][ $id ][ $meta_id ] = 'Alex';
		wc_save_order_items( $order->get_id(), $fields );
		$this->assertSame( 50.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Newly submitted shipping fields can affect order adjustments after totals.
	 */
	public function test_new_shipping_field_after_totals(): void {
		$this->enable_cogs_feature();
		$product  = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order    = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$shipping = new WC_Order_Item_Shipping();
		$order->add_item( $shipping );
		$order->add_product( $product );
		$order->calculate_totals();
		$id = $shipping->get_id();
		add_filter(
			'woocommerce_calculated_order_cogs_value',
			static function ( $cost, $current ) use ( $id ) {
				return 'Yes' === $current->get_shipping_methods()[ $id ]->get_meta( 'Insured' ) ? $cost + 2 : $cost;
			},
			10,
			2
		);
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $id ) {
				$current->get_shipping_methods()[ $id ]->update_meta_data( 'Insured', 'Yes' );
			},
			10,
			2
		);
		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'       => OrderInternalStatus::COMPLETED,
				'shipping_method_id' => array( $id ),
				'meta_key'           => array( $id => array( 'new-1' => 'Insured' ) ),
				'meta_value'         => array( $id => array( 'new-1' => 'No' ) ),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		$this->assertSame( 'Yes', wc_get_order_item_meta( $id, 'Insured', true ) );
		$this->assertSame( 10.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An unchanged Update keeps the recorded order adjustment even when an extension changes its rate.
	 */
	public function test_update_preserves_recorded_order_adjustment(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$fee     = 5;
		add_filter(
			'woocommerce_calculated_order_cogs_value',
			static function ( $value ) use ( &$fee ) {
				return $value + $fee;
			}
		);
		$order->calculate_totals();
		$fee = 10;
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array( $item_id ),
			)
		);
		$this->assertSame( 45.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A pending cost in order units can equal the previous amount in storage units.
	 */
	public function test_repriced_item_matching_stored_cost(): void {
		$this->enable_cogs_feature();
		add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
		add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $value / 2 );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		$this->assertSame( 16.0, $order->get_cogs_total_value() );
		$product->set_cogs_value( 4 );
		$product->save();
		add_action(
			'woocommerce_order_before_calculate_totals',
			static fn( $taxes, $current ) => $current->get_items()[ $item_id ]->calculate_cogs_value(),
			10,
			2
		);
		wc_save_order_items( $order->get_id(), array( 'order_status' => OrderInternalStatus::COMPLETED ) );
		$this->assertSame( 8.0, ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( 8.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A replacement product cannot silently inherit an unavailable cost from the original product.
	 */
	public function test_replaced_product_with_unavailable_cost(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$other   = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		add_action( 'woocommerce_before_save_order_item', static fn( $item ) => $item->set_product( $other ) );
		add_filter( 'woocommerce_order_item_product', static fn( $value, $item ) => $item->get_product_id() === $other->get_id() ? false : $value, 10, 2 );
		$result = wc_save_order_items( $order->get_id(), array( 'order_item_id' => array( $item_id ) ), true );
		$this->assertSame( $other->get_id(), ( new WC_Order_Item_Product( $item_id ) )->get_product_id() );
		$this->assertFalse( $result );
	}

	/**
	 * @testdox An extension can reprice one line on Update without repricing the other lines.
	 *
	 * @testWith [false]
	 *           [true]
	 *           [false, true]
	 *
	 * @param bool $via_meta Whether the extension changes a hidden cost input.
	 * @param bool $convert  Whether a getter reverses the storage conversion.
	 */
	public function test_completed_order_with_recalculated_line_cost( bool $via_meta, bool $convert = false ): void {
		$this->enable_cogs_feature();
		if ( $convert ) {
			add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $value / 2 );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->add_product( $product, 1 );
		$order->calculate_totals();

		$product->set_cogs_value( 10 );
		$product->save();
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $value, $item ) {
				return $value + (float) $item->get_meta( '_handling' );
			},
			10,
			2
		);
		add_action(
			'woocommerce_before_save_order_item',
			static function ( $item ) use ( $item_id, $via_meta ) {
				if ( $item->get_id() !== $item_id ) {
					return;
				}
				if ( $via_meta ) {
					$item->update_meta_data( '_handling', '3' );
				}
				$item->calculate_cogs_value();
			}
		);
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array_keys( $order->get_items() ),
			)
		);
		$this->assertSame( ( $via_meta ? 53.0 : 50.0 ) * ( $convert ? 2 : 1 ), ( new WC_Order_Item_Product( $item_id ) )->get_cogs_value() );
		$this->assertSame( ( $via_meta ? 61.0 : 58.0 ) * ( $convert ? 2 : 1 ), ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Update respects the quantity and configuration priced by an extension after totals.
	 *
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $engraved Whether the extension also changes the engraving.
	 */
	public function test_update_late_quantity_calculation( bool $engraved ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 10 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$id      = $order->add_product( $product );
		$order->add_product( $product );
		$order->calculate_totals();
		$meta_id = wc_add_order_item_meta( $id, 'Engraving', 'None' );
		add_action(
			'woocommerce_order_after_calculate_totals',
			static function ( $taxes, $current ) use ( $id, $engraved ) {
				$line = $current->get_items()[ $id ];
				$line->set_quantity( 2 );
				if ( $engraved ) {
					$line->update_meta_data( 'Engraving', 'Sam' );
				}
				$adjust = static fn( $cost ) => $cost + 3;
				add_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
				$line->calculate_cogs_value();
				remove_filter( 'woocommerce_calculated_order_item_cogs_value', $adjust );
			},
			10,
			2
		);
		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array( $id ),
				'meta_key'      => array( $id => array( $meta_id => 'Engraving' ) ),
				'meta_value'    => array( $id => array( $meta_id => 'None' ) ),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 23.0, $saved->get_items()[ $id ]->get_cogs_value() );
		$this->assertSame( 33.0, $saved->get_cogs_total_value() );
	}

	/**
	 * @testdox Changes to submitted configuration during totals calculation reprice the product.
	 *
	 * @testWith ["woocommerce_order_before_calculate_totals"]
	 *           ["woocommerce_order_after_calculate_totals"]
	 *           ["woocommerce_order_before_calculate_totals", true]
	 *           ["woocommerce_order_after_calculate_totals", true]
	 *           ["woocommerce_order_after_calculate_totals", false, 2]
	 *           ["woocommerce_order_after_calculate_totals", false, 1, "added"]
	 *           ["woocommerce_order_after_calculate_totals", true, 1, "priced"]
	 *           ["woocommerce_order_before_calculate_totals", true, 1, "replace"]
	 *           ["woocommerce_order_before_calculate_totals", true, 1, "restore"]
	 *
	 * @param string $hook     When the configuration is changed.
	 * @param bool   $copy     Whether a separate copy is saved.
	 * @param int    $quantity Submitted quantity.
	 * @param string $field    Whether the field is newly added or already priced.
	 */
	public function test_completed_order_late_configuration_edit( string $hook, bool $copy = false, int $quantity = 1, string $field = 'existing' ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = wc_create_order( array( 'status' => OrderStatus::COMPLETED ) );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		if ( 'added' === $field ) {
			add_filter( 'woocommerce_order_get_items', 'array_values' );
		}
		$meta_id = 'added' === $field ? 'new-1' : wc_add_order_item_meta( $item_id, 'Engraving', 'None' );
		add_action(
			$hook,
			static function ( $taxes, $current ) use ( $item_id, $copy, $field ) {
				$line = $copy ? $current->get_item( $item_id ) : current( $current->get_items() );
				if ( 'priced' === $field ) {
					$line->calculate_cogs_value();
				}
				if ( 'replace' === $field ) {
					$line->add_meta_data( 'Engraving', 'Sam', true );
				} else {
					$line->update_meta_data( 'Engraving', 'Sam' );
				}
				if ( 'restore' === $field ) {
					$line->save();
					$line->update_meta_data( 'Engraving', 'None' );
				}
				if ( $copy ) {
					$line->save();
				}
			},
			10,
			2
		);
		add_filter(
			'woocommerce_calculated_order_item_cogs_value',
			static function ( $cost, $item ) {
				return 'Sam' === $item->get_meta( 'Engraving' ) ? $cost + 2 : $cost;
			},
			10,
			2
		);
		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor fields.
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => (string) $quantity ),
				'meta_key'       => array( $item_id => array( $meta_id => 'Engraving' ) ),
				'meta_value'     => array( $item_id => array( $meta_id => 'None' ) ),
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		$this->assertSame( 'restore' === $field ? 'None' : 'Sam', wc_get_order_item_meta( $item_id, 'Engraving', true ) );
		$this->assertSame( 8.0 * $quantity + ( 'restore' === $field ? 0 : 2 ), ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Order costs reflect the saved quantity even when an extension saves early or changes it during save.
	 *
	 * @testWith ["woocommerce_before_save_order_item", "3"]
	 *           ["woocommerce_before_order_item_object_save", "5"]
	 *           ["woocommerce_order_before_calculate_totals", "5"]
	 *
	 * @param string $hook     Extension hook.
	 * @param string $quantity Submitted quantity.
	 */
	public function test_completed_order_cost_after_item_save_hook( string $hook, string $quantity ): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		$product->set_cogs_value( 10 );
		$product->save();
		add_action(
			$hook,
			static function ( $item, $current_order = null ) use ( $hook, $item_id ) {
				if ( 'woocommerce_order_before_calculate_totals' === $hook ) {
					$item = $current_order->get_items()[ $item_id ];
				}
				if ( $item->get_id() !== $item_id ) {
					return;
				}
				if ( 'woocommerce_before_save_order_item' === $hook ) {
					$item->save();
				} else {
					$item->set_quantity( 3 );
				}
			},
			10,
			2
		);

		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'   => OrderInternalStatus::COMPLETED,
				'order_item_id'  => array( $item_id ),
				'order_item_qty' => array( $item_id => $quantity ),
			)
		);
		$this->assertSame( 30.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox A line added by an extension during Update receives a cost without repricing the original sale.
	 *
	 * @testWith ["woocommerce_before_save_order_items"]
	 *           ["woocommerce_before_order_object_save"]
	 *           ["woocommerce_before_save_order_items", true]
	 *           ["woocommerce_update_order_item", true]
	 *
	 * @param string $hook    Hook used to add the line.
	 * @param bool   $convert Whether the getter and save filter convert costs.
	 */
	public function test_completed_order_cost_after_hook_adds_product( string $hook, bool $convert = false ): void {
		$this->enable_cogs_feature();
		if ( $convert ) {
			add_filter( 'woocommerce_order_item_get_cogs_value', static fn( $value ) => 2 * $value );
			add_filter( 'woocommerce_save_order_item_cogs_value', static fn( $value ) => $value / 2 );
		}
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();

		$product->set_cogs_value( 10 );
		$product->save();
		$added_id = 0;
		add_action(
			$hook,
			static function ( $current_order ) use ( $product, &$added_id, $order, $hook ) {
				if ( ! $added_id ) {
					if ( 'woocommerce_update_order_item' === $hook ) {
						$current_order = $order->get_id();
					}
					$current_order = is_int( $current_order ) ? new WC_Order( $current_order ) : $current_order;
					$added_id      = $current_order->add_product( $product, 1 );
				}
			}
		);
		$subtotals = array();
		if ( 'woocommerce_update_order_item' === $hook ) {
			add_action(
				$hook,
				static function ( $id, $item ) use ( &$subtotals ) {
					$subtotals[] = (float) $item->get_order()->get_subtotal();
				},
				20,
				2
			);
		}
		wc_save_order_items(
			$order->get_id(),
			array(
				'order_status'  => OrderInternalStatus::COMPLETED,
				'order_item_id' => array( $item_id ),
			)
		);
		if ( 'woocommerce_update_order_item' === $hook ) {
			$this->assertSame( 60.0, $subtotals[0] );
		}
		$this->assertEquals( 60, ( new WC_Order( $order->get_id() ) )->get_total() );
		$this->assertSame( $convert ? 20.0 : 10.0, ( new WC_Order_Item_Product( $added_id ) )->get_cogs_value() );
		$this->assertSame( $convert ? 100.0 : 50.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox An extension can convert a formatted item field back to its stored value without repricing the sale.
	 */
	public function test_completed_order_cost_with_formatted_item_meta(): void {
		$this->enable_cogs_feature();
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 5 );
		$order->calculate_totals();
		$meta_id = wc_add_order_item_meta( $item_id, 'extras', array( 'Mug', 'Box' ) );

		$product->set_cogs_value( 10 );
		$product->save();
		add_action(
			'woocommerce_before_save_order_item',
			static function ( $item ) {
				$item->update_meta_data( 'extras', explode( ', ', $item->get_meta( 'extras' ) ) );
			}
		);
		// phpcs:disable WordPress.DB.SlowDBQuery -- Order editor fields.
		$items = array(
			'order_status'  => OrderInternalStatus::COMPLETED,
			'order_item_id' => array( $item_id ),
			'meta_key'      => array( $item_id => array( $meta_id => 'extras' ) ),
			'meta_value'    => array( $item_id => array( $meta_id => 'Mug, Box' ) ),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		wc_save_order_items( $order->get_id(), $items );
		$this->assertSame( 40.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );

		$items['meta_value'][ $item_id ][ $meta_id ] = 'Mug, Bag';
		wc_save_order_items( $order->get_id(), $items );
		$this->assertSame( 50.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox Making a completed order editable does not reprice its items, but changing item metadata does.
	 */
	public function test_completed_order_update_with_editable_items(): void {
		$this->enable_cogs_feature();
		add_filter( 'wc_order_is_editable', '__return_true' );
		add_filter( 'woocommerce_calculated_order_item_cogs_value', 'floatval' );
		$product = WC_Helper_Product::create_simple_product( true, array( 'cogs_value' => 8 ) );
		$order   = new WC_Order();
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();
		$item_id = $order->add_product( $product, 2 );
		$order->add_product( $product, 3, array( 'total' => '30' ) );
		$order->calculate_totals();
		$meta_id = wc_add_order_item_meta( $item_id, 'engraving', "first\nsecond" );

		$product->set_cogs_value( 10 );
		$product->save();
		// phpcs:disable WordPress.DB.SlowDBQuery -- These are order editor form fields.
		$items = array(
			'order_status'  => OrderInternalStatus::COMPLETED,
			'order_item_id' => array( $item_id ),
			'meta_key'      => array( $item_id => array( $meta_id => 'engraving' ) ),
			'meta_value'    => array( $item_id => array( $meta_id => "first\r\nsecond" ) ),
			'line_total'    => array( $item_id => '15' ),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery
		wc_save_order_items( $order->get_id(), $items );

		$saved = new WC_Order( $order->get_id() );
		$this->assertSame( 40.0, $saved->get_cogs_total_value() );
		$this->assertEquals( 45, $saved->get_total() );

		add_action(
			'woocommerce_before_save_order_items',
			static function () use ( $item_id ) {
				wc_update_order_item_meta( $item_id, 'engraving', 'new engraving' );
			}
		);
		$items['meta_value'][ $item_id ][ $meta_id ] = 'new engraving';
		wc_save_order_items( $order->get_id(), $items );
		$this->assertSame( 50.0, ( new WC_Order( $order->get_id() ) )->get_cogs_total_value() );
	}

	/**
	 * @testdox wc_save_order_items() should skip reserved meta keys while still saving valid custom meta.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/62328
	 */
	public function test_wc_save_order_items_skips_reserved_meta_keys() {
		$order               = WC_Helper_Order::create_order();
		$order_item          = current( $order->get_items() );
		$item_id             = $order_item->get_id();
		$original_product_id = $order_item->get_product_id();

		// new-0 = internal key, new-1 = hidden key, new-2 = valid custom meta.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$items = array(
			'order_item_id'        => array( $item_id ),
			'order_item_name'      => array( $item_id => $order_item->get_name() ),
			'order_item_qty'       => array( $item_id => $order_item->get_quantity() ),
			'order_item_tax_class' => array( $item_id => $order_item->get_tax_class() ),
			'line_total'           => array( $item_id => $order_item->get_total() ),
			'line_subtotal'        => array( $item_id => $order_item->get_subtotal() ),
			'meta_key'             => array(
				$item_id => array(
					'new-0' => '_product_id',
					'new-1' => '_reduced_stock',
					'new-2' => 'custom_meta',
				),
			),
			'meta_value'           => array(
				$item_id => array(
					'new-0' => '99999',
					'new-1' => '5',
					'new-2' => 'hello world',
				),
			),
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		wc_save_order_items( $order->get_id(), $items );

		$saved_item = new WC_Order_Item_Product( $item_id );

		$this->assertEquals( 'hello world', $saved_item->get_meta( 'custom_meta', true ), 'Valid custom meta should still be saved' );
		$this->assertEquals( $original_product_id, $saved_item->get_product_id(), 'Reserved internal key should not overwrite core item data' );
		$this->assertFalse( $saved_item->meta_exists( '_reduced_stock' ), 'Reserved hidden key should not be stored as item meta' );
	}

	/**
	 * @testdox wc_save_order_items() should use the shipping method title when the posted shipping title is empty.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/36049
	 */
	public function test_wc_save_order_items_uses_shipping_method_title_when_posted_shipping_title_is_empty(): void {
		$order         = WC_Helper_Order::create_order();
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_order_id( $order->get_id() );
		$item_id = $shipping_item->save();

		$items = array(
			'shipping_method_id'    => array( $item_id ),
			'shipping_method'       => array( $item_id => 'free_shipping' ),
			'shipping_method_title' => array( $item_id => '' ),
			'shipping_cost'         => array( $item_id => 0 ),
			'shipping_taxes'        => array( $item_id => array() ),
		);

		wc_save_order_items( $order->get_id(), $items );

		$saved_item = new WC_Order_Item_Shipping( $item_id );

		$this->assertSame(
			'Free shipping',
			$saved_item->get_name(),
			'Known shipping methods should use their title when the posted title is empty'
		);
	}

	/**
	 * @testdox wc_save_order_items() should store the expected shipping cost after an admin edit.
	 *
	 * @dataProvider shipping_cost_data_provider
	 * @param string $posted_cost The submitted shipping cost.
	 * @param string $expected_cost The cost expected after saving.
	 */
	public function test_wc_save_order_items_saves_shipping_cost( string $posted_cost, string $expected_cost ): void {
		$order         = WC_Helper_Order::create_order();
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_order_id( $order->get_id() );
		$shipping_item->set_total( '10' );
		$item_id = $shipping_item->save();

		$items = array(
			'shipping_method_id'    => array( $item_id ),
			'shipping_method'       => array( $item_id => 'flat_rate' ),
			'shipping_method_title' => array( $item_id => 'Flat rate' ),
			'shipping_cost'         => array( $item_id => $posted_cost ),
			'shipping_taxes'        => array( $item_id => array() ),
		);

		wc_save_order_items( $order->get_id(), $items );

		$saved_item = new WC_Order_Item_Shipping( $item_id );
		$this->assertSame( $expected_cost, $saved_item->get_total(), 'The saved shipping total should match the submitted cost' );
	}

	/**
	 * Shipping cost inputs and their expected stored values.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function shipping_cost_data_provider(): array {
		return array(
			'empty'       => array( '', '0' ),
			'whitespace'  => array( ' ', '0' ),
			'nonnumeric'  => array( 'abc', '0' ),
			'normal cost' => array( '12.50', '12.50' ),
			'zero cost'   => array( '0', '0' ),
		);
	}

	/**
	 * @testdox wc_save_order_items() should preserve an existing shipping line named Shipping.
	 *
	 * @link https://github.com/woocommerce/woocommerce/issues/66847
	 */
	public function test_wc_save_order_items_preserves_existing_shipping_line_named_shipping(): void {
		$order         = WC_Helper_Order::create_order();
		$shipping_item = new WC_Order_Item_Shipping();
		$shipping_item->set_order_id( $order->get_id() );
		$shipping_item->set_method_id( 'flat_rate' );
		$shipping_item->set_method_title( __( 'Shipping', 'woocommerce' ) );
		$item_id = $shipping_item->save();

		$items = array(
			'shipping_method_id'    => array( $item_id ),
			'shipping_method'       => array( $item_id => 'flat_rate' ),
			'shipping_method_title' => array( $item_id => __( 'Shipping', 'woocommerce' ) ),
			'shipping_cost'         => array( $item_id => 0 ),
			'shipping_taxes'        => array( $item_id => array() ),
		);

		wc_save_order_items( $order->get_id(), $items );

		$saved_item = new WC_Order_Item_Shipping( $item_id );

		$this->assertSame(
			__( 'Shipping', 'woocommerce' ),
			$saved_item->get_name(),
			'Existing shipping lines named Shipping should not be replaced with the generic method title'
		);
	}

	/**
	 * A block-based default page is matched by its WooCommerce block opener, so a customized
	 * existing page is adopted instead of duplicated.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/68099
	 */
	public function test_wc_create_page_adopts_customized_block_page(): void {
		delete_option( 'woocommerce_cart_page_id' );

		$existing_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'my-custom-cart',
				'post_title'   => 'My custom cart',
				'post_content' => '<!-- wp:paragraph --><p>Intro added by the merchant.</p><!-- /wp:paragraph --><!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">customized</div><!-- /wp:woocommerce/cart -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart alignwide is-loading">default markup</div><!-- /wp:woocommerce/cart -->' );

		$this->assertEquals( $existing_page_id, $page_id );
		$this->assertEquals( $existing_page_id, get_option( 'woocommerce_cart_page_id' ) );
	}

	/**
	 * @testdox A customized page is adopted when its WooCommerce block is nested inside another block.
	 */
	public function test_wc_create_page_adopts_nested_block_page(): void {
		delete_option( 'woocommerce_cart_page_id' );

		$existing_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'nested-cart',
				'post_title'   => 'Nested cart',
				'post_content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Customized.</p><!-- /wp:paragraph --><!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">customized</div><!-- /wp:woocommerce/cart --></div><!-- /wp:group -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:group --><div class="wp-block-group"><!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">default</div><!-- /wp:woocommerce/cart --></div><!-- /wp:group -->' );

		$this->assertEquals( $existing_page_id, $page_id );
		$this->assertEquals( $existing_page_id, get_option( 'woocommerce_cart_page_id' ) );
	}

	/**
	 * @testdox The page with the requested slug and status is preferred when multiple pages contain the block.
	 */
	public function test_wc_create_page_prefers_matching_slug_and_status(): void {
		delete_option( 'woocommerce_cart_page_id' );

		wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_name'    => 'untitled-cart-draft',
				'post_title'   => '',
				'post_content' => '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">draft</div><!-- /wp:woocommerce/cart -->',
			)
		);
		$published_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'cart',
				'post_title'   => 'Cart',
				'post_content' => '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">customized</div><!-- /wp:woocommerce/cart -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">default</div><!-- /wp:woocommerce/cart -->' );

		$this->assertEquals( $published_page_id, $page_id );
	}

	/**
	 * @testdox A draft or private block page remains eligible when it is the only match.
	 * @testWith ["draft"]
	 *           ["private"]
	 *
	 * @param string $page_status Status of the existing page.
	 */
	public function test_wc_create_page_preserves_existing_status_policy( string $page_status ): void {
		delete_option( 'woocommerce_cart_page_id' );

		$existing_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => $page_status,
				'post_name'    => 'custom-cart',
				'post_title'   => 'Custom cart',
				'post_content' => '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">customized</div><!-- /wp:woocommerce/cart -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">default</div><!-- /wp:woocommerce/cart -->' );

		$this->assertEquals( $existing_page_id, $page_id );
		$this->assertSame( $page_status, get_post_status( $page_id ) );
	}

	/**
	 * A page holding a different block with the same name prefix (e.g. cart-link) is not adopted.
	 */
	public function test_wc_create_page_does_not_adopt_page_with_prefixed_block_name(): void {
		delete_option( 'woocommerce_cart_page_id' );

		$other_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'header-links',
				'post_title'   => 'Header links',
				'post_content' => '<!-- wp:woocommerce/cart-link {"cartIcon":"cart"} --><a href="/cart/">Cart</a><!-- /wp:woocommerce/cart-link -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">default</div><!-- /wp:woocommerce/cart -->' );

		$this->assertNotEquals( $other_page_id, $page_id );
		$this->assertSame( 'cart', get_post( $page_id )->post_name );
	}

	/**
	 * The classic shortcode matching keeps working unchanged.
	 */
	public function test_wc_create_page_still_matches_shortcode_content(): void {
		delete_option( 'woocommerce_cart_page_id' );

		$existing_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'old-cart',
				'post_title'   => 'Old cart',
				'post_content' => 'Before [woocommerce_cart] after',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->' );

		$this->assertEquals( $existing_page_id, $page_id );
	}

	/**
	 * @testdox Classic Cart and Checkout blocks are distinguished by their shortcode attribute.
	 */
	public function test_wc_create_page_distinguishes_classic_shortcode_blocks(): void {
		delete_option( 'woocommerce_cart_page_id' );
		delete_option( 'woocommerce_checkout_page_id' );

		$cart_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'cart',
				'post_title'   => 'Cart',
				'post_content' => '<!-- wp:paragraph --><p>Customized cart.</p><!-- /wp:paragraph --><!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /-->',
			)
		);

		$checkout_page_id = wc_create_page( 'checkout', 'woocommerce_checkout_page_id', 'Checkout', '<!-- wp:woocommerce/classic-shortcode {"shortcode":"checkout"} /-->' );
		$matched_cart_id  = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /-->' );

		$this->assertNotEquals( $cart_page_id, $checkout_page_id );
		$this->assertEquals( $checkout_page_id, get_option( 'woocommerce_checkout_page_id' ) );
		$this->assertEquals( $cart_page_id, $matched_cart_id );
	}

	/**
	 * @testdox An empty shortcode wrapper falls back to matching the requested slug.
	 */
	public function test_wc_create_page_does_not_match_empty_content_needle(): void {
		delete_option( 'woocommerce_cart_page_id' );

		wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'unrelated',
				'post_title'   => 'Unrelated page',
				'post_content' => 'Unrelated content',
			)
		);
		$cart_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'cart',
				'post_title'   => 'Cart',
				'post_content' => 'Existing cart content',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:shortcode --><!-- /wp:shortcode -->' );

		$this->assertEquals( $cart_page_id, $page_id );
	}

	/**
	 * A trashed page that only contains the block is not restored; the trash lookup keeps its strict match.
	 */
	public function test_wc_create_page_does_not_restore_trashed_page_by_block_only(): void {
		delete_option( 'woocommerce_cart_page_id' );

		$trashed_page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'trash',
				'post_name'    => 'cart__trashed',
				'post_title'   => 'Cart',
				'post_content' => '<!-- wp:paragraph --><p>Outdated intro.</p><!-- /wp:paragraph --><!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">old</div><!-- /wp:woocommerce/cart -->',
			)
		);

		$page_id = wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart">default</div><!-- /wp:woocommerce/cart -->' );

		$this->assertNotEquals( $trashed_page_id, $page_id );
		$this->assertSame( 'trash', get_post( $trashed_page_id )->post_status );
	}
}
