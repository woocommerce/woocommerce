<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Tax;

use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Utilities\ArrayUtil;
use Automattic\WooCommerce\Utilities\NumberUtil;
use WC_Customer;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Splits prices that include tax into a price before tax and taxes in whole minor units.
 *
 * A price including tax is what the customer pays, so it stays as it is. Each tax in it is rounded with
 * `wc_round_tax_total()`, half up by default, and the price before tax is the price less those taxes: £9.99 with 20% tax
 * is £1.67 tax (£1.665 rounded) and £8.32 before tax. The parts add up to the price however they are rounded later.
 *
 * A customer at another tax rate pays the price before tax plus their own tax; one at the same rate pays the price.
 *
 * @internal
 * @since 11.5.0
 */
final class InclusiveTaxSplit {

	/**
	 * Meta key for the prices including tax an order line was split from. See `get_line_split()`.
	 */
	const SPLIT_META_KEY = '_line_tax_split';

	/**
	 * Round a tax with `wc_round_tax_total()`, after rounding it to the rounding precision so float noise can't decide a
	 * half (1.665 calculated as 1.66499999… still rounds to 1.67).
	 *
	 * @param float|string $tax      Unrounded tax.
	 * @param int          $decimals Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return float
	 */
	private static function round_tax( $tax, int $decimals ): float {
		return (float) wc_round_tax_total( NumberUtil::round( $tax, wc_get_rounding_precision() ), $decimals );
	}

	/**
	 * Round each tax in a set of taxes.
	 *
	 * @param array $taxes    Unrounded taxes keyed by tax rate ID.
	 * @param int   $decimals Decimals to round to: the price decimals, or 0 for amounts in cents.
	 * @return array
	 */
	public static function round_taxes( array $taxes, int $decimals ): array {
		foreach ( $taxes as $rate_id => $tax ) {
			$taxes[ $rate_id ] = self::round_tax( $tax, $decimals );
		}

		return $taxes;
	}

	/**
	 * Get the price a customer at other tax rates pays for a price that includes the store's tax.
	 *
	 * A customer at the same rates pays the price. Otherwise they pay its price before tax plus their own taxes, rounded:
	 * £9.99 with 20% tax is £8.32 + £1.75 at 21%, or £8.32 with no tax.
	 *
	 * @param float $price      Price including tax, rounded to the decimals.
	 * @param array $base_rates Tax rates in the price, as `WC_Tax::calc_tax()` takes them.
	 * @param array $rates      The customer's tax rates. Empty if they pay no tax.
	 * @param int   $decimals   Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return float
	 */
	public static function get_price_for_rates( float $price, array $base_rates, array $rates, int $decimals ): float {
		if ( self::are_same_rates( $base_rates, $rates ) ) {
			return $price;
		}

		list( $price_before_tax, $taxes ) = self::split_for_rates( $price, $base_rates, $rates, $decimals );

		return $price_before_tax + array_sum( $taxes );
	}

	/**
	 * Split a price that includes tax for a customer: at the same rates it is split as it is, otherwise its price before
	 * tax gets the customer's own rounded taxes. See `get_price_for_rates()`.
	 *
	 * @param float $price      Price including tax, rounded to the decimals.
	 * @param array $base_rates Tax rates in the price, as `WC_Tax::calc_tax()` takes them.
	 * @param array $rates      The customer's tax rates. Empty if they pay no tax.
	 * @param int   $decimals   Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return array The price before tax, and the taxes keyed by tax rate ID.
	 */
	private static function split_for_rates( float $price, array $base_rates, array $rates, int $decimals ): array {
		if ( self::are_same_rates( $base_rates, $rates ) ) {
			return self::split( $price, $rates, $decimals );
		}

		$price_before_tax = self::split( $price, $base_rates, $decimals )[0];

		return array( $price_before_tax, self::get_exclusive_taxes( $price_before_tax, $rates, $decimals ) );
	}

	/**
	 * Get the rounded taxes on a price before tax.
	 *
	 * @param float $price_before_tax Price before tax.
	 * @param array $rates            Tax rates, as `WC_Tax::calc_tax()` takes them.
	 * @param int   $decimals         Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return array Taxes keyed by tax rate ID.
	 */
	private static function get_exclusive_taxes( float $price_before_tax, array $rates, int $decimals ): array {
		return self::round_taxes( (array) WC_Tax::calc_tax( $price_before_tax, $rates, false ), $decimals );
	}

	/**
	 * Split a price that includes tax.
	 *
	 * With three or more rates, a price built as a price before tax plus each tax rounded (see `get_price_for_rates()`)
	 * can split back with taxes a unit or more out. So step from the plain split's price before tax towards the price,
	 * and use the price before tax whose taxes add back up to it, if there is one.
	 *
	 * @param float $price     Price including tax, rounded to the decimals.
	 * @param array $tax_rates Tax rates in the price, as `WC_Tax::calc_tax()` takes them.
	 * @param int   $decimals  Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return array The price before tax, and the taxes keyed by tax rate ID.
	 */
	public static function split( float $price, array $tax_rates, int $decimals ): array {
		$taxes            = self::round_taxes( (array) WC_Tax::calc_tax( $price, $tax_rates, true ), $decimals );
		$price_before_tax = NumberUtil::round( $price - array_sum( $taxes ), $decimals );
		$rate_count       = count( $tax_rates );

		if ( $rate_count < 3 ) {
			return array( $price_before_tax, $taxes );
		}

		$candidate = $price_before_tax;
		$direction = 0.0;

		for ( $steps = 0; $steps <= $rate_count; $steps++ ) {
			// Exclusive taxes list compound rates last, so keep the order the rates came in.
			$candidate_taxes = array_replace( $taxes, self::get_exclusive_taxes( $candidate, $tax_rates, $decimals ) );
			$total           = NumberUtil::round( $candidate + array_sum( $candidate_taxes ), $decimals );

			if ( self::is_same_amount( $total, $price ) ) {
				// When the plain split's price before tax adds up, keep its taxes: a filter may have set them.
				return 0.0 === $direction ? array( $price_before_tax, $taxes ) : array( $candidate, $candidate_taxes );
			}

			$step = ( $total > $price ? -1.0 : 1.0 ) / pow( 10, $decimals );

			// Stepping back means no price before tax adds up to the price.
			if ( 0.0 !== $direction && $step !== $direction ) {
				break;
			}

			$direction = $step;
			$candidate = NumberUtil::round( $candidate + $step, $decimals );
		}

		return array( $price_before_tax, $taxes );
	}

	/**
	 * Get a product's price for a quantity, rounded once to the price decimals.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $args    Optional quantity and price, as `wc_get_price_excluding_tax()` takes them.
	 * @return array The price and the quantity.
	 */
	private static function get_product_line_price( WC_Product $product, array $args ): array {
		$price = '' !== ( $args['price'] ?? '' ) ? max( 0.0, (float) $args['price'] ) : (float) $product->get_price();
		$qty   = '' !== ( $args['qty'] ?? '' ) ? max( 0.0, (float) $args['qty'] ) : 1;

		return array( NumberUtil::round_amount( $price * $qty, wc_get_price_decimals() ), $qty );
	}

	/**
	 * Get the amounts for a new order line from a product, as the order charges them: £9.99 with 20% tax is £8.32 + £1.67,
	 * and a customer at other rates pays the price before tax plus their own taxes (see `get_price_for_rates()`). When the
	 * caller sets the line's amounts itself, the props hold the exact price before tax (£8.325) and no taxes.
	 *
	 * @param WC_Product $product     Product.
	 * @param array      $args        Optional quantity, price, order, and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @param bool       $amounts_set Whether the caller sets the line's subtotal, total or taxes itself.
	 * @return array Line props for `set_props()`: `subtotal` and `total`, and `taxes` and `tax_split` unless the caller sets
	 *               the amounts.
	 */
	public static function get_order_line_props( WC_Product $product, array $args = array(), bool $amounts_set = false ): array {
		$price_before_tax = wc_get_container()->get( LegacyProxy::class )->call_function( 'wc_get_price_excluding_tax', $product, $args + array( 'round_tax' => ! $amounts_set ) );
		$props            = array(
			'subtotal' => $price_before_tax,
			'total'    => $price_before_tax,
		);

		if ( $amounts_set ) {
			return $props;
		}

		list( $price, $qty ) = self::get_product_line_price( $product, $args );

		if ( empty( $qty ) || ! $product->is_taxable() || ! wc_prices_include_tax() || self::round_at_subtotal() ) {
			return $props + array(
				'taxes' => array(
					'total'    => array(),
					'subtotal' => array(),
				),
			);
		}

		$decimals      = wc_get_price_decimals();
		$product_rates = self::get_product_tax_rates( $product, $args );
		$order_rates   = self::get_order_tax_rates( $product, $args ) ?? $product_rates;

		list( $split_price_before_tax, $taxes ) = self::split_for_rates( $price, $product_rates, $order_rates, $decimals );

		// A `woocommerce_get_price_excluding_tax` filter changed the price before tax: keep it, and let the order tax it.
		if ( ! self::is_same_amount( (float) $price_before_tax, $split_price_before_tax ) ) {
			return $props;
		}

		$props['taxes'] = array(
			'total'    => $taxes,
			'subtotal' => $taxes,
		);

		// Record the split, and the entered price when the order charges other rates (or none), so it can be charged again.
		if ( $taxes || $product_rates ) {
			$line_price         = NumberUtil::round( (float) $price_before_tax + array_sum( $taxes ), $decimals );
			$entered            = array( $price, $product_rates );
			$props['tax_split'] = self::get_split_meta(
				array(
					'subtotal' => $line_price,
					'total'    => $line_price,
				),
				$order_rates,
				(float) $qty,
				array(
					'subtotal' => $entered,
					'total'    => $entered,
				)
			);
		}

		return $props;
	}

	/**
	 * Get the tax rates an order charges on a product, as it finds them when it calculates taxes.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $args    Optional order and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @return array|null Tax rates as `WC_Tax::calc_tax()` takes them, empty if the order is exempt from VAT. Null without
	 *                    an order, or when prices aren't adjusted for location: the rates in the product's price apply then.
	 */
	private static function get_order_tax_rates( WC_Product $product, array $args ): ?array {
		$order = ArrayUtil::get_value_or_default( $args, 'order' );

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		/** This filter is documented in includes/abstracts/abstract-wc-order.php */
		if ( apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
			return array();
		}

		if ( ! self::adjusts_non_base_location_prices() ) {
			return null;
		}

		$location = $order->get_taxable_location( ! empty( $args['tax_location']['country'] ) ? $args['tax_location'] : array() );

		return (array) wc_get_container()->get( LegacyProxy::class )->call_static(
			WC_Tax::class,
			'find_rates',
			array(
				'country'   => $location['country'] ?? '',
				'state'     => $location['state'] ?? '',
				'postcode'  => $location['postcode'] ?? '',
				'city'      => $location['city'] ?? '',
				'tax_class' => $product->get_tax_class(),
			)
		);
	}

	/**
	 * Get the tax rates in a product's price that includes tax: the store's base rates, or the rates where the customer or
	 * order is when prices are not adjusted for location.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $args    Optional order and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @return array Tax rates as `WC_Tax::calc_tax()` takes them.
	 */
	public static function get_product_tax_rates( WC_Product $product, array $args = array() ): array {
		$legacy      = wc_get_container()->get( LegacyProxy::class );
		$order       = ArrayUtil::get_value_or_default( $args, 'order' );
		$customer_id = $order ? $order->get_customer_id() : 0;
		$tax_rates   = false;

		if ( self::adjusts_non_base_location_prices() ) {
			$tax_rates = $legacy->call_static( WC_Tax::class, 'get_base_tax_rates', $product->get_tax_class( 'unfiltered' ) );
		} elseif ( $customer_id && empty( $args['tax_location']['country'] ) ) {
			$customer  = $legacy->get_instance_of( WC_Customer::class, $customer_id );
			$tax_rates = $legacy->call_static( WC_Tax::class, 'get_rates', $product->get_tax_class(), $customer );
		} elseif ( is_object( $order ) && method_exists( $order, 'get_taxable_location' ) ) {
			$tax_location = $order->get_taxable_location( ! empty( $args['tax_location']['country'] ) ? $args['tax_location'] : array() );
			if ( is_array( $tax_location ) && isset( $tax_location['country'] ) ) {
				if ( $customer_id ) {
					$customer  = $legacy->get_instance_of( WC_Customer::class, $customer_id );
					$tax_rates = $legacy->call_static(
						WC_Tax::class,
						'get_rates_from_location',
						$product->get_tax_class(),
						array( $tax_location['country'], $tax_location['state'] ?? '', $tax_location['postcode'] ?? '', $tax_location['city'] ?? '' ),
						$customer
					);
				} else {
					$tax_rates = $legacy->call_static(
						WC_Tax::class,
						'find_rates',
						array(
							'country'   => $tax_location['country'],
							'state'     => $tax_location['state'] ?? '',
							'postcode'  => $tax_location['postcode'] ?? '',
							'city'      => $tax_location['city'] ?? '',
							'tax_class' => $product->get_tax_class(),
						)
					);
				}
			}
		}

		// Fallback if no tax rates were determined.
		if ( false === $tax_rates ) {
			$tax_rates = $legacy->call_static( WC_Tax::class, 'get_rates', $product->get_tax_class(), null );
		}

		return (array) $tax_rates;
	}

	/**
	 * Get the price a price before tax and its taxes add up to, if it is a whole price in the decimals.
	 *
	 * @param float $price_before_tax Price before tax.
	 * @param array $taxes            Taxes keyed by tax rate ID.
	 * @param int   $decimals         Price decimals.
	 * @return float|null The price, or null if it has more decimals.
	 */
	private static function get_whole_price( float $price_before_tax, array $taxes, int $decimals ): ?float {
		$price   = $price_before_tax + NumberUtil::array_sum( $taxes );
		$rounded = NumberUtil::round( $price, $decimals );

		return self::is_same_amount( $price, $rounded ) ? $rounded : null;
	}

	/**
	 * Get the price a line stored before prices were split was charged: its unrounded amounts add up to it (£8.325 + £1.665
	 * is £9.99). A line with a whole price before tax was charged that price plus its rounded taxes, so it has none.
	 *
	 * @param float $price_before_tax Line price before tax.
	 * @param array $taxes            Line taxes keyed by tax rate ID.
	 * @param int   $decimals         Price decimals.
	 * @return float|null
	 */
	public static function get_unsplit_line_price( float $price_before_tax, array $taxes, int $decimals ): ?float {
		if ( ! $taxes || null !== self::get_whole_price( $price_before_tax, array(), $decimals ) ) {
			return null;
		}

		return self::get_whole_price( $price_before_tax, $taxes, $decimals );
	}

	/**
	 * Get the value of the meta that records the prices including tax an order line was split from. See `get_line_split()`.
	 *
	 * @param array $prices   Prices including tax keyed by `subtotal` and `total`.
	 * @param array $rates    Tax rates the prices were split at, as `WC_Tax::calc_tax()` takes them.
	 * @param float $quantity Line quantity.
	 * @param array $entered  Optional entered price and the tax rates in it, keyed like `$prices`, for a price charged at
	 *                        other rates: £9.99 with 20% tax charged as £10.07 at 21%.
	 * @return array The price, rates and quantity of each field, and the entered price and rates if they differ.
	 */
	private static function get_split_meta( array $prices, array $rates, float $quantity, array $entered = array() ): array {
		$rates = self::normalise_rates( $rates );
		$meta  = array();

		foreach ( $prices as $field => $price ) {
			$meta[ $field ] = array(
				'price'    => wc_format_decimal( $price ),
				'rates'    => $rates,
				'quantity' => $quantity,
			);

			if ( isset( $entered[ $field ] ) ) {
				list( $entered_price, $entered_rates ) = $entered[ $field ];
				$entered_rates                         = self::normalise_rates( (array) $entered_rates );

				if ( ! self::is_same_amount( (float) $entered_price, (float) $price ) || $entered_rates !== $rates ) {
					$meta[ $field ]['entered'] = array(
						'price' => wc_format_decimal( $entered_price ),
						'rates' => $entered_rates,
					);
				}
			}
		}

		return $meta;
	}

	/**
	 * Get the price including tax an order line's subtotal or total was split from, and the tax rates it was split at.
	 *
	 * They only count while the line's price before tax and taxes still add up to the price, scaled by any change in
	 * quantity. Amounts edited by hand or set by other code are a price before tax.
	 *
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param string                $field `subtotal` or `total`.
	 * @return array|null The price and tax rates, and the entered price and the tax rates in it (the same unless the line is
	 *                    charged at other rates), or null if the line has no split that still adds up.
	 */
	private static function get_line_split( WC_Order_Item_Product $item, string $field ): ?array {
		$meta     = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$split    = is_array( $meta ) && isset( $meta[ $field ] ) && is_array( $meta[ $field ] ) ? $meta[ $field ] : array();
		$quantity = (float) $item->get_quantity();

		if ( ! isset( $split['price'], $split['rates'], $split['quantity'] ) || ! $quantity || ! (float) $split['quantity'] ) {
			return null;
		}

		$decimals = wc_get_price_decimals();
		$scale    = static fn( $price ) => NumberUtil::round_amount( (float) $price * $quantity / (float) $split['quantity'], $decimals );
		$price    = $scale( $split['price'] );
		$stored   = self::get_line_amount( $item, $field ) + NumberUtil::array_sum( self::get_line_taxes( $item, $field ) );

		if ( ! self::is_same_amount( $stored, $price ) ) {
			return null;
		}

		$entered = isset( $split['entered']['price'], $split['entered']['rates'] ) ? $split['entered'] : $split;

		return array( $price, (array) $split['rates'], $scale( $entered['price'] ), (array) $entered['rates'] );
	}

	/**
	 * Record the prices including tax an order line was split from.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param array                 $prices  Prices including tax keyed by `subtotal` and `total`. A null price drops the field.
	 * @param array                 $rates   Tax rates the prices were split at.
	 * @param array                 $entered Optional entered price and the tax rates in it, keyed like `$prices`, for a price
	 *                                       charged at other rates. See `get_split_meta()`.
	 */
	public static function set_line_split( WC_Order_Item_Product $item, array $prices, array $rates, array $entered = array() ): void {
		$meta  = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$meta  = array_diff_key( is_array( $meta ) ? $meta : array(), $prices );
		$meta += self::get_split_meta( array_filter( $prices, static fn( $price ) => null !== $price ), $rates, (float) $item->get_quantity(), $entered );

		if ( isset( $meta['subtotal'] ) || isset( $meta['total'] ) ) {
			$item->update_meta_data( self::SPLIT_META_KEY, $meta );
		} else {
			$item->delete_meta_data( self::SPLIT_META_KEY );
		}
	}

	/**
	 * Record the split of an order line that holds a split price, such as a line from the cart: its price before tax plus
	 * its taxes is a whole price whose taxes, at the line's tax rates, are the line's taxes.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param array|null            $tax_rates Tax rates the line was taxed at, such as the cart's. Null to use the rates set
	 *                                         up for the line's tax rate IDs.
	 * @param array|null            $entered   Optional entered price for the line's quantity and the tax rates in it, such as
	 *                                         the product's price at the store's rates. It is recorded where the line is that
	 *                                         price charged at the line's rates, or without tax.
	 */
	private static function record_line_split( WC_Order_Item_Product $item, ?array $tax_rates = null, ?array $entered = null ): void {
		if ( self::round_at_subtotal() ) {
			return;
		}

		$decimals      = wc_get_price_decimals();
		$prices        = array();
		$field_rates   = array();
		$field_entered = array();
		$split_rates   = array();

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			$taxes = self::get_line_taxes( $item, $field );
			$rates = $taxes ? ( $tax_rates ?? self::get_tax_rates_by_id( array_keys( $taxes ) ) ) : array();

			if ( $taxes && ! $rates ) {
				continue;
			}

			$price = self::get_whole_price( self::get_line_amount( $item, $field ), $taxes, $decimals );

			if ( null === $price || array_map( 'floatval', self::split( $price, $rates, $decimals )[1] ) !== array_map( 'floatval', $taxes ) ) {
				continue;
			}

			$is_entered = null !== $entered && self::is_same_amount( self::get_price_for_rates( (float) $entered[0], (array) $entered[1], $rates, $decimals ), $price );

			// A line without taxes only holds a split of an entered price, such as one a VAT-exempt customer paid without its tax.
			if ( ! $taxes && ! $is_entered ) {
				continue;
			}

			$prices[ $field ]      = $price;
			$field_rates[ $field ] = $rates;
			$split_rates           = $rates;

			if ( $is_entered ) {
				$field_entered[ $field ] = $entered;
			}
		}

		if ( $prices && self::have_same_rate_ids( $field_rates ) ) {
			self::set_line_split( $item, $prices, $split_rates, $field_entered );
		}
	}

	/**
	 * Get the tax rates set up for tax rate IDs.
	 *
	 * @param array $rate_ids Tax rate IDs, in the order the taxes were worked out.
	 * @return array Tax rates as `WC_Tax::calc_tax()` takes them, or an empty array if a rate no longer exists.
	 */
	private static function get_tax_rates_by_id( array $rate_ids ): array {
		$rates = array();

		foreach ( $rate_ids as $rate_id ) {
			$rate = WC_Tax::_get_tax_rate( $rate_id );

			if ( ! is_array( $rate ) || ! $rate ) {
				return array();
			}

			$rates[ $rate_id ] = array(
				'rate'     => $rate['tax_rate'],
				'compound' => $rate['tax_rate_compound'] ? 'yes' : 'no',
			);
		}

		return self::normalise_rates( $rates );
	}

	/**
	 * Get the price including tax an order line's taxes are worked out from: its price before tax plus its taxes, from
	 * `get_line_amounts()`.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param string                $field     Amount to get the price for: `subtotal` or `total`.
	 * @param array                 $tax_rates Tax rates to apply, as `WC_Tax::calc_tax()` takes them.
	 * @return float|null The price, or null for a line that keeps its amounts.
	 */
	public static function get_line_price( WC_Order_Item_Product $item, string $field, array $tax_rates ): ?float {
		$amounts = self::get_line_amounts( $item, $field, $tax_rates );

		return null === $amounts ? null : NumberUtil::round( $amounts[0] + NumberUtil::array_sum( $amounts[1] ), wc_get_rounding_precision() );
	}

	/**
	 * Work out an order line's price before tax and taxes at the tax rates to apply.
	 *
	 * A split line (see `get_line_split()`) is charged its entered price like the cart charges it at the current rates, and
	 * split again, so an order moved to other rates and back charges the entered price again. A whole price before tax, such
	 * as a typed one, is kept and taxed. A price before tax with more decimals gets its taxes added, rounded once and split.
	 * An old line whose amounts aren't a whole price keeps them.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param string                $field     Amounts to work out: `subtotal` or `total`.
	 * @param array                 $tax_rates Tax rates to apply, as `WC_Tax::calc_tax()` takes them.
	 * @return array|null The price before tax, the taxes keyed by tax rate ID, the price including tax they were split from
	 *                    (null if they weren't), and the entered price with the tax rates in it to keep recording (null for
	 *                    none). Null for a line that keeps its amounts.
	 */
	public static function get_line_amounts( WC_Order_Item_Product $item, string $field, array $tax_rates ): ?array {
		$order = $item->get_order();

		if ( ! $order instanceof WC_Order || ! $order->get_prices_include_tax() ) {
			return null;
		}

		$decimals          = wc_get_price_decimals();
		$round_at_subtotal = self::round_at_subtotal();
		$split             = self::get_line_split( $item, $field );

		if ( null !== $split ) {
			list( , , $entered_price, $entered_rates ) = $split;

			// When tax is rounded at subtotal level, a line taxed at other rates is worked out as before.
			if ( $round_at_subtotal && ! self::are_same_rates( $entered_rates, $tax_rates ) ) {
				return null;
			}

			$price = self::adjusts_non_base_location_prices() ? self::get_price_for_rates( $entered_price, $entered_rates, $tax_rates, $decimals ) : $entered_price;

			if ( $round_at_subtotal ) {
				$taxes = (array) WC_Tax::calc_tax( $price, $tax_rates, true );

				return array( NumberUtil::round( $price - array_sum( $taxes ), wc_get_rounding_precision() ), $taxes, null, null );
			}

			return array_merge( self::split( $price, $tax_rates, $decimals ), array( $price, array( $entered_price, $entered_rates ) ) );
		}

		if ( $round_at_subtotal ) {
			return null;
		}

		$price_before_tax = self::get_line_amount( $item, $field );
		$stored_taxes     = self::get_line_taxes( $item, $field );
		$taxes            = (array) WC_Tax::calc_tax( $price_before_tax, $tax_rates, false );

		if ( null !== self::get_whole_price( $price_before_tax, array(), $decimals ) ) {
			return array( $price_before_tax, self::round_taxes( $taxes, $decimals ), null, null );
		}

		if ( $stored_taxes && null === self::get_whole_price( $price_before_tax, $stored_taxes, $decimals ) ) {
			return null;
		}

		$price = NumberUtil::round_amount( $price_before_tax + array_sum( $taxes ), $decimals );

		return array_merge( self::split( $price, $tax_rates, $decimals ), array( $price, null ) );
	}

	/**
	 * Split an order line again where its amounts no longer match its split: a line stored before prices were split whose
	 * amounts add up to a whole price (£8.325 + £1.665 becomes £8.32 + £1.67), and a split line whose quantity changed on
	 * the order screen, whose amounts add up to its price but are not its split (two at £9.99 posted as £16.64 + £3.34
	 * becomes £16.65 + £3.33). Amounts edited by hand at the same quantity are kept.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function refresh_line( WC_Order_Item_Product $item ): void {
		if ( ! self::splits_line_prices( $item ) ) {
			return;
		}

		$decimals    = wc_get_price_decimals();
		$meta        = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$prices      = array();
		$field_rates = array();
		$split_rates = array();
		$entered     = array();

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			$split = self::get_line_split( $item, $field );

			if ( null !== $split ) {
				// Only after a change in quantity: amounts edited by hand at the same quantity are kept.
				if ( (float) $meta[ $field ]['quantity'] !== (float) $item->get_quantity() ) {
					list( $prices[ $field ], $split_rates, $entered_price, $entered_rates ) = $split;
					$field_rates[ $field ] = $split_rates;
					$entered[ $field ]     = array( $entered_price, $entered_rates );
				}
				continue;
			}

			if ( isset( $meta[ $field ] ) ) {
				continue;
			}

			$price_before_tax = self::get_line_amount( $item, $field );
			$taxes            = self::get_line_taxes( $item, $field );
			$price            = self::get_unsplit_line_price( $price_before_tax, $taxes, $decimals );
			$rates            = null !== $price ? self::get_tax_rates_by_id( array_keys( $taxes ) ) : array();

			// Only a line whose taxes are the unrounded taxes in its price, at the rates it was taxed at.
			if ( $rates && self::is_same_amount( NumberUtil::array_sum( $taxes ), array_sum( (array) WC_Tax::calc_tax( $price, $rates, true ) ) ) ) {
				$prices[ $field ]      = $price;
				$field_rates[ $field ] = $rates;
				$split_rates           = $rates;
			}
		}

		if ( $prices && self::have_same_rate_ids( $field_rates ) ) {
			self::set_line_price( $item, $prices, $split_rates, $entered );
		}
	}

	/**
	 * Take the taxes out of a split order line for an order that is exempt from VAT, and keep its entered price, so the line
	 * charges that price again if the order stops being exempt. The line is charged its price before tax: £9.99 with 20%
	 * tax becomes £8.32. Without location price adjustment, as in the cart, the taxes come out of the price it was charged.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function remove_line_taxes( WC_Order_Item_Product $item ): void {
		if ( ! self::splits_line_prices( $item ) ) {
			return;
		}

		$prices  = array();
		$entered = array();
		$adjust  = self::adjusts_non_base_location_prices();

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			$split = self::get_line_split( $item, $field );

			if ( null !== $split ) {
				list( $price, $rates, $entered_price, $entered_rates ) = $split;
				list( $from_price, $from_rates )                       = $adjust ? array( $entered_price, $entered_rates ) : array( $price, $rates );

				$prices[ $field ]  = self::get_price_for_rates( $from_price, $from_rates, array(), wc_get_price_decimals() );
				$entered[ $field ] = array( $entered_price, $entered_rates );
			}
		}

		if ( $prices ) {
			self::set_line_price( $item, $prices, array(), $entered );
		}
	}

	/**
	 * Split prices including tax into an order line's subtotal or total and their taxes, and record the split.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param array                 $prices  Prices including tax keyed by `subtotal` and `total`.
	 * @param array                 $rates   Tax rates to split them at, as `WC_Tax::calc_tax()` takes them.
	 * @param array                 $entered Optional entered price and the tax rates in it, keyed like `$prices`. See
	 *                                       `get_split_meta()`.
	 */
	public static function set_line_price( WC_Order_Item_Product $item, array $prices, array $rates, array $entered = array() ): void {
		$taxes    = $item->get_taxes();
		$subtotal = $item->get_subtotal();

		foreach ( $prices as $field => $price ) {
			list( $price_before_tax, $taxes[ $field ] ) = self::split( $price, $rates, wc_get_price_decimals() );

			if ( 'subtotal' === $field ) {
				$subtotal = (string) $price_before_tax;
			} else {
				$item->set_total( (string) $price_before_tax );
			}
		}

		// set_total() raises a lower subtotal, but with two or more rates a discounted split can have a higher price before tax.
		$item->set_subtotal( $subtotal );

		// Set both fields' taxes at once: set_taxes() won't let the subtotal's tax drop below the total's.
		$item->set_taxes( $taxes );
		self::set_line_split( $item, $prices, $rates, $entered );
	}

	/**
	 * Record the split of an order line from the cart, and the product's price it was worked out from, so the order can
	 * split it again at other rates. Without location price adjustment, the cart treats the product's price as including
	 * the customer's own taxes.
	 *
	 * @param WC_Order_Item_Product $item     Order line.
	 * @param WC_Product|null       $product  The line's product.
	 * @param float                 $quantity Line quantity.
	 * @param WC_Customer|null      $customer The cart's customer.
	 */
	public static function record_cart_line_split( WC_Order_Item_Product $item, ?WC_Product $product, float $quantity, ?WC_Customer $customer ): void {
		$tax_rates = $product ? WC_Tax::get_rates( $product->get_tax_class(), $customer ) : null;
		$entered   = null;

		if ( $product && $product->is_taxable() ) {
			$entered = array(
				self::get_product_line_price( $product, array( 'qty' => $quantity ) )[0],
				self::adjusts_non_base_location_prices() ? WC_Tax::get_base_tax_rates( $product->get_tax_class( 'unfiltered' ) ) : $tax_rates,
			);
		}

		self::record_line_split( $item, $tax_rates, $entered );
	}

	/**
	 * Give an order line's total the subtotal's taxes and split again, so a line left without coupons is charged its full
	 * price.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function reset_line_total( WC_Order_Item_Product $item ): void {
		$taxes          = $item->get_taxes();
		$taxes['total'] = $taxes['subtotal'];
		$item->set_taxes( $taxes );

		$split = self::get_line_split( $item, 'subtotal' );

		if ( null === $split ) {
			self::set_line_split( $item, array( 'total' => null ), array() );
			return;
		}

		list( $price, $rates, $entered_price, $entered_rates ) = $split;
		self::set_line_split( $item, array( 'total' => $price ), $rates, array( 'total' => array( $entered_price, $entered_rates ) ) );
	}

	/**
	 * Whether an order line's prices are split: its order's prices include tax and tax is rounded per line.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return bool
	 */
	private static function splits_line_prices( WC_Order_Item_Product $item ): bool {
		$order = $item->get_order();

		return $order instanceof WC_Order && $order->get_prices_include_tax() && ! self::round_at_subtotal();
	}

	/**
	 * Whether tax is rounded at subtotal level, so prices that include tax aren't split.
	 *
	 * @return bool
	 */
	private static function round_at_subtotal(): bool {
		return 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
	}

	/**
	 * Whether prices that include tax are adjusted for a customer outside the store's base location.
	 *
	 * @return bool
	 */
	private static function adjusts_non_base_location_prices(): bool {
		/** This filter is documented in includes/admin/settings/class-wc-settings-tax.php */
		return (bool) apply_filters( 'woocommerce_adjust_non_base_location_prices', true ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
	}

	/**
	 * Get an order line's stored subtotal or total.
	 *
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param string                $field `subtotal` or `total`.
	 * @return float
	 */
	private static function get_line_amount( WC_Order_Item_Product $item, string $field ): float {
		return (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() );
	}

	/**
	 * Get the taxes an order line stores on its subtotal or total.
	 *
	 * The order screen posts a tax for every tax column on the order, empty where the line has none, so skip those.
	 *
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param string                $field `subtotal` or `total`.
	 * @return array Taxes keyed by tax rate ID.
	 */
	private static function get_line_taxes( WC_Order_Item_Product $item, string $field ): array {
		return array_filter( $item->get_taxes()[ $field ] ?? array(), 'is_numeric' );
	}

	/**
	 * Whether two sets of tax rates charge the same percentages, in the same order, whatever their tax rate IDs.
	 *
	 * @param array $rates Tax rates, as `WC_Tax::calc_tax()` takes them.
	 * @param array $other Tax rates to compare them with.
	 * @return bool
	 */
	private static function are_same_rates( array $rates, array $other ): bool {
		return array_values( self::normalise_rates( $rates ) ) === array_values( self::normalise_rates( $other ) );
	}

	/**
	 * Whether the subtotal and total use the same tax rates, with the same tax rate IDs, so one split can record both.
	 *
	 * @param array $field_rates Tax rates keyed by `subtotal` and `total`.
	 * @return bool
	 */
	private static function have_same_rate_ids( array $field_rates ): bool {
		return count( array_unique( array_map( 'wp_json_encode', array_map( array( self::class, 'normalise_rates' ), $field_rates ) ) ) ) <= 1;
	}

	/**
	 * Keep only the percentage and compound flag of each tax rate.
	 *
	 * @param array $rates Tax rates, as `WC_Tax::calc_tax()` takes them.
	 * @return array Tax rates keyed by tax rate ID.
	 */
	private static function normalise_rates( array $rates ): array {
		return array_map(
			static function ( $rate ) {
				return array(
					'rate'     => (float) ( $rate['rate'] ?? 0 ),
					'compound' => 'yes' === ( $rate['compound'] ?? 'no' ) ? 'yes' : 'no',
				);
			},
			$rates
		);
	}

	/**
	 * Whether two amounts are the same once float noise and the rounding precision they are stored with are allowed for.
	 *
	 * @param float $amount Amount.
	 * @param float $other  Amount to compare it with.
	 * @return bool
	 */
	private static function is_same_amount( float $amount, float $other ): bool {
		return abs( $amount - $other ) < pow( 10, 1 - wc_get_rounding_precision() );
	}
}
