<?php
/**
 * TestCreditOrderItem class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\Abilities;

/**
 * An order item type that an extension registers, like a gift card that pays for part of an order.
 */
class TestCreditOrderItem extends \WC_Order_Item_Fee {

	/**
	 * Get the order item type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'test_credit';
	}
}
