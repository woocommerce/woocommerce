<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Utilities;

use Automattic\WooCommerce\Internal\Orders\PointOfSaleOrderUtil;
use Automattic\WooCommerce\Internal\POS\StoreApi\Context;
use WC_Order;

/**
 * Public helpers for code that must behave differently for a Point of Sale request.
 *
 * @since 11.5.0
 */
final class PointOfSaleUtil {

	/**
	 * Whether the cart or checkout request being handled comes from Point of Sale.
	 *
	 * True only while a POS Store API route is being handled, so it is false during plugin load and
	 * for every web request. `WC()->is_store_api_request()` is true for these requests as well.
	 *
	 * @since 11.5.0
	 */
	public static function is_pos_request(): bool {
		return Context::is_pos_request();
	}

	/**
	 * Whether the order was created by Point of Sale.
	 *
	 * Unlike `is_pos_request()`, this works in any request, for example in order hooks, emails and admin screens.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $order The order to check. Refunds and values that are not orders return false.
	 */
	public static function is_pos_order( $order ): bool {
		return $order instanceof WC_Order && PointOfSaleOrderUtil::is_pos_order( $order );
	}
}
