<?php
/**
 * Whether direct bank transfers are accepted for virtual orders.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'type'        => 'boolean',
	'Edit'        => 'checkbox',
	'label'       => __( 'Accept for virtual orders', 'woocommerce' ),
	'description' => sprintf(
		/* translators: %s: payment method name, such as "cash on delivery". */
		__( 'Accept %s if the order is virtual', 'woocommerce' ),
		__( 'direct bank transfers', 'woocommerce' )
	),
);
