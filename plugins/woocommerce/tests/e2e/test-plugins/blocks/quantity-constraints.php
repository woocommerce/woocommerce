<?php
/**
 * Plugin Name: WooCommerce Blocks Test Quantity Constraints
 * Description: Modifies the quantity constraints of products that have the `e2e_quantity_constraint` meta: `limits` or `sold-individually`.
 * Plugin URI: https://github.com/woocommerce/woocommerce
 * Author: WooCommerce
 *
 * @package woocommerce-blocks-test-quantity-constraints
 */

declare(strict_types=1);

// Only requests from specs that enable this plugin send the cookie.
if ( ! isset( $_COOKIE['woocommerce-blocks-test-quantity-constraints'] ) ) {
	return;
}

$limits = array(
	'min'  => 4,
	'step' => 2,
	'max'  => 8,
);

foreach ( $limits as $name => $limit ) {
	add_filter(
		"woocommerce_quantity_input_{$name}",
		function ( $value, $product ) use ( $limit ) {
			return 'limits' === $product->get_meta( 'e2e_quantity_constraint' ) ? $limit : $value;
		},
		10,
		2
	);
}

add_filter(
	'woocommerce_is_sold_individually',
	function ( $value, $product ) {
		return 'sold-individually' === $product->get_meta( 'e2e_quantity_constraint' ) ? true : $value;
	},
	10,
	2
);
