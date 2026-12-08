<?php
/**
 * The `bacs` collection: the fields of the direct bank transfer settings page.
 *
 * Each field folder's `field.php` holds its data. The `@woocommerce/entity-fields/bacs` script
 * module adds what PHP can't describe.
 *
 * @package WooCommerce\Admin
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

return array(
	'origin' => 'woocommerce',
	'kind'   => 'woo_settings_payments',
	'name'   => 'bacs',
	'module' => '@woocommerce/entity-fields/bacs',
);
