<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Checkout\Helpers;

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Helper_Product;
use WC_Order;
use WC_Product_Simple;
use WC_Unit_Test_Case;

/**
 * Class ReserveStockOrderHoldsTest.
 *
 * Covers what happens to the holds an order already has when the reservation runs again for the
 * same order, and when a later item of the order cannot be reserved.
 */
class ReserveStockOrderHoldsTest extends WC_Unit_Test_Case {

	/**
	 * A store that manages stock and holds it for unpaid orders.
	 */
	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_schema_version', 430 );
		update_option( 'woocommerce_hold_stock_minutes', 60 );
	}

	/**
	 * Leave no reservation behind.
	 */
	public function tearDown(): void {
		global $wpdb;

		$wpdb->query( "DELETE FROM {$wpdb->wc_reserved_stock}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		parent::tearDown();
	}

	/**
	 * @testdox Reserving stock again for the same order within the same second keeps the hold and does not report missing stock.
	 */
	public function test_reserving_again_within_the_same_second_keeps_the_hold(): void {
		$product = $this->create_stock_managed_product( 1 );
		$order   = $this->create_order( OrderStatus::PENDING, array( $product->get_id() => 1 ) );

		// Both reservations have to land in the same second for the second write to be identical, so
		// start right after a second boundary rather than risk the pair straddling one.
		$this->wait_for_the_next_database_second();

		$reserve_stock = new ReserveStock();
		$reserve_stock->reserve_stock_for_order( $order );
		$first_expiry = $this->get_hold_expiry( $order );

		// A second reservation in the same second writes identical values, which the database reports
		// as zero affected rows. That must read as "the hold is already in place", not as missing stock.
		try {
			$reserve_stock->reserve_stock_for_order( $order );
		} catch ( ReserveStockException $e ) {
			$this->fail( 'Reserving again for an order that already holds the stock must not fail: ' . $e->getMessage() );
		}

		$this->assertSame( $first_expiry, $this->get_hold_expiry( $order ), 'Both reservations must land in the same second, or the second one is an ordinary update and this test proves nothing.' );
		$this->assertSame( 1, wc_get_held_stock_quantity( $product ), 'The hold written by the first reservation must still be in place.' );
	}

	/**
	 * @testdox Reserving again after stock dropped below an existing hold still reports missing stock.
	 */
	public function test_reserving_again_after_stock_dropped_below_the_hold_reports_missing_stock(): void {
		global $wpdb;

		$product = $this->create_stock_managed_product( 2 );
		$order   = $this->create_order( OrderStatus::PENDING, array( $product->get_id() => 2 ) );

		$reserve_stock = new ReserveStock();
		$reserve_stock->reserve_stock_for_order( $order );

		// Make the hold an earlier attempt rather than one from this second; with stock now below the
		// hold, the retry has to be refused whatever the age of the row.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->wc_reserved_stock} SET `expires` = `expires` - INTERVAL 2 SECOND WHERE `order_id` = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$product->set_stock_quantity( 1 );
		$product->save();

		$this->expectException( ReserveStockException::class );
		$reserve_stock->reserve_stock_for_order( $order );
	}

	/**
	 * @testdox Reserving again in the same second after stock dropped below the hold still reports missing stock.
	 */
	public function test_reserving_again_in_the_same_second_after_stock_dropped_reports_missing_stock(): void {
		$product = $this->create_stock_managed_product( 2 );
		$order   = $this->create_order( OrderStatus::PENDING, array( $product->get_id() => 2 ) );

		// Both calls land in the same second, so the second write is identical to the first.
		$this->wait_for_the_next_database_second();

		$reserve_stock = new ReserveStock();
		$reserve_stock->reserve_stock_for_order( $order );

		$product->set_stock_quantity( 1 );
		$product->save();

		$this->expectException( ReserveStockException::class );
		$reserve_stock->reserve_stock_for_order( $order );
	}

	/**
	 * @testdox A refused reservation still fails when another order's hold clears before the follow-up check.
	 */
	public function test_refused_reservation_still_fails_when_another_hold_clears_before_the_follow_up_check(): void {
		global $wpdb;

		$product = $this->create_stock_managed_product( 1 );
		$holder  = $this->create_order( OrderStatus::PENDING, array( $product->get_id() => 1 ) );
		$order   = $this->create_order( OrderStatus::PENDING, array( $product->get_id() => 1 ) );

		$reserve_stock = new ReserveStock();
		$reserve_stock->reserve_stock_for_order( $holder );

		// The other order's hold stops counting between the insert and the follow-up check, as when it
		// expires or a concurrent request cancels its order.
		$cleared = false;
		add_filter(
			'query',
			function ( $query ) use ( &$cleared, $wpdb, $holder ) {
				if ( ! $cleared && false !== strpos( $query, 'SELECT 1 FROM DUAL WHERE' ) ) {
					$cleared = true;
					$wpdb->delete( $wpdb->wc_reserved_stock, array( 'order_id' => $holder->get_id() ) );
				}
				return $query;
			}
		);

		$exception = null;
		try {
			$reserve_stock->reserve_stock_for_order( $order );
		} catch ( ReserveStockException $e ) {
			$exception = $e;
		}

		$this->assertTrue( $cleared, 'The other hold must clear right before the follow-up check, or this test proves nothing.' );
		$this->assertInstanceOf( ReserveStockException::class, $exception, 'The insert wrote no hold for this order, so the reservation must fail.' );
		$this->assertSame(
			0,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->wc_reserved_stock} WHERE `order_id` = %d", $order->get_id() ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'No hold may exist for the refused order.'
		);
	}

	/**
	 * @testdox A later item that cannot be reserved does not release the holds a pending order already has.
	 */
	public function test_failed_reservation_of_a_later_item_keeps_the_holds_of_a_pending_order(): void {
		// Created in this order so the available product is reserved first; rows are reserved by product id.
		$available = $this->create_stock_managed_product( 1 );
		$short     = $this->create_stock_managed_product( 1 );
		$order     = $this->create_order(
			OrderStatus::PENDING,
			array(
				$available->get_id() => 1,
				$short->get_id()     => 2,
			)
		);

		$exception = null;
		try {
			( new ReserveStock() )->reserve_stock_for_order( $order );
		} catch ( ReserveStockException $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( ReserveStockException::class, $exception, 'Reserving two units of a product with one in stock must fail.' );
		$this->assertSame( 1, wc_get_held_stock_quantity( $available ), 'The hold on the available product belongs to a placed order and must survive the failure.' );
	}

	/**
	 * @testdox A later item that cannot be reserved releases every hold of a draft order.
	 */
	public function test_failed_reservation_of_a_later_item_releases_the_holds_of_a_draft_order(): void {
		$available = $this->create_stock_managed_product( 1 );
		$short     = $this->create_stock_managed_product( 1 );
		$order     = $this->create_order(
			OrderStatus::CHECKOUT_DRAFT,
			array(
				$available->get_id() => 1,
				$short->get_id()     => 2,
			)
		);

		$exception = null;
		try {
			( new ReserveStock() )->reserve_stock_for_order( $order );
		} catch ( ReserveStockException $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( ReserveStockException::class, $exception, 'Reserving two units of a product with one in stock must fail.' );
		$this->assertSame( 0, wc_get_held_stock_quantity( $available ), 'A draft was never placed, so nothing stays reserved for it.' );
	}

	/**
	 * Waits for the next second on the database clock, which stamps the hold rows.
	 */
	private function wait_for_the_next_database_second(): void {
		global $wpdb;

		usleep( 1000000 - (int) $wpdb->get_var( 'SELECT MICROSECOND( NOW( 6 ) )' ) );
	}

	/**
	 * The expiry time stored on the hold of an order with a single held product.
	 *
	 * @param WC_Order $order Order holding the stock.
	 * @return string|null
	 */
	private function get_hold_expiry( WC_Order $order ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( "SELECT `expires` FROM {$wpdb->wc_reserved_stock} WHERE `order_id` = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A product that manages stock and does not allow backorders.
	 *
	 * @param int $quantity Stock quantity.
	 * @return WC_Product_Simple
	 */
	private function create_stock_managed_product( int $quantity ): WC_Product_Simple {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->set_backorders( 'no' );
		$product->save();

		return $product;
	}

	/**
	 * An order in the given status holding the given products.
	 *
	 * @param string          $status     Order status.
	 * @param array<int, int> $quantities Quantity keyed by product ID.
	 * @return WC_Order
	 */
	private function create_order( string $status, array $quantities ): WC_Order {
		$order = new WC_Order();
		foreach ( $quantities as $product_id => $quantity ) {
			$order->add_product( wc_get_product( $product_id ), $quantity );
		}
		$order->set_total( 10 );
		$order->set_status( $status );
		$order->save();

		return $order;
	}
}
