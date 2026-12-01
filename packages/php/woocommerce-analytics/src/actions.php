<?php
/**
 * Hooks registered whenever the package is loaded.
 *
 * @package automattic/woocommerce-analytics
 */

// Not in Woocommerce_Analytics::init(): consumers skip init() once a store stops tracking, but its orders keep their references.
if ( function_exists( 'add_action' ) ) {
	Automattic\Woocommerce_Analytics\Order_Reference::init_hooks();
}
