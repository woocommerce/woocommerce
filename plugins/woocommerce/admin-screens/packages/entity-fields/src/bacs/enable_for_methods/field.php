<?php
/**
 * Shipping methods that enable direct bank transfers.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'type'        => 'array',
	'label'       => __( 'Enable for shipping methods', 'woocommerce' ),
	'description' => __( 'Select shipping methods for which this payment method is enabled.', 'woocommerce' ),
	'placeholder' => __( 'Select shipping methods', 'woocommerce' ),
);
