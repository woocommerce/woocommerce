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
		if ( $value ) {
			return $value;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// Without checked versions, wp_update_plugins() treats every plugin as changed and calls WordPress.org.
		return (object) array(
			'last_checked' => time(),
			'checked'      => wp_list_pluck( get_plugins(), 'Version' ),
			'response'     => array(),
			'no_update'    => array(),
			'translations' => array(),
		);
	}
);

add_filter(
	'pre_site_transient_update_themes',
	function ( $value ) {
		if ( $value ) {
			return $value;
		}
		// Without checked versions, wp_update_themes() treats every theme as changed and calls WordPress.org.
		return (object) array(
			'last_checked' => time(),
			'checked'      => array_map(
				function ( $theme ) {
					return $theme->get( 'Version' );
				},
				wp_get_themes()
			),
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
