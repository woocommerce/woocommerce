<?php
/**
 * Mock OrderUtil class for testing.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\WooCommerce\Utilities;

if ( ! class_exists( OrderUtil::class ) ) {
	/**
	 * Mock OrderUtil class for testing.
	 */
	class OrderUtil {
		/**
		 * Whether HPOS is the authoritative order storage.
		 *
		 * @var bool
		 */
		public static $hpos_enabled = false;

		/**
		 * Whether HPOS is the authoritative order storage.
		 *
		 * @return bool
		 */
		public static function custom_orders_table_usage_is_enabled() {
			return self::$hpos_enabled;
		}
	}
}
