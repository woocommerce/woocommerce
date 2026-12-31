<?php
/**
 * Plugin Name: Woo Extension Tooling WP-CLI Compatibility
 * Description: Keeps WooCommerce extension wp-env setup working with WP-CLI 3.
 *
 * @package WooCommerce\ExtensionTooling
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- Restore the WP-CLI 2 memory limit on disposable sites.
	ini_set( 'memory_limit', '-1' );

	// WP-CLI 3 runs plugin and theme commands in admin context, where the redirect can abort them.
	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
