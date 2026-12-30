<?php
/**
 * PointOfSaleOrderUtil class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Orders;

use Automattic\WooCommerce\Utilities\PointOfSaleUtil;
use WC_Abstract_Order;

/**
 * Helper class for POS order related functionality.
 *
 * @internal Just for internal use.
 */
class PointOfSaleOrderUtil {
	/**
	 * Check if the order was paid at POS, regardless of where it was created.
	 *
	 * An order is considered paid at POS if:
	 * - It was created via the POS REST API, OR
	 * - It was paid via card terminal, OR
	 * - It was paid via cash at POS.
	 *
	 * @param WC_Abstract_Order $order Order instance.
	 * @return bool
	 *
	 * @since 10.6.0
	 */
	public static function is_order_paid_at_pos( WC_Abstract_Order $order ): bool {
		if ( PointOfSaleUtil::is_pos_order( $order ) ) {
			return true;
		}

		if ( 'mobile_pos' === $order->get_meta( '_wcpay_ipp_channel' ) ) {
			return true;
		}

		if ( 'mobile_pos' === $order->get_meta( '_stripe_ipp_channel' ) ) {
			return true;
		}

		if ( '' !== $order->get_meta( '_cash_change_amount' ) ) {
			return true;
		}

		return false;
	}
}
