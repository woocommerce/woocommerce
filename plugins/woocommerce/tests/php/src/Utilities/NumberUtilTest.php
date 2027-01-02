<?php

declare( strict_types=1 );

namespace Automattic\WooCommerce\Tests\Utilities;

use Automattic\WooCommerce\Utilities\NumberUtil;

/**
 * A collection of tests for the string utility class.
 */
class NumberUtilTest extends \WC_Unit_Test_Case {
	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number.
	 */
	public function test_round_when_passing_a_number() {
		$actual   = NumberUtil::round( 1234.5 );
		$expected = 1235;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number and precision.
	 */
	public function test_round_when_passing_a_number_and_precision() {
		$actual   = NumberUtil::round( 1234.5678, 2 );
		$expected = 1234.57;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number and a mode flag.
	 */
	public function test_round_when_passing_a_number_and_mode_flag() {
		$actual   = NumberUtil::round( 1234.5, 0, PHP_ROUND_HALF_DOWN );
		$expected = 1234;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number-like string.
	 */
	public function test_round_when_passing_a_number_like_string() {
		$actual   = NumberUtil::round( '1234.5678' );
		$expected = 1235;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number-like string and precision.
	 */
	public function test_round_when_passing_a_number_like_string_and_precision() {
		$actual   = NumberUtil::round( '1234.5678', 2 );
		$expected = 1234.57;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number-like string and a mode flag.
	 */
	public function test_round_when_passing_a_number_like_string_and_mode_flag() {
		$actual   = NumberUtil::round( '1234.5', 0, PHP_ROUND_HALF_DOWN );
		$expected = 1234;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should work as the built-in function of the same name when passing a number-like string with spaces.
	 */
	public function test_round_when_passing_a_number_like_string_with_spaces() {
		$actual   = NumberUtil::round( '  1234.5678  ' );
		$expected = 1235;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Data provider for the `round` tests for non-numeric values.
	 *
	 * @return array Values to test.
	 */
	public function data_provider_for_test_round_when_passing_a_non_number_like_string() {
		return array(
			array( null ),
			array( '' ),
			array( 'foobar' ),
			array( array() ),
			array( false ),
		);
	}

	/**
	 * @testdox `round` should return 0 when passing a non-numeric value except 'true'.
	 *
	 * @dataProvider data_provider_for_test_round_when_passing_a_non_number_like_string
	 *
	 * @param mixed $value Value to test.
	 */
	public function test_round_when_passing_a_non_number_like_string( $value ) {
		$actual   = NumberUtil::round( $value );
		$expected = 0;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox `round` should return 0 due to it not being numeric.
	 */
	public function test_round_when_passing_the_boolean_true() {
		$actual   = NumberUtil::round( true );
		$expected = 0;
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Data provider for test_array_sum.
	 */
	public function data_provider_for_test_array_sum(): iterable {
		yield 'all numeric values' => array(
			array( 0, '0', 1, '1', 1.1, '1.1', ' 1.1 ' ),
			5.3,
		);
		yield 'all integers' => array(
			array( 1, '1', 2, '2' ),
			6,
		);
		yield 'numeric and non-numeric values' => array(
			// "4th wall" will convert to a valid float since it begins with a number.
			array( 1.1, '1.1', 'we 3 kings', '4th wall', null ),
			6.2,
		);
		yield 'all non-numeric values' => array(
			array( 'macaroni', '&', 'cheese' ),
			0,
		);
		yield 'empty array' => array(
			array(),
			0,
		);
	}

	/**
	 * @testdox array_sum should return a sum of the numeric values in an array, ignoring non-numeric
	 * values, and not triggering any warnings (especially with PHP 8.3+).
	 *
	 * @dataProvider data_provider_for_test_array_sum
	 *
	 * @param array $arr The input array for generating the actual value.
	 * @param float $expected The expected result.
	 */
	public function test_array_sum( $arr, $expected ) {
		$actual_sum = NumberUtil::array_sum( $arr );
		$this->assertFloatEquals( $expected, $actual_sum );
	}

	/**
	 * Data provider for test_normalize.
	 *
	 * @return array Test cases.
	 */
	public function data_provider_for_test_normalize(): array {
		return array(
			'integer value'                           => array( 123, 123, 0 ),
			'float value'                             => array( 123.45, 123.45, 0 ),
			'integer string'                          => array( '123', 123.0, 0 ),
			'float string'                            => array( '123.45', 123.45, 0 ),
			'negative integer string'                 => array( '-123', -123.0, 0 ),
			'negative float string'                   => array( '-123.45', -123.45, 0 ),
			'zero string'                             => array( '0', 0.0, 0 ),
			'zero float string'                       => array( '0.0', 0.0, 0 ),
			'non-numeric string with default'         => array( 'abc', 0, 0 ),
			'null with default'                       => array( null, 0, 0 ),
			'empty string with default'               => array( '', 0, 0 ),
			'array with default'                      => array( array(), 0, 0 ),
			'boolean false with default'              => array( false, 0, 0 ),
			'non-numeric string with custom fallback' => array( 'abc', 42, 42 ),
			'null with custom fallback'               => array( null, 42, 42 ),
			'empty string with custom fallback'       => array( '', 42, 42 ),
			'array with custom fallback'              => array( array(), 42, 42 ),
			'boolean false with custom fallback'      => array( false, 42, 42 ),
		);
	}

	/**
	 * @testdox normalize should convert numeric values to proper numeric types and return fallback for non-numeric values.
	 *
	 * @dataProvider data_provider_for_test_normalize
	 *
	 * @param mixed $input The input value to normalize.
	 * @param mixed $expected The expected result.
	 * @param mixed $fallback The fallback value to use.
	 */
	public function test_normalize( $input, $expected, $fallback ) {
		$actual = NumberUtil::normalize( $input, $fallback );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * @testdox normalize should return float for string inputs that are numeric.
	 */
	public function test_normalize_returns_float_for_numeric_strings() {
		$actual = NumberUtil::normalize( '123' );
		$this->assertIsFloat( $actual );
		$this->assertEquals( 123.0, $actual );
	}

	/**
	 * @testdox normalize should return original type for non-string numeric inputs.
	 */
	public function test_normalize_returns_original_type_for_numeric_inputs() {
		$int_input   = 123;
		$float_input = 123.45;

		$int_result   = NumberUtil::normalize( $int_input );
		$float_result = NumberUtil::normalize( $float_input );

		$this->assertIsInt( $int_result );
		$this->assertIsFloat( $float_result );
		$this->assertEquals( $int_input, $int_result );
		$this->assertEquals( $float_input, $float_result );
	}

	/**
	 * @testdox normalize should use default fallback of 0 when no fallback is provided.
	 */
	public function test_normalize_uses_default_fallback() {
		$actual = NumberUtil::normalize( 'abc' );
		$this->assertEquals( 0, $actual );
	}

	/**
	 * Data provider for test_sanitize_cost_in_current_locale.
	 *
	 * @return array Test cases.
	 */
	public function data_provider_for_test_sanitize_cost_in_current_locale(): array {
		return array(
			'simple integer'                   => array(
				'1234',
				'1234',
				',',
				'.',
				'$',
			),
			'decimal number'                   => array(
				'12.34',
				'12.34',
				',',
				'.',
				'$',
			),
			'number with thousand separator'   => array(
				'1,234.56',
				'1234.56',
				',',
				'.',
				'$',
			),
			'grouped integer'                  => array(
				'5,500',
				'5500',
				',',
				'.',
				'$',
			),
			'Indian grouping'                  => array(
				'1,23,456',
				'123456',
				',',
				'.',
				'₹',
			),
			'Indian grouping with decimals'    => array(
				'₹ 12,34,567.89',
				'1234567.89',
				',',
				'.',
				'₹',
			),
			'comma decimal'                    => array(
				'5,50',
				'5.50',
				'.',
				',',
				'€',
			),
			'grouped integer with currency'    => array(
				'1 234 €',
				'1234',
				' ',
				',',
				'€',
			),
			'narrow no-break space'            => array(
				"1\u{202F}234\u{202F}€",
				'1234',
				"\u{202F}",
				',',
				'€',
			),
			'no-break space with decimals'     => array(
				"1\u{00A0}234,56\u{00A0}€",
				'1234.56',
				"\u{00A0}",
				',',
				'€',
			),
			'decimal with currency'            => array(
				'1 234,56 €',
				'1234.56',
				' ',
				',',
				'€',
			),
			'no thousands separator'           => array(
				'5,50',
				'5.50',
				'',
				',',
				'€',
			),
			'number with currency symbol'      => array(
				'$1234.56',
				'1234.56',
				',',
				'.',
				'$',
			),
			'number with html currency symbol' => array(
				'&#36;1234.56',
				'1234.56',
				',',
				'.',
				'$',
			),
			'european format'                  => array(
				'1.234,56',
				'1234.56',
				'.',
				',',
				'€',
			),
			'zero value'                       => array(
				'0',
				'0',
				',',
				'.',
				'$',
			),
			'zero with decimal'                => array(
				'0.00',
				'0.00',
				',',
				'.',
				'$',
			),
			'empty string'                     => array(
				'',
				'',
				',',
				'.',
				'$',
			),
			'null value'                       => array(
				null,
				'',
				',',
				'.',
				'$',
			),
			'whitespace padded'                => array(
				'  123.45  ',
				'123.45',
				',',
				'.',
				'$',
			),
		);
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should properly format costs according to locale settings
	 *
	 * @dataProvider data_provider_for_test_sanitize_cost_in_current_locale
	 *
	 * @param mixed  $input Input value to test.
	 * @param string $expected Expected result.
	 * @param string $thousand_separator Thousand separator to use.
	 * @param string $decimal_separator Decimal separator to use.
	 * @param string $currency_symbol Currency symbol to use.
	 */
	public function test_sanitize_cost_in_current_locale( $input, string $expected, string $thousand_separator, string $decimal_separator, string $currency_symbol ): void {
		$currencies = array(
			'$' => 'USD',
			'€' => 'EUR',
			'₹' => 'INR',
		);
		update_option( 'woocommerce_currency', $currencies[ $currency_symbol ] );
		update_option( 'woocommerce_price_thousand_sep', $thousand_separator );
		update_option( 'woocommerce_price_decimal_sep', $decimal_separator );

		$actual = NumberUtil::sanitize_cost_in_current_locale( $input );
		$this->assertSame( $expected, $actual );
	}

	/**
	 * @testdox A grouped integer must have three digits after its last thousands separator.
	 *
	 * @testWith ["5,50", ",", "."]
	 *           ["5,5", ",", "."]
	 *           ["5,5000", ",", "."]
	 *           ["5,", ",", "."]
	 *           [",", ",", "."]
	 *           [",500", ",", "."]
	 *           ["5,,500", ",", "."]
	 *           ["1,234,50", ",", "."]
	 *           ["1.234.50", ".", ","]
	 *           ["5 50", " ", ","]
	 *           ["5\u202f50", "\u202f", ","]
	 *           ["5'50", "'", "."]
	 *
	 * @param string $input              Cost as entered.
	 * @param string $thousand_separator Store thousands separator.
	 * @param string $decimal_separator  Store decimal separator.
	 */
	public function test_rejects_invalid_final_thousands_group( string $input, string $thousand_separator, string $decimal_separator ): void {
		update_option( 'woocommerce_price_thousand_sep', $thousand_separator );
		update_option( 'woocommerce_price_decimal_sep', $decimal_separator );

		$this->expectException( \InvalidArgumentException::class );
		NumberUtil::sanitize_cost_in_current_locale( $input );
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should properly handle slashes in input
	 */
	public function test_sanitize_cost_in_current_locale_slashes() {
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_currency_pos', 'left' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );

		$actual = NumberUtil::sanitize_cost_in_current_locale( '1\\,234\\.56' );
		$this->assertEquals( '1234.56', $actual );
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should error with unrelated HTML entities in input
	 */
	public function test_sanitize_cost_in_current_locale_html_entities() {
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_currency_pos', 'left' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );

		// WordPress 7.2's HTML API-based KSES parser can output a literal non-breaking space instead of &nbsp;.
		// Accept either representation while still checking that the invalid value is rejected.
		$this->expectExceptionMessageMatches( '/^1,234\.56(?:&nbsp;|\x{00a0}) is not a valid numeric value\. Allowed characters are numbers, the thousand \(,\), and decimal \(\.\) separators\.$/u' );
		NumberUtil::sanitize_cost_in_current_locale( '&#36;1,234.56&nbsp;' );
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should error with unsafe HTML in input
	 */
	public function test_sanitize_cost_in_current_locale_unsafe_html() {
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_currency_pos', 'left' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		update_option( 'woocommerce_price_decimal_sep', '.' );

		$this->expectExceptionMessage( '&lt;b&gt;1,234.56&lt;/b&gt; is not a valid numeric value. Allowed characters are numbers, the thousand (,), and decimal (.) separators.' );
		// Legacy KSES preserves script contents, while WordPress 7.2's HTML API-based parser removes them.
		// Use an empty script so this test checks unsafe HTML rejection with either parser.
		NumberUtil::sanitize_cost_in_current_locale( '<b>1,234.56</b><script></script>' );
	}

	/**
	 * Data provider for test_sanitize_cost_in_current_locale_with_special_thousand_separators.
	 */
	public function data_provider_for_test_sanitize_cost_in_current_locale_with_special_thousand_separators(): array {
		return array(
			// 1. Special chars present but not used in current locale (should error).
			'space in USD locale'                          => array(
				'1 234.56',  // Input with space.
				'',          // Expected output (empty as it should error).
				',',         // Locale thousand sep.
				'.',         // Locale decimal sep.
				'$',         // Currency.
				true,        // Should throw error.
			),
			'apostrophe in USD locale'                     => array(
				"1'234.56",
				'',
				',',
				'.',
				'$',
				true,
			),

			// 2. Special chars present and correctly used in appropriate locales.
			'space correctly used in FR locale'            => array(
				'1 234,56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),
			'apostrophe correctly used in CH locale'       => array(
				"1'234.56",
				'1234.56',
				"'",
				'.',
				'CHF',
				false,
			),

			// 3. Special chars present but incorrectly used
			'incorrect space position in FR locale'        => array(
				'12 34,56',
				'1234.56',
				' ',
				',',
				'€',
				false, // This is a borderline edge case but I think it's recoverable and is more likely to result in false positives if we error here.
			),
			'mixed separators in FR locale'                => array(
				"1'234,56",
				'',
				' ',
				',',
				'€',
				true,
			),
			'incorrect apostrophe position in CH locale'   => array(
				"12'34.56",
				'1234.56',
				"'",
				'.',
				'CHF',
				false, // This is a borderline edge case but I think it's recoverable and is more likely to result in false positives if we error here.
			),
			'mixed separators in CH locale'                => array(
				'1 234.56',
				'',
				"'",
				'.',
				'CHF',
				true,
			),

			// 4. Decimal separator without thousands separator.
			'decimal only in USD locale'                   => array(
				'1234.56',
				'1234.56',
				',',
				'.',
				'$',
				false,
			),
			'decimal only in FR locale'                    => array(
				'1234,56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),

			// 5. Thousands separator with decimal
			'thousands and decimal in USD locale'          => array(
				'1,234.56',
				'1234.56',
				',',
				'.',
				'$',
				false,
			),
			'space thousands and decimal in FR locale'     => array(
				'1 234,56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),
			'apostrophe thousands and decimal in CH locale' => array(
				"1'234.56",
				'1234.56',
				"'",
				'.',
				'CHF',
				false,
			),

			// 6. Multiple thousands separators
			'multiple commas in USD locale'                => array(
				'1,234,567.89',
				'1234567.89',
				',',
				'.',
				'$',
				false,
			),
			'multiple spaces in FR locale'                 => array(
				'1 234 567,89',
				'1234567.89',
				' ',
				',',
				'€',
				false,
			),
			'multiple apostrophes in CH locale'            => array(
				"1'234'567.89",
				'1234567.89',
				"'",
				'.',
				'CHF',
				false,
			),

			// 7. Invalid multiple separators (Technically invalid but I think it is recoverable and is more likely to result in false positives if we error)
			'invalid multiple commas in USD locale'        => array(
				'1,23,4.56',
				'1234.56',
				',',
				'.',
				'$',
				false,
			),
			'invalid multiple spaces in FR locale'         => array(
				'1 23 4,56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),
			'invalid multiple apostrophes in CH locale'    => array(
				"1'23'4.56",
				'1234.56',
				"'",
				'.',
				'CHF',
				false,
			),

			// 8. Standard decimal format across different locales
			'standard decimal in USD locale'               => array(
				'1234.56',
				'1234.56',
				',',
				'.',
				'$',
				false,
			),
			'standard decimal in FR locale'                => array(
				'1234.56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),
			'standard decimal in CH locale'                => array(
				'1234.56',
				'1234.56',
				"'",
				'.',
				'CHF',
				false,
			),
			'standard decimal with thousands in USD locale' => array(
				'1234567.89',
				'1234567.89',
				',',
				'.',
				'$',
				false,
			),
			'standard decimal with thousands in FR locale' => array(
				'1234567.89',
				'1234567.89',
				' ',
				',',
				'€',
				false,
			),
			'standard decimal with thousands in CH locale' => array(
				'1234567.89',
				'1234567.89',
				"'",
				'.',
				'CHF',
				false,
			),
			'standard decimal with period thousand and comma decimal locale' => array(
				'1234.56',
				'1234.56',
				'.',
				',',
				'€',
				false,
			),
			'standard decimal with comma thousand and period decimal locale' => array(
				'1234.56',
				'1234.56',
				',',
				'.',
				'$',
				false,
			),
			'standard decimal with space thousand and comma decimal locale' => array(
				'1234.56',
				'1234.56',
				' ',
				',',
				'€',
				false,
			),
			'standard decimal with apostrophe thousand and period decimal locale' => array(
				'1234.56',
				'1234.56',
				"'",
				'.',
				'CHF',
				false,
			),
		);
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should properly handle special thousand separators (space and apostrophe)
	 *
	 * @dataProvider data_provider_for_test_sanitize_cost_in_current_locale_with_special_thousand_separators
	 *
	 * @param string  $input              Input value to test.
	 * @param string  $expected           Expected result.
	 * @param string  $thousand_separator Thousand separator to use.
	 * @param string  $decimal_separator  Decimal separator to use.
	 * @param string  $currency_symbol    Currency symbol to use.
	 * @param boolean $should_throw       Whether the test should throw an exception.
	 */
	public function test_sanitize_cost_in_current_locale_with_special_thousand_separators(
		$input,
		string $expected,
		string $thousand_separator,
		string $decimal_separator,
		string $currency_symbol,
		bool $should_throw
	) {
		// Set up locale settings via WordPress options.
		update_option( 'woocommerce_currency', '$' === $currency_symbol ? 'USD' : ( '€' === $currency_symbol ? 'EUR' : 'CHF' ) );
		update_option( 'woocommerce_price_thousand_sep', $thousand_separator );
		update_option( 'woocommerce_price_decimal_sep', $decimal_separator );

		if ( $should_throw ) {
			try {
				$actual = NumberUtil::sanitize_cost_in_current_locale( $input );
				$this->fail( 'Expected exception was not thrown' );
			} catch ( \Exception $e ) {
				$this->assertStringContainsString( 'is not a valid numeric value', $e->getMessage() );
				return;
			}
		}

		$actual = NumberUtil::sanitize_cost_in_current_locale( $input );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Data provider for test_sanitize_cost_in_current_locale_decimal_separator_validation
	 */
	public function data_provider_for_test_sanitize_cost_in_current_locale_decimal_separator_validation(): array {
		return array(
			'multiple decimal separators USD'       => array(
				'1,234.56.78',
				',',
				'.',
				'$',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'multiple decimal separators EUR'       => array(
				'1 234,56,78',
				' ',
				',',
				'€',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'multiple decimal separators'           => array(
				'1.234.56',
				',',
				'.',
				'$',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'decimal before thousand separator USD' => array(
				'1.234,567',
				',',
				'.',
				'$',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'decimal between thousands separators'  => array(
				'1,234.5,50',
				',',
				'.',
				'$',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'decimal before thousand separator EUR' => array(
				'1,234.567',
				'.',
				',',
				'€',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
			'decimal before thousand separator CHF' => array(
				'1.234\'567',
				'\'',
				'.',
				'CHF',
				'is not a valid numeric value: there should be one decimal separator and it has to be after the thousands separator',
			),
		);
	}

	/**
	 * @testdox sanitize_cost_in_current_locale should properly validate decimal separator placement
	 *
	 * @dataProvider data_provider_for_test_sanitize_cost_in_current_locale_decimal_separator_validation
	 *
	 * @param string $input Input value to test.
	 * @param string $thousand_separator Thousand separator to use.
	 * @param string $decimal_separator Decimal separator to use.
	 * @param string $currency_symbol Currency symbol to use.
	 * @param string $expected_error Expected error message.
	 */
	public function test_sanitize_cost_in_current_locale_decimal_separator_validation(
		string $input,
		string $thousand_separator,
		string $decimal_separator,
		string $currency_symbol,
		string $expected_error
	) {
		// Set up locale settings.
		update_option( 'woocommerce_currency', '$' === $currency_symbol ? 'USD' : ( '€' === $currency_symbol ? 'EUR' : 'CHF' ) );
		update_option( 'woocommerce_price_thousand_sep', $thousand_separator );
		update_option( 'woocommerce_price_decimal_sep', $decimal_separator );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( $expected_error );

		NumberUtil::sanitize_cost_in_current_locale( $input );
	}

	/**
	 * @testdox `round_amount` rounds an amount calculated just below a half like the cart totals, not down.
	 */
	public function test_round_amount_ignores_float_noise(): void {
		// The float just below 1.175, as 1.41 less 20% VAT can come out. Since PHP 8.4, round() gives 1.17 for it.
		$this->assertSame( 1.18, NumberUtil::round_amount( 1.1749999999999998, 2 ) );
	}

	/**
	 * @testdox `round_amount` keeps every decimal a store with more decimals than WC_ROUNDING_PRECISION shows.
	 */
	public function test_round_amount_keeps_many_decimals(): void {
		update_option( 'woocommerce_price_num_decimals', 8 );
		$rounded = NumberUtil::round_amount( '0.123456789', 8 );
		update_option( 'woocommerce_price_num_decimals', 2 );

		$this->assertSame( 0.12345679, $rounded );
	}

	/**
	 * @testdox `round_amount` applies the rounding mode to ties when the rounding precision is lowered to the decimals.
	 */
	public function test_round_amount_rounding_mode_with_lowered_precision(): void {
		$precision = fn() => 2;
		add_filter( 'woocommerce_internal_rounding_precision', $precision );
		$half_down = NumberUtil::round_amount( 4.975, 2, PHP_ROUND_HALF_DOWN );
		remove_filter( 'woocommerce_internal_rounding_precision', $precision );

		$this->assertSame( 4.97, $half_down );
	}

	/**
	 * @testdox `round_amount` treats a non-numeric value as 0.
	 */
	public function test_round_amount_non_numeric(): void {
		$this->assertSame( 0.0, NumberUtil::round_amount( '', 2 ) );
	}
}
