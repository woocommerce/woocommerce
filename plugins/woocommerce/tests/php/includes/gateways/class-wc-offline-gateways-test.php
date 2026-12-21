<?php
declare( strict_types = 1 );

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for the offline payment gateways.
 */
class WC_Offline_Gateways_Test extends WC_Unit_Test_Case {

	/**
	 * @testdox $gateway_class reports a failure when the order write fails, and success once it stores the order, with an order total of $total.
	 *
	 * @testWith ["WC_Gateway_COD", 10]
	 *           ["WC_Gateway_COD", 0]
	 *           ["WC_Gateway_BACS", 10]
	 *           ["WC_Gateway_BACS", 0]
	 *           ["WC_Gateway_Cheque", 10]
	 *           ["WC_Gateway_Cheque", 0]
	 *
	 * @param string $gateway_class Gateway class.
	 * @param int    $total         Order total.
	 */
	public function test_process_payment_fails_when_the_order_is_not_stored( string $gateway_class, int $total ): void {
		$order = wc_create_order();
		$order->set_total( $total );
		$order->save();
		$gateway = new $gateway_class();

		$fail = static function () {
			throw new Exception( 'Disk full.' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail );
		$result = $gateway->process_payment( $order->get_id() );
		remove_action( 'woocommerce_before_order_object_save', $fail );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status(), 'The order should stay pending' );

		$this->assertSame( 'success', $gateway->process_payment( $order->get_id() )['result'], 'A retry should store the order' );
		$this->assertNotSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
	}
}
