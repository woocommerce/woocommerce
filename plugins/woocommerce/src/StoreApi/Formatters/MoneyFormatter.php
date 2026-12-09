<?php
namespace Automattic\WooCommerce\StoreApi\Formatters;

use Automattic\WooCommerce\Utilities\NumberUtil;

/**
 * Money Formatter.
 *
 * Formats monetary values using store settings.
 */
class MoneyFormatter implements FormatterInterface {
	/**
	 * Format a given price value and return the result as a string without decimals.
	 *
	 * @param int|float|string $value Value to format. Int is allowed, as it may also represent a valid price.
	 * @param array            $options Options that influence the formatting.
	 * @return string
	 */
	public function format( $value, array $options = [] ) {

		if ( ! is_int( $value ) && ! is_string( $value ) && ! is_float( $value ) ) {
			wc_doing_it_wrong(
				__FUNCTION__,
				'Function expects a $value arg of type INT, STRING or FLOAT.',
				'9.2'
			);

			return '';
		}

		$options = wp_parse_args(
			$options,
			[
				'decimals'      => wc_get_price_decimals(),
				'rounding_mode' => PHP_ROUND_HALF_UP,
			]
		);

		// Ensure rounding mode is valid.
		$rounding_modes           = [ PHP_ROUND_HALF_UP, PHP_ROUND_HALF_DOWN, PHP_ROUND_HALF_EVEN, PHP_ROUND_HALF_ODD ];
		$options['rounding_mode'] = absint( $options['rounding_mode'] );
		if ( ! in_array( $options['rounding_mode'], $rounding_modes, true ) ) {
			$options['rounding_mode'] = PHP_ROUND_HALF_UP;
		}

		$decimals = absint( $options['decimals'] );

		// Round like the cart totals, so float noise can't decide the result, then remove the decimal points. The last
		// round() only drops noise the multiplication adds (2.01 * 100 is 200.99999…).
		$value = NumberUtil::round_amount( $value, $decimals, $options['rounding_mode'] );
		$value = round( $value * pow( 10, $decimals ) );

		// This ensures returning the value as a string without decimal points ready for price parsing.
		return wc_format_decimal( $value, 0, true );
	}
}
