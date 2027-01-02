<?php
declare( strict_types = 1 );

// phpcs:disable Squiz.Classes.ClassFileName.NoMatch, Squiz.Classes.ValidClassName.NotCamelCaps -- backcompat nomenclature.

use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Internal\RestApi\Routes\V4\ShippingZoneMethod\ShippingMethodSchema;
use Automattic\WooCommerce\Internal\RestApi\Routes\V4\ShippingZones\ShippingZoneSchema;
use Automattic\WooCommerce\Internal\Shipping\ShippingZoneMethodService;

/**
 * Test for WC_Shipping_Flat_Rate class.
 */
class WC_Shipping_Flat_Rate_Test extends WC_Unit_Test_Case {

	/**
	 * @var WC_Shipping_Flat_Rate Shipping method instance.
	 */
	private $sut;

	/**
	 * @var Closure Function to call protected method evaluate_cost.
	 */
	private $call_evaluate_cost;

	/**
	 * @var Closure Function to call public method sanitize_cost.
	 */
	private $call_sanitize_cost;

	/**
	 * Set up test case.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut                = new WC_Shipping_Flat_Rate();
		$this->call_evaluate_cost = function ( $sum, $args ) {
			return $this->evaluate_cost( $sum, $args );
		};
		$this->call_sanitize_cost = function ( $value ) {
			return $this->sanitize_cost( $value );
		};
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
	}

	/**
	 * Tear down test case.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		try {
			update_option( 'woocommerce_price_decimal_sep', '.' );
			update_option( 'woocommerce_price_thousand_sep', ',' );
			// The class terms these tests create are rolled back, so they must not stay memoized.
			WC()->shipping()->shipping_classes = array();
		} finally {
			parent::tearDown();
		}
	}


	/**
	 * @testDox Shipping cost with decimal separator works as expected.
	 */
	public function test_evaluate_cost_sep_dec() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'12345,67',
			array(
				'qty'  => 1,
				'cost' => 1,
			)
		);
		$this->assertEquals( 12345.67, $val );
	}

	/**
	 * @testDox Shipping cost with incorrect decimal separator works as expected.
	 */
	public function test_evaluate_cost_dec_separator_inverse() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'12345.67',
			array(
				'qty'  => 1,
				'cost' => 1,
			)
		);
		$this->assertEquals( 12345.67, $val );
	}

	/**
	 * Percent fee calculation works as expected.
	 */
	public function test_evaluate_cost_percent_fee() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="10.1"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 10.1, $val );
	}

	/**
	 * @testdox A 15% fee that falls exactly halfway rounds half up at $decimals price decimals, even when floating point stores it just below.
	 * @testWith [2, 16.90, 2.54]
	 *           [2, 3.30, 0.50]
	 *           [3, 0.19, 0.029]
	 *           [0, 30, 5]
	 *
	 * @param int   $decimals Store price decimals.
	 * @param float $cost     Cost the fee applies to.
	 * @param float $expected Fee rounded half up at the store's price decimals.
	 */
	public function test_evaluate_cost_percent_fee_rounds_half_up( int $decimals, float $cost, float $expected ): void {
		update_option( 'woocommerce_price_num_decimals', $decimals );

		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="15"]',
			array(
				'qty'  => 1,
				'cost' => $cost,
			)
		);

		$this->assertEquals( $expected, $val, "15% of {$cost} should round half up to {$expected} at {$decimals} decimals." );
	}

	/**
	 * Percent fee calculation keeps the decimals when the store uses a comma as the decimal separator.
	 */
	public function test_evaluate_cost_percent_fee_comma() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="10,1" min_fee="12,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 12.5, $val, 'The minimum fee should apply, read with a comma decimal.' );

		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="10,1"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 10.1, $val, 'The percentage should keep its decimals.' );
	}

	/**
	 * A fee below a comma-decimal minimum is raised to that minimum.
	 */
	public function test_evaluate_cost_percent_fee_below_comma_min_fee() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="5" min_fee="12,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 12.5, $val, 'A fee below the minimum should be raised to it.' );

		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="12,25" min_fee="12,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 12.5, $val, 'A fee just below the minimum should be raised to it.' );
	}

	/**
	 * A fee below a comma-decimal maximum is not capped.
	 */
	public function test_evaluate_cost_percent_fee_below_comma_max_fee() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="3" max_fee="20,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 3, $val, 'A fee below the maximum should not be capped.' );

		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="20,25" max_fee="20,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 20.25, $val, 'A fee just below the maximum should not be capped.' );

		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="30" max_fee="20,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 20.5, $val, 'A fee above the maximum should be capped to it.' );
	}

	/**
	 * A comma-decimal percent fee keeps its decimals inside a cost formula.
	 */
	public function test_evaluate_cost_comma_percent_fee_in_formula() {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'10,5 + [fee percent="2,5"]',
			array(
				'qty'  => 1,
				'cost' => 100,
			)
		);
		$this->assertEquals( 13.0, $val, 'The fee should keep its decimals when added to a base cost.' );
	}

	/**
	 * @testDox sanitize_cost() accepts and preserves valid math expressions.
	 *
	 * @dataProvider provider_valid_math_expressions
	 *
	 * @param string $value           Value to test.
	 * @param string $decimal_sep     Decimal separator to use.
	 * @param string $thousand_sep    Thousand separator to use.
	 */
	public function test_sanitize_cost_accepts_math_expressions( string $value, string $decimal_sep, string $thousand_sep ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$result = $this->call_sanitize_cost->call( $this->sut, $value );
		$this->assertEquals( $value, trim( $result ) );
	}

	/**
	 * @testDox sanitize_cost() rejects invalid math expressions.
	 *
	 * @dataProvider provider_invalid_math_expressions
	 *
	 * @param string $value       Value to sanitize.
	 * @param string $decimal_sep Decimal separator to use.
	 * @param string $thousand_sep Thousand separator to use.
	 */
	public function test_sanitize_cost_rejects_invalid_expressions( string $value, string $decimal_sep, string $thousand_sep ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$this->expectException( Exception::class );
		$this->call_sanitize_cost->call( $this->sut, $value );
	}

	/**
	 * Valid math expression cases.
	 *
	 * Format: [ value, decimal_separator, thousand_separator ]
	 */
	public function provider_valid_math_expressions(): array {
		return array(
			'plain number'                  => array( '10.00', '.', ',' ),
			'empty string'                  => array( '', '.', ',' ),
			'shortcode qty'                 => array( '[qty]', '.', ',' ),
			'shortcode expression'          => array( '10.00 * [qty]', '.', ',' ),
			'shortcode weight'              => array( '[weight]', '.', ',' ),
			'shortcode weight expression'   => array( '2.50 * [weight] + 1', '.', ',' ),
			'shortcode weight with min'     => array( '[weight min="1"]', '.', ',' ),
			'shortcode weight min and max'  => array( '2 * [weight min="1" max="20"]', '.', ',' ),
			'weight min zero'               => array( '2 * [weight min="0"]', '.', ',' ),
			'weight max zero'               => array( '2 * [weight max="0"]', '.', ',' ),
			'weight equal limits'           => array( '2 * [weight min="1" max="1"]', '.', ',' ),
			'weight empty limits'           => array( '2 * [weight min="" max=""]', '.', ',' ),

			// Safe because the minimum keeps the divisor away from zero.
			'weight division with min'      => array( '10 / [weight min="1"]', '.', ',' ),

			// period decimal, comma thousand.
			'simple division'               => array( '3.50 / 1.21', '.', ',' ),
			'simple multiplication'         => array( '10.00 * 1.21', '.', ',' ),
			'simple addition'               => array( '10 + 5', '.', ',' ),
			'simple subtraction'            => array( '20 - 3.50', '.', ',' ),
			'chained operators'             => array( '10 * 2 + 5', '.', ',' ),

			// comma decimal, period thousand.
			'EU locale division'            => array( '3,50 / 1,21', ',', '.' ),
			'EU locale multiplication'      => array( '10,00 * 1,21', ',', '.' ),

			// No thousand separator locale.
			'no thousand separator simple'  => array( '3.50 / 1.21', '.', '' ),
			'no thousand separator chained' => array( '10 * 2 + 5', '.', '' ),
		);
	}

	/**
	 * Invalid math expression cases.
	 *
	 * Format: [ value, decimal_separator, thousand_separator ]
	 */
	public function provider_invalid_math_expressions(): array {
		return array(
			// Thousand-separated operands must not be used in math expressions
			// as evaluate_cost() normalises all separators to ".", causing
			// "10,000" to be evaluated as "10.0" instead of "10000".
			'thousand separated operand'    => array( '10,500 * 3000', '.', ',' ),
			'EU thousand separated operand' => array( '10.500 * 3000', ',', '.' ),

			// Trailing operator — incomplete expressions.
			'trailing plus'                 => array( '20 +', '.', ',' ),
			'trailing minus'                => array( '20 -', '.', ',' ),
			'trailing multiply'             => array( '20 *', '.', ',' ),
			'trailing divide'               => array( '3.50 /', '.', ',' ),

			// Invalid characters.
			'alphabetic string'             => array( 'abc', '.', ',' ),
			'alphanumeric'                  => array( '10abc', '.', ',' ),
			'hyphenated weight name'        => array( '[weight-foo]', '.', ',' ),
			'dotted weight name'            => array( '[weight.foo]', '.', ',' ),
			'hyphenated weight with limits' => array( '2 * [weight-foo min="1"]', ',', '.' ),
			'dotted weight with limits'     => array( '2 * [weight.foo max="2"]', ',', '.' ),

			// Divides by zero on any package whose items have no weight set.
			'weight division'               => array( '10 / [weight]', '.', ',' ),
			'weight division with min zero' => array( '10 / [weight min="0"]', '.', ',' ),
		);
	}

	/**
	 * @testdox The [weight] placeholder is replaced with the package weight.
	 *
	 * @dataProvider provider_weight_substitution
	 *
	 * @param string           $sum      Cost expression to evaluate.
	 * @param int|float|string $weight   Weight passed in the args.
	 * @param float            $expected Expected result.
	 */
	public function test_evaluate_cost_substitutes_weight( string $sum, $weight, float $expected ): void {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			$sum,
			array(
				'qty'    => 2,
				'cost'   => 100,
				'weight' => $weight,
			)
		);

		$this->assertFloatEquals( $expected, (float) $val, null, "Expected '{$sum}' to evaluate to {$expected}." );
	}

	/**
	 * Weight substitution cases.
	 *
	 * Only enough to prove the placeholder is wired into evaluate_cost() and survives the expression
	 * evaluator. Substitution and clamping are covered exhaustively in WeightPlaceholderTest.
	 *
	 * Format: [ expression, weight, expected result ]. Quantity is always 2 and cost is always 100.
	 *
	 * @return array
	 */
	public function provider_weight_substitution(): array {
		return array(
			'weight on its own'            => array( '[weight]', 3, 3.0 ),
			'weight multiplied'            => array( '2 * [weight]', 1.5, 3.0 ),
			'weight combined with qty'     => array( '[weight] + [qty]', 2.25, 4.25 ),
			'zero weight keeps expression' => array( '10 * [weight]', 0, 0.0 ),
			'min raises a low weight'      => array( '[weight min="1"]', 0, 1.0 ),
			'min keeps divisor non-zero'   => array( '10 / [weight min="2"]', 0, 5.0 ),
		);
	}

	/**
	 * @testdox The [weight] placeholder falls back to zero when callers omit the weight argument.
	 */
	public function test_evaluate_cost_weight_defaults_to_zero_when_arg_missing(): void {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'10 + [weight]',
			array(
				'qty'  => 1,
				'cost' => 1,
			)
		);

		$this->assertFloatEquals( 10.0, (float) $val, null, 'Subclasses that pass only cost and qty should still evaluate [weight] as zero.' );
	}

	/**
	 * @testdox A non-numeric weight coming from the args filter is treated as zero.
	 */
	public function test_evaluate_cost_ignores_non_numeric_weight_from_filter(): void {
		$callback = function ( $args ) {
			$args['weight'] = 'not-a-number';
			return $args;
		};
		add_filter( 'woocommerce_evaluate_shipping_cost_args', $callback );

		try {
			$val = $this->call_evaluate_cost->call(
				$this->sut,
				'5 + [weight]',
				array(
					'qty'    => 1,
					'cost'   => 1,
					'weight' => 2,
				)
			);
		} finally {
			remove_filter( 'woocommerce_evaluate_shipping_cost_args', $callback );
		}

		$this->assertFloatEquals( 5.0, (float) $val, null, 'A non-numeric weight from a filter should fall back to zero.' );
	}

	/**
	 * @testdox The [weight] placeholder works alongside a comma decimal separator.
	 */
	public function test_evaluate_cost_weight_with_comma_decimal_separator(): void {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'1,5 * [weight]',
			array(
				'qty'    => 1,
				'cost'   => 1,
				'weight' => 2.5,
			)
		);

		$this->assertFloatEquals( 3.75, (float) $val, null, 'The substituted weight should survive decimal separator normalisation.' );
	}

	/**
	 * @testdox Weight limits accept dot decimals even when the store uses a comma decimal separator.
	 *
	 * @testWith ["10 * [weight min=\"0.5\"]", 0.0, 5.0]
	 *           ["10 * [weight max=\"1.5\"]", 3.0, 15.0]
	 *
	 * @param string $sum      Cost formula with a decimal weight limit.
	 * @param float  $weight   Package weight in the store's unit.
	 * @param float  $expected Expected shipping cost.
	 */
	public function test_evaluate_cost_weight_with_decimal_bounds( string $sum, float $weight, float $expected ): void {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			$this->sut->sanitize_cost( $sum ),
			array(
				'qty'    => 1,
				'cost'   => 1,
				'weight' => $weight,
			)
		);

		$this->assertFloatEquals( $expected, (float) $val, null, "Expected '{$sum}' to honor its decimal weight limit." );
	}

	/**
	 * @testdox Invalid weight limits produce a validation error when saving the cost.
	 *
	 * @testWith ["10 * [weight min=\"0,5\"]"]
	 *           ["10 * [weight max=\"1,5\"]"]
	 *           ["10 * [weight min=\"100,000.50\"]"]
	 *           ["10 * [weight max=\"100,00.5\"]"]
	 *           ["10 * [weight min=\"1.000,50\"]"]
	 *           ["10 * [weight max=\"1 000.50\"]"]
	 *           ["10 * [weight min=\"abc\"]"]
	 *           ["10 * [weight max=\"abc\"]"]
	 *           ["10 * [weight min=\"-1\"]"]
	 *           ["10 * [weight max=\"-1\"]"]
	 *           ["10 * [weight min=\"20\" max=\"10\"]"]
	 *           ["10 * [weight min=\"0.5\" max=\"0\"]"]
	 *
	 * @param string $sum Cost formula with an invalid weight limit.
	 */
	public function test_sanitize_cost_rejects_invalid_weight_limits( string $sum ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->sut->sanitize_cost( $sum );
	}

	/**
	 * @testdox The [fee] shortcode stays based on cost when a weight is supplied.
	 */
	public function test_evaluate_cost_weight_does_not_change_fee_base(): void {
		$val = $this->call_evaluate_cost->call(
			$this->sut,
			'[fee percent="10"] + [weight]',
			array(
				'qty'    => 1,
				'cost'   => 100,
				'weight' => 2,
			)
		);

		$this->assertFloatEquals( 12.0, (float) $val, null, 'The fee should be a percentage of cost, with the weight added on top.' );
	}

	/**
	 * A plain amount is stored dot-decimal whichever separator the merchant typed, so the value
	 * that reaches evaluate_cost() is the one PHP can read. setUp() puts the store on a comma
	 * decimal separator and a dot thousand separator, which is where the forms differ.
	 *
	 * The three rows are three different routes through the sanitiser: a value that is already
	 * dot-decimal is taken as it stands, one written in the store's own separators is converted,
	 * and one carrying a thousand separator has that removed rather than read as a decimal point.
	 *
	 * @testdox sanitize_cost() stores a plain amount dot-decimal whichever separator was typed.
	 *
	 * @testWith ["10.5", "10.5"]
	 *           ["10,5", "10.5"]
	 *           ["1.000,50", "1000.50"]
	 *
	 * @param string $typed    What the merchant entered.
	 * @param string $expected What should be stored.
	 */
	public function test_sanitize_cost_stores_a_plain_amount_dot_decimal( string $typed, string $expected ): void {
		$result = $this->call_sanitize_cost->call( $this->sut, $typed );

		$this->assertSame( $expected, trim( $result ), 'Entered as "' . $typed . '" on a comma-decimal store.' );
	}

	/**
	 * @testdox sanitize_cost() delocalises a plain thousand-separated cost so it is never evaluated as free shipping.
	 *
	 * @dataProvider provider_thousand_separated_costs
	 *
	 * @param string $value        Raw cost as a merchant would enter it.
	 * @param string $decimal_sep  Decimal separator for the locale.
	 * @param string $thousand_sep Thousand separator for the locale.
	 * @param string $expected     Delocalised cost sanitize_cost() should return.
	 * @param float  $evaluated    Amount evaluate_cost() should yield for the sanitized cost.
	 */
	public function test_sanitize_cost_delocalises_thousand_separated_value( string $value, string $decimal_sep, string $thousand_sep, string $expected, float $evaluated ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$sanitized = $this->call_sanitize_cost->call( $this->sut, $value );
		$this->assertSame( $expected, $sanitized, 'sanitize_cost() should delocalise the thousand-separated value.' );

		$result = $this->call_evaluate_cost->call(
			$this->sut,
			$sanitized,
			array(
				'qty'  => 1,
				'cost' => 1,
			)
		);
		$this->assertEqualsWithDelta( $evaluated, $result, 0.0001, 'evaluate_cost() should evaluate the sanitized cost to the expected amount.' );
	}

	/**
	 * Plain thousand-separated costs across locales.
	 *
	 * Format: [ raw value, decimal separator, thousand separator, sanitized value, evaluated amount ].
	 *
	 * @return array
	 */
	public function provider_thousand_separated_costs(): array {
		return array(
			// period decimal, comma thousand (US).
			'US thousand separator' => array( '1,234.56', '.', ',', '1234.56', 1234.56 ),

			// comma decimal, period thousand (EU).
			'EU thousand separator' => array( '1.234,56', ',', '.', '1234.56', 1234.56 ),
		);
	}

	/**
	 * @testdox sanitize_cost() rejects a cost with more than one decimal separator rather than saving a wrong amount.
	 *
	 * @testWith ["12.34.56", ".", ","]
	 *           ["12,34,56", ",", "."]
	 *
	 * @param string $value        Cost written with two decimal separators.
	 * @param string $decimal_sep  Decimal separator for the locale.
	 * @param string $thousand_sep Thousand separator for the locale.
	 */
	public function test_sanitize_cost_rejects_two_decimal_separators( string $value, string $decimal_sep, string $thousand_sep ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$this->expectException( InvalidArgumentException::class );
		$this->call_sanitize_cost->call( $this->sut, $value );
	}

	/**
	 * @testdox sanitize_cost() rejects a comma-grouped number in a formula when the store's decimal separator isn't a comma.
	 *
	 * @testWith ["1,000 * [qty]", ",", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *           ["10 + 1,000 * [qty]", ",", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *           ["1,234,567 * [qty]", ",", "enter 1,234,567 as 1234567."]
	 *           ["[fee percent=\"10\" max_fee=\"1,000\"]", ",", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *           ["1,000.50 * [qty]", ",", "enter 1,000.50 as 1000.50."]
	 *           ["1, 000 * [qty]", ",", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *           ["1,00,000 * [qty]", ",", "enter 1,00,000 without commas, using . for decimals."]
	 *           ["1,000,00 * [qty]", ",", "enter 1,000,00 without commas, using . for decimals."]
	 *           ["[fee percent=\"10\" min_fee=\"2,500\"]", ",", "enter 2,500 as 2500, or as 2.500 if it is a decimal."]
	 *           ["1,000 * [qty]", " ", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *           ["1,000 * [qty]", "", "enter 1,000 as 1000, or as 1.000 if it is a decimal."]
	 *
	 * @param string $value        Cost formula.
	 * @param string $thousand_sep Thousand separator for the locale.
	 * @param string $message      Expected end of the error message.
	 */
	public function test_sanitize_cost_rejects_comma_grouped_number_in_formula( string $value, string $thousand_sep, string $message ): void {
		update_option( 'woocommerce_price_decimal_sep', '.' );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $message );
		$this->call_sanitize_cost->call( $this->sut, $value );
	}

	/**
	 * @testdox sanitize_cost() keeps formulas whose commas can't be thousands separators, and they are charged as before.
	 *
	 * @testWith ["1000 * [qty]", ".", ",", 2000]
	 *           ["2,50 * [qty]", ".", ",", 5]
	 *           ["0,125 * [weight]", ".", ",", 0.125]
	 *           ["[fee percent=\"10\" max_fee=\"1000\"]", ".", ",", 10]
	 *           ["[fee percent=\"0.5\" min_fee=\"1,5\"]", ".", ",", 1.5]
	 *           ["1,000 * [qty]", ",", ".", 2]
	 *
	 * @param string $value        Cost formula.
	 * @param string $decimal_sep  Decimal separator for the locale.
	 * @param string $thousand_sep Thousand separator for the locale.
	 * @param float  $expected     Cost charged for 2 items costing 100 and weighing 1.
	 */
	public function test_sanitize_cost_keeps_formula_commas_that_are_not_thousands_separators( string $value, string $decimal_sep, string $thousand_sep, float $expected ): void {
		update_option( 'woocommerce_price_decimal_sep', $decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $thousand_sep );

		$this->assertSame( $value, $this->call_sanitize_cost->call( $this->sut, $value ), 'The formula should be saved as entered.' );

		$cost = $this->call_evaluate_cost->call(
			$this->sut,
			$value,
			array(
				'qty'    => 2,
				'cost'   => 100,
				'weight' => 1,
			)
		);
		$this->assertEqualsWithDelta( $expected, (float) $cost, 0.0001, 'The formula should be charged as before.' );
	}

	/**
	 * @testdox sanitize_cost() keeps comma lists in other shortcodes' attributes.
	 *
	 * @testWith ["wc_test_ids"]
	 *           ["fee-table"]
	 *
	 * @param string $tag Shortcode name.
	 */
	public function test_sanitize_cost_ignores_commas_in_other_shortcodes( string $tag ): void {
		update_option( 'woocommerce_price_decimal_sep', '.' );
		update_option( 'woocommerce_price_thousand_sep', ',' );
		add_shortcode( $tag, fn() => '5' );

		$value = '[' . $tag . ' ids="123,456"] + [qty]';
		$saved = $this->call_sanitize_cost->call( $this->sut, $value );
		remove_shortcode( $tag );

		$this->assertSame( $value, $saved, 'A comma list in another shortcode is not a thousands separator.' );
	}

	/**
	 * @testDox Per-item shipping tax does not fatal when the cart is not loaded.
	 */
	public function test_add_rate_per_item_tax_without_cart(): void {
		$tax_rate_id = WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Test Sales Tax',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);

		// Taxes are off here and get_option() skips instance_form_fields, so set both or add_rate() skips tax.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_shipping_tax_class', 'inherit' );
		$this->sut->tax_status = ProductTaxStatus::TAXABLE;

		// WC()->cart is null outside front-end requests (WP-Cron, REST API, non-AJAX admin).
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->sut->add_rate(
				array(
					'id'       => 'flat_rate_no_cart',
					'label'    => 'Flat rate',
					'cost'     => array(
						'item_key' => 10,
						'order'    => 5,
					),
					'calc_tax' => 'per_item',
				)
			);
		} finally {
			WC()->cart = $cart;
		}

		$this->assertArrayHasKey( 'flat_rate_no_cart', $this->sut->rates, 'The rate should be added without a cart' );

		$taxes = $this->sut->rates['flat_rate_no_cart']->get_taxes();
		$this->assertArrayHasKey( $tax_rate_id, $taxes, 'The order cost should be taxed at the standard tax class' );
		$this->assertEqualsWithDelta( 0.5, $taxes[ $tax_rate_id ], 0.0001, 'The order cost of 5 should be taxed at 10 percent' );
		$this->assertCount( 1, $taxes, 'The item cost has no cart item to read a tax class from, so it is skipped' );
	}

	/**
	 * @testdox Explicit class restrictions suppress only the affected flat-rate package.
	 *
	 * @testWith ["class", ""]
	 *           ["class", "5"]
	 *           ["order", ""]
	 *           ["order", "5"]
	 * @param string $type Calculation type.
	 * @param string $base Base shipping cost.
	 */
	public function test_restricted_class_suppresses_mixed_package( string $type, string $base ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, $base, $type, 'unavailable' );

		$this->sut->calculate_shipping( $package );
		$this->assertSame( array(), $this->sut->rates, 'A restricted class must suppress the whole method, even with another class cost.' );

		unset( $package['contents'][1] );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( 1, $this->sut->rates, 'The same method must remain available for a package without the restricted class.' );
	}

	/**
	 * @testdox Missing class behavior retains the existing mixed-cart shipping cost.
	 */
	public function test_legacy_blank_class_keeps_mixed_package_rate(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );

		$blank_package             = $package;
		$blank_package['contents'] = array( $package['contents'][1] );
		$this->sut->calculate_shipping( $blank_package );
		$this->assertSame( array(), $this->sut->rates, 'A blank base and blank sole class do not offer a rate.' );

		$this->sut->calculate_shipping( $package );
		$this->assertSame( '10', current( $this->sut->rates )->get_cost(), 'A legacy blank class adds no surcharge to the other class.' );
	}

	/**
	 * @testdox Disabling a class surcharge keeps its saved formula for later use.
	 */
	public function test_no_class_cost_ignores_saved_formula(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '5', 'class', 'none', '3 * [qty]' );

		$this->sut->calculate_shipping( $package );
		$this->assertSame( '15', current( $this->sut->rates )->get_cost(), 'The disabled class formula must not contribute to the total.' );
		$this->assertSame( '3 * [qty]', $this->sut->get_option( 'class_cost_' . $classes[1]->term_id ) );
	}

	/**
	 * @testdox A virtual item in a restricted class does not suppress shipping.
	 */
	public function test_virtual_product_does_not_restrict_shipping(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$package['contents'][1]['data']->set_virtual( true );
		$this->configure_class_costs( $classes, '', 'class', 'unavailable' );

		$this->sut->calculate_shipping( $package );
		$this->assertSame( '10', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * @testdox Products without a shipping class can explicitly exclude a flat rate.
	 */
	public function test_unclassified_product_can_restrict_shipping(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$package['contents'][1]['data']->set_shipping_class_id( 0 );
		$this->configure_class_costs( $classes, '5', 'class' );
		$this->sut->instance_settings['no_class_cost_behavior'] = 'unavailable';

		$this->sut->calculate_shipping( $package );
		$this->assertSame( array(), $this->sut->rates );
	}

	/**
	 * @testdox New settings preserve legacy blank and zero rates without a migration.
	 *
	 * @testWith ["", "none", 0]
	 *           ["0", "add", 1]
	 * @param string $cost Existing class cost.
	 * @param string $behavior Expected displayed behavior.
	 * @param int    $rate_count Expected number of rates.
	 */
	public function test_class_behavior_defaults_preserve_saved_costs( string $cost, string $behavior, int $rate_count ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', null, $cost );
		$package['contents'] = array( $package['contents'][1] );
		$settings            = get_option( $this->sut->get_instance_option_key() );

		$this->assertSame( $behavior, $this->sut->get_option( 'class_cost_behavior_' . $classes[1]->term_id ) );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $rate_count, $this->sut->rates );
		$this->assertSame( $settings, get_option( $this->sut->get_instance_option_key() ), 'Reading the new defaults must not migrate stored options.' );

		$this->save_current_method_settings();
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $rate_count, $this->sut->rates, 'Saving unchanged settings must preserve blank and zero availability.' );
		$this->assertSame( $cost, $this->sut->get_option( 'class_cost_' . $classes[1]->term_id ) );
	}

	/**
	 * @testdox Saving a blank class leaves its cost available to REST clients.
	 *
	 * @testWith [false]
	 *           [true]
	 * @param bool $unclassified Whether the product has no class.
	 */
	public function test_blank_cost_remains_automatic_after_save( bool $unclassified ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '5', 'class' );
		$package['contents'] = array( $package['contents'][1] );
		if ( $unclassified ) {
			$package['contents'][0]['data']->set_shipping_class_id( 0 );
		}
		$key = $unclassified ? 'no_class_cost' : 'class_cost_' . $classes[1]->term_id;
		$this->save_current_method_settings();

		$controller = new WC_REST_Shipping_Zone_Methods_Controller();
		$request    = new WP_REST_Request( 'PUT' );
		$request->set_param( 'settings', array( $key => '9' ) );
		$controller->update_fields( 1, $this->sut, $request );
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->sut->calculate_shipping( $package );
		$this->assertSame( '14', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * @testdox A checkout-only filter can still provide a price after saving blank settings.
	 */
	public function test_filtered_cost_after_blank_save(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '5', 'class' );
		$this->save_current_method_settings();
		$cost_key = 'class_cost_' . $classes[1]->term_id;
		add_filter(
			'woocommerce_shipping_flat_rate_instance_option',
			static function ( $value, $key ) use ( $cost_key ) {
				return $key === $cost_key ? '9' : $value;
			},
			10,
			2
		);

		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->sut->calculate_shipping( $package );
		$this->assertSame( '24', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * @testdox A REST cost update preserves a merchant's explicit restriction.
	 *
	 * @testWith ["none", 1]
	 *           ["unavailable", 0]
	 * @param string $behavior Saved choice.
	 * @param int    $count Expected number of rates.
	 */
	public function test_rest_update_preserves_explicit_behavior( string $behavior, int $count ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '5', 'class', $behavior, '7' );
		$key        = 'class_cost_' . $classes[1]->term_id;
		$controller = new WC_REST_Shipping_Zone_Methods_Controller();
		$request    = new WP_REST_Request( 'PUT' );
		$request->set_param( 'settings', array( $key => '9' ) );
		$controller->update_fields( 1, $this->sut, $request );

		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->assertSame( '9', $this->sut->get_option( $key ) );
		$this->assertSame( $behavior, $this->sut->get_option( 'class_cost_behavior_' . $classes[1]->term_id ) );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $count, $this->sut->rates );
		if ( $count ) {
			$this->assertSame( '15', current( $this->sut->rates )->get_cost() );
		}
	}

	/**
	 * @testdox REST exposes effective choices for legacy settings without writing defaults.
	 */
	public function test_rest_class_behavior_defaults(): void {
		list( , $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );
		$controller = new WC_REST_Shipping_Zone_Methods_Controller();
		$settings   = $controller->get_settings( $this->sut );

		$this->assertSame( 'add', $settings[ 'class_cost_behavior_' . $classes[0]->term_id ]['value'] );
		$this->assertSame( 'none', $settings[ 'class_cost_behavior_' . $classes[1]->term_id ]['value'] );
		$this->assertSame( 'none', $settings['no_class_cost_behavior']['value'] );
		$this->assertArrayNotHasKey( 'no_class_cost_behavior', get_option( $this->sut->get_instance_option_key() ) );
	}

	/**
	 * @testdox New literal zeros and blanks add no cost, while formulas can still offer free shipping.
	 *
	 * @testWith ["0", "none", 0]
	 *           ["0.00", "none", 0]
	 *           ["", "none", 0]
	 *           ["0 * [qty]", "add", 1]
	 * @param string $cost Submitted class cost.
	 * @param string $behavior Expected selection on reload.
	 * @param int    $count Expected number of rates.
	 */
	public function test_new_class_cost( string $cost, string $behavior, int $count ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', null, '7' );
		$package['contents'] = array( $package['contents'][1] );
		$key                 = 'class_cost_behavior_' . $classes[1]->term_id;
		$this->sut->instance_settings[ 'class_cost_' . $classes[1]->term_id ] = $cost;
		$this->sut->instance_settings[ $key ]                                 = 'add';
		$this->save_current_method_settings();

		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->assertSame( $behavior, $this->sut->get_option( $key ) );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $count, $this->sut->rates );
	}

	/**
	 * @testdox A REST write treats a new literal zero as blank and keeps an existing zero.
	 *
	 * @testWith ["7", "0", "", "none", 0]
	 *           ["0", "0", "0", "add", 1]
	 *           ["7", "0,00", "", "none", 0]
	 *           ["0,00", "0,00", "0,00", "add", 1]
	 * @param string $saved Class cost stored before the request.
	 * @param string $sent Class cost in the request, which REST does not delocalise.
	 * @param string $stored Expected class cost after the request.
	 * @param string $behavior Expected choice in effect.
	 * @param int    $count Expected number of rates.
	 */
	public function test_rest_zero_class_cost( string $saved, string $sent, string $stored, string $behavior, int $count ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', null, $saved );
		$package['contents'] = array( $package['contents'][1] );
		$key                 = 'class_cost_' . $classes[1]->term_id;
		$controller          = new WC_REST_Shipping_Zone_Methods_Controller();
		$request             = new WP_REST_Request( 'PUT' );
		$request->set_param( 'settings', array( $key => $sent ) );
		$controller->update_fields( 1, $this->sut, $request );

		$this->assertSame( $stored, $controller->get_settings( $this->sut )[ $key ]['value'], 'The response must report the cost that was stored.' );
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->assertSame( $behavior, $this->sut->get_option( 'class_cost_behavior_' . $classes[1]->term_id ) );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $count, $this->sut->rates );
	}

	/**
	 * @testdox The v4 service and schema report the stored class cost and the choices in effect.
	 */
	public function test_v4_reports_stored_class_settings(): void {
		list( , $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', null, '7' );
		$key = 'class_cost_' . $classes[1]->term_id;

		$method = ( new ShippingZoneMethodService() )->update_shipping_method_settings( $this->sut, array( $key => '0' ) );

		$this->assertSame( '', get_option( $this->sut->get_instance_option_key() )[ $key ], 'A new zero must be stored as a blank cost.' );
		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'zone_id', 0 );
		$settings = ( new ShippingMethodSchema() )->get_item_response( $method, $request )['settings'];
		$this->assertSame( '', $settings[ $key ], 'The response must not echo the zero that was replaced.' );
		$this->assertSame( 'add', $settings[ 'class_cost_behavior_' . $classes[0]->term_id ] );
		$this->assertSame( 'none', $settings[ 'class_cost_behavior_' . $classes[1]->term_id ] );
		$this->assertSame( 'none', $settings['no_class_cost_behavior'] );
	}

	/**
	 * @testdox A v4 zone response reports the class choices in effect for its flat rates.
	 */
	public function test_v4_zone_reports_class_behaviors(): void {
		list( , $classes ) = $this->create_shipping_class_package();
		$zone              = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Class behaviors' );
		$zone->save();
		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		update_option(
			'woocommerce_flat_rate_' . $instance_id . '_settings',
			array(
				'cost'                               => '5',
				'class_cost_' . $classes[0]->term_id => '10',
				'class_cost_' . $classes[1]->term_id => '',
			)
		);

		$response = ( new ShippingZoneSchema() )->get_item_response( $zone, new WP_REST_Request( 'GET' ) );
		$settings = $response['methods'][0]['settings'];

		$this->assertSame( $instance_id, $response['methods'][0]['instance_id'] );
		$this->assertSame( '10', $settings[ 'class_cost_' . $classes[0]->term_id ] );
		$this->assertSame( 'add', $settings[ 'class_cost_behavior_' . $classes[0]->term_id ] );
		$this->assertSame( 'none', $settings[ 'class_cost_behavior_' . $classes[1]->term_id ] );
		$this->assertSame( 'none', $settings['no_class_cost_behavior'] );
	}

	/**
	 * @testdox Class settings, including the one for unclassified products, apply only while shipping classes exist.
	 */
	public function test_class_settings_need_a_shipping_class(): void {
		update_option(
			'woocommerce_flat_rate_1_settings',
			array(
				'cost'                   => '5',
				'no_class_cost'          => '7',
				'no_class_cost_behavior' => 'unavailable',
			)
		);
		$this->sut = new WC_Shipping_Flat_Rate( 1 );

		$this->sut->calculate_shipping(
			array(
				'contents'      => array(
					array(
						'data'       => new WC_Product_Simple(),
						'quantity'   => 1,
						'line_total' => 20,
					),
				),
				'contents_cost' => 20,
			)
		);

		$this->assertSame( '5', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * @testdox Setting a new zero must not reactivate an older slug-based price.
	 */
	public function test_new_zero_replaces_legacy_slug_cost(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', null, '10' );
		update_option( 'woocommerce_flat_rate_settings', array( 'class_cost_' . $classes[1]->slug => '7' ) );
		$this->sut = new WC_Shipping_Flat_Rate( 1 );

		$this->sut->instance_settings[ 'class_cost_' . $classes[1]->term_id ] = '0';
		$this->save_current_method_settings();

		$this->sut           = new WC_Shipping_Flat_Rate( 1 );
		$package['contents'] = array( $package['contents'][1] );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( 0, $this->sut->rates );
	}

	/**
	 * @testdox REST reports a stored blank cost even when its choice comes from a legacy slug cost.
	 */
	public function test_rest_reports_stored_blank_over_legacy_slug_cost(): void {
		list( , $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );
		update_option( 'woocommerce_flat_rate_settings', array( 'class_cost_' . $classes[1]->slug => '7' ) );
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$id        = $classes[1]->term_id;

		$settings = ( new WC_REST_Shipping_Zone_Methods_Controller() )->get_settings( $this->sut );

		$this->assertSame( 'add', $settings[ 'class_cost_behavior_' . $id ]['value'] );
		$this->assertSame( '', $settings[ 'class_cost_' . $id ]['value'], 'The response must report the stored cost, not the legacy fallback.' );
	}

	/**
	 * @testdox The reported choice follows a filter that blanks a cost falling back to a legacy slug cost.
	 */
	public function test_class_behavior_follows_filtered_legacy_cost(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );
		update_option( 'woocommerce_flat_rate_settings', array( 'class_cost_' . $classes[1]->slug => '7' ) );
		$cost_key = 'class_cost_' . $classes[1]->term_id;
		add_filter(
			'woocommerce_shipping_flat_rate_instance_option',
			static function ( $value, $key ) use ( $cost_key ) {
				return $key === $cost_key ? '' : $value;
			},
			10,
			2
		);
		$this->sut           = new WC_Shipping_Flat_Rate( 1 );
		$package['contents'] = array( $package['contents'][1] );

		$settings = ( new WC_REST_Shipping_Zone_Methods_Controller() )->get_settings( $this->sut );
		$this->sut->calculate_shipping( $package );

		$this->assertSame( 'none', $settings[ 'class_cost_behavior_' . $classes[1]->term_id ]['value'] );
		$this->assertSame( '', $settings[ $cost_key ]['value'] );
		$this->assertCount( 0, $this->sut->rates, 'Calculation must agree with the reported choice.' );
	}

	/**
	 * @testdox Legacy slug costs remain active when the newer term-id cost is blank.
	 */
	public function test_class_behavior_preserves_legacy_slug_cost(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );
		update_option( 'woocommerce_flat_rate_settings', array( 'class_cost_' . $classes[1]->slug => '7' ) );
		$this->sut           = new WC_Shipping_Flat_Rate( 1 );
		$package['contents'] = array( $package['contents'][1] );

		$this->sut->calculate_shipping( $package );
		$this->assertCount( 1, $this->sut->rates );
		$this->assertSame( '7', current( $this->sut->rates )->get_cost() );
		$this->save_current_method_settings();
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->sut->calculate_shipping( $package );
		$this->assertSame( '7', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * @testdox Unset class behavior preserves filtered costs before and after saving settings.
	 *
	 * @testWith [false, false]
	 *           [true, false]
	 *           [false, true]
	 *           [true, true]
	 * @param bool $unclassified Whether the product has no shipping class.
	 * @param bool $disabled Whether the merchant explicitly disabled its class cost.
	 */
	public function test_class_behavior_preserves_filtered_cost( bool $unclassified, bool $disabled ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class' );
		$cost_key     = $unclassified ? 'no_class_cost' : 'class_cost_' . $classes[1]->term_id;
		$behavior_key = $unclassified ? 'no_class_cost_behavior' : 'class_cost_behavior_' . $classes[1]->term_id;
		if ( $unclassified ) {
			$package['contents'][1]['data']->set_shipping_class_id( 0 );
		}
		$package['contents'] = array( $package['contents'][1] );
		if ( $disabled ) {
			$this->sut->instance_settings[ $behavior_key ] = 'none';
		}
		add_filter(
			'woocommerce_shipping_flat_rate_instance_option',
			static function ( $value, $key ) use ( $cost_key ) {
				return $cost_key === $key ? '7' : $value;
			},
			10,
			2
		);

		$this->assertSame( $disabled ? 'none' : 'add', $this->sut->get_option( $behavior_key ) );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $disabled ? 0 : 1, $this->sut->rates );
		if ( ! $disabled ) {
			$this->assertSame( '7', current( $this->sut->rates )->get_cost() );
		}
		$this->save_current_method_settings();
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
		$this->sut->calculate_shipping( $package );
		$this->assertCount( $disabled ? 0 : 1, $this->sut->rates );
	}

	/**
	 * @testdox An explicit restriction also suppresses additional rates from the flat-rate action.
	 */
	public function test_restriction_skips_additional_rates_action(): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '', 'class', 'unavailable' );
		$called = false;
		add_action(
			'woocommerce_flat_rate_shipping_add_rate',
			static function () use ( &$called ) {
				$called = true;
			}
		);

		$this->sut->calculate_shipping( $package );
		$this->assertFalse( $called, 'An extension must not add another rate for an explicitly excluded method.' );

		$this->sut->instance_settings[ 'class_cost_behavior_' . $classes[1]->term_id ] = 'add';
		$this->sut->calculate_shipping( $package );
		$this->assertTrue( $called, 'The existing action must still run for an unrestricted method.' );
	}

	/**
	 * @testdox Invalid class behaviors fall back to the existing cost calculation.
	 *
	 * @testWith ["invalid"]
	 *           [null]
	 *           [["unavailable"]]
	 * @param mixed $behavior Submitted setting value.
	 */
	public function test_invalid_class_behavior_keeps_legacy_calculation( $behavior ): void {
		list( $package, $classes ) = $this->create_shipping_class_package();
		$this->configure_class_costs( $classes, '5', 'class', null, '3 * [qty]' );
		$key                                  = 'class_cost_behavior_' . $classes[1]->term_id;
		$this->sut->instance_settings[ $key ] = $this->sut->get_field_value(
			$key,
			$this->sut->get_instance_form_fields()[ $key ],
			array( $this->sut->get_field_key( $key ) => $behavior )
		);

		$this->sut->calculate_shipping( $package );
		$this->assertSame( '18', current( $this->sut->rates )->get_cost() );
	}

	/**
	 * Save the values currently shown by the Settings API.
	 */
	private function save_current_method_settings(): void {
		$post_data = array();
		foreach ( $this->sut->get_instance_form_fields() as $key => $field ) {
			if ( 'title' !== $field['type'] ) {
				$post_data[ $this->sut->get_field_key( $key ) ] = $this->sut->get_option( $key );
			}
		}
		$this->sut->set_post_data( $post_data );
		$request                 = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the request around this settings test.
		$_REQUEST['instance_id'] = 1;
		try {
			$this->sut->process_admin_options();
		} finally {
			$_REQUEST = $request;
		}
	}

	/**
	 * Create two physical products in distinct shipping classes.
	 *
	 * @return array Package and class terms.
	 */
	private function create_shipping_class_package(): array {
		$classes = array();
		$items   = array();
		foreach ( array( 'local', 'regional' ) as $name ) {
			$term = wp_insert_term( $name, 'product_shipping_class' );
			if ( is_wp_error( $term ) ) {
				throw new RuntimeException( esc_html( $term->get_error_message() ) );
			}
			$classes[] = get_term( $term['term_id'], 'product_shipping_class' );
			$product   = new WC_Product_Simple();
			$product->set_shipping_class_id( $term['term_id'] );
			$items[] = array(
				'data'       => $product,
				'quantity'   => 1,
				'line_total' => 20,
			);
		}
		add_filter(
			'woocommerce_get_shipping_classes',
			static function () use ( $classes ) {
				return $classes;
			}
		);

		return array(
			array(
				'contents'      => $items,
				'contents_cost' => 40,
			),
			$classes,
		);
	}

	/**
	 * Configure an instance with a priced first class and a configurable second class.
	 *
	 * @param array       $classes Shipping class terms.
	 * @param string      $base Base cost.
	 * @param string      $type Calculation type.
	 * @param string|null $behavior Optional second-class behavior.
	 * @param string      $cost Second-class cost.
	 */
	private function configure_class_costs( array $classes, string $base, string $type, ?string $behavior = null, string $cost = '' ): void {
		$settings = array(
			'cost'                               => $base,
			'type'                               => $type,
			'class_cost_' . $classes[0]->term_id => '10',
			'class_cost_' . $classes[1]->term_id => $cost,
		);
		if ( null !== $behavior ) {
			$settings[ 'class_cost_behavior_' . $classes[1]->term_id ] = $behavior;
		}
		update_option( 'woocommerce_flat_rate_1_settings', $settings );
		$this->sut = new WC_Shipping_Flat_Rate( 1 );
	}
}
