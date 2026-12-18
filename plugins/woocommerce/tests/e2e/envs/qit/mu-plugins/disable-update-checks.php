<?php
/**
 * Plugin Name: Disable Update Checks
 * Description: Prevents external API calls to WordPress.org for plugin/theme updates.
 *              Avoids SSL errors and warnings in environments without outbound HTTPS.
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

// Return empty update data so WordPress never calls home.
add_filter(
	'pre_site_transient_update_plugins',
	function ( $value ) {
		return $value ? $value : (object) array(
			'last_checked' => time(),
			'response'     => array(),
			'no_update'    => array(),
			'translations' => array(),
		);
	}
);

add_filter(
	'pre_site_transient_update_themes',
	function ( $value ) {
		return $value ? $value : (object) array(
			'last_checked' => time(),
			'response'     => array(),
			'no_update'    => array(),
			'translations' => array(),
		);
	}
);

add_filter(
	'pre_site_transient_update_core',
	function ( $value ) {
		// Without version_checked, wp_version_check() drops this object and calls WordPress.org.
		return $value ? $value : (object) array(
			'last_checked'    => time(),
			'version_checked' => get_bloginfo( 'version' ),
			'updates'         => array(),
			'translations'    => array(),
		);
	}
);
