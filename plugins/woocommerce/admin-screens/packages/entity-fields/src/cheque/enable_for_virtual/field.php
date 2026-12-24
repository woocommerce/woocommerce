<?php
/**
 * Whether check payments are accepted for virtual orders. Its getter and setter are in the
 * `@woocommerce/entity-fields/cheque` script module.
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
		__( 'check payments', 'woocommerce' )
	),
);
