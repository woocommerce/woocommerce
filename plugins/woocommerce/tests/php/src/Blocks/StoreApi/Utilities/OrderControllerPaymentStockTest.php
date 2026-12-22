<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Blocks\StoreApi\Utilities;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\StoreApi\Utilities\OrderController;
use WC_Helper_Product;
use WC_Order;
use WC_Product;
use WC_Unit_Test_Case;

/**
 * Tests for the stock check and stock hold OrderController runs before an existing order is paid for.
 */
class OrderControllerPaymentStockTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var OrderController
	 */
	private $sut;

	/**
	 * Set up a store that manages and holds stock.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_schema_version', 430 );
		update_option( 'woocommerce_hold_stock_minutes', 60 );

		$this->sut = new OrderController();
	}

	/**
	 * @testdox Should report a pending or failed order's product that has sold out.
	 *
	 * @testWith ["pending"]
	 *           ["failed"]
	 *
	 * @param string $status Order status.
	 */
	public function test_reports_sold_out_product( string $status ): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1, $status );
		wc_update_product_stock( $product->get_id(), 0, 'set' );

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertSame( 'woocommerce_rest_out_of_stock', $error['code'] ?? null );
		$this->assertStringContainsString( 'is no longer in stock', $error['message'] );
	}

	/**
	 * @testdox Should report a product whose last unit is held by another order.
	 */
	public function test_reports_stock_held_by_another_order(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_reserve_stock_for_order( $this->create_order( $product, 1 ) );

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertSame( 'woocommerce_rest_out_of_stock', $error['code'] ?? null );
		$this->assertStringContainsString( '(0 available)', $error['message'] );
	}

	/**
	 * @testdox Should add up the quantities of items that draw on the same stock.
	 */
	public function test_adds_up_items_sharing_stock(): void {
		$product = $this->create_product( 3 );
		$order   = $this->create_order( $product, 2 );
		$order->add_product( $product, 2 );
		$order->save();

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertStringContainsString( '(3 available)', $error['message'] ?? '' );
	}

	/**
	 * @testdox Should check the quantity the order item quantity filter returns, which is the quantity that gets held.
	 *
	 * @testWith [1, 1, true]
	 *           [2, 3, false]
	 *
	 * @param int  $stock             Stock of the product. The order has one line of two.
	 * @param int  $filtered_quantity Units the filter says the line takes from stock.
	 * @param bool $expect_can_pay    Whether the order can be paid for.
	 */
	public function test_checks_the_filtered_item_quantity( int $stock, int $filtered_quantity, bool $expect_can_pay ): void {
		$product = $this->create_product( $stock );
		$order   = $this->create_order( $product, 2 );
		add_filter(
			'woocommerce_order_item_quantity',
			function () use ( $filtered_quantity ) {
				return $filtered_quantity;
			}
		);

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		if ( ! $expect_can_pay ) {
			$this->assertStringContainsString( '(2 available)', $error['message'] ?? '' );
			return;
		}

		$this->assertNull( $error );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array( $product->get_id() => $filtered_quantity ), $this->get_holds( $order ), 'The hold should be for the filtered quantity.' );
	}

	/**
	 * @testdox Should not let an order's own hold stand in for stock that was lowered below what the order needs.
	 */
	public function test_own_hold_does_not_pass_when_stock_no_longer_covers_it(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_reserve_stock_for_order( $order );
		wc_update_product_stock( $product->get_id(), 0, 'set' );

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertSame( 'woocommerce_rest_out_of_stock', $error['code'] ?? null );

		$this->expectException( ReserveStockException::class );
		$this->sut->reserve_stock_for_payment( $order );
	}

	/**
	 * @testdox Should let an order be paid for when its product is marked out of stock by the no stock threshold, only if the order holds units that are still there.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $order_has_hold Whether the order holds its unit before the threshold is raised.
	 */
	public function test_own_hold_passes_when_the_threshold_marks_covered_stock_out_of_stock( bool $order_has_hold ): void {
		$product = $this->create_product( 2 );
		$order   = $this->create_order( $product, 1 );

		if ( $order_has_hold ) {
			wc_reserve_stock_for_order( $order );
		}

		update_option( 'woocommerce_notify_no_stock_amount', 2 );
		$product = wc_get_product( $product->get_id() );
		$product->save();
		$this->assertFalse( wc_get_product( $product->get_id() )->is_in_stock(), 'The threshold should mark the product out of stock.' );

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		if ( ! $order_has_hold ) {
			$this->assertSame( 'woocommerce_rest_out_of_stock', $error['code'] ?? null );
			return;
		}

		$this->assertNull( $error );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array( $product->get_id() => 1 ), $this->get_holds( $order ), 'The order should keep the hold it had.' );
	}

	/**
	 * @testdox Should not let an expired hold stand in for stock.
	 */
	public function test_expired_own_hold_does_not_pass(): void {
		global $wpdb;

		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_reserve_stock_for_order( $order );
		$wpdb->update( $wpdb->wc_reserved_stock, array( 'expires' => '2000-01-01 00:00:00' ), array( 'order_id' => $order->get_id() ) );
		wc_update_product_stock( $product->get_id(), 0, 'set' );

		$this->assertNotNull( $this->sut->get_failed_order_stock_error( $order->get_id() ) );
	}

	/**
	 * @testdox Should skip the check when stock was already reduced for the order or its items.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $set_order_flag Whether the order is also flagged as having its stock reduced.
	 */
	public function test_skips_orders_whose_stock_was_reduced( bool $set_order_flag ): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_reduce_stock_levels( $order->get_id() );

		if ( $set_order_flag ) {
			$order->get_data_store()->set_stock_reduced( $order->get_id(), true );
		}

		$order = wc_get_order( $order->get_id() );

		$this->assertNull( $this->sut->get_failed_order_stock_error( $order->get_id() ) );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array(), $this->get_holds( $order ), 'Stock that was already taken should not be held again.' );
	}

	/**
	 * @testdox Should not hold stock when the order is only checked.
	 */
	public function test_checking_does_not_hold_stock(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );

		$this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertSame( array(), $this->get_holds( $order ) );
	}

	/**
	 * @testdox Should hold the stock of a pending or failed order before payment.
	 *
	 * @testWith ["pending"]
	 *           ["failed"]
	 *
	 * @param string $status Order status.
	 */
	public function test_reserve_stock_for_payment_holds_stock( string $status ): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1, $status );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array( $product->get_id() => 1 ), $this->get_holds( $order ) );
		$this->assertSame( 1, wc_get_held_stock_quantity( $product ), 'Other shoppers should see the unit as held.' );
		$this->assertSame( $status, wc_get_order( $order->get_id() )->get_status(), 'Holding stock should not change the order status.' );
	}

	/**
	 * @testdox Should throw and not hold stock when the product has sold out.
	 */
	public function test_reserve_stock_for_payment_throws_when_sold_out(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_update_product_stock( $product->get_id(), 0, 'set' );

		try {
			$this->sut->reserve_stock_for_payment( $order );
			$this->fail( 'A sold out product should stop the payment.' );
		} catch ( ReserveStockException $e ) {
			$this->assertSame( 'woocommerce_rest_out_of_stock', $e->getErrorCode() );
			$this->assertSame( 403, $e->getCode() );
		}

		$this->assertSame( array(), $this->get_holds( $order ) );
	}

	/**
	 * @testdox Should throw when another order takes the last unit after the check and before the hold is saved.
	 */
	public function test_reserve_stock_for_payment_throws_when_the_unit_is_taken_before_the_hold(): void {
		$product     = $this->create_product( 1 );
		$order       = $this->create_order( $product, 1 );
		$other_order = $this->create_order( $product, 1 );

		// This filter runs inside the hold write, after the stock check has passed.
		add_filter(
			'woocommerce_order_hold_stock_minutes',
			function ( $minutes, $held_order ) use ( $order, $other_order ) {
				if ( $held_order->get_id() === $order->get_id() ) {
					( new ReserveStock() )->reserve_stock_for_order( $other_order, 60 );
				}
				return $minutes;
			},
			10,
			2
		);

		try {
			$this->sut->reserve_stock_for_payment( $order );
			$this->fail( 'The hold should have been refused.' );
		} catch ( ReserveStockException $e ) {
			$this->assertSame( 'woocommerce_product_not_enough_stock', $e->getErrorCode() );
		}

		$this->assertSame( array(), $this->get_holds( $order ) );
	}

	/**
	 * @testdox Should not hold stock when stock holds are turned off.
	 */
	public function test_reserve_stock_for_payment_respects_disabled_holds(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		add_filter( 'woocommerce_hold_stock_for_checkout', '__return_false' );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array(), $this->get_holds( $order ) );
	}

	/**
	 * @testdox Should pass the product's stock state, the product and the order to the pay-for-order stock filters.
	 */
	public function test_stock_filters_receive_their_documented_arguments(): void {
		$product = $this->create_product( 5 );
		$order   = $this->create_order( $product, 1 );

		$received = array();
		$capture  = function ( $value, $filtered_product, $filtered_order ) use ( &$received ) {
			$received[ current_filter() ] = array( $value, $filtered_product->get_id(), $filtered_order->get_id() );
			return $value;
		};
		add_filter( 'woocommerce_pay_order_product_in_stock', $capture, 10, 3 );
		add_filter( 'woocommerce_pay_order_product_has_enough_stock', $capture, 10, 3 );

		$this->assertNull( $this->sut->get_failed_order_stock_error( $order->get_id() ) );

		$expected = array( true, $product->get_id(), $order->get_id() );
		$this->assertSame(
			array(
				'woocommerce_pay_order_product_in_stock' => $expected,
				'woocommerce_pay_order_product_has_enough_stock' => $expected,
			),
			$received
		);
	}

	/**
	 * @testdox Should stop the payment for a stocked product when a pay-for-order stock filter returns false.
	 *
	 * @testWith ["woocommerce_pay_order_product_in_stock", "is no longer in stock"]
	 *           ["woocommerce_pay_order_product_has_enough_stock", "do not have enough"]
	 *
	 * @param string $hook             Filter to attach to.
	 * @param string $expected_message Part of the expected error message.
	 */
	public function test_stock_filter_can_stop_the_payment( string $hook, string $expected_message ): void {
		$product = $this->create_product( 5 );
		$order   = $this->create_order( $product, 1 );
		add_filter( $hook, '__return_false' );

		$error = $this->sut->get_failed_order_stock_error( $order->get_id() );

		$this->assertStringContainsString( $expected_message, $error['message'] ?? '' );

		$this->expectException( ReserveStockException::class );
		$this->sut->reserve_stock_for_payment( $order );
	}

	/**
	 * @testdox Should allow the payment, without holding stock, when the pay-for-order stock filters allow a sold out product.
	 */
	public function test_stock_filters_can_allow_a_sold_out_product(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );
		wc_update_product_stock( $product->get_id(), 0, 'set' );
		add_filter( 'woocommerce_pay_order_product_in_stock', '__return_true' );
		add_filter( 'woocommerce_pay_order_product_has_enough_stock', '__return_true' );

		$this->assertNull( $this->sut->get_failed_order_stock_error( $order->get_id() ) );

		$this->sut->reserve_stock_for_payment( $order );

		$this->assertSame( array(), $this->get_holds( $order ), 'There is no stock to hold, and the hold write must not refuse the payment.' );
	}

	/**
	 * @testdox Should hold the other products of an order when the pay-for-order stock filters allow a sold out product.
	 */
	public function test_other_products_are_held_when_stock_filters_allow_a_sold_out_product(): void {
		$sold_out = $this->create_product( 1 );
		$in_stock = $this->create_product( 3 );
		$order    = $this->create_order( $sold_out, 1 );
		$order->add_product( $in_stock, 2 );
		$order->save();
		wc_update_product_stock( $sold_out->get_id(), 0, 'set' );
		add_filter( 'woocommerce_pay_order_product_in_stock', '__return_true' );
		add_filter( 'woocommerce_pay_order_product_has_enough_stock', '__return_true' );

		$this->sut->reserve_stock_for_payment( wc_get_order( $order->get_id() ) );

		$holds = $this->get_holds( $order );
		$this->assertArrayHasKey( $in_stock->get_id(), $holds, 'The product that is in stock should be held.' );
		$this->assertEquals( 2, $holds[ $in_stock->get_id() ] );
		$this->assertArrayNotHasKey( $sold_out->get_id(), $holds, 'There is no stock to hold for the sold out product.' );
	}

	/**
	 * @testdox Should hold the products of an order whose stock was not reduced yet when another item was already reduced.
	 */
	public function test_unreduced_products_are_held_when_another_item_was_reduced(): void {
		$reduced   = $this->create_product( 1 );
		$unreduced = $this->create_product( 3 );
		$order     = $this->create_order( $reduced, 1 );
		wc_reduce_stock_levels( $order->get_id() );
		$order = wc_get_order( $order->get_id() );
		$order->add_product( $unreduced, 2 );
		$order->save();

		$this->sut->reserve_stock_for_payment( wc_get_order( $order->get_id() ) );

		$holds = $this->get_holds( $order );
		$this->assertArrayHasKey( $unreduced->get_id(), $holds, 'The product whose stock was not reduced should be held.' );
		$this->assertEquals( 2, $holds[ $unreduced->get_id() ] );
		$this->assertArrayNotHasKey( $reduced->get_id(), $holds, 'Stock that was already taken should not be held again.' );
	}

	/**
	 * Create a product with managed stock and no backorders.
	 *
	 * @param int $stock Stock quantity.
	 * @return WC_Product
	 */
	private function create_product( int $stock ): WC_Product {
		return WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => $stock,
				'backorders'     => 'no',
			)
		);
	}

	/**
	 * Create an unpaid order for a product.
	 *
	 * @param WC_Product $product  Product to order.
	 * @param int        $quantity Quantity to order.
	 * @param string     $status   Order status.
	 * @return WC_Order
	 */
	private function create_order( WC_Product $product, int $quantity, string $status = OrderStatus::PENDING ): WC_Order {
		$order = wc_create_order( array( 'status' => $status ) );
		$order->add_product( $product, $quantity );
		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Get an order's unexpired stock holds.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, int|float>
	 */
	private function get_holds( WC_Order $order ): array {
		return ( new ReserveStock() )->get_held_stock_for_order( wc_get_order( $order->get_id() ) );
	}
}
