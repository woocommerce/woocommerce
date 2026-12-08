<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Checkout\Helpers;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Helper_Product;
use WC_Order;
use WC_Product;
use WC_Unit_Test_Case;

/**
 * Tests for renewing and reading an order's own stock hold in ReserveStock.
 */
class ReserveStockTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ReserveStock
	 */
	private $sut;

	/**
	 * Set up a store that manages stock.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_schema_version', 430 );

		$this->sut = new ReserveStock();
	}

	/**
	 * @testdox Should return the order's unexpired holds keyed by product, and nothing once they expire.
	 */
	public function test_get_held_stock_for_order_returns_unexpired_holds_only(): void {
		global $wpdb;

		$product = $this->create_product( 5 );
		$order   = $this->create_order( $product, 2 );

		$this->assertSame( array(), $this->sut->get_held_stock_for_order( $order ), 'An order without a hold should hold nothing.' );

		$this->sut->reserve_stock_for_order( $order, 60 );

		$this->assertSame( array( $product->get_id() => 2 ), $this->sut->get_held_stock_for_order( $order ) );

		$wpdb->update( $wpdb->wc_reserved_stock, array( 'expires' => '2000-01-01 00:00:00' ), array( 'order_id' => $order->get_id() ) );

		$this->assertSame( array(), $this->sut->get_held_stock_for_order( $order ), 'An expired hold should not be returned.' );
	}

	/**
	 * @testdox Should return nothing for an order in a status whose holds are not counted as held stock.
	 */
	public function test_get_held_stock_for_order_ignores_statuses_that_are_not_counted(): void {
		$product = $this->create_product( 5 );
		$order   = $this->create_order( $product, 1 );
		$this->sut->reserve_stock_for_order( $order, 60 );

		// Not saved: saving the status change would release the hold.
		$order->set_status( OrderStatus::CANCELLED );

		$this->assertSame( array(), $this->sut->get_held_stock_for_order( $order ) );
	}

	/**
	 * Create a product with managed stock and no backorders.
	 *
	 * @param int $stock Stock quantity.
	 * @return WC_Product
	 */
	private function create_product( int $stock ): WC_Product {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => $stock,
				'backorders'     => 'no',
			)
		);

		return $product;
	}

	/**
	 * Create a pending order for a product.
	 *
	 * @param WC_Product $product  Product to order.
	 * @param int        $quantity Quantity to order.
	 * @return WC_Order
	 */
	private function create_order( WC_Product $product, int $quantity ): WC_Order {
		$order = wc_create_order();
		$order->add_product( $product, $quantity );
		$order->save();

		return $order;
	}
}
