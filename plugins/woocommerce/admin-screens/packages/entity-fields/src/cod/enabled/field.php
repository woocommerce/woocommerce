<?php
/**
 * Whether cash on delivery payments are enabled.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'type'  => 'boolean',
	'Edit'  => 'toggle',
	'label' => __( 'Enable cash on delivery payments', 'woocommerce' ),
);
