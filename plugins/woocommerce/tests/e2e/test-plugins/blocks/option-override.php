<?php
/**
 * Plugin Name: WooCommerce Blocks Test Option Override
 * Description: Overrides the store options in the `woocommerce-blocks-test-option-override` cookie, only for requests that send it.
 * Plugin URI: https://github.com/woocommerce/woocommerce
 * Author: WooCommerce
 *
 * @package woocommerce-blocks-test-option-override
 */

declare(strict_types=1);

// Only requests from specs that call `overrideOptions()` send the cookie.
if ( ! isset( $_COOKIE['woocommerce-blocks-test-option-override'] ) ) {
	return;
}

$allowed_options = array(
	'e2e_feature_flags',
	'pickup_location_pickup_locations',
	'wc_blocks_use_blockified_product_grid_block_as_template',
	'woocommerce_calc_taxes',
	'woocommerce_cart_redirect_after_add',
	'woocommerce_customer_stock_notifications_allow_signups',
	'woocommerce_customer_stock_notifications_require_account',
	'woocommerce_customer_stock_notifications_require_double_opt_in',
	'woocommerce_default_customer_address',
	'woocommerce_enable_ajax_add_to_cart',
	'woocommerce_enable_delayed_account_creation',
	'woocommerce_feature_customer_stock_notifications_enabled',
	'woocommerce_pickup_location_settings',
	'woocommerce_prices_include_tax',
	'woocommerce_product_wishlist_enabled',
	'woocommerce_registration_generate_password',
	'woocommerce_ship_to_countries',
	'woocommerce_shipping_cost_requires_address',
	'woocommerce_tax_display_cart',
	'woocommerce_tax_display_shop',
);

// WordPress adds slashes to `$_COOKIE` only after it loads the plugins, so the JSON must not be unslashed here.
// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
$overrides_json = $_COOKIE['woocommerce-blocks-test-option-override'];
$overrides      = is_string( $overrides_json ) ? json_decode( $overrides_json, true ) : null;

// Stop the request, because a test that runs without its override can pass for the wrong reason.
// `pre_option_*` ignores `false`, so a `false` value would leave the stored option in place.
if ( ! is_array( $overrides ) || array_diff( array_keys( $overrides ), $allowed_options ) || in_array( false, $overrides, true ) ) {
	http_response_code( 400 );
	exit( 'The option override cookie is not valid JSON, has an option that is not in the allowed list of option-override.php, or has a false value.' );
}

foreach ( $overrides as $option => $value ) {
	add_filter(
		"pre_option_{$option}",
		function () use ( $value ) {
			return $value;
		}
	);
}
