<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Admin\API\Reports;

use Automattic\WooCommerce\Admin\API\Reports\Cache;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrdersStatsDataStore;
use Automattic\WooCommerce\Admin\API\Reports\Products\DataStore as ProductsDataStore;
use Automattic\WooCommerce\Enums\OrderStatus;
use WC_Order;
use WC_Product;

/**
 * Fixtures for report tests that cover orders with refunds.
 */
trait RefundedOrdersTestTrait {

	/**
	 * Create and sync four completed orders of two units each: one left as is, one free, one with a single $25 unit
	 * refunded, and one set to Refunded.
	 *
	 * Without the refunds they add up to 8 units and $150. With them, to 5 units and $75.
	 *
	 * @param WC_Product $product Product to order.
	 */
	private function create_orders_with_refunds( WC_Product $product ): void {
		// On the old format, setting an order to Refunded writes no product rows for the refund.
		delete_option( 'woocommerce_analytics_uses_old_full_refund_data' );

		$orders = array(
			$this->create_completed_order( $product, 50 ),
			$this->create_completed_order( $product, 0 ),
		);

		$partially_refunded = $this->create_completed_order( $product, 50 );
		$refund             = wc_create_refund(
			array(
				'amount'     => 25,
				'order_id'   => $partially_refunded->get_id(),
				'line_items' => array(
					current( $partially_refunded->get_items() )->get_id() => array(
						'qty'          => 1,
						'refund_total' => 25,
					),
				),
			)
		);
		$this->assertNotWPError( $refund );
		$orders[] = $partially_refunded;

		$fully_refunded = $this->create_completed_order( $product, 50 );
		$fully_refunded->update_status( OrderStatus::REFUNDED );
		$orders[] = $fully_refunded;

		foreach ( $orders as $order ) {
			$this->sync_order_and_refunds( $order->get_id() );
		}

		Cache::invalidate();
	}

	/**
	 * Create a completed order of two units.
	 *
	 * @param WC_Product $product    Product to order.
	 * @param float      $line_total Total of the order's only line.
	 * @return WC_Order
	 */
	private function create_completed_order( WC_Product $product, float $line_total ): WC_Order {
		$order = wc_create_order();
		$order->add_product(
			$product,
			2,
			array(
				'subtotal' => $line_total,
				'total'    => $line_total,
			)
		);
		$order->calculate_totals( false );
		$order->set_status( OrderStatus::COMPLETED );
		$order->save();

		return $order;
	}

	/**
	 * Write the analytics rows of an order and its refunds.
	 *
	 * @param int $order_id Order ID.
	 */
	private function sync_order_and_refunds( int $order_id ): void {
		$order = wc_get_order( $order_id );

		foreach ( array_merge( array( $order ), $order->get_refunds() ) as $record ) {
			OrdersStatsDataStore::sync_order( $record->get_id() );
			ProductsDataStore::sync_order_products( $record->get_id() );
		}
	}

	/**
	 * Query arguments for a period from yesterday to tomorrow.
	 *
	 * @return array
	 */
	private function get_period_args(): array {
		return array(
			'after'  => gmdate( 'Y-m-d', strtotime( '-1 day' ) ) . 'T00:00:00',
			'before' => gmdate( 'Y-m-d', strtotime( '+1 day' ) ) . 'T23:59:59',
		);
	}
}
