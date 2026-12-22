<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Tax;

use Automattic\WooCommerce\Utilities\NumberUtil;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Splits a line price into its price before tax and its taxes, in minor units (pennies).
 *
 * Each tax is rounded on its own with wc_round_tax_total(), and the price before tax is the line price less those rounded
 * taxes, so the parts always add up to the line price. The tax filters run once per call, in WC_Tax::calc_tax() and
 * wc_round_tax_total().
 *
 * @since 11.5.0
 */
class LineTaxCalculator {

	/**
	 * Convert per-line shipping taxes to minor units without applying the tax rounding filter.
	 *
	 * @param array $taxes Shipping taxes in major units keyed by rate ID.
	 * @return array<int|string, float>
	 */
	public function shipping_taxes_in_minor_units( array $taxes ): array {
		foreach ( $taxes as $rate_id => $tax ) {
			// Orders normalize in major units. Scaling first can move a value across a half-cent boundary.
			$taxes[ $rate_id ] = wc_add_number_precision( NumberUtil::normalize( $tax ), false );
		}
		return $taxes;
	}

	/**
	 * Get the per-line shipping tax for display, rounding each rate as the cart does.
	 *
	 * @param array $taxes Shipping taxes in major units keyed by rate ID.
	 * @return float Shipping tax in major units.
	 */
	public function rounded_shipping_tax_total( array $taxes ): float {
		$total = 0.0;
		foreach ( $this->shipping_taxes_in_minor_units( $taxes ) as $tax ) {
			$rounded = wc_round_tax_total( $tax, 0 );
			$total  += wc_remove_number_precision( is_numeric( $rounded ) ? (float) $rounded : NumberUtil::round( $tax, 0, wc_get_tax_rounding_mode() ) );
		}
		return $total;
	}

	/**
	 * Split a line price that includes tax.
	 *
	 * For £9.99 at 20%, rounded half up: £8.32 + £1.67.
	 *
	 * @param float $price Line price including tax, in minor units. Rounded to a whole unit unless `$round` is false.
	 * @param array $rates Tax rates in the price, as WC_Tax::calc_tax() takes them.
	 * @param bool  $round Whether to round the taxes to whole units. Pass false when tax is rounded at subtotal level.
	 * @return array{net: int|float, taxes: array<int|string, int|float>} Price before tax, and the taxes keyed by rate ID.
	 */
	public function split_price( float $price, array $rates, bool $round = true ): array {
		$price = $round ? (int) round( $price ) : $price;
		$taxes = $this->round_taxes( WC_Tax::calc_tax( $price, $rates, true ), $round );

		return array(
			'net'   => $price - array_sum( $taxes ),
			'taxes' => $taxes,
		);
	}

	/**
	 * Add taxes to a line price before tax.
	 *
	 * @param float $net   Line price before tax, in minor units.
	 * @param array $rates Tax rates to add, as WC_Tax::calc_tax() takes them.
	 * @param bool  $round Whether to round the taxes to whole units.
	 * @return array{net: int|float, taxes: array<int|string, int|float>} Price before tax, and the taxes keyed by rate ID.
	 */
	public function add_taxes( float $net, array $rates, bool $round = true ): array {
		$net = $round ? (int) round( $net ) : $net;

		return array(
			'net'   => $net,
			'taxes' => $this->round_taxes( WC_Tax::calc_tax( $net, $rates, false ), $round ),
		);
	}

	/**
	 * Get what a customer pays for a line price that the merchant entered including the store's base taxes.
	 *
	 * - A customer at the store's rates, or any customer when prices don't change by location, pays the entered price,
	 *   split at their own rates. Rates count as the store's when their percentages and compound flags match in order,
	 *   whatever their IDs: a customer at another 20% rate pays the entered price too.
	 * - A customer at other rates pays the store's price before tax plus their own taxes. The parts are kept as they are,
	 *   not split again: with three or more rates, a second split can come back one unit different.
	 * - A VAT-exempt customer pays the store's price before tax. When prices don't change by location, they pay the
	 *   entered price less their own taxes instead (see issue #20911).
	 *
	 * @param float $price               Entered line price, including the store's base taxes, in minor units.
	 * @param array $base_rates          The store's base rates for the product's tax class.
	 * @param array $customer_rates      The customer's rates for the product's tax class.
	 * @param bool  $is_exempt           Whether the customer is VAT exempt.
	 * @param bool  $adjust_for_location Whether prices change with the customer's location
	 *                                   (`woocommerce_adjust_non_base_location_prices`).
	 * @param bool  $round               Whether to round the taxes to whole units.
	 * @return array{net: int|float, taxes: array<int|string, int|float>} Price before tax, and the taxes keyed by rate ID.
	 */
	public function split_for_customer( float $price, array $base_rates, array $customer_rates, bool $is_exempt, bool $adjust_for_location, bool $round = true ): array {
		if ( ! $adjust_for_location ) {
			$split = $this->split_price( $price, $customer_rates, $round );

			return $is_exempt ? $this->without_taxes( $split['net'] ) : $split;
		}

		if ( ! $is_exempt && $this->are_same_rates( $customer_rates, $base_rates ) ) {
			return $this->split_price( $price, $customer_rates, $round );
		}

		$net = $this->split_price( $price, $base_rates, $round )['net'];

		return $is_exempt ? $this->without_taxes( $net ) : $this->add_taxes( $net, $customer_rates, $round );
	}

	/**
	 * Whether two sets of rates charge the same: the same percentages and compound flags, in the same order.
	 *
	 * @param array $rates Rates, as WC_Tax::calc_tax() takes them.
	 * @param array $other Other rates.
	 * @return bool
	 */
	public function are_same_rates( array $rates, array $other ): bool {
		$values = static fn( array $set ) => array_map(
			static fn( $rate ) => array( (float) ( $rate['rate'] ?? 0 ), 'yes' === ( $rate['compound'] ?? 'no' ) ),
			array_values( $set )
		);

		return $values( $rates ) === $values( $other );
	}

	/**
	 * Share a whole amount in proportion to weights. The units left after rounding down go to the largest remainders, so
	 * the shares add up to the amount.
	 *
	 * Used to share a line's discounted tax between the coupons that discount it.
	 *
	 * @param int   $amount  Amount to share, in minor units.
	 * @param array $weights Weights, keyed by anything.
	 * @return int[] Shares, with the same keys.
	 */
	public function share( int $amount, array $weights ): array {
		$total = array_sum( array_map( 'floatval', $weights ) );

		if ( ! $total ) {
			return array_map( '__return_zero', $weights );
		}

		$shares     = array();
		$remainders = array();

		foreach ( $weights as $key => $weight ) {
			$exact              = $amount * (float) $weight / $total;
			$shares[ $key ]     = (int) floor( $exact );
			$remainders[ $key ] = $exact - $shares[ $key ];
		}

		arsort( $remainders );

		foreach ( array_slice( array_keys( $remainders ), 0, $amount - array_sum( $shares ) ) as $key ) {
			++$shares[ $key ];
		}

		return $shares;
	}

	/**
	 * Get the parts of a line with no tax.
	 *
	 * @param int|float $net Line price before tax, in minor units.
	 * @return array{net: int|float, taxes: array<int|string, int|float>}
	 */
	private function without_taxes( $net ): array {
		return array(
			'net'   => $net,
			'taxes' => array(),
		);
	}

	/**
	 * Round each tax to a whole minor unit with the store's tax rounding.
	 *
	 * @param mixed $taxes Taxes in minor units keyed by rate ID, as WC_Tax::calc_tax() and its filter return them.
	 * @param bool  $round Whether to round them. If not, they are only cast to numbers.
	 * @return array<int|string, int|float>
	 */
	private function round_taxes( $taxes, bool $round ): array {
		if ( ! $round ) {
			return array_map( 'floatval', (array) $taxes );
		}

		$rounded = array();

		foreach ( (array) $taxes as $rate_id => $tax ) {
			$tax   = (float) $tax;
			$value = wc_round_tax_total( $tax, 0 );

			// A wc_round_tax_total callback can return anything, so fall back to the store's own rounding.
			$rounded[ $rate_id ] = is_numeric( $value )
				? (int) round( (float) $value )
				: (int) NumberUtil::round( $tax, 0, wc_get_tax_rounding_mode() ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctionParameters.round_modeFound
		}

		return $rounded;
	}
}
