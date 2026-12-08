<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Checkout\Helpers;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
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
	 * @testdox Should keep the hold when it is renewed in the same second it was written.
	 */
	public function test_renewing_a_hold_in_the_same_second_keeps_it(): void {
		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );

		global $wpdb;

		// Freeze NOW() so the second write sets the values the row already has and changes no rows.
		$wpdb->query( 'SET TIMESTAMP = UNIX_TIMESTAMP()' );

		try {
			$this->sut->reserve_stock_for_order( $order, 60 );
			$this->sut->reserve_stock_for_order( $order, 60 );
		} finally {
			$wpdb->query( 'SET TIMESTAMP = DEFAULT' );
		}

		$this->assertSame( array( $product->get_id() => 1 ), $this->sut->get_held_stock_for_order( $order ), 'The hold should survive a renewal that changes no rows.' );
	}

	/**
	 * @testdox Should refuse to renew a hold when stock no longer covers it, and release it.
	 */
	public function test_renewing_a_hold_fails_when_stock_no_longer_covers_it(): void {
		global $wpdb;

		$product = $this->create_product( 1 );
		$order   = $this->create_order( $product, 1 );

		// Freeze NOW() so the second write would set the values the row already has.
		$wpdb->query( 'SET TIMESTAMP = UNIX_TIMESTAMP()' );

		try {
			$this->sut->reserve_stock_for_order( $order, 60 );

			// Only the quantity is lowered. The stock status stays "in stock", so the refusal comes from the hold write.
			update_post_meta( $product->get_id(), '_stock', 0 );

			$this->sut->reserve_stock_for_order( $order, 60 );
			$this->fail( 'Renewing the hold should have thrown.' );
		} catch ( ReserveStockException $e ) {
			$this->assertSame( 'woocommerce_product_not_enough_stock', $e->getErrorCode() );
		} finally {
			$wpdb->query( 'SET TIMESTAMP = DEFAULT' );
		}

		$this->assertSame( array(), $this->sut->get_held_stock_for_order( $order ), 'A refused renewal should release the hold.' );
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
	 * @testdox Should leave a skipped product unchecked and without a hold, and hold the other products.
	 */
	public function test_skipped_products_are_not_checked_or_held(): void {
		$sold_out = $this->create_product( 0 );
		$in_stock = $this->create_product( 3 );
		$order    = $this->create_order( $sold_out, 1 );
		$order->add_product( $in_stock, 2 );
		$order->save();

		$this->sut->reserve_stock_for_order( $order, 60, array( $sold_out->get_id() ) );

		$holds = $this->sut->get_held_stock_for_order( $order );
		$this->assertArrayHasKey( $in_stock->get_id(), $holds );
		$this->assertEquals( 2, $holds[ $in_stock->get_id() ] );
		$this->assertArrayNotHasKey( $sold_out->get_id(), $holds );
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
