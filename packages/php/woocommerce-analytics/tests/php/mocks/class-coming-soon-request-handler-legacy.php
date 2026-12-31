<?php
/**
 * Mock ComingSoonRequestHandler from WooCommerce before 11.4, which has no is_showing_coming_soon().
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\WooCommerce\Internal\ComingSoon;

if ( ! class_exists( ComingSoonRequestHandler::class, false ) ) {
	/**
	 * Mock ComingSoonRequestHandler class from WooCommerce before 11.4.
	 */
	class ComingSoonRequestHandler {}
}
