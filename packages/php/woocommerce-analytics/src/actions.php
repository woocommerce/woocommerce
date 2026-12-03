<?php
/**
 * Hooks registered whenever the package is loaded.
 *
 * @package automattic/woocommerce-analytics
 */

// Not in Woocommerce_Analytics::init(): consumers skip init() once a store stops tracking, but its orders keep their references and found-from pages.
if ( function_exists( 'add_action' ) ) {
	Automattic\Woocommerce_Analytics\Order_Reference::init_hooks();
	Automattic\Woocommerce_Analytics\Found_From::init_privacy_hooks();
} else {
	// Loaded before WordPress's plugin API; WP_Hook::build_preinitialized_hooks() picks this up.
	global $wp_filter;
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$wp_filter['plugins_loaded'][10][] = array(
		'accepted_args' => 0,
		'function'      => array( Automattic\Woocommerce_Analytics\Order_Reference::class, 'init_hooks' ),
	);
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$wp_filter['plugins_loaded'][10][] = array(
		'accepted_args' => 0,
		'function'      => array( Automattic\Woocommerce_Analytics\Found_From::class, 'init_privacy_hooks' ),
	);
}
