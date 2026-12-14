<?php
/**
 * Lets a test choose whether output has started, which PHPUnit's own output would otherwise decide. Load it only in a separate process.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

/**
 * Stand-in for headers_sent(), which the tracking class calls unqualified from this namespace.
 *
 * @return bool
 */
function headers_sent() {
	return ! empty( $GLOBALS['wc_analytics_headers_sent'] );
}
