<?php
/**
 * Order functions tests
 *
 * @package WooCommerce\Tests\Order.
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Enums\OrderInternalStatus;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Internal\Orders\UnpaidOrderTimeoutMarker;
use Automattic\WooCommerce\Internal\Utilities\Users;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Class WC_Order_Functions_Test
 */
class WC_Order_Functions_Test extends \WC_Unit_Test_Case {
	/**
	 * @testdox Gateway refunds survive subsequent processing failures without another gateway call.
	 *
	 * @dataProvider data_provider_refund_payment_failures
	 * @param string $stage Failure stage.
	 */
	public function test_wc_create_refund_payment_failures( string $stage ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_total( 100 );
		$order->set_payment_method( 'issue_71705' );
		$order->save();

		$gateway           = $this->getMockBuilder( WC_Payment_Gateway::class )->disableOriginalConstructor()->onlyMethods( array( 'supports', 'process_refund' ) )->getMock();
		$gateway->id       = 'issue_71705';
		$controller        = WC_Payment_Gateways::instance();
		$original_gateways = $controller->payment_gateways();

		$controller->payment_gateways[ $gateway->id ] = $gateway;
		$gateway->method( 'supports' )->willReturn( true );
		$manual = 'manual' === $stage;
		$gateway->expects( $manual ? $this->never() : $this->once() )
			->method( 'process_refund' )
			->willReturn( 'rejected' === $stage ? new WP_Error( 'rejected', 'Gateway rejected refund' ) : true );

		$hooks   = array(
			'paid_save'    => 'woocommerce_before_order_refund_object_save',
			'parent_save'  => 'woocommerce_before_order_object_save',
			'notification' => 'woocommerce_order_partially_refunded',
			'manual'       => 'woocommerce_order_partially_refunded',
			'note_error'   => 'woocommerce_order_partially_refunded',
		);
		$failure = static function ( $value ) use ( $stage ) {
			if ( 'paid_save' === $stage && ! $value->get_refunded_payment( 'edit' ) ) {
				return;
			}
			throw new Exception( 'Synthetic refund processing failure' );
		};
		if ( isset( $hooks[ $stage ] ) ) {
			add_filter( $hooks[ $stage ], $failure );
		}
		$note_failure = static function ( $data ) {
			if ( false !== strpos( $data['comment_content'], 'Do not refund again.' ) ) {
				throw new Error( 'Synthetic order note error' );
			}
			return $data;
		};
		if ( 'note_error' === $stage ) {
			add_filter( 'woocommerce_new_order_note_data', $note_failure );
		}

		try {
			$result = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => 25,
					'refund_payment' => ! $manual,
				)
			);
		} finally {
			if ( isset( $hooks[ $stage ] ) ) {
				remove_filter( $hooks[ $stage ], $failure );
			}
			$controller->payment_gateways = $original_gateways;
			remove_filter( 'woocommerce_new_order_note_data', $note_failure );
		}

		$fresh_order = wc_get_order( $order->get_id() );
		$refunds     = $fresh_order->get_refunds();
		$warnings    = array_values(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $order->get_id() ) ),
				static function ( $note ) {
					return false !== strpos( $note->content, 'Do not refund again.' );
				}
			)
		);
		if ( $manual || 'rejected' === $stage ) {
			$this->assertWPError( $result );
			$this->assertNotSame( 'woocommerce_refund_post_payment_error', $result->get_error_code() );
			$this->assertCount( 0, $refunds, 'A failed or manual refund must retain the existing cleanup behavior.' );
			$this->assertEquals( 0, $fresh_order->get_total_refunded() );
			$this->assertCount( 0, $warnings, 'Unpaid refunds must not leave a gateway-success warning.' );
			return;
		}

		$this->assertCount( 1, $refunds, 'Exactly one refund must remain after the gateway accepts it.' );
		$refund = reset( $refunds );
		$this->assertEquals( 25, $fresh_order->get_total_refunded() );
		$this->assertEquals( 75, $fresh_order->get_remaining_refund_amount() );
		$this->assertSame( 'paid_save' !== $stage, $refund->get_refunded_payment( 'edit' ) );
		if ( 'success' === $stage ) {
			$this->assertInstanceOf( WC_Order_Refund::class, $result );
			$this->assertCount( 0, $warnings, 'Successful processing must not leave a failure warning.' );
			return;
		}

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_refund_post_payment_error', $result->get_error_code() );
		$this->assertSame( $refund->get_id(), $result->get_error_data()['refund_id'] );
		$this->assertTrue( $result->get_error_data()['refunded_payment'] );
		$this->assertStringContainsString( 'Do not refund again.', $result->get_error_message() );
		$this->assertStringContainsString( 'Synthetic refund processing failure', $result->get_error_message(), 'A note failure must not replace the original error.' );
		if ( 'note_error' === $stage ) {
			$this->assertCount( 0, $warnings, 'The simulated note failure must not prevent returning the payment outcome.' );
		} else {
			$this->assertCount( 1, $warnings, 'The order must retain exactly one warning for the failed refund processing.' );
			$this->assertSame( $result->get_error_message(), $warnings[0]->content );
			$this->assertFalse( $warnings[0]->customer_note, 'The failure warning must be private, not sent to the customer.' );
		}
	}

	/**
	 * Refund processing outcomes.
	 *
	 * @return array
	 */
	public static function data_provider_refund_payment_failures(): array {
		return array(
			'success'                    => array( 'success' ),
			'gateway rejection'          => array( 'rejected' ),
			'paid save fails'            => array( 'paid_save' ),
			'parent save fails'          => array( 'parent_save' ),
			'notification fails'         => array( 'notification' ),
			'manual refund'              => array( 'manual' ),
			'note callback throws error' => array( 'note_error' ),
		);
	}

	/**
	 * Test that wc_restock_refunded_items() preserves order item stock metadata.
	 */
	public function test_wc_restock_refunded_items_stock_metadata() {
		// Create a product, with stock management enabled.
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);

		// Place an order for the product, qty 2.
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();

		$checkout = WC_Checkout::instance();
		$order    = new WC_Order();
		$checkout->set_data_from_cart( $order );
		$order->set_status( OrderInternalStatus::PROCESSING );
		$order->save();

		// Get the line item.
		$items     = $order->get_items();
		$line_item = reset( $items );

		// Force a restock of one item.
		$refunded_items                         = array();
		$refunded_items[ $line_item->get_id() ] = array(
			'qty' => 1,
		);
		wc_restock_refunded_items( $order, $refunded_items );

		// Verify metadata.
		$this->assertEquals( 1, (int) $line_item->get_meta( '_reduced_stock', true ) );
		$this->assertEquals( 1, (int) $line_item->get_meta( '_restock_refunded_items', true ) );

		// Force another restock of one item.
		wc_restock_refunded_items( $order, $refunded_items );

		// Verify metadata.
		$this->assertEquals( 0, (int) $line_item->get_meta( '_reduced_stock', true ) );
		$this->assertEquals( 2, (int) $line_item->get_meta( '_restock_refunded_items', true ) );
	}

	/**
	 * @testdox Should update total sales exactly once across order status transitions.
	 *
	 * Tests the fix for issue #23796
	 */
	public function test_wc_update_total_sales_counts() {

		$product_id = WC_Helper_Product::create_simple_product()->get_id();

		WC()->cart->add_to_cart( $product_id, 2 );

		$order_id = WC_Checkout::instance()->create_order(
			array(
				'billing_email'  => 'a@b.com',
				'payment_method' => 'dummy',
			)
		);

		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		$order = new WC_Order( $order_id );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::FAILED );
		$order->update_status( OrderStatus::FAILED );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::PROCESSING );
		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::ON_HOLD );
		$order->update_status( OrderStatus::FAILED );
		$order->update_status( OrderStatus::FAILED );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::ON_HOLD );
		$order->update_status( OrderStatus::ON_HOLD );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::COMPLETED );
		$order->update_status( OrderStatus::FAILED );
		$order->update_status( OrderStatus::FAILED );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::COMPLETED );
		$order->update_status( OrderStatus::COMPLETED );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::CANCELLED );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::COMPLETED );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::REFUNDED );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		// Test trashing the order.
		$order->delete( false );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );

		// To successfully untrash, we need to grab a new instance of the order.
		wc_get_order( $order_id )->untrash();
		$this->assertEquals( 2, wc_get_product( $product_id )->get_total_sales() );

		// Test full deletion of the order (again, we need to grab a new instance of the order).
		wc_get_order( $order_id )->delete( true );
		$this->assertEquals( 0, wc_get_product( $product_id )->get_total_sales() );
	}


	/**
	 * Test wc_update_coupon_usage_counts and check usage_count after order reflection.
	 *
	 * Tests the fix for issue #31245
	 */
	public function test_wc_update_coupon_usage_counts() {
		$coupon   = WC_Helper_Coupon::create_coupon( 'test' );
		$order_id = WC_Checkout::instance()->create_order(
			array(
				'billing_email'  => 'a@b.com',
				'payment_method' => 'dummy',
			)
		);

		$order = new WC_Order( $order_id );
		$order->apply_coupon( $coupon );

		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::CANCELLED );
		$this->assertEquals( 0, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PENDING );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::FAILED );
		$this->assertEquals( 0, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::COMPLETED );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::REFUNDED );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		// Test trashing the order.
		$order->delete( false );
		$this->assertEquals( 0, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		// To successfully untrash, we need to grab a new instance of the order.
		$order = wc_get_order( $order_id );
		$order->untrash();
		$this->assertEquals( 1, $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );
	}

	/**
	 * @testdox wc_update_coupon_usage_counts() does not count coupon usage for a refund.
	 */
	public function test_wc_update_coupon_usage_counts_ignores_refunds() {
		$coupon = WC_Helper_Coupon::create_coupon( 'test_usage_on_refund' );
		$refund = wc_create_refund(
			array(
				'order_id' => WC_Helper_Order::create_order( 0 )->get_id(),
				'amount'   => 1,
			)
		);
		$item   = new WC_Order_Item_Coupon();
		$item->set_code( $coupon->get_code() );
		$refund->add_item( $item );
		$refund->save();

		wc_update_coupon_usage_counts( $refund->get_id() );

		$coupon = new WC_Coupon( $coupon->get_code() );
		$this->assertSame( 0, $coupon->get_usage_count() );
		$this->assertSame( array(), $coupon->get_used_by() );
	}

	/**
	 * @testdox wc_update_coupon_usage_counts() does not count coupon usage for an order whose data store cannot record it.
	 */
	public function test_wc_update_coupon_usage_counts_skips_orders_whose_data_store_cannot_record_usage() {
		$coupon = WC_Helper_Coupon::create_coupon( 'test_usage_without_recording_support' );
		$order  = WC_Helper_Order::create_order();
		$item   = new WC_Order_Item_Coupon();
		$item->set_code( $coupon->get_code() );
		$order->add_item( $item );
		$order->save();

		// Load the order with a data store that lacks the coupon usage methods of WC_Order_Data_Store_Interface.
		add_filter(
			'woocommerce_data_stores',
			function ( $stores ) {
				$stores['test-basic-order'] = new class() extends Abstract_WC_Order_Data_Store_CPT {
				};
				return $stores;
			}
		);
		$order_class = get_class(
			new class() extends WC_Order {
				/**
				 * Get a data store without the coupon usage methods.
				 *
				 * @return WC_Data_Store
				 */
				public function get_data_store() {
					return WC_Data_Store::load( 'test-basic-order' );
				}
			}
		);
		add_filter(
			'woocommerce_order_class',
			function () use ( $order_class ) {
				return $order_class;
			}
		);
		wc_get_container()->get( OrderCache::class )->remove( $order->get_id() );

		wc_update_coupon_usage_counts( $order->get_id() );
		wc_update_coupon_usage_counts( $order->get_id() );

		$this->assertSame( 0, ( new WC_Coupon( $coupon->get_code() ) )->get_usage_count() );
	}

	/**
	 * Add a raw coupon item to an order and save it, bypassing apply_coupon().
	 *
	 * @param WC_Order $order Order.
	 * @param string   $code  Coupon code.
	 */
	private function add_raw_coupon_item( WC_Order $order, string $code ): void {
		$item = new WC_Order_Item_Coupon();
		$item->set_code( $code );
		$item->set_discount( 1 );
		$order->add_item( $item );
		$order->save();
	}

	/**
	 * @testdox Coupon usage is not marked as recorded while the order has no coupons, so coupons added later are counted.
	 */
	public function test_wc_update_coupon_usage_counts_counts_coupons_added_after_first_status_change() {
		$coupon = WC_Helper_Coupon::create_coupon( 'late-coupon' );
		$order  = WC_Helper_Order::create_order();
		$store  = $order->get_data_store();

		$this->assertFalse( $store->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::ON_HOLD );
		$this->assertFalse( $store->get_recorded_coupon_usage_counts( $order ) );

		$this->add_raw_coupon_item( $order, $coupon->get_code() );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertTrue( $store->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::CANCELLED );
		$this->assertEquals( 0, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );
	}

	/**
	 * @testdox An order without coupons never gets the recorded flag through valid status changes.
	 */
	public function test_wc_update_coupon_usage_counts_does_not_flag_orders_without_coupons() {
		$order = WC_Helper_Order::create_order();
		$store = $order->get_data_store();

		foreach ( array( OrderStatus::PENDING, OrderStatus::ON_HOLD, OrderStatus::PROCESSING, OrderStatus::COMPLETED ) as $status ) {
			$order->update_status( $status );
			$this->assertFalse( $store->get_recorded_coupon_usage_counts( $order ), "Flag set for status {$status}." );
		}
	}

	/**
	 * @testdox Removing coupon lines without lowering usage and re-adding them later does not count the coupon twice.
	 */
	public function test_wc_update_coupon_usage_counts_does_not_double_count_coupons_removed_and_re_added() {
		$coupon = WC_Helper_Coupon::create_coupon( 'removed-coupon' );
		$order  = WC_Helper_Order::create_order();
		$store  = $order->get_data_store();

		$this->add_raw_coupon_item( $order, $coupon->get_code() );
		$order->update_status( OrderStatus::PROCESSING );
		$this->assertTrue( $store->get_recorded_coupon_usage_counts( $order ) );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->remove_order_items( 'coupon' );
		$order->save();
		$order->update_status( OrderStatus::ON_HOLD );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$this->add_raw_coupon_item( $order, $coupon->get_code() );
		$order->update_status( OrderStatus::PROCESSING );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );
	}

	/**
	 * @testdox Pinning: a coupon applied to an auto-draft order is counted once when the order is later paid.
	 */
	public function test_wc_update_coupon_usage_counts_admin_applied_coupon_paid_later_counts_once() {
		$coupon = WC_Helper_Coupon::create_coupon( 'admin-coupon' );
		$order  = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::AUTO_DRAFT );
		$order->save();

		$result = $order->apply_coupon_using_edited_totals( $coupon->get_code() );
		$this->assertTrue( $result );

		$order->update_status( OrderStatus::PENDING );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );

		$order->payment_complete();
		$order = wc_get_order( $order->get_id() );
		$this->assertEquals( 1, ( new WC_Coupon( $coupon ) )->get_usage_count() );
		$this->assertTrue( $order->get_data_store()->get_recorded_coupon_usage_counts( $order ) );

		\Automattic\WooCommerce\Admin\API\Reports\Coupons\DataStore::sync_order_coupons( $order->get_id() );
		global $wpdb;
		$rows = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_coupon_lookup WHERE order_id = %d AND coupon_id = %d",
				$order->get_id(),
				$coupon->get_id()
			)
		);
		$this->assertEquals( 1, (int) $rows );
	}

	/**
	 * Test getting total refunded for an item with and without refunds.
	 */
	public function test_get_total_refunded_for_item() {
		// Create a product.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 99.99 );
		$product->save();

		// Create an order with the product.
		$order = new WC_Order();
		$item  = new WC_Order_Item_Product();
		$item->set_props(
			array(
				'product'  => $product,
				'quantity' => 2,
				'total'    => 199.98,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();

		// Get the item ID.
		$items   = $order->get_items();
		$item_id = array_key_first( $items );

		// Test that by default there is no refund.
		$this->assertEquals( 0, $order->get_total_refunded_for_item( $item_id ) );

		// Create first partial refund for 1 item.
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 49.99,
				'line_items' => array(
					$item_id => array(
						'qty'          => 0.5,
						'refund_total' => 49.99,
					),
				),
			)
		);

		// Verify the refunded amount for the item after first refund.
		$this->assertEquals( 49.99, $order->get_total_refunded_for_item( $item_id ) );

		// Create second partial refund for remaining amount.
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 149.99,
				'line_items' => array(
					$item_id => array(
						'qty'          => 1.5,
						'refund_total' => 149.99,
					),
				),
			)
		);

		// Verify the total refunded amount for the item after both refunds.
		$this->assertEquals( 199.98, $order->get_total_refunded_for_item( $item_id ) );
	}

	/**
	 * Test that creating a full refund with free items triggers fully refunded action.
	 */
	public function test_full_refund_with_free_items() {
		// Create a paid product.
		$paid_product = WC_Helper_Product::create_simple_product();
		$paid_product->set_regular_price( 10 );
		$paid_product->save();

		// Create a free product.
		$free_product = WC_Helper_Product::create_simple_product();
		$free_product->set_regular_price( 0 );
		$free_product->save();

		// Create an order with both products.
		$order = new WC_Order();

		// Add paid product.
		$paid_item = new WC_Order_Item_Product();
		$paid_item->set_props(
			array(
				'product'  => $paid_product,
				'quantity' => 1,
				'total'    => 10,
			)
		);
		$order->add_item( $paid_item );

		// Add free product.
		$free_item = new WC_Order_Item_Product();
		$free_item->set_props(
			array(
				'product'  => $free_product,
				'quantity' => 1,
				'total'    => 0,
			)
		);
		$order->add_item( $free_item );

		$order->calculate_totals();
		$order->save();

		// Track if fully refunded action was triggered.
		$fully_refunded_triggered = false;
		add_action(
			'woocommerce_order_fully_refunded',
			function () use ( &$fully_refunded_triggered ) {
				$fully_refunded_triggered = true;
			}
		);

		// Track if partially refunded action was triggered.
		$partially_refunded_triggered = false;
		add_action(
			'woocommerce_order_partially_refunded',
			function () use ( &$partially_refunded_triggered ) {
				$partially_refunded_triggered = true;
			}
		);

		// Create a full refund.
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => $order->get_total(),
				'reason'   => 'Testing refund with free items',
			)
		);

		$this->assertNotWPError( $refund, 'Refund should be created successfully' );

		// Verify that fully refunded action was triggered and partially refunded was not.
		$this->assertTrue( $fully_refunded_triggered, 'Fully refunded action should be triggered' );
		$this->assertFalse( $partially_refunded_triggered, 'Partially refunded action should not be triggered' );
	}

	/**
	 * Test that wc_wptexturize_order_note() preserves URLs with double hyphens.
	 *
	 * @dataProvider url_protection_test_data
	 * @param string $input                            The input string to test.
	 * @param bool   $expected_contains_double_hyphens Whether the result should contain double hyphens.
	 * @param bool   $expected_contains_em_dash        Whether the result should contain em-dash.
	 * @param string $test_description                 Description of the test case.
	 */
	public function test_wc_wptexturize_order_note( $input, $expected_contains_double_hyphens, $expected_contains_em_dash, $test_description ) {
		// Test the function.
		$result = wc_wptexturize_order_note( $input );

		// Always make at least one assertion - that we got a string result.
		$this->assertIsString( $result, $test_description . ' - Result should be a string' );

		// For empty input, result should also be empty.
		if ( empty( $input ) ) {
			$this->assertEmpty( $result, $test_description . ' - Empty input should produce empty result' );
			return; // Exit early for empty input case.
		}

		// Check if URLs with double hyphens are preserved.
		if ( $expected_contains_double_hyphens ) {
			$this->assertStringContainsString( '--', $result, $test_description . ' - Should preserve double hyphens in URLs' );
		} else {
			// If we don't expect double hyphens, make sure there are none (except in URLs).
			$url_pattern          = '/\b(?:https?):\/\/[^\s<>"{}|\\^`\[\]]+/i';
			$content_without_urls = preg_replace( $url_pattern, '', $result );
			$this->assertStringNotContainsString( '--', $content_without_urls, $test_description . ' - Should not contain double hyphens outside URLs' );
		}

		// Check if non-URL double hyphens are converted to em-dashes (either Unicode or HTML entity).
		if ( $expected_contains_em_dash ) {
			$contains_em_dash = strpos( $result, '—' ) !== false || strpos( $result, '&#8212;' ) !== false;
			$this->assertTrue( $contains_em_dash, $test_description . ' - Should convert non-URL double hyphens to em-dashes (found: ' . $result . ')' );
		} else {
			// If we don't expect em-dash, verify it's not there.
			$contains_em_dash = strpos( $result, '—' ) !== false || strpos( $result, '&#8212;' ) !== false;
			$this->assertFalse( $contains_em_dash, $test_description . ' - Should not contain em-dashes (found: ' . $result . ')' );
		}

		// Ensure the result is not empty for non-empty input.
		$this->assertNotEmpty( $result, $test_description . ' - Result should not be empty for non-empty input' );
	}

	/**
	 * Data provider for URL protection tests.
	 *
	 * @return array Test data with format: [input, expected_double_hyphens, expected_em_dash, description]
	 */
	public function url_protection_test_data() {
		return array(
			// URL with double hyphens should be preserved.
			array(
				'Check API status at https://api.example.com/status--check for details',
				true,  // Should contain double hyphens.
				false, // Should not contain em-dash (no non-URL double hyphens).
				'URL with double hyphens in path',
			),
			// Multiple URLs with double hyphens.
			array(
				'First URL: https://api.test.com/endpoint--1 and second URL: https://api.test.com/endpoint--2',
				true,  // Should contain double hyphens.
				false, // Should not contain em-dash.
				'Multiple URLs with double hyphens',
			),
			// Text with double hyphens (not URLs) should be converted.
			array(
				'This is a test -- it should convert to em-dash',
				false, // Should not contain double hyphens.
				true,  // Should contain em-dash.
				'Non-URL double hyphens should be converted',
			),
			// Mixed content: URL with double hyphens + text with double hyphens.
			array(
				'Check the API at https://api.example.com/status--check -- this should work properly',
				true, // Should contain double hyphens (in URL).
				true, // Should contain em-dash (from text).
				'Mixed content: URL and text with double hyphens',
			),
			// HTTPS URL with complex path.
			array(
				'Visit https://example.com/path--with--multiple--hyphens/page.html',
				true,  // Should contain double hyphens.
				false, // Should not contain em-dash.
				'HTTPS URL with multiple double hyphens in path',
			),
			// HTTP URL with double hyphens.
			array(
				'API endpoint: http://legacy-api.example.com/v1/status--check',
				true,  // Should contain double hyphens.
				false, // Should not contain em-dash.
				'HTTP URL with double hyphens',
			),
			// No URLs, just regular text formatting.
			array(
				'Just some text -- with double hyphens -- to convert',
				false, // Should not contain double hyphens.
				true,  // Should contain em-dash.
				'Text without URLs should be texturized normally',
			),
			// Empty content.
			array(
				'',
				false, // Should not contain double hyphens.
				false, // Should not contain em-dash.
				'Empty content should be handled gracefully',
			),
			// URL at end of sentence.
			array(
				'Please check https://api.example.com/endpoint--status.',
				true,  // Should contain double hyphens.
				false, // Should not contain em-dash.
				'URL at end of sentence with punctuation',
			),
		);
	}

	/**
	 * Test that wc_wptexturize_order_note() works correctly with customer note content.
	 */
	public function test_wc_wptexturize_order_note_customer_note() {
		$content = 'Check API status at https://api.example.com/status--check -- this is important';

		$result = wc_wptexturize_order_note( $content );

		// Should preserve URL double hyphens.
		$this->assertStringContainsString( 'status--check', $result, 'Should preserve double hyphens in URLs' );

		// Should convert text double hyphens to em-dash (either Unicode or HTML entity).
		$contains_em_dash = strpos( $result, '—' ) !== false || strpos( $result, '&#8212;' ) !== false;
		$this->assertTrue( $contains_em_dash, 'Should convert text double hyphens to em-dash (found: ' . $result . ')' );
	}

	/**
	 * Test URL preservation with line breaks (specific to email templates).
	 */
	public function test_url_preservation_with_line_breaks() {
		$content_with_breaks = "Check API status:\nhttps://api.example.com/status--check\n\nThen verify the results -- everything should work.";

		// Test the core function.
		$result = wc_wptexturize_order_note( $content_with_breaks );
		$this->assertStringContainsString( 'status--check', $result, 'URLs should be preserved even with line breaks' );

		// Test that nl2br() doesn't affect URL preservation (used in HTML emails).
		$html_result = nl2br( $result );
		$this->assertStringContainsString( 'status--check', $html_result, 'URLs should remain preserved after nl2br()' );
		$this->assertStringContainsString( '<br />', $html_result, 'Line breaks should be converted to <br> tags' );

		// Verify em-dash conversion still works for non-URL content.
		$contains_em_dash = strpos( $result, '—' ) !== false || strpos( $result, '&#8212;' ) !== false;
		$this->assertTrue( $contains_em_dash, 'Non-URL double hyphens should still be converted to em-dash' );
	}

	/**
	 * Test handling of duplicate URLs in content.
	 */
	public function test_duplicate_url_handling() {
		// Content with multiple sets of duplicate URLs.
		$content = 'First URL: https://api.example.com/status--check appears here. ' .
					'Second URL: https://api.example.com/health--monitor is different. ' .
					'Third URL: https://api.example.com/debug--console is unique. ' .
					'Now repeat first: https://api.example.com/status--check again. ' .
					'And second: https://api.example.com/health--monitor once more. ' .
					'And first again: https://api.example.com/status--check third time. ' .
					'Plus some text -- that should convert to em-dash.';

		$result = wc_wptexturize_order_note( $content );

		// Verify each URL appears the correct number of times.
		$status_count = substr_count( $result, 'https://api.example.com/status--check' );
		$this->assertEquals( 3, $status_count, 'First URL should appear 3 times' );

		$health_count = substr_count( $result, 'https://api.example.com/health--monitor' );
		$this->assertEquals( 2, $health_count, 'Second URL should appear 2 times' );

		$debug_count = substr_count( $result, 'https://api.example.com/debug--console' );
		$this->assertEquals( 1, $debug_count, 'Third URL should appear 1 time' );

		// All double hyphens in URLs should remain intact.
		$this->assertStringContainsString( 'status--check', $result, 'First URL double hyphens should be preserved' );
		$this->assertStringContainsString( 'health--monitor', $result, 'Second URL double hyphens should be preserved' );
		$this->assertStringContainsString( 'debug--console', $result, 'Third URL double hyphens should be preserved' );

		// Verify text double hyphens were converted to em-dash.
		$contains_em_dash = strpos( $result, '—' ) !== false || strpos( $result, '&#8212;' ) !== false;
		$this->assertTrue( $contains_em_dash, 'Non-URL double hyphens should be converted to em-dash' );

		// Ensure no placeholders leaked into final output.
		$this->assertStringNotContainsString( '___WC_URL_PLACEHOLDER_', $result, 'No placeholders should remain in output' );
	}

	/**
	 * Test edge cases for URL detection regex.
	 */
	public function test_url_detection_edge_cases() {
		$edge_cases = array(
			// URL with query parameters and double hyphens.
			'https://api.example.com/search--results?query=test&type=--advanced',
			// URL with fragment and double hyphens.
			'https://docs.example.com/section--a#subsection--b',
			// Multiple protocols.
			'Check http://old.example.com/legacy--api and https://new.example.com/modern--api',
			// URL with port number.
			'https://localhost:8080/dev--server/status--check',
		);

		foreach ( $edge_cases as $content ) {
			$result = wc_wptexturize_order_note( $content );

			// All URLs should preserve their double hyphens.
			$this->assertStringContainsString( '--', $result, "Edge case should preserve double hyphens: {$content}" );
		}
	}

	/**
	 * Test `wc_delete_shop_order_transients`: purging user metas depending on the order state.
	 */
	public function test_wc_delete_shop_order_transients_usermeta_purge(): void {
		$customer    = WC_Helper_Customer::create_customer();
		$customer_id = $customer->get_id();
		$order       = WC_Helper_Order::create_order( $customer_id, null, array( 'status' => OrderStatus::COMPLETED ) );
		$order_id    = $order->get_id();

		// Verify the metas getting purged for order a state different from checkout draft.
		Users::update_site_user_meta( $customer_id, 'wc_order_count', 123 );
		Users::update_site_user_meta( $customer_id, 'wc_last_order', 456 );
		Users::update_site_user_meta( $customer_id, 'wc_money_spent', 789 );
		wc_delete_shop_order_transients( $order_id );
		$this->assertSame( '', Users::get_site_user_meta( $customer_id, 'wc_order_count' ) );
		$this->assertSame( '', Users::get_site_user_meta( $customer_id, 'wc_last_order' ) );
		$this->assertSame( '', Users::get_site_user_meta( $customer_id, 'wc_money_spent' ) );

		// Cleanup.
		$order->delete();
		$customer->delete();
	}

	/**
	 * @testdox Refunding an item copies its metadata without allowing refund hooks to change the original metadata.
	 * @dataProvider data_provider_refund_item_metadata
	 *
	 * @param string $item_class Order item class.
	 * @param string $operation  Metadata operation performed by the new order item hook.
	 */
	public function test_wc_create_refund_preserves_original_item_metadata( string $item_class, string $operation ): void {
		$order = wc_create_order();
		$item  = new $item_class();
		$item->set_name( 'Refund metadata test' );
		$item->set_total( 10 );
		$item->add_meta_data( 'foo', 'bar', true );
		$item->add_meta_data( 'duplicate', 'first' );
		$item->add_meta_data( 'duplicate', 'second' );
		$item->add_meta_data(
			'structured',
			array(
				'nested' => array(
					'zero'  => 0,
					'empty' => '',
				),
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$item->read_meta_data( true );

		$original_meta = array_map(
			static function ( $meta ) {
				return $meta->get_data();
			},
			$item->get_meta_data()
		);
		$callback      = static function ( $item_id, $new_item ) use ( $operation ) {
			switch ( $operation ) {
				case 'add':
					$new_item->add_meta_data( 'foo', 'refund value', true );
					break;
				case 'update':
					$new_item->update_meta_data( 'foo', 'refund value' );
					break;
				case 'delete':
					$new_item->delete_meta_data( 'foo' );
					break;
			}
			$new_item->save_meta_data();
		};

		add_action( 'woocommerce_new_order_item', $callback, 10, 2 );
		try {
			$refund = wc_create_refund(
				array(
					'order_id'   => $order->get_id(),
					'amount'     => 10,
					'line_items' => array(
						$item->get_id() => array(
							'qty'          => 1,
							'refund_total' => 10,
						),
					),
				)
			);
		} finally {
			remove_action( 'woocommerce_new_order_item', $callback, 10 );
		}

		$this->assertNotWPError( $refund, 'The refund should be created successfully.' );
		$item->read_meta_data( true );
		$this->assertSame(
			$original_meta,
			array_map(
				static function ( $meta ) {
					return $meta->get_data();
				},
				$item->get_meta_data()
			),
			'The original metadata IDs, keys, and values should remain unchanged in the database.'
		);

		$refund_items = $refund->get_items( $item->get_type() );
		$this->assertCount( 1, $refund_items, 'There should be one refunded item.' );
		$refund_item = reset( $refund_items );
		$refund_item->read_meta_data( true );
		$this->assertSame( $item->get_id(), (int) $refund_item->get_meta( '_refunded_item_id' ), 'The refund should reference the original item.' );
		$this->assertSame(
			'copy' === $operation ? 'bar' : ( 'delete' === $operation ? '' : 'refund value' ),
			$refund_item->get_meta( 'foo' ),
			'The refund metadata should reflect the hook operation.'
		);
		$this->assertSame(
			array( 'first', 'second' ),
			array_values( wp_list_pluck( $refund_item->get_meta( 'duplicate', false ), 'value' ) ),
			'Copying metadata should preserve repeated keys.'
		);
		$this->assertSame( $item->get_meta( 'structured' ), $refund_item->get_meta( 'structured' ), 'Structured metadata should be copied unchanged.' );
		$this->assertEmpty(
			array_intersect( wp_list_pluck( $original_meta, 'id' ), wp_list_pluck( $refund_item->get_meta_data(), 'id' ) ),
			'The refund metadata should have its own database IDs.'
		);
	}

	/**
	 * Provide refundable item types and metadata operations.
	 *
	 * @return array
	 */
	public static function data_provider_refund_item_metadata(): array {
		$cases = array();
		foreach ( array( WC_Order_Item_Product::class, WC_Order_Item_Fee::class, WC_Order_Item_Shipping::class ) as $item_class ) {
			foreach ( array( 'copy', 'add', 'update', 'delete' ) as $operation ) {
				$cases[ $item_class . '-' . $operation ] = array( $item_class, $operation );
			}
		}
		return $cases;
	}

	/**
	 * @testdox Should record the logged-in user who issued the refund.
	 */
	public function test_wc_create_refund_records_the_current_user(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );

		$order  = WC_Helper_Order::create_order();
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);

		$this->assertNotWPError( $refund );
		$this->assertSame( $user_id, $refund->get_refunded_by() );
		$this->assertSame(
			$user_id,
			wc_get_order( $refund->get_id() )->get_refunded_by(),
			'The refunding user should survive a round trip through the data store.'
		);
	}

	/**
	 * @testdox Should attribute a refund to nobody when no user is logged in, rather than to user 1.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/36329
	 */
	public function test_wc_create_refund_records_no_user_when_nobody_is_logged_in(): void {
		wp_set_current_user( 0 );

		$order  = WC_Helper_Order::create_order();
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => 10,
			)
		);

		$this->assertNotWPError( $refund );
		$this->assertSame( 0, $refund->get_refunded_by() );
		$this->assertSame(
			0,
			wc_get_order( $refund->get_id() )->get_refunded_by(),
			'An unattributed refund should stay unattributed after a round trip through the data store.'
		);
	}

	/**
	 * @testdox Should page order notes without changing unpaginated results or type filtering.
	 */
	public function test_wc_get_order_notes_pagination(): void {
		$order = WC_Helper_Order::create_order();
		$order->add_order_note( 'First internal note' );
		add_filter( 'woocommerce_email_log_add_order_note', '__return_false' );
		try {
			$order->add_order_note( 'Customer note', 1 );
		} finally {
			remove_filter( 'woocommerce_email_log_add_order_note', '__return_false' );
		}
		$order->add_order_note( 'Last internal note' );

		$args = array(
			'order_id' => $order->get_id(),
			'limit'    => 1,
		);
		$this->assertSame( 'Last internal note', wc_get_order_notes( $args + array( 'page' => 1 ) )[0]->content );
		$this->assertSame( 'Customer note', wc_get_order_notes( $args + array( 'page' => 2 ) )[0]->content );
		$this->assertSame( 'First internal note', wc_get_order_notes( $args + array( 'page' => 3 ) )[0]->content );
		$this->assertEmpty( wc_get_order_notes( $args + array( 'page' => 4 ) ) );
		$this->assertCount( 3, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame(
			'First internal note',
			wc_get_order_notes(
				$args + array(
					'page' => 2,
					'type' => 'internal',
				)
			)[0]->content
		);
	}

	/**
	 * @testdox Should return no order notes when order_id or post_id is empty or non-positive unless order__in or post__in is provided.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/71100
	 */
	public function test_wc_get_order_notes_returns_empty_for_empty_or_invalid_order_id(): void {
		$order1 = WC_Helper_Order::create_order();
		$order1->add_order_note( 'Order 1 internal note' );
		$order1->add_order_note( 'Order 1 customer note', 1 );

		$order2 = WC_Helper_Order::create_order();
		$order2->add_order_note( 'Order 2 internal note' );

		$invalid_ids = array( 0, '0', '', null, false, -1, 'invalid' );
		foreach ( $invalid_ids as $invalid_id ) {
			$this->assertSame(
				array(),
				wc_get_order_notes( array( 'order_id' => $invalid_id ) ),
				sprintf( 'Expected empty array for order_id=%s', var_export( $invalid_id, true ) ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			);
			$this->assertSame(
				array(),
				wc_get_order_notes( array( 'post_id' => $invalid_id ) ),
				sprintf( 'Expected empty array for post_id=%s', var_export( $invalid_id, true ) ) // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			);
		}

		// Calling without order_id or post_id should continue returning notes across orders.
		$all_customer_notes = wc_get_order_notes( array( 'type' => 'customer' ) );
		$this->assertContains( 'Order 1 customer note', wp_list_pluck( $all_customer_notes, 'content' ) );

		// Using order__in / post__in should continue working even without order_id or with default order_id => 0.
		$order1_notes = wc_get_order_notes( array( 'order__in' => array( $order1->get_id() ) ) );
		$this->assertContains( 'Order 1 internal note', wp_list_pluck( $order1_notes, 'content' ) );
		$this->assertNotContains( 'Order 2 internal note', wp_list_pluck( $order1_notes, 'content' ) );

		$order2_notes = wc_get_order_notes(
			array(
				'order_id'  => 0,
				'order__in' => array( $order2->get_id() ),
			)
		);
		$this->assertContains( 'Order 2 internal note', wp_list_pluck( $order2_notes, 'content' ) );
		$this->assertNotContains( 'Order 1 internal note', wp_list_pluck( $order2_notes, 'content' ) );

		// An empty order__in overrides post__in after mapping, so zero order_id must still return empty.
		$this->assertSame(
			array(),
			wc_get_order_notes(
				array(
					'order_id'  => 0,
					'post__in'  => array( $order1->get_id() ),
					'order__in' => array(),
				)
			)
		);

		// A null order_id falls back to a valid post_id to match isset()-based mapping precedence.
		$post_id_fallback_notes = wc_get_order_notes(
			array(
				'order_id' => null,
				'post_id'  => $order1->get_id(),
			)
		);
		$this->assertContains( 'Order 1 internal note', wp_list_pluck( $post_id_fallback_notes, 'content' ) );
		$this->assertNotContains( 'Order 2 internal note', wp_list_pluck( $post_id_fallback_notes, 'content' ) );
	}

	/**
	 * @testdox Should show an order note's time in the current site timezone after the timezone changes.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/48953
	 */
	public function test_wc_get_order_note_uses_current_site_timezone(): void {
		update_option( 'timezone_string', 'America/New_York' );
		$note_id = wp_insert_comment(
			array(
				'comment_post_ID'  => WC_Helper_Order::create_order()->get_id(),
				'comment_type'     => 'order_note',
				'comment_content'  => 'Order status changed from Pending payment to Completed.',
				'comment_approved' => 1,
				'comment_date'     => '2024-06-28 11:34:05',
				'comment_date_gmt' => '2024-06-28 15:34:05',
			)
		);

		update_option( 'timezone_string', 'Asia/Tokyo' );
		$note = wc_get_order_note( $note_id );

		$this->assertSame( strtotime( '2024-06-28 15:34:05 UTC' ), $note->date_created->getTimestamp(), 'The note should keep the moment it was created.' );
		$this->assertSame( '2024-06-29 00:34:05', $note->date_created->date( 'Y-m-d H:i:s' ), 'The note should be shown in the new site timezone.' );
	}

	/**
	 * @testdox wc_cancel_unpaid_orders() marks the orders it cancels before the status hooks run.
	 */
	public function test_wc_cancel_unpaid_orders_marks_orders_cancelled_by_timeout(): void {
		global $wpdb;

		$original_manage_stock = get_option( 'woocommerce_manage_stock' );
		$original_hold_minutes = get_option( 'woocommerce_hold_stock_minutes' );
		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_hold_stock_minutes', '60' );

		$order_cache = wc_get_container()->get( OrderCache::class );
		$expired     = time() - 3 * HOUR_IN_SECONDS;
		$orders      = array();
		foreach ( array( 'checkout', 'admin' ) as $created_via ) {
			$order = WC_Helper_Order::create_order();
			$order->set_created_via( $created_via );
			$order->save();
			$orders[ $created_via ] = $order->get_id();

			if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$wpdb->update( OrdersTableDataStore::get_orders_table_name(), array( 'date_updated_gmt' => gmdate( 'Y-m-d H:i:s', $expired ) ), array( 'id' => $order->get_id() ) );
			} else {
				$wpdb->update(
					$wpdb->posts,
					array(
						'post_modified'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $expired ) ),
						'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $expired ),
					),
					array( 'ID' => $order->get_id() )
				);
				clean_post_cache( $order->get_id() );
			}
			$order_cache->remove( $order->get_id() );
		}

		$marked_in_hook = null;
		$callback       = function ( $order_id ) use ( $order_cache, &$marked_in_hook ) {
			$order_cache->remove( $order_id );
			$marked_in_hook = UnpaidOrderTimeoutMarker::is_marked( wc_get_order( $order_id ) );
		};
		add_action( 'woocommerce_order_status_pending_to_cancelled', $callback );

		wc_cancel_unpaid_orders();

		remove_action( 'woocommerce_order_status_pending_to_cancelled', $callback );
		as_unschedule_all_actions( 'woocommerce_cancel_unpaid_orders' );
		update_option( 'woocommerce_manage_stock', $original_manage_stock );
		update_option( 'woocommerce_hold_stock_minutes', $original_hold_minutes );

		$order_cache->remove( $orders['checkout'] );
		$order_cache->remove( $orders['admin'] );
		$cancelled = wc_get_order( $orders['checkout'] );
		$untouched = wc_get_order( $orders['admin'] );
		$notes     = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $orders['checkout'] ) ), 'content' ) );

		$this->assertSame( OrderStatus::CANCELLED, $cancelled->get_status() );
		$this->assertTrue( $marked_in_hook, 'The marker should be saved before the status hooks run.' );
		$this->assertTrue( UnpaidOrderTimeoutMarker::is_marked( $cancelled ) );
		$this->assertStringContainsString( 'Unpaid order cancelled', $notes );
		$this->assertSame( OrderStatus::PENDING, $untouched->get_status() );
		$this->assertFalse( UnpaidOrderTimeoutMarker::is_marked( $untouched ) );
	}

	/**
	 * Create a pending guest order with the given coupons applied and counted.
	 *
	 * @param string   $email        Billing email.
	 * @param string[] $coupon_codes Coupon codes.
	 * @return WC_Order
	 */
	private function create_counted_guest_order( string $email, array $coupon_codes ): WC_Order {
		$order = WC_Helper_Order::create_order( 0 );
		$order->set_billing_email( $email );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		foreach ( $coupon_codes as $code ) {
			$order->apply_coupon( $code );
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Create a pending order for a customer with the given coupon applied and counted.
	 *
	 * @param int    $customer_id Customer user ID.
	 * @param string $coupon_code Coupon code.
	 * @return WC_Order
	 */
	private function create_counted_customer_order( int $customer_id, string $coupon_code ): WC_Order {
		$order = WC_Helper_Order::create_order( $customer_id );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( $coupon_code );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * @testdox Cancelling a customer order after its billing email changed removes the customer row and leaves an email row alone.
	 */
	public function test_cancel_customer_order_after_billing_email_changed_removes_customer_row() {
		WC_Helper_Coupon::create_coupon( 'cancel_customer_email' );
		$customer = WC_Helper_Customer::create_customer( 'cancelcustomer', 'hunter2', 'cancelcustomer@example.com' );

		$order = $this->create_counted_customer_order( $customer->get_id(), 'cancel_customer_email' );
		$this->create_counted_guest_order( 'shared@example.com', array( 'cancel_customer_email' ) );

		$this->assertEqualsCanonicalizing( array( (string) $customer->get_id(), 'shared@example.com' ), ( new WC_Coupon( 'cancel_customer_email' ) )->get_used_by() );

		$order->set_billing_email( 'shared@example.com' );
		$order->save();
		$order->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'cancel_customer_email' );
		$this->assertSame( array( 'shared@example.com' ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );
	}

	/**
	 * @testdox Reactivating a cancelled guest order after its billing email changed counts and later releases the new email.
	 */
	public function test_reactivating_cancelled_guest_order_with_changed_email_counts_new_email() {
		WC_Helper_Coupon::create_coupon( 'reactivate_changed_email' );

		$this->create_counted_guest_order( 'first@example.com', array( 'reactivate_changed_email' ) );
		$order = $this->create_counted_guest_order( 'first@example.com', array( 'reactivate_changed_email' ) );

		$order->update_status( OrderStatus::CANCELLED );
		$coupon = new WC_Coupon( 'reactivate_changed_email' );
		$this->assertSame( array( 'first@example.com' ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );

		$order = wc_get_order( $order->get_id() );
		$order->set_billing_email( 'second@example.com' );
		$order->save();
		$order->update_status( OrderStatus::PROCESSING );

		$coupon = new WC_Coupon( 'reactivate_changed_email' );
		$this->assertEqualsCanonicalizing( array( 'first@example.com', 'second@example.com' ), $coupon->get_used_by() );
		$this->assertEquals( 2, $coupon->get_usage_count() );
		$this->assertSame( array( $coupon->get_id() => 'second@example.com' ), wc_get_order( $order->get_id() )->get_meta( '_coupon_usage_identities' ) );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'reactivate_changed_email' );
		$this->assertSame( array( 'first@example.com' ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );
	}

	/**
	 * @testdox Cancelling an order after its billing email changed removes the row it added, not another order's row.
	 */
	public function test_cancel_releases_identity_recorded_before_billing_email_changed() {
		WC_Helper_Coupon::create_coupon( 'cancel_changed_email' );

		$order_a = $this->create_counted_guest_order( 'reserve@example.com', array( 'cancel_changed_email' ) );
		$this->create_counted_guest_order( 'buyer@example.com', array( 'cancel_changed_email' ) );

		$order_a->set_billing_email( 'buyer@example.com' );
		$order_a->save();
		$order_a->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'cancel_changed_email' );
		$this->assertSame( array( 'buyer@example.com' ), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 1, $coupon->get_usage_count() );
		$this->assertSame( '', (string) wc_get_order( $order_a->get_id() )->get_meta( '_coupon_usage_identities' ) );
	}

	/**
	 * @testdox Cancelling an order releases each coupon under the identity it was counted with.
	 */
	public function test_cancel_releases_each_coupon_under_its_own_identity() {
		WC_Helper_Coupon::create_coupon( 'cancel_first' );
		WC_Helper_Coupon::create_coupon( 'cancel_second' );

		$order_a = $this->create_counted_guest_order( 'reserve@example.com', array( 'cancel_first' ) );
		$this->create_counted_guest_order( 'buyer@example.com', array( 'cancel_first' ) );

		$order_a->set_billing_email( 'buyer@example.com' );
		$order_a->save();
		$order_a->apply_coupon( 'cancel_second' );

		$this->assertSame( array( 'buyer@example.com' ), array_values( ( new WC_Coupon( 'cancel_second' ) )->get_used_by() ) );

		wc_get_order( $order_a->get_id() )->update_status( OrderStatus::CANCELLED );

		$first = new WC_Coupon( 'cancel_first' );
		$this->assertSame( array( 'buyer@example.com' ), array_values( $first->get_used_by() ) );
		$this->assertEquals( 1, $first->get_usage_count() );

		$second = new WC_Coupon( 'cancel_second' );
		$this->assertSame( array(), array_values( $second->get_used_by() ) );
		$this->assertEquals( 0, $second->get_usage_count() );
	}

	/**
	 * @testdox Cancelling an order releases a coupon applied to an already counted order under the identity it was counted with.
	 */
	public function test_cancel_releases_coupon_applied_to_counted_order_under_its_own_identity() {
		WC_Helper_Coupon::create_coupon( 'cancel_applied_first' );
		WC_Helper_Coupon::create_coupon( 'cancel_applied_second' );

		$order_a = $this->create_counted_guest_order( 'reserve@example.com', array( 'cancel_applied_first' ) );
		$order_a->apply_coupon( 'cancel_applied_second' );
		$this->create_counted_guest_order( 'buyer@example.com', array( 'cancel_applied_second' ) );

		$order_a = wc_get_order( $order_a->get_id() );
		$order_a->set_billing_email( 'buyer@example.com' );
		$order_a->save();
		$order_a->update_status( OrderStatus::CANCELLED );

		$second = new WC_Coupon( 'cancel_applied_second' );
		$this->assertSame( array( 'buyer@example.com' ), array_values( $second->get_used_by() ) );
		$this->assertEquals( 1, $second->get_usage_count() );
	}

	/**
	 * @testdox Cancelling a guest order whose billing email did not change still removes its own row.
	 */
	public function test_cancel_guest_order_removes_its_own_row() {
		WC_Helper_Coupon::create_coupon( 'cancel_plain_guest' );

		$order = $this->create_counted_guest_order( 'plain@example.com', array( 'cancel_plain_guest' ) );
		$this->assertContains( 'plain@example.com', ( new WC_Coupon( 'cancel_plain_guest' ) )->get_used_by() );

		$order->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'cancel_plain_guest' );
		$this->assertSame( array(), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 0, $coupon->get_usage_count() );
	}

	/**
	 * @testdox Applying two coupons on one order instance keeps a single identity row holding both, and cancelling releases both.
	 */
	public function test_two_coupons_applied_on_one_instance_keep_one_identity_row() {
		WC_Helper_Coupon::create_coupon( 'identity_coupon_a' );
		WC_Helper_Coupon::create_coupon( 'identity_coupon_b' );

		$order = WC_Helper_Order::create_order( 0 );
		$order->set_billing_email( 'reserve@example.com' );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order->apply_coupon( 'identity_coupon_a' );
		$order->apply_coupon( 'identity_coupon_b' );

		$coupon_a = new WC_Coupon( 'identity_coupon_a' );
		$coupon_b = new WC_Coupon( 'identity_coupon_b' );

		$rows = array_values( wc_get_order( $order->get_id() )->get_meta( '_coupon_usage_identities', false ) );
		$this->assertCount( 1, $rows );
		$this->assertEqualsCanonicalizing( array( $coupon_a->get_id(), $coupon_b->get_id() ), array_keys( $rows[0]->value ) );

		$this->create_counted_guest_order( 'buyer@example.com', array( 'identity_coupon_a', 'identity_coupon_b' ) );

		$cancelled = wc_get_order( $order->get_id() );
		$cancelled->set_billing_email( 'buyer@example.com' );
		$cancelled->save();
		$cancelled->update_status( OrderStatus::CANCELLED );

		foreach ( array( 'identity_coupon_a', 'identity_coupon_b' ) as $code ) {
			$coupon = new WC_Coupon( $code );
			$this->assertSame( array( 'buyer@example.com' ), array_values( $coupon->get_used_by() ), $code );
			$this->assertEquals( 1, $coupon->get_usage_count(), $code );
		}
	}

	/**
	 * @testdox Cancelling an order counted before identities were recorded falls back to its current email.
	 */
	public function test_cancel_order_without_recorded_identities_falls_back_to_current_email() {
		WC_Helper_Coupon::create_coupon( 'cancel_no_identities' );

		$order = $this->create_counted_guest_order( 'legacy@example.com', array( 'cancel_no_identities' ) );
		$order->delete_meta_data( '_coupon_usage_identities' );
		$order->save();
		$this->assertContains( 'legacy@example.com', ( new WC_Coupon( 'cancel_no_identities' ) )->get_used_by() );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'cancel_no_identities' );
		$this->assertSame( array(), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 0, $coupon->get_usage_count() );
	}

	/**
	 * @testdox Completing an order, or regenerating its downloads, skips lines that were refunded.
	 */
	public function test_wc_downloadable_product_permissions_skips_refunded_lines() {
		wc_get_container()->get( Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class )->add_approved_directory( 'https://always.trusted' );
		$products = array();
		foreach ( array( 'qty-refunded', 'amount-refunded', 'kept' ) as $name ) {
			$products[ $name ] = WC_Helper_Product::create_downloadable_product(
				array(
					array(
						'name' => $name,
						'file' => "https://always.trusted/$name.pdf",
					),
				)
			);
		}

		$order = new WC_Order();
		foreach ( $products as $product ) {
			$order->add_product( $product );
		}
		$order->calculate_totals();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();

		$items = array_values( $order->get_items() );
		wc_create_refund(
			array(
				'amount'     => $items[0]->get_total() + 1,
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$items[0]->get_id() => array(
						'qty'          => 1,
						'refund_total' => $items[0]->get_total(),
					),
					$items[1]->get_id() => array(
						'qty'          => 0,
						'refund_total' => 1,
					),
				),
			)
		);

		wc_get_order( $order->get_id() )->update_status( OrderStatus::COMPLETED );
		$this->assertSame( array( $products['kept']->get_id() ), $this->get_download_permission_product_ids( $order ), 'Completing the order should give a download only for the line that was not refunded.' );

		WC_Data_Store::load( 'customer-download' )->delete_by_order_id( $order->get_id() );
		wc_downloadable_product_permissions( $order->get_id(), true );
		$this->assertSame( array( $products['kept']->get_id() ), $this->get_download_permission_product_ids( $order ), 'Regenerating the downloads should give a download only for the line that was not refunded.' );
	}

	/**
	 * @testdox wc_order_search() returns no orders for a term that is empty after sanitizing, including a term that is not a string.
	 */
	public function test_wc_order_search_returns_no_orders_for_empty_term(): void {
		WC_Helper_Order::create_order();

		$this->assertSame( array(), wc_order_search( '<br>' ), 'A term with only a tag should match no orders' );
		$this->assertSame( array(), wc_order_search( array( 'foo' ) ), 'An array term should match no orders' );
	}

	/**
	 * Get the product IDs of an order's download permissions.
	 *
	 * @param WC_Order $order The order.
	 * @return int[]
	 */
	private function get_download_permission_product_ids( WC_Order $order ): array {
		$downloads = WC_Data_Store::load( 'customer-download' )->get_downloads( array( 'order_id' => $order->get_id() ) );
		return array_map( fn( $download ) => (int) $download->get_product_id(), $downloads );
	}

	/**
	 * @testdox Counting a customer's order records its emails on a per-user coupon, and cancelling it removes them with the use.
	 */
	public function test_customer_order_records_and_releases_used_by_emails() {
		$customer_id = $this->factory->user->create( array( 'user_email' => 'lifecycle@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'lifecycle_emails', array( 'usage_limit_per_user' => '1' ) );

		$order = $this->create_counted_customer_order( $customer_id, 'lifecycle_emails' );

		$coupon_id = ( new WC_Coupon( 'lifecycle_emails' ) )->get_id();
		$this->assertContains( $customer_id . ':lifecycle@example.com', get_post_meta( $coupon_id, '_used_by_email', false ) );
		$this->assertContains( $customer_id . ':' . strtolower( $order->get_billing_email() ), get_post_meta( $coupon_id, '_used_by_email', false ) );

		wc_get_order( $order->get_id() )->update_status( OrderStatus::CANCELLED );

		$coupon = new WC_Coupon( 'lifecycle_emails' );
		$this->assertSame( array(), array_values( $coupon->get_used_by() ) );
		$this->assertEquals( 0, $coupon->get_usage_count() );
		$this->assertSame( array(), get_post_meta( $coupon_id, '_used_by_email', false ) );
	}

	/**
	 * @testdox Applying a per-user coupon to a customer order that already counts its coupons records the order's billing email.
	 */
	public function test_apply_coupon_to_counted_order_records_billing_email() {
		$customer_id = $this->factory->user->create( array( 'user_email' => 'apply-account@example.com' ) );
		WC_Helper_Coupon::create_coupon( 'apply_counted_emails', array( 'usage_limit_per_user' => '1' ) );

		$order = WC_Helper_Order::create_order( $customer_id );
		$order->set_billing_email( 'apply-billing@example.com' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		$order->get_data_store()->set_recorded_coupon_usage_counts( $order, true );

		wc_get_order( $order->get_id() )->apply_coupon( 'apply_counted_emails' );

		$coupon  = new WC_Coupon( 'apply_counted_emails' );
		$records = get_post_meta( $coupon->get_id(), '_used_by_email', false );
		$this->assertContains( $customer_id . ':apply-account@example.com', $records );
		$this->assertContains( $customer_id . ':apply-billing@example.com', $records );
		$this->assertEquals( 1, $coupon->get_usage_count(), 'The use is counted once.' );
		$this->assertSame( array( (string) $customer_id ), array_values( $coupon->get_used_by() ) );
	}

	/**
	 * Creates a completed order holding a downloadable product with granted download permissions.
	 *
	 * @param int[] $line_quantities Quantity of the downloadable product per line item.
	 * @param int   $download_limit  Download limit of the product (-1 = unlimited).
	 * @return array{order: WC_Order, product: WC_Product, items: list<WC_Order_Item_Product>}
	 */
	private function create_completed_order_with_downloadable_product( array $line_quantities, int $download_limit = -1 ): array {
		$approved_directories = wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class );
		if ( ! $approved_directories->approved_directory_exists( 'https://example.com/' ) ) {
			$approved_directories->add_approved_directory( 'https://example.com/' );
		}

		$product = WC_Helper_Product::create_downloadable_product(
			array(
				array(
					'name' => 'Test download',
					'file' => 'https://example.com/file.zip',
				),
			)
		);
		$this->assertInstanceOf( WC_Product_Simple::class, $product, 'The downloadable product should be saved.' );
		$product->set_download_limit( $download_limit );
		$product->save();

		$order = new WC_Order();
		foreach ( $line_quantities as $quantity ) {
			$order->add_product( $product, $quantity );
		}
		$order->set_billing_email( 'customer@example.com' );
		$order->calculate_totals();
		$order->save();
		$order->update_status( OrderStatus::COMPLETED );

		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
			$items[] = $item;
		}
		return array(
			'order'   => $order,
			'product' => $product,
			'items'   => $items,
		);
	}

	/**
	 * Returns the download permissions stored for a given order/product pair.
	 *
	 * @param WC_Order   $order   The order.
	 * @param WC_Product $product The product.
	 * @return WC_Customer_Download[]
	 */
	private function get_download_permissions( WC_Order $order, WC_Product $product ): array {
		return WC_Data_Store::load( 'customer-download' )->get_downloads(
			array(
				'order_id'   => $order->get_id(),
				'product_id' => $product->get_id(),
			)
		);
	}

	/**
	 * Creates a refund for one line item.
	 *
	 * @param WC_Order $order   The order.
	 * @param int      $item_id The line item id.
	 * @param int      $qty     Quantity to refund (0 = amount-only refund).
	 * @param string   $amount  Refund amount.
	 * @return WC_Order_Refund|WP_Error
	 */
	private function refund_line_item( WC_Order $order, int $item_id, int $qty, string $amount ) {
		return wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $amount,
				'line_items' => array(
					$item_id => array(
						'qty'          => $qty,
						'refund_total' => $amount,
					),
				),
			)
		);
	}

	/**
	 * @testdox Only a quantity refund with units left preserves download access.
	 *
	 * @see https://github.com/woocommerce/woocommerce/issues/67008
	 *
	 * @testWith [3, 1, 1]
	 *           [2, 1, 1]
	 *           [2, 2, 0]
	 *           [3, 0, 0]
	 *
	 * @param int $ordered_qty                  Ordered quantity of the downloadable product.
	 * @param int $refund_qty                   Quantity being refunded (0 = amount-only refund).
	 * @param int $expected_remaining_downloads Expected number of remaining download permissions.
	 */
	public function test_refund_download_permission_revocation( int $ordered_qty, int $refund_qty, int $expected_remaining_downloads ): void {
		$env    = $this->create_completed_order_with_downloadable_product( array( $ordered_qty ) );
		$order  = $env['order'];
		$item   = $env['items'][0];
		$amount = $refund_qty > 0 ? wc_format_decimal( (float) $item->get_total() / $ordered_qty * $refund_qty ) : '1';

		$this->assertCount( 1, $this->get_download_permissions( $order, $env['product'] ), 'The completed order must have granted a download permission.' );

		$refund = $this->refund_line_item( $order, $item->get_id(), $refund_qty, $amount );

		$this->assertNotWPError( $refund, 'The refund should be created successfully.' );
		$this->assertCount( $expected_remaining_downloads, $this->get_download_permissions( $order, $env['product'] ), 'The saved permissions should reflect the refund.' );
	}

	/**
	 * @testdox Refunding the last unit or only an amount after a partial refund revokes download access.
	 *
	 * @testWith [1]
	 *           [0]
	 *
	 * @param int $second_refund_qty Quantity of the second refund (0 = amount-only refund).
	 */
	public function test_second_refund_after_partial_refund_revokes_download_permission( int $second_refund_qty ): void {
		$env   = $this->create_completed_order_with_downloadable_product( array( 2 ) );
		$order = $env['order'];
		$item  = $env['items'][0];
		$half  = wc_format_decimal( (float) $item->get_total() / 2 );

		$first = $this->refund_line_item( $order, $item->get_id(), 1, $half );
		$this->assertNotWPError( $first, 'The first refund should be created successfully.' );
		$this->assertCount( 1, $this->get_download_permissions( $order, $env['product'] ), 'The download permission must survive the first partial refund.' );

		// A fresh order instance mirrors a later request handling the second refund.
		$order  = new WC_Order( $order->get_id() );
		$second = $this->refund_line_item( $order, $item->get_id(), $second_refund_qty, $half );
		$this->assertNotWPError( $second, 'The second refund should be created successfully.' );
		$this->assertCount( 0, $this->get_download_permissions( $order, $env['product'] ), 'The second refund must revoke the download permission.' );
	}

	/**
	 * @testdox Refunding one line keeps every permission and its remaining downloads until the last unit is refunded.
	 */
	public function test_refunding_one_of_two_lines_of_same_product_keeps_download_permissions(): void {
		$env       = $this->create_completed_order_with_downloadable_product( array( 1, 1 ), 2 );
		$order     = $env['order'];
		$downloads = $this->get_download_permissions( $order, $env['product'] );
		$this->assertCount( 2, $downloads, 'Each order line must have its own permission.' );

		// A merchant can change the remaining downloads independently of the product limit.
		$downloads[0]->set_downloads_remaining( 7 );
		$downloads[0]->save();
		$before = array(
			$downloads[0]->get_id() => 7,
			$downloads[1]->get_id() => 2,
		);

		$first_item = $env['items'][0];
		$refund     = $this->refund_line_item( $order, $first_item->get_id(), 1, (string) $first_item->get_total() );
		$this->assertNotWPError( $refund, 'The first line should be refunded.' );

		$after = array();
		foreach ( $this->get_download_permissions( $order, $env['product'] ) as $download ) {
			$after[ $download->get_id() ] = (int) $download->get_downloads_remaining();
		}
		ksort( $before );
		ksort( $after );
		$this->assertSame( $before, $after, 'Both original permission rows and their individual limits must be preserved.' );

		$second_item = $env['items'][1];
		$refund      = $this->refund_line_item( $order, $second_item->get_id(), 1, (string) $second_item->get_total() );
		$this->assertNotWPError( $refund, 'The second line should be refunded.' );
		$this->assertCount( 0, $this->get_download_permissions( $order, $env['product'] ), 'Refunding the last unit must revoke both permissions.' );
	}

	/**
	 * @testdox A partial refund keeps access to a variation and a full refund revokes only that variation.
	 */
	public function test_partial_refund_keeps_variation_download_permissions(): void {
		wc_get_container()->get( Automattic\WooCommerce\Internal\ProductDownloads\ApprovedDirectories\Register::class )->add_approved_directory( 'https://always.trusted' );
		$variation_ids = array_slice( WC_Helper_Product::create_variation_product()->get_children(), 0, 2 );
		$order         = new WC_Order();
		foreach ( $variation_ids as $variation_id ) {
			$variation = new WC_Product_Variation( $variation_id );
			$variation->set_downloadable( true );
			$variation->set_downloads(
				array(
					array(
						'name' => 'File',
						'file' => 'https://always.trusted/file.pdf',
					),
				)
			);
			$variation->save();
			$order->add_product( $variation, 2 );
		}
		$order->set_billing_email( 'customer@example.com' );
		$order->calculate_totals();
		$order->save();
		$order->update_status( OrderStatus::COMPLETED );
		$this->assertEqualsCanonicalizing( $variation_ids, $this->get_download_permission_product_ids( $order ), 'Each variation should have a permission.' );

		$item = array_values( $order->get_items( 'line_item' ) )[0];
		$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
		$half = wc_format_decimal( (float) $item->get_total() / 2 );
		$this->assertNotWPError( $this->refund_line_item( $order, $item->get_id(), 1, $half ) );
		$this->assertEqualsCanonicalizing( $variation_ids, $this->get_download_permission_product_ids( $order ), 'Both variations still have units left.' );

		$this->assertNotWPError( $this->refund_line_item( $order, $item->get_id(), 1, $half ) );
		$this->assertSame( array( $variation_ids[1] ), $this->get_download_permission_product_ids( $order ), 'Only the other variation should remain accessible.' );
	}

	/**
	 * @testdox Refunding a custom line with no product ID leaves other products' permissions untouched.
	 */
	public function test_refund_without_product_id_keeps_other_download_permissions(): void {
		$env   = $this->create_completed_order_with_downloadable_product( array( 1 ) );
		$order = $env['order'];
		$item  = new WC_Order_Item_Product();
		$item->set_name( 'Custom line' );
		$item->set_quantity( 1 );
		$item->set_total( '5' );
		$item->set_subtotal( '5' );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();

		$refund = $this->refund_line_item( $order, $item->get_id(), 1, '5' );
		$this->assertNotWPError( $refund, 'The custom line should be refunded.' );
		$this->assertSame( array( $env['product']->get_id() ), $this->get_download_permission_product_ids( $order ), 'The unrelated product must remain accessible.' );
	}

	/**
	 * @testdox A refund hook that increases the refunded quantity to the full quantity revokes download access.
	 */
	public function test_create_refund_hook_changing_quantity_is_respected_for_download_permissions(): void {
		$env   = $this->create_completed_order_with_downloadable_product( array( 2 ) );
		$order = $env['order'];
		$item  = $env['items'][0];

		$raise_quantity = function ( $refund ) {
			foreach ( $refund->get_items( 'line_item' ) as $refunded_item ) {
				$refunded_item->set_quantity( -2 );
			}
		};
		add_action( 'woocommerce_create_refund', $raise_quantity );
		$refund = $this->refund_line_item( $order, $item->get_id(), 1, (string) $item->get_total() );

		$this->assertNotWPError( $refund, 'The refund should be created successfully.' );
		$this->assertCount( 0, $this->get_download_permissions( $order, $env['product'] ), 'A hook callback refunding the full quantity must lead to the permission being revoked.' );
	}

	/**
	 * @testdox The revocation filter can override the default decision once per product across multiple refunded lines.
	 *
	 * @testWith [1, true]
	 *           [2, false]
	 *
	 * @param int  $line_quantity Quantity ordered on each line.
	 * @param bool $should_revoke Expected default revocation decision.
	 */
	public function test_refund_download_permission_revocation_filter( int $line_quantity, bool $should_revoke ): void {
		$env   = $this->create_completed_order_with_downloadable_product( array( $line_quantity, $line_quantity ) );
		$order = $env['order'];
		$this->assertCount( 2, $this->get_download_permissions( $order, $env['product'] ), 'Each line should grant a permission.' );

		$calls = array();
		add_filter(
			'woocommerce_refund_should_revoke_download_permissions',
			static function ( $revoke, $product_id, $refunded_order, $refund ) use ( &$calls ) {
				$calls[] = array( $revoke, $product_id, $refunded_order->get_id(), $refund->get_id() );
				return ! $revoke;
			},
			10,
			4
		);

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => 20,
				'line_items' => array_fill_keys(
					array_keys( $order->get_items( 'line_item' ) ),
					array(
						'qty'          => 1,
						'refund_total' => 10,
					)
				),
			)
		);

		$this->assertNotWPError( $refund, 'Both lines should be refunded together.' );
		$this->assertCount( 1, $calls, 'The filter should run once for both lines.' );
		$this->assertSame( array( $should_revoke, $env['product']->get_id(), $order->get_id(), $refund->get_id() ), $calls[0], 'The filter must receive the default decision and refund context.' );
		$this->assertCount( $should_revoke ? 2 : 0, $this->get_download_permissions( $order, $env['product'] ), 'The override must apply to all permission rows.' );
	}
}
