<?php
/**
 * Currency precision utilities.
 *
 * @package Automattic\WooCommerce\Internal\Utilities
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Utilities;

/**
 * Resolves price precision without reducing the configured store precision.
 *
 * @since 11.5.0
 */
final class CurrencyUtil {
	/**
	 * Currency decimals indexed by currency code.
	 *
	 * @var array<string, int>|null
	 */
	private static $currency_decimals;

	/**
	 * Get price decimals for an order currency.
	 *
	 * Compares against the saved store currency rather than the filtered one, so loading an order never runs
	 * `woocommerce_currency` callbacks.
	 *
	 * @since 11.5.0
	 * @param mixed $currency Currency code.
	 * @return int
	 */
	public static function get_price_decimals( $currency ): int {
		$store_decimals = wc_get_price_decimals();
		if ( ! is_string( $currency ) || '' === $currency || get_option( 'woocommerce_currency' ) === $currency ) {
			return $store_decimals;
		}

		if ( null === self::$currency_decimals ) {
			self::$currency_decimals = array_column( include WC_ABSPATH . 'i18n/locale-info.php', 'num_decimals', 'currency_code' );
		}

		return max( $store_decimals, self::$currency_decimals[ $currency ] ?? $store_decimals );
	}
}
