<?php
/**
 * Plugin Name: WooCommerce E2E: No setup wizard redirect in WP-CLI
 * Description: Stops WooCommerce's setup wizard redirect from ending WP-CLI commands in the E2E environment.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Author: WooCommerce
 *
 * Since WP-CLI 3.0, `wp plugin` and `wp theme` commands run as a wp-admin request, so `admin_init`
 * fires. Right after WooCommerce is activated on a fresh install, its setup wizard redirect then
 * runs on `admin_init` and exits, and the WP-CLI command ends with exit code 0 without doing
 * anything. wp-env activates each plugin in its own `wp plugin activate` call, so the plugin
 * listed after WooCommerce in .wp-env.e2e.json would never be activated, and in nightly runs the
 * `wp theme activate` in tests/e2e/bin/test-env-setup.sh would be skipped.
 *
 * This turns the redirect off for WP-CLI requests only. The `_wc_activation_redirect` transient is
 * left alone, so a browser request still gets the redirect exactly as before. On WP-CLI 2.x,
 * commands never fire `admin_init`, so this has no effect there.
 *
 * It is a must-use plugin, mounted through the "mappings" in .wp-env.e2e.json, because it has to
 * be loaded before wp-env activates any plugin.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
