<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Utilities;

use Automattic\WooCommerce\Utilities\PointOfSaleUtil;
use WC_Order;
use WC_Order_Refund;
use WC_Unit_Test_Case;

/**
 * Tests for the PointOfSaleUtil class.
 *
 * @covers \Automattic\WooCommerce\Utilities\PointOfSaleUtil
 */
class PointOfSaleUtilTest extends WC_Unit_Test_Case {

	/**
	 * @testdox is_pos_order is true only for orders created via the POS REST API.
	 *
	 * @testWith ["pos-rest-api", true]
	 *           ["checkout", false]
	 *           ["store-api", false]
	 *           ["admin", false]
	 *           ["", false]
	 *
	 * @param string $created_via The order's created_via value.
	 * @param bool   $expected    The expected result.
	 */
	public function test_is_pos_order_depends_on_created_via( string $created_via, bool $expected ): void {
		$order = new WC_Order();
		$order->set_created_via( $created_via );

		$this->assertSame( $expected, PointOfSaleUtil::is_pos_order( $order ), "Unexpected result for created_via '{$created_via}'" );
	}

	/**
	 * @testdox is_pos_order still identifies a POS order after it is saved and loaded again.
	 */
	public function test_is_pos_order_is_true_for_reloaded_pos_order(): void {
		$order = new WC_Order();
		$order->set_created_via( 'pos-rest-api' );
		$order->save();

		$this->assertTrue( PointOfSaleUtil::is_pos_order( wc_get_order( $order->get_id() ) ), 'A stored POS order should be identified as a POS order' );
	}

	/**
	 * @testdox is_pos_order is false for a refund, which has no created_via of its own.
	 */
	public function test_is_pos_order_is_false_for_refund(): void {
		$this->assertFalse( PointOfSaleUtil::is_pos_order( new WC_Order_Refund() ), 'A refund should not be identified as a POS order' );
	}

	/**
	 * @testdox is_pos_order is false, without an error, for a value that is not an order.
	 *
	 * @testWith [false]
	 *           [null]
	 *           [123]
	 *           ["pos-rest-api"]
	 *
	 * @param mixed $value A value that is not an order.
	 */
	public function test_is_pos_order_is_false_for_non_order( $value ): void {
		$this->assertFalse( PointOfSaleUtil::is_pos_order( $value ), 'A value that is not an order should not be identified as a POS order' );
	}
}
