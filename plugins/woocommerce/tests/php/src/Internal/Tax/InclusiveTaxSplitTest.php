<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Tax;

use Automattic\WooCommerce\Internal\Tax\InclusiveTaxSplit;
use WC_Unit_Test_Case;

/**
 * Tests for the InclusiveTaxSplit class.
 */
class InclusiveTaxSplitTest extends WC_Unit_Test_Case {

	/**
	 * A 20% tax rate, as `WC_Tax::calc_tax()` takes it.
	 */
	private const VAT = array(
		1 => array(
			'rate'     => 20.0,
			'compound' => 'no',
		),
	);

	/**
	 * @testdox Should round the tax half up and take it off the price, so the parts add up to the price.
	 *
	 * @testWith [9.99, 8.32, 1.67]
	 *           [6.03, 5.02, 1.01]
	 *           [0.99, 0.82, 0.17]
	 *           [9.98, 8.32, 1.66]
	 *           [12.00, 10.00, 2.00]
	 *           [0.00, 0.00, 0.00]
	 *
	 * @param float $price                     Price including 20% tax.
	 * @param float $expected_price_before_tax Expected price before tax.
	 * @param float $expected_tax              Expected tax.
	 */
	public function test_split( float $price, float $expected_price_before_tax, float $expected_tax ): void {
		list( $price_before_tax, $taxes ) = InclusiveTaxSplit::split( $price, self::VAT, 2 );

		$this->assertSame( $expected_tax, $taxes[1], 'The tax should be rounded to the nearest penny, halves up' );
		$this->assertSame( $expected_price_before_tax, $price_before_tax, 'The price before tax should be the price less the rounded tax' );
	}

	/**
	 * @testdox Should split an amount in cents into whole cents.
	 */
	public function test_split_in_cents(): void {
		$this->assertSame( array( 832.0, array( 1 => 167.0 ) ), InclusiveTaxSplit::split( 999.0, self::VAT, 0 ) );
	}

	/**
	 * @testdox Should round each tax on its own when a price includes more than one tax.
	 */
	public function test_split_with_several_tax_rates(): void {
		$two_rates = array(
			1 => array(
				'rate'     => 10.0,
				'compound' => 'no',
			),
			2 => array(
				'rate'     => 10.0,
				'compound' => 'no',
			),
		);
		$compound  = array(
			1 => array(
				'rate'     => 10.0,
				'compound' => 'no',
			),
			2 => array(
				'rate'     => 10.0,
				'compound' => 'yes',
			),
		);

		$this->assertSame(
			array(
				0.04,
				array(
					1 => 0.01,
					2 => 0.01,
				),
			),
			InclusiveTaxSplit::split( 0.06, $two_rates, 2 ),
			'Two taxes of half a penny should each round up, and the price before tax should take the rest'
		);
		$this->assertSame(
			array(
				10.0,
				array(
					1 => 1.0,
					2 => 1.1,
				),
			),
			InclusiveTaxSplit::split( 12.10, $compound, 2 ),
			'A compound tax should be taken out of the price first'
		);
	}

	/**
	 * @testdox Should split a price built from a price before tax and each tax rounded back into those parts.
	 *
	 * @testWith [[20]]
	 *           [[10, 10]]
	 *           [[5, 7, 0.5]]
	 *           [[6.25, 1.75, 1.25, 1]]
	 *           [[4.5, 4.5, 4.49, 4.49, 4.49]]
	 *           [["10c", 5, 7, 0.5]]
	 *
	 * @param array $percentages Tax rates on the price. A "c" marks a compound rate.
	 */
	public function test_split_gives_back_the_parts_of_a_price( array $percentages ): void {
		$rates      = $this->get_rates( $percentages );
		$mismatches = array();

		for ( $price_before_tax = 1.0; $price_before_tax <= 3000; $price_before_tax++ ) {
			$taxes = InclusiveTaxSplit::round_taxes( \WC_Tax::calc_tax( $price_before_tax, $rates, false ), 0 );
			$taxes = array_replace( array_fill_keys( array_keys( $rates ), 0.0 ), $taxes );
			$price = $price_before_tax + array_sum( $taxes );

			if ( array( $price_before_tax, $taxes ) !== InclusiveTaxSplit::split( $price, $rates, 0 ) ) {
				$mismatches[] = $price;
			}
		}

		$this->assertSame( array(), $mismatches, 'Each price should split back into the price before tax and taxes it was built from' );
	}

	/**
	 * @testdox Should split a price with one or two tax rates as it did before, by rounding each tax in it.
	 *
	 * @testWith [[20]]
	 *           [[10, 10]]
	 *           [[9, 9]]
	 *
	 * @param array $percentages Tax rates on the price.
	 */
	public function test_split_with_one_or_two_rates_rounds_each_tax_in_the_price( array $percentages ): void {
		$rates      = $this->get_rates( $percentages );
		$mismatches = array();

		for ( $price = 0.0; $price <= 3000; $price++ ) {
			$taxes = InclusiveTaxSplit::round_taxes( \WC_Tax::calc_tax( $price, $rates, true ), 0 );

			if ( array( $price - array_sum( $taxes ), $taxes ) !== InclusiveTaxSplit::split( $price, $rates, 0 ) ) {
				$mismatches[] = $price;
			}
		}

		$this->assertSame( array(), $mismatches );
	}

	/**
	 * @testdox Should keep the taxes a woocommerce_price_inc_tax_amount filter sets when a price has three or more rates.
	 */
	public function test_split_keeps_taxes_a_filter_set(): void {
		$extra = 0.0;
		add_filter(
			'woocommerce_price_inc_tax_amount',
			function ( $tax, $key ) use ( &$extra ) {
				if ( 1 === $key ) {
					return 0;
				}
				return 2 === $key ? $tax * 2 + $extra : $tax;
			},
			10,
			2
		);
		$rates = $this->get_rates( array( 10, 10, 10 ) );

		$this->assertSame(
			array(
				100.0,
				array(
					1 => 0.0,
					2 => 20.0,
					3 => 10.0,
				),
			),
			InclusiveTaxSplit::split( 130.0, $rates, 0 ),
			'Filtered taxes that add up to the same'
		);

		$extra = 0.01;

		$this->assertSame(
			array(
				99.99,
				array(
					1 => 0.0,
					2 => 20.01,
					3 => 10.0,
				),
			),
			InclusiveTaxSplit::split( 130.0, $rates, 2 ),
			'Filtered taxes that add up to more'
		);
	}

	/**
	 * @testdox Should split a price into parts that add up to it when a woocommerce_calc_tax filter drops a rate from exclusive taxes.
	 */
	public function test_split_adds_up_when_a_filter_drops_an_exclusive_tax(): void {
		add_filter(
			'woocommerce_calc_tax',
			function ( $taxes, $price, $rates, $price_includes_tax ) {
				unset( $price, $rates );
				if ( ! $price_includes_tax ) {
					unset( $taxes[3] );
				}
				return $taxes;
			},
			10,
			4
		);

		list( $price_before_tax, $taxes ) = InclusiveTaxSplit::split( 13.0, $this->get_rates( array( 10, 10, 10 ) ), 0 );

		$this->assertSame( 13.0, $price_before_tax + array_sum( $taxes ) );
	}

	/**
	 * Get tax rates, as `WC_Tax::calc_tax()` takes them.
	 *
	 * @param array $percentages Rate percentages. A "c" marks a compound rate.
	 * @return array
	 */
	private function get_rates( array $percentages ): array {
		$rates = array();

		foreach ( array_values( $percentages ) as $index => $percentage ) {
			$rates[ $index + 1 ] = array(
				'rate'     => (float) $percentage,
				'compound' => str_ends_with( (string) $percentage, 'c' ) ? 'yes' : 'no',
			);
		}

		return $rates;
	}

	/**
	 * @testdox Should let the wc_round_tax_total filter round the tax, and still add up to the price.
	 */
	public function test_split_runs_the_tax_rounding_filter(): void {
		add_filter(
			'wc_round_tax_total',
			function ( $rounded, $tax, $decimals ) {
				return round( (float) $tax, (int) $decimals, PHP_ROUND_HALF_DOWN );
			},
			10,
			3
		);

		$this->assertSame( array( 8.33, array( 1 => 1.66 ) ), InclusiveTaxSplit::split( 9.99, self::VAT, 2 ) );
	}
}
