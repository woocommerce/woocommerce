<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Tax;

use Automattic\WooCommerce\Internal\Tax\LineTaxCalculator;
use Automattic\WooCommerce\Utilities\NumberUtil;
use WC_Unit_Test_Case;

/**
 * Tests for the LineTaxCalculator class.
 */
class LineTaxCalculatorTest extends WC_Unit_Test_Case {

	/**
	 * Highest price, in minor units, that the exhaustive test checks unless WC_TAX_SPLIT_MAX is set.
	 */
	private const DEFAULT_MAX_PRICE = 20000;

	/**
	 * Rate sets for the exhaustive test: percentage and whether the rate is compound.
	 */
	private const RATE_SETS = array(
		'20%'         => array( array( '20', false ) ),
		'21%'         => array( array( '21', false ) ),
		'19%'         => array( array( '19', false ) ),
		'10%'         => array( array( '10', false ) ),
		'8.875%'      => array( array( '8.875', false ) ),
		'7.7%'        => array( array( '7.7', false ) ),
		'5%'          => array( array( '5', false ) ),
		'9%+9%'       => array( array( '9', false ), array( '9', false ) ),
		'5%+9.975%'   => array( array( '5', false ), array( '9.975', false ) ),
		'10%+5%c'     => array( array( '10', false ), array( '5', true ) ),
		'10%+10%+10%' => array( array( '10', false ), array( '10', false ), array( '10', false ) ),
		'5%+7%+0.5%'  => array( array( '5', false ), array( '7', false ), array( '0.5', false ) ),
	);

	/**
	 * The System Under Test.
	 *
	 * @var LineTaxCalculator
	 */
	private $sut;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = new LineTaxCalculator();
	}

	/**
	 * @testdox Should share $amount by $weights into $expected, giving the units left over to the largest remainders.
	 *
	 * @testWith [100, {"a": 1, "b": 1, "c": 1}, {"a": 34, "b": 33, "c": 33}]
	 *           [7, {"a": 2, "b": 1}, {"a": 5, "b": 2}]
	 *           [5, {"a": 0, "b": 3}, {"a": 0, "b": 5}]
	 *           [5, {"a": 0, "b": 0}, {"a": 0, "b": 0}]
	 *           [0, {"a": 1, "b": 2}, {"a": 0, "b": 0}]
	 *
	 * @param int   $amount   Amount to share, in minor units.
	 * @param array $weights  Weights, keyed by name.
	 * @param array $expected Expected shares.
	 */
	public function test_share( int $amount, array $weights, array $expected ): void {
		$shares = $this->sut->share( $amount, $weights );

		$this->assertSame( $expected, $shares );
	}

	/**
	 * @testdox Should keep taxes unrounded, and the parts adding up to the price, when tax is rounded at subtotal level.
	 */
	public function test_split_price_without_rounding(): void {
		$split = $this->sut->split_price( 999.0, $this->make_rates( self::RATE_SETS['20%'] ), false );

		$this->assertEqualsWithDelta( 166.5, $split['taxes'][1], 0.000001, 'Unrounded tax' );
		$this->assertEqualsWithDelta( 832.5, $split['net'], 0.000001, 'Price before tax' );

		$added = $this->sut->add_taxes( 832.5, $this->make_rates( self::RATE_SETS['20%'] ), false );

		$this->assertEqualsWithDelta( 832.5, $added['net'], 0.000001, 'Price before tax kept' );
		$this->assertEqualsWithDelta( 166.5, $added['taxes'][1], 0.000001, 'Unrounded tax added' );
	}

	/**
	 * @testdox Should split $price at $rate_set into $net and $taxes, rounding half $mode.
	 *
	 * @testWith [999, "20%", "up", 832, [167]]
	 *           [999, "20%", "down", 833, [166]]
	 *           [99, "9%+9%", "up", 83, [8, 8]]
	 *           [90417, "5%+7%+0.5%", "up", 80370, [4019, 5626, 402]]
	 *           [1155, "10%+5%c", "up", 1000, [100, 55]]
	 *           [2997, "20%", "up", 2497, [500]]
	 *
	 * @param int    $price    Line price including tax, in minor units.
	 * @param string $rate_set Key of RATE_SETS.
	 * @param string $mode     `up` or `down`.
	 * @param int    $net      Expected price before tax.
	 * @param array  $taxes    Expected taxes, in rate order.
	 */
	public function test_split_price( int $price, string $rate_set, string $mode, int $net, array $taxes ): void {
		$this->round_half( $mode );

		$result = $this->sut->split_price( $price, $this->make_rates( self::RATE_SETS[ $rate_set ] ) );

		$this->assertSame( $net, $result['net'], 'Price before tax' );
		$this->assertSame( $taxes, array_values( $result['taxes'] ), 'Taxes' );
	}

	/**
	 * @testdox Should charge a customer $expected_total ($expected_net before tax) for £9.99 entered at 20%: $_dataName.
	 *
	 * @dataProvider customer_provider
	 *
	 * @param string|null $customer_rate       Customer's single rate, or null for no rate.
	 * @param bool        $is_exempt           Whether the customer is VAT exempt.
	 * @param bool        $adjust_for_location Whether prices change with location.
	 * @param int         $expected_net        Expected price before tax.
	 * @param int         $expected_total      Expected price paid.
	 */
	public function test_split_for_customer( ?string $customer_rate, bool $is_exempt, bool $adjust_for_location, int $expected_net, int $expected_total ): void {
		$this->round_half( 'up' );
		$base_rates     = $this->make_rates( array( array( '20', false ) ) );
		$customer_rates = null === $customer_rate ? array() : $this->make_rates( array( array( $customer_rate, false ) ), 10 );

		if ( '20' === $customer_rate ) {
			$customer_rates = $base_rates;
		}

		$result = $this->sut->split_for_customer( 999, $base_rates, $customer_rates, $is_exempt, $adjust_for_location );

		$this->assertSame( $expected_net, $result['net'], 'Price before tax' );
		$this->assertSame( $expected_total, $result['net'] + array_sum( $result['taxes'] ), 'Price paid' );
	}

	/**
	 * Customers for test_split_for_customer().
	 *
	 * @return array
	 */
	public function customer_provider(): array {
		return array(
			'store rate'                         => array( '20', false, true, 832, 999 ),
			'other rate'                         => array( '21', false, true, 832, 1007 ),
			'another 20% rate'                   => array( '20.0', false, true, 832, 999 ),
			'no rate'                            => array( null, false, true, 832, 832 ),
			'exempt'                             => array( '20', true, true, 832, 832 ),
			'other rate, no location adjustment' => array( '21', false, false, 826, 999 ),
			'exempt, no location adjustment'     => array( '21', true, false, 826, 826 ),
			'no rate, no location adjustment'    => array( null, false, false, 999, 999 ),
		);
	}

	/**
	 * @testdox Should split every price at $rate_set into whole parts that add up, each tax rounded half $mode: $_dataName.
	 *
	 * @dataProvider exhaustive_provider
	 *
	 * @param string $rate_set Key of RATE_SETS.
	 * @param string $mode     `up` or `down`.
	 */
	public function test_split_price_for_every_price( string $rate_set, string $mode ): void {
		$this->round_half( $mode );
		$rates    = $this->make_rates( self::RATE_SETS[ $rate_set ] );
		$max      = getenv( 'WC_TAX_SPLIT_MAX' );
		$max      = is_string( $max ) && '' !== $max ? (int) $max : self::DEFAULT_MAX_PRICE;
		$failures = array();

		for ( $price = 1; $price <= $max; $price++ ) {
			if ( 10 <= count( $failures ) ) {
				break;
			}

			$result   = $this->sut->split_price( $price, $rates );
			$expected = $this->get_exact_taxes( $price, self::RATE_SETS[ $rate_set ] );

			if ( $result['net'] + array_sum( $result['taxes'] ) !== $price || $result['net'] < 0 ) {
				$failures[] = "$price: parts " . $result['net'] . ' + ' . implode( ' + ', $result['taxes'] );
				continue;
			}

			foreach ( array_values( $result['taxes'] ) as $index => $tax ) {
				if ( ! $this->is_rounded( $tax, $expected[ $index ], $mode ) ) {
					$failures[] = "$price: rate $index tax $tax, exact {$expected[ $index ][0]}/{$expected[ $index ][1]}";
				}
			}
		}

		$this->assertSame( array(), $failures, "Prices up to $max at $rate_set" );
	}

	/**
	 * Rate sets and rounding modes for the exhaustive test.
	 *
	 * @return array
	 */
	public function exhaustive_provider(): array {
		$cases = array();

		foreach ( array_keys( self::RATE_SETS ) as $rate_set ) {
			foreach ( array( 'up', 'down' ) as $mode ) {
				$cases[ "$rate_set half $mode" ] = array( $rate_set, $mode );
			}
		}

		return $cases;
	}

	/**
	 * Get each rate's exact tax in a price, as a fraction of integers, without WC_Tax.
	 *
	 * Rates are scaled to millionths. A compound rate comes off the price first; the regular rates share the rest in
	 * proportion to their size, as WC_Tax::calc_inclusive_tax() does.
	 *
	 * @param int   $price Price in minor units.
	 * @param array $set   Rate set: percentage and whether the rate is compound.
	 * @return array Numerator and denominator for each rate, in rate order.
	 */
	private function get_exact_taxes( int $price, array $set ): array {
		$scale    = 1000000;
		$compound = 0;
		$regular  = 0;

		foreach ( $set as list( $rate, $is_compound ) ) {
			$scaled = (int) round( (float) $rate * 10000 );

			if ( $is_compound ) {
				$compound += $scaled;
			} else {
				$regular += $scaled;
			}
		}

		$exact = array();

		foreach ( $set as list( $rate, $is_compound ) ) {
			$scaled  = (int) round( (float) $rate * 10000 );
			$exact[] = $is_compound
				? array( $price * $scaled, $scale + $compound )
				: array( $price * $scale * $scaled, ( $scale + $compound ) * ( $scale + $regular ) );
		}

		return $exact;
	}

	/**
	 * Whether a tax is its exact amount rounded half up or half down.
	 *
	 * WC_Tax rounds its taxes to six decimals before they are rounded to whole units, so an amount within a millionth of
	 * a half can round either way. An exact half must round as the mode says.
	 *
	 * @param int    $tax   Rounded tax.
	 * @param array  $exact Exact tax: numerator and denominator.
	 * @param string $mode  `up` or `down`.
	 * @return bool
	 */
	private function is_rounded( int $tax, array $exact, string $mode ): bool {
		list( $numerator, $denominator ) = $exact;

		$whole     = intdiv( $numerator, $denominator );
		$remainder = 2 * ( $numerator - $whole * $denominator );

		if ( $remainder === $denominator ) {
			return ( 'up' === $mode ? $whole + 1 : $whole ) === $tax;
		}

		if ( abs( $remainder - $denominator ) < 0.000002 * $denominator ) {
			return $whole === $tax || $whole + 1 === $tax;
		}

		return ( $remainder > $denominator ? $whole + 1 : $whole ) === $tax;
	}

	/**
	 * Round taxes half up or half down, whatever the store's rounding mode.
	 *
	 * @param string $mode `up` or `down`.
	 */
	private function round_half( string $mode ): void {
		$php_mode = 'up' === $mode ? PHP_ROUND_HALF_UP : PHP_ROUND_HALF_DOWN;

		add_filter(
			'wc_round_tax_total',
			function ( $rounded, $value, $precision ) use ( $php_mode ) {
				unset( $rounded ); // Avoid parameter not used PHPCS errors.
				return NumberUtil::round( $value, $precision, $php_mode ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctionParameters.round_modeFound
			},
			10,
			3
		);
	}

	/**
	 * Make rates in the form WC_Tax::calc_tax() takes them.
	 *
	 * @param array $set   Rate set: percentage and whether the rate is compound.
	 * @param int   $first First rate ID.
	 * @return array
	 */
	private function make_rates( array $set, int $first = 1 ): array {
		$rates = array();

		foreach ( $set as $index => list( $rate, $is_compound ) ) {
			$rates[ $first + $index ] = array(
				'rate'     => (float) $rate,
				'label'    => "Tax $index",
				'shipping' => 'yes',
				'compound' => $is_compound ? 'yes' : 'no',
			);
		}

		return $rates;
	}
}
