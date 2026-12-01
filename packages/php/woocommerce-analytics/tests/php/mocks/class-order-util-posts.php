<?php
/**
 * Stand-in for WooCommerce's OrderUtil on a store whose posts table is authoritative. Load it only in a separate process.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\WooCommerce\Utilities;

/**
 * Mock OrderUtil reporting HPOS as not authoritative.
 */
class OrderUtil {
	/**
	 * Whether HPOS is the authoritative order store.
	 *
	 * @return bool
	 */
	public static function custom_orders_table_usage_is_enabled() {
		return false;
	}
}
