<?php
/**
 * Plugin Name: WooCommerce E2E: WP-CLI 2.x behaviour on WP-CLI 3
 * Description: Keeps WP-CLI commands in the E2E environment behaving as they did on WP-CLI 2.x.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Author: WooCommerce
 *
 * WP-CLI 3.0 changed two things that break the E2E environment setup. This undoes both, for
 * WP-CLI requests only.
 *
 * 1. Memory limit. WP-CLI 2.x set `memory_limit` to -1; 3.0 doesn't, and the `wordpress:cli` image
 *    has no php.ini, so commands run out of memory at PHP's default 128M. On 2.x this only raises
 *    the limit earlier in bootstrap.
 *
 * 2. Setup wizard redirect. Since 3.0, `wp plugin` and `wp theme` run as a wp-admin request. Right
 *    after WooCommerce is activated, the redirect on `admin_init` exits the command with code 0, so
 *    the next plugin or theme activation silently doesn't happen. The `_wc_activation_redirect`
 *    transient is left alone, so browser requests still get the redirect.
 *
 * It's a must-use plugin, mounted in .wp-env.e2e.json, so it loads before wp-env activates any plugin.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- WP-CLI 2.x did the same for every command.
	ini_set( 'memory_limit', '-1' );

	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
