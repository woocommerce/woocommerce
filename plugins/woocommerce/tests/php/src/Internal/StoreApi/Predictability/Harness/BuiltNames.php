<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness;

/**
 * Code the static check reads in its tests: hook and setting names written as a class constant, also with a fully
 * qualified class name, built from literal parts and a variable, and built from no literal part, and calls written over
 * several lines, one nested in another's arguments, setting reads sharing a line, and a method named like a
 * function that reads a setting.
 */
class BuiltNames {

	/**
	 * A setting's name, held in a class constant.
	 *
	 * @var string
	 */
	const SETTING = 'woocommerce_traced_constant_setting';

	/**
	 * A setting's name, held in a class constant that the code reads through its fully qualified class name.
	 *
	 * @var string
	 */
	const QUALIFIED_SETTING = 'woocommerce_traced_qualified_setting';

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
			// phpcs:ignore Squiz.Classes.SelfMemberReference.NotUsed -- The static check's tests read a name written with a fully qualified class name.
			return get_option( \Automattic\WooCommerce\Tests\Internal\StoreApi\Predictability\Harness\BuiltNames::QUALIFIED_SETTING );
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
	 * Reads a second setting on the same line as a first, only when the first does not decide.
	 *
	 * @return bool
	 */
	public function either(): bool {
		return 'yes' === get_option( 'woocommerce_manage_stock' ) || 'yes' === get_option( 'woocommerce_traced_second_setting' );
	}

	/**
	 * Reads a network setting on the same line as a setting, only when the setting does not decide.
	 *
	 * @return bool
	 */
	public function either_network(): bool {
		return 'yes' === get_option( 'woocommerce_manage_stock' ) || 'yes' === get_site_option( 'woocommerce_traced_network_setting' );
	}

	/**
	 * Reads one setting name as a network setting or as a site setting, on one line.
	 *
	 * @param bool   $network Whether to read the network setting.
	 * @param string $key     Setting name.
	 * @return mixed
	 */
	public function network_or_site( bool $network, string $key ) {
		return $network ? get_site_option( $key ) : get_option( $key );
	}

	/**
	 * An option of this object, through a filter, as a settings API object's get_option() reads one.
	 *
	 * @param string $key Option key.
	 * @return mixed
	 */
	public function get_option( string $key ) {
		return apply_filters( 'woocommerce_traced_object_option', 'Traced title', $key );
	}

	/**
	 * Whether this object has a title or, only when it has none, a setting is set.
	 *
	 * @return bool
	 */
	public function titled(): bool {
		return (bool) $this->get_option( 'title' ) || (bool) get_option( 'woocommerce_traced_fallback_setting' );
	}

	/**
	 * Reads settings named by quoted strings as PHP reads them: a backslash that single quotes keep, escapes in double
	 * quotes, around a run-time part too, an escape the static check does not read, and two names that differ only in
	 * the spaces inside the quotes.
	 *
	 * @param string $type Part of the names known only at run time.
	 * @return array
	 */
	public function quoted( string $type ): array {
		return array(
			get_option( 'woocommerce_traced\kept_setting' ),
			get_option( "woocommerce_traced\x5Fescaped_setting" ),
			get_option( "woocommerce_traced\X5Fupper_setting" ), // phpcs:ignore Squiz.Strings.DoubleQuoteUsage.NotRequired -- PHP reads \X5F in double quotes as "_".
			get_option( "woocommerce_traced\\limit_{$type}_enabled" ),
			get_option( "woocommerce_traced\u{5F}unicode_setting" ),
			get_option( 'woocommerce_traced  ' . $type ),
			get_option( 'woocommerce_traced ' . $type ),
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
