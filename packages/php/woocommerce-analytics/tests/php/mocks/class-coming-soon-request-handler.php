<?php
/**
 * Mock ComingSoonRequestHandler class for testing.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\WooCommerce\Internal\ComingSoon;

if ( ! class_exists( ComingSoonRequestHandler::class, false ) ) {
	/**
	 * Mock ComingSoonRequestHandler class for testing.
	 */
	class ComingSoonRequestHandler {
		/**
		 * Whether the coming soon screen was selected for this request.
		 *
		 * @var bool
		 */
		public static $showing = false;

		/**
		 * Whether the coming soon screen was selected for this request.
		 *
		 * @return bool
		 */
		public static function is_showing_coming_soon(): bool {
			return self::$showing;
		}
	}
}
