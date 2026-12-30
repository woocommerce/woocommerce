<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Utilities;

use Automattic\WooCommerce\Internal\POS\StoreApi\Context;

/**
 * Public helpers for code that must behave differently for a Point of Sale request.
 *
 * @since 11.6.0
 */
final class PointOfSaleUtil {

	/**
	 * Whether the cart or checkout request being handled comes from Point of Sale.
	 *
	 * True only while a POS Store API route is being handled, so it is false during plugin load and
	 * for every web request. `WC()->is_store_api_request()` is true for these requests as well.
	 *
	 * @since 11.6.0
	 */
	public static function is_pos_request(): bool {
		return Context::is_pos_request();
	}
}
