<?php
/**
 * Plugin Name: JSON Basic Authentication
 * Description: Basic Authentication handler for the JSON API, used for development and debugging purposes
 * Author: WordPress API Team
 * Author URI: https://github.com/WP-API
 * Version: 0.1
 * Plugin URI: https://github.com/WP-API/Basic-Auth
 *
 * @package Automattic\WooCommerce\E2EPlaywright
 */

declare(strict_types=1);

/**
 * Authenticate a REST request from its Basic Authorization header.
 *
 * @param int|false $user The user ID found so far, if any.
 * @return int|false|null
 */
function qit_e2e_json_basic_auth_handler( $user ) {
	global $wp_qit_e2e_json_basic_auth_error;

	$wp_qit_e2e_json_basic_auth_error = null;

	// Don't authenticate twice.
	if ( ! empty( $user ) ) {
		return $user;
	}

	// Check that we're trying to authenticate.
	if ( ! isset( $_SERVER['PHP_AUTH_USER'] ) ) {
		return $user;
	}

	// wp_authenticate() sanitizes the username, and a password must reach it unchanged.
	// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$username = wp_unslash( $_SERVER['PHP_AUTH_USER'] );
	$password = wp_unslash( $_SERVER['PHP_AUTH_PW'] ?? '' );
	// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	/**
	 * In multi-site, wp_authenticate_spam_check filter is run on authentication. This filter calls
	 * get_currentuserinfo which in turn calls the determine_current_user filter. This leads to infinite
	 * recursion and a stack overflow unless the current function is removed from the determine_current_user
	 * filter during authentication.
	 */
	remove_filter( 'determine_current_user', 'qit_e2e_json_basic_auth_handler', 20 );

	$user = wp_authenticate( $username, $password );

	add_filter( 'determine_current_user', 'qit_e2e_json_basic_auth_handler', 20 );

	if ( is_wp_error( $user ) ) {
		$wp_qit_e2e_json_basic_auth_error = $user;
		return null;
	}

	$wp_qit_e2e_json_basic_auth_error = true;

	return $user->ID;
}
add_filter( 'determine_current_user', 'qit_e2e_json_basic_auth_handler', 20 );

/**
 * Report the Basic Authentication result to the REST API.
 *
 * @param WP_Error|null|true $error The authentication error so far, if any.
 * @return WP_Error|null|true
 */
function qit_e2e_json_basic_auth_error( $error ) {
	// Passthrough other errors.
	if ( ! empty( $error ) ) {
		return $error;
	}

	global $wp_qit_e2e_json_basic_auth_error;

	return $wp_qit_e2e_json_basic_auth_error;
}
add_filter( 'rest_authentication_errors', 'qit_e2e_json_basic_auth_error' );
