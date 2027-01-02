<?php
/**
 * The `cod` collection: the fields of the cash on delivery settings page.
 *
 * Each field folder's `field.php` holds its data. The `@woocommerce/entity-fields/cod` script
 * module adds what PHP can't describe.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'origin' => 'woocommerce',
	'kind'   => 'woo_settings_payments',
	'name'   => 'cod',
	'module' => '@woocommerce/entity-fields/cod',
);
