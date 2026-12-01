<?php
/**
 * Plugin Name: WooCommerce E2E: WP-CLI 2.x behaviour on WP-CLI 3
 * Description: Keeps WP-CLI commands in the E2E environment behaving as they did on WP-CLI 2.x.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * Author: WooCommerce
 *
 * WP-CLI 3.0 changed two things that break the E2E environment setup. This undoes both, for WP-CLI
 * requests only. Browser requests are never affected.
 *
 * 1. Memory limit. WP-CLI 2.x set PHP's `memory_limit` to -1 (unlimited); 3.0 doesn't. The
 *    `wordpress:cli` image has no php.ini, so commands get PHP's default 128M and run out of memory
 *    with WooCommerce and the E2E plugins loaded (`wp rewrite structure`, `wp user create`,
 *    `wp option update` and others in tests/e2e/bin/test-env-setup.sh). This sets it back to -1.
 *    On 2.x it only raises the limit earlier in bootstrap, since 2.x reaches -1 before the command runs.
 *
 * 2. Setup wizard redirect. Since 3.0, `wp plugin` and `wp theme` commands run as a wp-admin
 *    request, so `admin_init` fires. Right after WooCommerce is activated on a fresh install, its
 *    setup wizard redirect then runs on `admin_init` and exits, and the command ends with exit code
 *    0 without doing anything. wp-env activates each plugin in its own `wp plugin activate` call,
 *    so the plugin listed after WooCommerce in .wp-env.e2e.json would never be activated, and in
 *    nightly runs the `wp theme activate` in test-env-setup.sh would be skipped. This turns the
 *    redirect off for WP-CLI requests and leaves the `_wc_activation_redirect` transient alone, so
 *    a browser request still gets the redirect as before.
 *
 * Other code that only runs in wp-admin still runs during `wp plugin` and `wp theme` commands on
 * 3.0. Setting `context: cli` in a WP-CLI config would restore 2.x for that as well, but wp-env runs
 * its plugin activation before any config file can be written in the container.
 *
 * It is a must-use plugin, mounted through the "mappings" in .wp-env.e2e.json, because it has to be
 * loaded before wp-env activates any plugin.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed -- WP-CLI 2.x did the same for every command.
	ini_set( 'memory_limit', '-1' );

	add_filter( 'woocommerce_enable_setup_wizard', '__return_false' );
}
