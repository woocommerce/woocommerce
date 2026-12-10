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

		$price_before_tax = self::split( $price, $base_rates, $decimals )[0];

		return $price_before_tax + array_sum( self::round_taxes( (array) WC_Tax::calc_tax( $price_before_tax, $rates, false ), $decimals ) );
	}

	/**
	 * Split a price that includes tax.
	 *
	 * @param float $price     Price including tax, rounded to the decimals.
	 * @param array $tax_rates Tax rates in the price, as `WC_Tax::calc_tax()` takes them.
	 * @param int   $decimals  Decimals to round to: the price decimals, or 0 for an amount in cents.
	 * @return array The price before tax, and the taxes keyed by tax rate ID.
	 */
	public static function split( float $price, array $tax_rates, int $decimals ): array {
		$taxes = self::round_taxes( (array) WC_Tax::calc_tax( $price, $tax_rates, true ), $decimals );

		return array( NumberUtil::round( $price - array_sum( $taxes ), $decimals ), $taxes );
	}

	/**
	 * Get a product's price before tax as the cart charges it, for display: £9.99 with 20% tax is £8.32.
	 *
	 * `wc_get_price_excluding_tax()` returns the exact price before tax (£8.325), which code may multiply or pass to an order
	 * line. Show this price instead, so it matches the cart. Both are the same when the price doesn't include tax or tax
	 * is rounded at subtotal level.
	 *
	 * @param WC_Product|mixed $product Product.
	 * @param array            $args    Optional quantity, price, order, and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @return float|string Price before tax, or an empty string if price calculation failed.
	 */
	public static function get_price_excluding_tax( $product, array $args = array() ) {
		$legacy = wc_get_container()->get( LegacyProxy::class );

		if ( ! $product instanceof WC_Product || ! $product->is_taxable() || ! wc_prices_include_tax() || 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			return $legacy->call_function( 'wc_get_price_excluding_tax', $product, $args );
		}

		$args  = wp_parse_args(
			$args,
			array(
				'qty'   => '',
				'price' => '',
			)
		);
		$price = '' !== $args['price'] ? max( 0.0, (float) $args['price'] ) : (float) $product->get_price();
		$qty   = '' !== $args['qty'] ? max( 0.0, (float) $args['qty'] ) : 1;

		if ( empty( $qty ) ) {
			return 0.0;
		}

		$decimals         = wc_get_price_decimals();
		$price_before_tax = self::split( NumberUtil::round_amount( $price * $qty, $decimals ), self::get_product_tax_rates( $product, $args ), $decimals )[0];

		/** This filter is documented in includes/wc-product-functions.php */
		return apply_filters( 'woocommerce_get_price_excluding_tax', $price_before_tax, $qty, $product ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
	}

	/**
	 * Get the amounts for a new order line from a product, as the order charges them when it calculates taxes: £9.99 with
	 * 20% tax is £8.32 + £1.67. A customer at other rates gets the price before tax plus their own taxes (£1.75 at 21%),
	 * and a customer with no rate or exempt from VAT gets none (see `get_price_for_rates()`).
	 *
	 * The taxes are empty when the product's price doesn't include tax or tax is rounded at subtotal level: the order works
	 * them out then. When the caller sets the line's amounts itself, the props hold the exact price before tax (£8.325) and
	 * no taxes, as before prices were split: split taxes would no longer match the amounts it sets.
	 *
	 * @param WC_Product $product     Product.
	 * @param array      $args        Optional quantity, price, order, and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @param bool       $amounts_set Whether the caller sets the line's subtotal, total or taxes itself.
	 * @return array Line props for `set_props()`: `subtotal` and `total`, and `taxes` and `tax_split` unless the caller sets
	 *               the amounts.
	 */
	public static function get_order_line_props( WC_Product $product, array $args = array(), bool $amounts_set = false ): array {
		if ( $amounts_set ) {
			$price_before_tax = wc_get_container()->get( LegacyProxy::class )->call_function( 'wc_get_price_excluding_tax', $product, $args );

			return array(
				'subtotal' => $price_before_tax,
				'total'    => $price_before_tax,
			);
		}

		$price_before_tax      = self::get_price_excluding_tax( $product, $args );
		list( $taxes, $rates ) = self::get_order_line_taxes( $product, $args );
		$props                 = array(
			'subtotal' => $price_before_tax,
			'total'    => $price_before_tax,
			'taxes'    => array(
				'total'    => $taxes,
				'subtotal' => $taxes,
			),
		);

		if ( $taxes ) {
			$price              = NumberUtil::round( (float) $price_before_tax + array_sum( $taxes ), wc_get_price_decimals() );
			$props['tax_split'] = self::get_split_meta(
				array(
					'subtotal' => $price,
					'total'    => $price,
				),
				$rates,
				(float) ( '' !== ( $args['qty'] ?? '' ) ? $args['qty'] : 1 )
			);
		}

		return $props;
	}

	/**
	 * Get the taxes for a new order line from a product whose price includes tax. See `get_order_line_props()`.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $args    Optional quantity, price, order, and tax location, as `wc_get_price_excluding_tax()` takes them.
	 * @return array Taxes keyed by tax rate ID, and the tax rates they were worked out with.
	 */
	private static function get_order_line_taxes( WC_Product $product, array $args ): array {
		$args  = wp_parse_args(
			$args,
			array(
				'qty'   => '',
				'price' => '',
			)
		);
		$price = '' !== $args['price'] ? max( 0.0, (float) $args['price'] ) : (float) $product->get_price();
		$qty   = '' !== $args['qty'] ? max( 0.0, (float) $args['qty'] ) : 1;

		if ( empty( $qty ) || ! $product->is_taxable() || ! wc_prices_include_tax() || 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			return array( array(), array() );
		}

		$decimals      = wc_get_price_decimals();
		$price         = NumberUtil::round_amount( $price * $qty, $decimals );
		$product_rates = self::get_product_tax_rates( $product, $args );
		$order_rates   = self::get_order_tax_rates( $product, $args ) ?? $product_rates;

		if ( self::are_same_rates( $product_rates, $order_rates ) ) {
			return array( self::split( $price, $order_rates, $decimals )[1], $order_rates );
		}

		$price_before_tax = self::split( $price, $product_rates, $decimals )[0];

		return array( self::round_taxes( (array) WC_Tax::calc_tax( $price_before_tax, $order_rates, false ), $decimals ), $order_rates );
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

		/** This filter is documented in includes/admin/settings/class-wc-settings-tax.php */
		if ( ! $order instanceof WC_Order || ! apply_filters( 'woocommerce_adjust_non_base_location_prices', true ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
			return null;
		}

		/** This filter is documented in includes/abstracts/abstract-wc-order.php */
		if ( apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( 'is_vat_exempt' ), $order ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
			return array();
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

		/** This filter is documented in includes/admin/settings/class-wc-settings-tax.php */
		if ( apply_filters( 'woocommerce_adjust_non_base_location_prices', true ) ) { // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.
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
	public static function get_whole_price( float $price_before_tax, array $taxes, int $decimals ): ?float {
		$price   = $price_before_tax + NumberUtil::array_sum( $taxes );
		$rounded = NumberUtil::round( $price, $decimals );

		return self::is_same_amount( $price, $rounded ) ? $rounded : null;
	}


	/**
	 * Get the value of the meta that records the prices including tax an order line was split from. See `get_line_split()`.
	 *
	 * @param array $prices   Prices including tax keyed by `subtotal` and `total`.
	 * @param array $rates    Tax rates the prices were split at, as `WC_Tax::calc_tax()` takes them.
	 * @param float $quantity Line quantity.
	 * @return array The price, rates and quantity of each field.
	 */
	public static function get_split_meta( array $prices, array $rates, float $quantity ): array {
		$split = array(
			'quantity' => $quantity,
			'rates'    => array(),
		);
		$meta  = array();

		foreach ( $rates as $rate_id => $rate ) {
			$split['rates'][ $rate_id ] = array(
				'rate'     => (float) ( $rate['rate'] ?? 0 ),
				'compound' => 'yes' === ( $rate['compound'] ?? 'no' ) ? 'yes' : 'no',
			);
		}

		foreach ( $prices as $field => $price ) {
			$meta[ $field ] = array( 'price' => wc_format_decimal( $price ) ) + $split;
		}

		return $meta;
	}

	/**
	 * Get the price including tax an order line's subtotal or total was split from, and the tax rates it was split at.
	 *
	 * The line records them when it is split (see `get_split_meta()`). They only count while the line's price before tax
	 * and taxes still add up to the price, scaled by any change in quantity: amounts edited by hand or set by other code
	 * are a price before tax, not a split.
	 *
	 * @param WC_Order_Item_Product $item  Order line.
	 * @param string                $field `subtotal` or `total`.
	 * @return array|null The price and tax rates, or null if the line has no split that still adds up.
	 */
	public static function get_line_split( WC_Order_Item_Product $item, string $field ): ?array {
		$meta     = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$split    = is_array( $meta ) && isset( $meta[ $field ] ) && is_array( $meta[ $field ] ) ? $meta[ $field ] : array();
		$quantity = (float) $item->get_quantity();

		if ( ! isset( $split['price'], $split['rates'], $split['quantity'] ) || ! $quantity || ! (float) $split['quantity'] ) {
			return null;
		}

		$price  = NumberUtil::round_amount( (float) $split['price'] * $quantity / (float) $split['quantity'], wc_get_price_decimals() );
		$stored = (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() ) + NumberUtil::array_sum( self::get_line_taxes( $item, $field ) );

		return self::is_same_amount( $stored, $price ) ? array( $price, (array) $split['rates'] ) : null;
	}

	/**
	 * Record the prices including tax an order line was split from.
	 *
	 * @param WC_Order_Item_Product $item   Order line.
	 * @param array                 $prices Prices including tax keyed by `subtotal` and `total`. A null price drops the field.
	 * @param array                 $rates  Tax rates the prices were split at.
	 */
	public static function set_line_split( WC_Order_Item_Product $item, array $prices, array $rates ): void {
		$meta = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$meta = is_array( $meta ) ? $meta : array();

		foreach ( $prices as $field => $price ) {
			unset( $meta[ $field ] );

			if ( null !== $price ) {
				$meta += self::get_split_meta( array( $field => $price ), $rates, (float) $item->get_quantity() );
			}
		}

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
	 */
	public static function record_line_split( WC_Order_Item_Product $item, ?array $tax_rates = null ): void {
		if ( 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			return;
		}

		$decimals = wc_get_price_decimals();
		$prices   = array();
		$rates    = array();

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			$taxes = self::get_line_taxes( $item, $field );
			$rates = $taxes ? ( $tax_rates ?? self::get_tax_rates_by_id( array_keys( $taxes ) ) ) : array();
			$price = $rates ? self::get_whole_price( (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() ), $taxes, $decimals ) : null;

			if ( null !== $price && array_map( 'floatval', self::split( $price, $rates, $decimals )[1] ) === array_map( 'floatval', $taxes ) ) {
				$prices[ $field ] = $price;
			}
		}

		if ( $prices ) {
			self::set_line_split( $item, $prices, $rates );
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
				'rate'     => (float) $rate['tax_rate'],
				'compound' => $rate['tax_rate_compound'] ? 'yes' : 'no',
			);
		}

		return $rates;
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
	 * A line split from a price including tax (see `get_line_split()`) keeps that price, charged like the cart charges it
	 * at the rates that apply now (see `get_price_for_rates()`), and is split again. A whole price before tax, such as one
	 * typed into the line, is kept and each of its taxes is rounded. A price before tax with more decimals gets its taxes
	 * added, and the result is rounded once and split. A line stored before prices were split whose amounts don't add up
	 * to a whole price keeps its amounts.
	 *
	 * When tax is rounded at subtotal level, only a line split before that setting was turned on gets its price back,
	 * split without rounding.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param string                $field     Amounts to work out: `subtotal` or `total`.
	 * @param array                 $tax_rates Tax rates to apply, as `WC_Tax::calc_tax()` takes them.
	 * @return array|null The price before tax, the taxes keyed by tax rate ID, and the price including tax they were split
	 *                    from (null if they weren't). Null for a line that keeps its amounts.
	 */
	public static function get_line_amounts( WC_Order_Item_Product $item, string $field, array $tax_rates ): ?array {
		$order = $item->get_order();

		if ( ! $order instanceof WC_Order || ! $order->get_prices_include_tax() ) {
			return null;
		}

		$decimals          = wc_get_price_decimals();
		$round_at_subtotal = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
		$split             = self::get_line_split( $item, $field );

		if ( null !== $split ) {
			list( $price, $split_rates ) = $split;

			// When tax is rounded at subtotal level, a line taxed at other rates is worked out as before.
			if ( $round_at_subtotal && ! self::are_same_rates( $split_rates, $tax_rates ) ) {
				return null;
			}

			/** This filter is documented in includes/admin/settings/class-wc-settings-tax.php */
			$price = apply_filters( 'woocommerce_adjust_non_base_location_prices', true ) ? self::get_price_for_rates( $price, $split_rates, $tax_rates, $decimals ) : $price; // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Documented where it is first applied.

			if ( $round_at_subtotal ) {
				$taxes = (array) WC_Tax::calc_tax( $price, $tax_rates, true );

				return array( NumberUtil::round( $price - array_sum( $taxes ), wc_get_rounding_precision() ), $taxes, null );
			}

			return array_merge( self::split( $price, $tax_rates, $decimals ), array( $price ) );
		}

		if ( $round_at_subtotal ) {
			return null;
		}

		$price_before_tax = (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() );
		$stored_taxes     = self::get_line_taxes( $item, $field );
		$taxes            = (array) WC_Tax::calc_tax( $price_before_tax, $tax_rates, false );

		if ( null !== self::get_whole_price( $price_before_tax, array(), $decimals ) ) {
			return array( $price_before_tax, self::round_taxes( $taxes, $decimals ), null );
		}

		if ( $stored_taxes && null === self::get_whole_price( $price_before_tax, $stored_taxes, $decimals ) ) {
			return null;
		}

		$price = NumberUtil::round_amount( $price_before_tax + array_sum( $taxes ), $decimals );

		return array_merge( self::split( $price, $tax_rates, $decimals ), array( $price ) );
	}

	/**
	 * Split an order line again where its amounts no longer match its split: a line stored before prices were split whose
	 * amounts add up to a whole price (£8.325 + £1.665 becomes £8.32 + £1.67), and a split line whose amounts add up to its
	 * price but are not its split, such as after a change in quantity on the order screen (two at £9.99 posted as
	 * £16.64 + £3.34 becomes £16.65 + £3.33).
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public static function refresh_line( WC_Order_Item_Product $item ): void {
		$order = $item->get_order();

		if ( ! $order instanceof WC_Order || ! $order->get_prices_include_tax() || 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' ) ) {
			return;
		}

		$decimals = wc_get_price_decimals();
		$meta     = $item->get_meta( self::SPLIT_META_KEY, true, 'edit' );
		$prices   = array();
		$rates    = array();

		foreach ( array( 'subtotal', 'total' ) as $field ) {
			$split = self::get_line_split( $item, $field );

			if ( null !== $split ) {
				$stored = (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() );

				if ( ! self::is_same_amount( $stored, self::split( $split[0], $split[1], $decimals )[0] ) ) {
					list( $prices[ $field ], $rates ) = $split;
				}
				continue;
			}

			if ( isset( $meta[ $field ] ) ) {
				continue;
			}

			$price_before_tax = (float) ( 'subtotal' === $field ? $item->get_subtotal() : $item->get_total() );
			$taxes            = self::get_line_taxes( $item, $field );
			$price            = $taxes && null === self::get_whole_price( $price_before_tax, array(), $decimals ) ? self::get_whole_price( $price_before_tax, $taxes, $decimals ) : null;
			$field_rates      = null !== $price ? self::get_tax_rates_by_id( array_keys( $taxes ) ) : array();

			// Only a line whose taxes are the unrounded taxes in its price, at the rates it was taxed at.
			if ( $field_rates && self::is_same_amount( NumberUtil::array_sum( $taxes ), array_sum( (array) WC_Tax::calc_tax( $price, $field_rates, true ) ) ) ) {
				$prices[ $field ] = $price;
				$rates            = $field_rates;
			}
		}

		if ( ! $prices ) {
			return;
		}

		$item_taxes = $item->get_taxes();

		foreach ( $prices as $field => $price ) {
			list( $price_before_tax, $item_taxes[ $field ] ) = self::split( $price, $rates, $decimals );

			if ( 'subtotal' === $field ) {
				$item->set_subtotal( (string) $price_before_tax );
			} else {
				$item->set_total( (string) $price_before_tax );
			}
		}

		// Set both fields' taxes at once: set_taxes() won't let the subtotal's tax drop below the total's.
		$item->set_taxes( $item_taxes );
		self::set_line_split( $item, $prices, $rates );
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
		$percentages = static function ( array $tax_rates ): array {
			return array_map(
				static function ( $rate ) {
					return array( (float) ( $rate['rate'] ?? 0 ), 'yes' === ( $rate['compound'] ?? 'no' ) );
				},
				array_values( $tax_rates )
			);
		};

		return $percentages( $rates ) === $percentages( $other );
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
