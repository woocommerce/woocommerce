<?php
/**
 * Records the cookies the tracking class sends, which PHPUnit's CLI would drop. Load it only in a separate process.
 *
 * @package automattic/woocommerce-analytics
 */

namespace Automattic\Woocommerce_Analytics;

/**
 * Stand-in for setrawcookie(), which the tracking class calls unqualified from this namespace.
 *
 * @param string $name    Cookie name.
 * @param string $value   Cookie value.
 * @param array  $options Cookie options.
 * @return bool
 */
function setrawcookie( $name, $value = '', $options = array() ) {
	$GLOBALS['wc_analytics_sent_cookies'][] = array(
		'name'    => $name,
		'value'   => $value,
		'options' => $options,
	);
	return true;
}
