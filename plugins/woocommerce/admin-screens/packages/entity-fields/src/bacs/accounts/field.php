<?php
/**
 * Bank accounts for direct bank transfers. Its control, getter and setter are in
 * `field.tsx`, next to this file.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'label'       => __( 'Account details', 'woocommerce' ),
	'description' => __( 'These account details will be displayed within the order thank you page and confirmation email.', 'woocommerce' ),
);
