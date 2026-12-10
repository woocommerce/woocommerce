<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * Code the static check reads in its tests: hook and setting names written as a class constant, also with a fully
 * qualified class name, built from literal parts and a variable, and built from no literal part, and calls written over
 * several lines, one nested in another's arguments.
 */
class BuiltNames {

	/**
	 * A setting's name, held in a class constant.
	 *
	 * @var string
	 */
	const SETTING = 'woocommerce_traced_constant_setting';

	/**
	 * Reads settings and fires a hook whose names the source gives in different ways.
	 *
	 * @param string $type Part of the names known only at run time.
	 * @return mixed
	 */
	public function read( string $type ) {
		if ( 'constant' === $type ) {
			return get_option( self::SETTING );
		}
		if ( 'qualified' === $type ) {
			return get_option( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION );
		}
		if ( 'concatenated' === $type ) {
			return get_option( 'woocommerce_traced_' . $type . '_setting' );
		}
		if ( 'unknown' === $type ) {
			return get_option( $type );
		}
		return apply_filters( "woocommerce_traced_{$type}_filter", 1 );
	}

	/**
	 * Reads a setting whose default, when asked for, comes from reading another setting in the same call's arguments.
	 *
	 * @param bool $legacy Whether the default comes from the other setting.
	 * @return mixed
	 */
	public function nested( bool $legacy ) {
		return get_option(
			'woocommerce_manage_stock',
			$legacy ? get_option(
				'woocommerce_traced_legacy_setting'
			) : 'yes'
		);
	}

	/**
	 * Fires a hook from a call written over several lines.
	 *
	 * @return mixed
	 */
	public function spread() {
		return apply_filters(
			'woocommerce_traced_spread_filter',
			array(
				'part' => 1,
			)
		);
	}
}
