<?php
/**
 * The instructions added to the thank you page and emails.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'type'        => 'text',
	'Edit'        => 'textarea',
	'label'       => __( 'Instructions', 'woocommerce' ),
	'description' => __( 'Instructions that will be added to the thank you page and emails.', 'woocommerce' ),
);
