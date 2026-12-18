<?php //phpcs:ignore Generic.PHP.RequireStrictTypes.MissingDeclaration
// many places seem to be calling round with a string, and that causes PHP > 8.1 to throw a TypeError.
// It's not respecting the 'mixed' type hint in the docblock, and type unions aren't supported until PHP > 8.0.
// so I'm not sure how to handle this since adding the type union will cause errors below PHP < 8.0.
/**
 * A class of utilities for dealing with numbers.
 */


namespace Automattic\WooCommerce\Utilities;

/**
 * A class of utilities for dealing with numbers.
 */
final class NumberUtil {
	/**
	 * Converts numbers (floats, strings, integers) to numeric values to be safely used in PHP functions like floor() which expect int or float.
	 *
	 * @param mixed $value The value to convert.
	 * @param mixed $fallback The value to return if the conversion fails.
	 * @return int|float|mixed Returns the numeric value or the fallback value if conversion fails.
	 */
	public static function normalize( $value, $fallback = 0 ) {
		// Trim string values to handle whitespace consistently across PHP versions.
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}

		if ( is_numeric( $value ) ) {
			$numeric_value = is_string( $value ) ? floatval( $value ) : $value;

			// Round to precision to avoid floating-point precision issues.
			return is_int( $numeric_value ) ? $numeric_value : round( $numeric_value, WC_ROUNDING_PRECISION );
		}

		return $fallback;
	}

	/**
	 * Round a number using the built-in `round` function, but unless the value to round is numeric
	 * (a number or a string that can be parsed as a number), apply 'floatval' first to it
	 * (so it will convert it to 0 in most cases).
	 *
	 * This is needed because in PHP 7 applying `round` to a non-numeric value returns 0,
	 * but in PHP 8 it throws an error. Specifically, in WooCommerce we have a few places where
	 * round('') is often executed.
	 *
	 * @param mixed $val The value to round.
	 * @param int   $precision The optional number of decimal digits to round to.
	 * @param int   $mode A constant to specify the mode in which rounding occurs.
	 *
	 * @return float The value rounded to the given precision as a float.
	 */
	public static function round( $val, int $precision = 0, int $mode = PHP_ROUND_HALF_UP ): float {
		return round( self::normalize( $val ), $precision, $mode );
	}

	/**
	 * Round a money amount to the given decimals the way cart totals do: first to WooCommerce's rounding precision,
	 * so float noise can't decide the result (4.975 calculated as 4.97499999… still rounds to 4.98), then to the decimals.
	 *
	 * Unlike round(), this uses wc_get_rounding_precision(), which keeps two extra digits for stores with many decimals,
	 * instead of always rounding to WC_ROUNDING_PRECISION first. Non-numeric values count as 0.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $val      The amount to round.
	 * @param int   $decimals Decimals to round to.
	 * @param int   $mode     Rounding mode for the final step, such as PHP_ROUND_HALF_UP.
	 * @phpstan-param 1|2|3|4 $mode
	 * @return float
	 */
	public static function round_amount( $val, int $decimals, int $mode = PHP_ROUND_HALF_UP ): float {
		$val       = is_numeric( is_string( $val ) ? trim( $val ) : $val ) ? (float) $val : 0.0;
		$precision = wc_get_rounding_precision();

		// Skip the first step when the precision has no digits past the decimals, so the rounding mode still decides ties.
		if ( $precision > $decimals ) {
			$val = round( $val, $precision );
		}

		return round( $val, $decimals, $mode );
	}

	/**
	 * Floor a number using the built-in `floor` function.
	 *
	 * @param mixed $val The value to floor.
	 * @return float
	 */
	public static function floor( $val ): float {
		return floor( self::normalize( $val ) );
	}

	/**
	 * Ceil a number using the built-in `ceil` function.
	 *
	 * @param mixed $val The value to ceil.
	 * @return float
	 */
	public static function ceil( $val ): float {
		return ceil( self::normalize( $val ) );
	}

	/**
	 * Get the sum of an array of values using the built-in array_sum function, but sanitize the array values
	 * first to ensure they are all floats.
	 *
	 * This is needed because in PHP 8.3 non-numeric values that cannot be cast as an int or a float will
	 * cause an E_WARNING to be emitted. Prior to PHP 8.3 these values were just ignored.
	 *
	 * Note that, unlike the built-in array_sum, this one will always return a float, never an int.
	 *
	 * @param array $arr The array of values to sum.
	 *
	 * @return float
	 */
	public static function array_sum( array $arr ): float {
		$sanitized_array = array_map( 'floatval', $arr );

		return array_sum( $sanitized_array );
	}

	/**
	 * Sanitize a cost value based on the current locale decimal and thousand separators.
	 *
	 * @param string $value               The value to sanitize.
	 * @return string                     The sanitized value.
	 * @throws \InvalidArgumentException If the value is not a valid numeric value.
	 */
	public static function sanitize_cost_in_current_locale( $value ): string {
		$value                      = is_null( $value ) ? '' : $value;
		$value                      = wp_kses_post( trim( wp_unslash( $value ) ) );
		$currency_symbol_encoded    = get_woocommerce_currency_symbol();
		$currency_symbol_variations = array( $currency_symbol_encoded, wp_kses_normalize_entities( $currency_symbol_encoded ), html_entity_decode( $currency_symbol_encoded, ENT_COMPAT ) );

		$value = trim( str_replace( $currency_symbol_variations, '', $value ) );

		// Count the number of decimal points.
		$decimal_point_count = substr_count( $value, '.' );

		// If it's a standard decimal number (single decimal point and is_numeric), accept it directly. This could be in the case where the frontend has de-localised the value.
		// We check for the decimal point count in addition to using is_numeric.
		// This is because is_numeric is much looser and accepts non-base10 numbers as well as 'e' to demarcate exponents.
		if ( 1 === $decimal_point_count && is_numeric( $value ) ) {
			return $value;
		}

		// Otherwise, attempt to delocalise according to localisation rules.
		$allowed_characters_regex = sprintf(
			'/^[0-9\%s\%s]*$/',
			wc_get_price_thousand_separator(),
			wc_get_price_decimal_separator()
		);

		if ( 1 !== preg_match( $allowed_characters_regex, $value ) ) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %1$s: Invalid value that was input by the user, %2$s: thousand separator, %3$s: decimal separator */
						__( '%1$s is not a valid numeric value. Allowed characters are numbers, the thousand (%2$s), and decimal (%3$s) separators.', 'woocommerce' ),
						$value,
						wc_get_price_thousand_separator(),
						wc_get_price_decimal_separator()
					)
				)
			);
		}

		// A space left by the currency symbol is padding, even when a non-breaking space groups thousands.
		$value = preg_replace( '/^\h+|(?<!\h)\h+$/u', '', $value ) ?? $value;

		// Validate decimal and thousand separator positions.
		$decimal_separator      = wc_get_price_decimal_separator();
		$thousand_separator     = wc_get_price_thousand_separator();
		$decimal_position       = strpos( $value, $decimal_separator );
		$last_thousand_position = '' !== $thousand_separator ? strrpos( $value, $thousand_separator ) : false;

		if (
			substr_count( $value, $decimal_separator ) > 1 ||
			( false !== $decimal_position && false !== $last_thousand_position && $decimal_position <= $last_thousand_position )
		) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %s: Invalid value that was input by the user */
						__( '%s is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator.', 'woocommerce' ),
						$value
					)
				)
			);
		}

		// Like the shipping modal, check only the final group so a misplaced decimal like 5,50 cannot become 550.
		if (
			false === $decimal_position && false !== $last_thousand_position &&
			! preg_match( '/[0-9]' . preg_quote( $thousand_separator, '/' ) . '[0-9]{3}$/D', $value )
		) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %1$s: Invalid amount, %2$s: Store decimal separator. */
						__( '%1$s is not a valid numeric value. Use the store’s decimal separator (%2$s).', 'woocommerce' ),
						$value,
						$decimal_separator
					)
				)
			);
		}

		/**
		 * For context, as of 2025.
		 * The full set of thousands separators is PERIOD, COMMA, SPACE, APOSTROPHE.
		 * And the full set of decimal separators is PERIOD, COMMA.
		 * There are no locales that use the same thousands and decimal separators.
		 */

		$value = str_replace( wc_get_price_thousand_separator(), '', $value );
		$value = str_replace( wc_get_price_decimal_separator(), '.', $value );

		if ( $value && ! is_numeric( $value ) ) {
			/* translators: %s: Invalid value that was input by the user */
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %s: Invalid value that was input by the user */
						__( '%s is not a valid numeric value.', 'woocommerce' ),
						$value
					)
				)
			);
		}

		return $value;
	}
}
