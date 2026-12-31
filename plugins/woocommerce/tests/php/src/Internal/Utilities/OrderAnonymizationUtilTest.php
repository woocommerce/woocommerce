<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Utilities;

use Automattic\WooCommerce\Internal\Utilities\OrderAnonymizationUtil;
use WC_Helper_Order;
use WC_Order;
use WC_Unit_Test_Case;

/**
 * Tests for the OrderAnonymizationUtil class.
 */
class OrderAnonymizationUtilTest extends WC_Unit_Test_Case {

	/**
	 * @testdox Should read the flag from a freshly loaded order so it survives a round trip.
	 */
	public function test_flag_survives_a_database_round_trip(): void {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( OrderAnonymizationUtil::ANONYMIZED_META_KEY, 'yes' );
		$order->save();

		$order_id = $order->get_id();
		wp_cache_flush();

		$reloaded = wc_get_order( $order_id );

		$this->assertInstanceOf( WC_Order::class, $reloaded, 'The order is loaded again' );
		$this->assertTrue(
			OrderAnonymizationUtil::is_anonymized( $reloaded ),
			'The flag is readable after the order is loaded again'
		);
	}

	/**
	 * @testdox Should report anything that is not an order as not anonymized, without raising an error.
	 *
	 * Callers pass on whatever wc_get_order() gave them, and a visitor controls the ID it was asked
	 * for: a refund ID yields a WC_Order_Refund, which has no billing email at all, and an unknown
	 * ID yields false. Neither is an order whose personal data was removed, and neither may raise an
	 * error here. Callers remain responsible for refusing a value that is not an order.
	 */
	public function test_values_that_are_not_orders_are_not_anonymized(): void {
		$refund = new \WC_Order_Refund();
		$refund->save();

		$this->assertFalse(
			OrderAnonymizationUtil::is_anonymized( $refund ),
			'A refund is not an anonymized order'
		);
		$this->assertFalse(
			OrderAnonymizationUtil::is_anonymized( false ),
			'The false that wc_get_order() returns for an unknown ID is not an anonymized order'
		);
		$this->assertFalse(
			OrderAnonymizationUtil::is_anonymized( null ),
			'A null order is not an anonymized order'
		);
	}
}
