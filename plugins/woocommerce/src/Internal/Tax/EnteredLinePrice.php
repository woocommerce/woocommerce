<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Tax;

use Automattic\WooCommerce\Enums\ProductTaxStatus;
use Automattic\WooCommerce\Utilities\NumberUtil;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the unit price an order line was charged, including tax, so recalculating the order splits that price again.
 *
 * Each line stores a snapshot of its split amounts. It is split again only while it matches the snapshot, or the
 * snapshot scaled by a quantity change. Any other change deletes the snapshot, and the line is calculated as before.
 *
 * @since 11.5.0
 */
class EnteredLinePrice {

	/**
	 * Order line meta key for the snapshot.
	 */
	public const META_KEY = '_line_price_split';

	/**
	 * Largest difference, in currency units, between a stored amount and its snapshot that still counts as equal. The
	 * order screen rounds amounts it scales to the rounding precision (six decimals by default). Stores with more than
	 * four price decimals use half a minor unit instead (see get_tolerance()).
	 */
	private const TOLERANCE = 0.0001;

	/**
	 * The split function.
	 *
	 * @var LineTaxCalculator
	 */
	private $calculator;

	/**
	 * Set up the class.
	 *
	 * @internal
	 * @param LineTaxCalculator $calculator The split function.
	 */
	final public function init( LineTaxCalculator $calculator ): void {
		$this->calculator = $calculator;
	}

	/**
	 * Whether new lines get a snapshot: prices include tax, tax is on, and tax is rounded per line.
	 *
	 * @param bool $prices_include_tax Whether the order's or store's prices include tax.
	 * @return bool
	 */
	private function splits_lines( bool $prices_include_tax ): bool {
		return $prices_include_tax && wc_tax_enabled() && $this->rounds_per_line();
	}

	/**
	 * Whether tax is rounded per line, so split amounts are whole.
	 *
	 * @return bool
	 */
	private function rounds_per_line(): bool {
		return 'yes' !== get_option( 'woocommerce_tax_round_at_subtotal' );
	}

	/**
	 * Keep the cart's whole amounts on a line created from a cart line, and record the price they were split from.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param array                 $values  Cart line.
	 * @param WC_Product|null       $product Product of the cart line.
	 */
	public function record_cart_line( WC_Order_Item_Product $item, array $values, ?WC_Product $product ): void {
		if ( ! $product || ! $product->is_taxable() || ! $this->splits_lines( wc_prices_include_tax() ) ) {
			return;
		}

		// A line object from woocommerce_checkout_create_order_line_item_object can change its total. Keep that line as before.
		if ( abs( (float) $item->get_total() - (float) ( $values['line_total'] ?? 0 ) ) > 0.000001 ) {
			return;
		}

		$taxes = isset( $values['line_tax_data'] ) && is_array( $values['line_tax_data'] ) ? $values['line_tax_data'] : array();

		$item->set_split_amounts(
			(float) ( $values['line_subtotal'] ?? 0 ),
			(array) ( $taxes['subtotal'] ?? array() ),
			(float) ( $values['line_total'] ?? 0 ),
			(array) ( $taxes['total'] ?? array() )
		);
		$this->save_snapshot( $item, $this->get_entered_price( $product ), false );
	}

	/**
	 * Record the price of a line that an order adds for a product, so its taxes are split from it when calculated.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param WC_Product            $product Product.
	 * @param mixed                 $order   Order the line is for, if known.
	 */
	public function record_product_line( WC_Order_Item_Product $item, WC_Product $product, $order ): void {
		if ( ! $product->is_taxable() || ! $this->splits_lines( $order instanceof WC_Order ? $order->get_prices_include_tax() : wc_prices_include_tax() ) ) {
			return;
		}

		$this->save_snapshot( $item, $this->get_entered_price( $product ), false );
	}

	/**
	 * Get a product's entered price: its unit price, and the tax class whose base rates the price includes.
	 *
	 * @param WC_Product $product Product.
	 * @return array{unit: string, base_class: string}
	 */
	private function get_entered_price( WC_Product $product ): array {
		return array(
			'unit'       => (string) wc_format_decimal( $product->get_price() ),
			'base_class' => (string) $product->get_tax_class( 'unfiltered' ),
		);
	}

	/**
	 * Record the price of a line that an API priced from its product, unless the request also set the line's amounts.
	 *
	 * Call it after the request's quantity, totals and meta are set on the line. An order that is not saved yet uses the
	 * store's setting for prices including tax, because the REST API sets it on a new order after its lines.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param mixed                 $product Product the line was priced from.
	 * @param mixed                 $order   Order the line is for, if known.
	 * @param array                 $request Line data from the request.
	 */
	public function record_priced_line( WC_Order_Item_Product $item, $product, $order, array $request ): void {
		if ( $product instanceof WC_Product && ! isset( $request['subtotal'] ) && ! isset( $request['total'] ) ) {
			$this->record_product_line( $item, $product, $order instanceof WC_Order && $order->get_id() ? $order : null );
		}
	}

	/**
	 * Whether a line is split from its entered price and still matches its snapshot.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return bool
	 */
	public function is_split_line( WC_Order_Item_Product $item ): bool {
		return null !== $this->get_snapshot( $item );
	}

	/**
	 * Keep a line split from its entered price when a request changes its quantity and scales its amounts by the same ratio.
	 *
	 * The REST API cannot set line taxes, so they stay at the old quantity. A subtotal within half a minor unit of the scaled
	 * snapshot takes the scaled snapshot amounts and taxes. The total can keep the discount scaled, keep it as a fixed
	 * amount, or remove it. Call it after the request is set, on a line that matched its snapshot before the request.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 */
	public function scale_to_quantity( WC_Order_Item_Product $item ): void {
		$snapshot = $item->get_meta( self::META_KEY, true, 'edit' );

		if ( ! is_array( $snapshot ) ) {
			return;
		}

		$scale = $this->get_scale( $item, $snapshot );
		// A small margin above half a minor unit, so a client that rounds the scaled amount half up still matches.
		$tolerance = 0.5 / ( 10 ** wc_get_price_decimals() ) + 1e-9;

		$matches = null !== $scale
			&& (int) ( $snapshot['product'] ?? 0 ) === $this->get_product_key( $item )
			&& (string) ( $snapshot['tax_class'] ?? '' ) === $item->get_tax_class()
			&& is_numeric( $snapshot['total'] ?? null )
			&& $this->is_scaled( $snapshot['subtotal'] ?? null, $item->get_subtotal( 'edit' ), $scale, $tolerance );

		if ( ! $matches ) {
			return;
		}

		$subtotal_taxes = (array) ( $snapshot['subtotal_taxes'] ?? array() );
		$total_taxes    = (array) ( $snapshot['total_taxes'] ?? array() );
		$subtotal       = (float) $snapshot['subtotal'] * $scale;
		$discount       = (float) $snapshot['subtotal'] - (float) $snapshot['total'];
		$total          = (float) $item->get_total( 'edit' );
		$discount_scale = null;
		$closest        = $tolerance;

		// The posted total keeps the discount scaled with the quantity, keeps it as a fixed amount, or removes it. A small
		// discount can match more than one of these, so take the closest.
		foreach ( array( $scale, 1.0, 0.0 ) as $candidate ) {
			$difference = abs( $total - ( $subtotal - $discount * $candidate ) );

			if ( $difference < $closest ) {
				$discount_scale = $candidate;
				$closest        = $difference;
			}
		}

		if ( null === $discount_scale ) {
			return;
		}

		$format = fn( float $amount ): string => wc_format_decimal( $amount, wc_get_rounding_precision() );
		$taxes  = array();

		foreach ( array_keys( $subtotal_taxes + $total_taxes ) as $rate_id ) {
			$subtotal_tax      = (float) ( $subtotal_taxes[ $rate_id ] ?? 0 );
			$taxes[ $rate_id ] = $format( $subtotal_tax * $scale - ( $subtotal_tax - (float) ( $total_taxes[ $rate_id ] ?? 0 ) ) * $discount_scale );
		}

		$item->set_split_amounts(
			$format( $subtotal ),
			array_map( fn( $tax ) => $format( (float) $tax * $scale ), $subtotal_taxes ),
			$format( $subtotal - $discount * $discount_scale ),
			$taxes
		);

		// A fixed discount no longer scales with the quantity, so record the line as it is now.
		if ( 1.0 === $discount_scale && 1.0 !== $scale ) {
			$this->save_snapshot( $item, $snapshot, ! empty( $snapshot['checked'] ) );
		}
	}

	/**
	 * Split a line's entered price at the rates for a location, keeping its discount as an amount including tax.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param array                 $location  Country, state, postcode and city, as WC_Order_Item::calculate_taxes() takes them.
	 * @param bool                  $is_exempt Whether the customer is VAT exempt, so the line has no tax.
	 * @return bool False if the line can't be split, so the caller should calculate it as before.
	 */
	public function calculate_taxes( WC_Order_Item_Product $item, array $location, bool $is_exempt = false ): bool {
		$snapshot = $this->get_snapshot( $item );

		if ( null === $snapshot ) {
			return false;
		}

		$discount = $this->get_discount( $item, $snapshot );

		if ( null === $discount ) {
			// The total was changed by other code, for example typed on the order screen: calculate the line as before.
			$item->delete_meta_data( self::META_KEY );
			return false;
		}

		return $this->write_split( $item, $snapshot, $this->find_rates( $item, $location ), $is_exempt, $discount );
	}

	/**
	 * Take a coupon discount off a line with an entered price.
	 *
	 * The line is split from its entered price at the given rates first, so a line added without its taxes calculated
	 * yet is discounted from the price the customer pays. A line with no discount keeps its subtotal parts.
	 *
	 * @param WC_Order_Item_Product $item      Order line, with its total reset to its subtotal.
	 * @param float                 $amount    Discount, including tax unless the customer is VAT exempt.
	 * @param array                 $rates     Tax rates of the order's tax location for the line.
	 * @param bool                  $is_exempt Whether the customer is VAT exempt.
	 * @return bool False if the line can't be split, so the caller should apply the discount as before.
	 */
	public function apply_discount( WC_Order_Item_Product $item, float $amount, array $rates, bool $is_exempt ): bool {
		$snapshot = $this->get_snapshot( $item );

		if ( null === $snapshot ) {
			return false;
		}

		return $this->write_split( $item, $snapshot, $rates, $is_exempt, $this->discount_to_minor( $amount ) );
	}

	/**
	 * Split a line's entered price, take a discount off it, and save the amounts and a new snapshot.
	 *
	 * The first split checks that the line's price before tax came from the entered price. If other code set another
	 * price, such as a filter on the price before tax, the snapshot is deleted and the line keeps that price.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param array                 $snapshot  Snapshot that matches the line.
	 * @param array                 $rates     The customer's rates for the line.
	 * @param bool                  $is_exempt Whether the customer is VAT exempt.
	 * @param int|float             $discount  Discount including tax, in minor units.
	 * @return bool False if the line's price did not come from the entered price, so the caller should calculate it as before.
	 */
	private function write_split( WC_Order_Item_Product $item, array $snapshot, array $rates, bool $is_exempt, $discount ): bool {
		$subtotal = $this->split_entered_price( $item, $snapshot, $rates, $is_exempt );
		$total    = $subtotal;

		if ( empty( $snapshot['checked'] ) && ! $this->is_from_entered_price( $item, $snapshot, $subtotal, count( $rates ) ) ) {
			$item->delete_meta_data( self::META_KEY );
			return false;
		}

		if ( $discount > 0 ) {
			$price = max( 0, $subtotal['net'] + array_sum( $subtotal['taxes'] ) - $discount );
			$total = $is_exempt
				? array(
					'net'   => $price,
					'taxes' => array(),
				)
				: $this->calculator->split_price( $price, $rates, $this->rounds_per_line() );
		}

		$item->set_split_amounts(
			$this->from_minor( $subtotal['net'] ),
			$this->taxes_from_minor( $subtotal['taxes'] ),
			$this->from_minor( $total['net'] ),
			$this->taxes_from_minor( $total['taxes'] )
		);
		$this->save_snapshot( $item, $snapshot, true );

		return true;
	}

	/**
	 * Whether a line's recorded price before tax came from its entered price: it is within a unit per tax rate of the
	 * split. A product line priced with wc_get_price_excluding_tax() keeps exact taxes, so it can be a fraction off.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param array                 $snapshot  Snapshot that matches the line.
	 * @param array                 $split     Split of the entered price, in minor units.
	 * @param int                   $rate_count Number of the customer's rates.
	 * @return bool
	 */
	private function is_from_entered_price( WC_Order_Item_Product $item, array $snapshot, array $split, int $rate_count ): bool {
		$recorded  = (float) ( $snapshot['subtotal'] ?? 0 ) * (float) $this->get_scale( $item, $snapshot ) * ( 10 ** wc_get_price_decimals() );
		$base_rate = count( WC_Tax::get_base_tax_rates( (string) ( $snapshot['base_class'] ?? $item->get_tax_class() ) ) );

		return abs( $recorded - $split['net'] ) <= 1 + $rate_count + $base_rate;
	}

	/**
	 * Split a line's entered price at its quantity, for the customer's rates and exemption.
	 *
	 * @param WC_Order_Item_Product $item      Order line.
	 * @param array                 $snapshot  Snapshot that matches the line.
	 * @param array                 $rates     The customer's rates for the line.
	 * @param bool                  $is_exempt Whether the customer is VAT exempt.
	 * @return array{net: int|float, taxes: array<int|string, int|float>}
	 */
	private function split_entered_price( WC_Order_Item_Product $item, array $snapshot, array $rates, bool $is_exempt ): array {
		$entered = (float) $snapshot['unit'] * (float) $item->get_quantity() * ( 10 ** wc_get_price_decimals() );
		$adjust  = (bool) apply_filters( 'woocommerce_adjust_non_base_location_prices', true ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Documented in WC_Cart_Totals.

		$base_rates = WC_Tax::get_base_tax_rates( (string) ( $snapshot['base_class'] ?? $item->get_tax_class() ) );

		return $this->calculator->split_for_customer( $entered, $base_rates, $rates, $is_exempt, $adjust, $this->rounds_per_line() );
	}

	/**
	 * Get a line's snapshot if the line can be split and its subtotal still matches the snapshot.
	 *
	 * A snapshot that no longer matches is deleted, so the line is calculated as before from then on.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return array|null The snapshot, or null if the line can't be split.
	 */
	private function get_snapshot( WC_Order_Item_Product $item ): ?array {
		if ( ! wc_tax_enabled() || ProductTaxStatus::TAXABLE !== $item->get_tax_status() || '0' === $item->get_tax_class() || ! $item->meta_exists( self::META_KEY ) ) {
			return null;
		}

		$snapshot = $item->get_meta( self::META_KEY, true, 'edit' );

		if ( ! is_array( $snapshot ) ) {
			return null;
		}

		$order = $item->get_order();

		if ( ! $order instanceof WC_Order || ! $order->get_prices_include_tax() ) {
			return null;
		}

		$scale = $this->get_scale( $item, $snapshot );

		$matches = is_numeric( $snapshot['unit'] ?? null )
			&& null !== $scale
			&& (int) ( $snapshot['product'] ?? 0 ) === $this->get_product_key( $item )
			&& (string) ( $snapshot['tax_class'] ?? '' ) === $item->get_tax_class()
			&& $this->is_scaled( $snapshot['subtotal'] ?? null, $item->get_subtotal( 'edit' ), $scale )
			&& $this->are_scaled( (array) ( $snapshot['subtotal_taxes'] ?? array() ), (array) ( $item->get_taxes( 'edit' )['subtotal'] ?? array() ), $scale );

		if ( ! $matches ) {
			$item->delete_meta_data( self::META_KEY );
			return null;
		}

		return $snapshot;
	}

	/**
	 * Get a line's discount, in minor units including tax, from its snapshot.
	 *
	 * A total equal to the subtotal, with the same taxes, has no discount (as after a coupon is removed). A total that
	 * matches the snapshot, scaled by any quantity change, keeps the snapshot's discount, scaled the same way.
	 *
	 * @param WC_Order_Item_Product $item     Order line.
	 * @param array                 $snapshot Snapshot that matches the line's subtotal.
	 * @return int|float|null The discount, or null if other code changed the total.
	 */
	private function get_discount( WC_Order_Item_Product $item, array $snapshot ) {
		$taxes = $item->get_taxes( 'edit' );

		if ( $this->is_scaled( $item->get_subtotal( 'edit' ), $item->get_total( 'edit' ), 1.0 ) && $this->are_scaled( (array) ( $taxes['subtotal'] ?? array() ), (array) ( $taxes['total'] ?? array() ), 1.0 ) ) {
			return 0;
		}

		$scale = (float) $this->get_scale( $item, $snapshot );

		if ( ! $this->is_scaled( $snapshot['total'] ?? null, $item->get_total( 'edit' ), $scale ) || ! $this->are_scaled( (array) ( $snapshot['total_taxes'] ?? array() ), (array) ( $taxes['total'] ?? array() ), $scale ) ) {
			return null;
		}

		$subtotal = (float) $snapshot['subtotal'] + NumberUtil::array_sum( (array) ( $snapshot['subtotal_taxes'] ?? array() ) );
		$total    = (float) $snapshot['total'] + NumberUtil::array_sum( (array) ( $snapshot['total_taxes'] ?? array() ) );
		$discount = ( $subtotal - $total ) * $scale;

		// A total above the subtotal is a surcharge from other code, not a discount: calculate the line as before.
		if ( $discount < -$this->get_tolerance() ) {
			return null;
		}

		return $this->discount_to_minor( max( 0.0, $discount ) );
	}

	/**
	 * Get the change in quantity since the snapshot.
	 *
	 * @param WC_Order_Item_Product $item     Order line.
	 * @param array                 $snapshot Snapshot.
	 * @return float|null New quantity ÷ snapshot quantity, or null if the snapshot has no quantity.
	 */
	private function get_scale( WC_Order_Item_Product $item, array $snapshot ): ?float {
		$quantity = (float) ( $snapshot['quantity'] ?? 0 );

		return $quantity > 0 && (float) $item->get_quantity() > 0 ? (float) $item->get_quantity() / $quantity : null;
	}

	/**
	 * Save a snapshot of the line's current amounts.
	 *
	 * @param WC_Order_Item_Product $item    Order line.
	 * @param array                 $entered Entered price: `unit` and `base_class` (see get_entered_price()).
	 * @param bool                  $checked Whether the line's amounts are known to come from the entered price.
	 */
	private function save_snapshot( WC_Order_Item_Product $item, array $entered, bool $checked ): void {
		$taxes = $item->get_taxes( 'edit' );

		$item->update_meta_data(
			self::META_KEY,
			array(
				'unit'           => (string) $entered['unit'],
				'base_class'     => (string) ( $entered['base_class'] ?? $item->get_tax_class() ),
				'tax_class'      => $item->get_tax_class(),
				'checked'        => $checked,
				'product'        => $this->get_product_key( $item ),
				'quantity'       => (float) $item->get_quantity(),
				'subtotal'       => (string) $item->get_subtotal( 'edit' ),
				'subtotal_taxes' => array_map( 'strval', (array) ( $taxes['subtotal'] ?? array() ) ),
				'total'          => (string) $item->get_total( 'edit' ),
				'total_taxes'    => array_map( 'strval', (array) ( $taxes['total'] ?? array() ) ),
			)
		);
	}

	/**
	 * Get the ID of a line's product: the variation if there is one.
	 *
	 * @param WC_Order_Item_Product $item Order line.
	 * @return int
	 */
	private function get_product_key( WC_Order_Item_Product $item ): int {
		return (int) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() );
	}

	/**
	 * Find a line's tax rates for a location.
	 *
	 * @param WC_Order_Item_Product $item     Order line.
	 * @param array                 $location Country, state, postcode and city.
	 * @return array
	 */
	private function find_rates( WC_Order_Item_Product $item, array $location ): array {
		return isset( $location['country'] ) ? WC_Tax::find_rates( array_merge( $location, array( 'tax_class' => $item->get_tax_class() ) ) ) : array();
	}

	/**
	 * Whether an amount equals another scaled by a quantity change.
	 *
	 * @param mixed      $recorded  Amount in the snapshot.
	 * @param mixed      $current   Amount on the line.
	 * @param float      $scale     New quantity ÷ snapshot quantity.
	 * @param float|null $tolerance Largest difference that counts as equal. Defaults to get_tolerance().
	 * @return bool
	 */
	private function is_scaled( $recorded, $current, float $scale, ?float $tolerance = null ): bool {
		return is_numeric( $recorded ) && is_numeric( $current ) && abs( (float) $current - (float) $recorded * $scale ) < ( $tolerance ?? $this->get_tolerance() );
	}

	/**
	 * Get the largest difference between an amount and its snapshot that still counts as equal.
	 *
	 * @return float
	 */
	private function get_tolerance(): float {
		return min( self::TOLERANCE, 0.5 / ( 10 ** wc_get_price_decimals() ) );
	}

	/**
	 * Whether every tax equals its snapshot scaled by a quantity change. A rate missing on one side counts as zero.
	 *
	 * @param array $recorded Taxes in the snapshot, keyed by rate ID.
	 * @param array $current  Taxes on the line, keyed by rate ID.
	 * @param float $scale    New quantity ÷ snapshot quantity.
	 * @return bool
	 */
	private function are_scaled( array $recorded, array $current, float $scale ): bool {
		foreach ( array_keys( $recorded + $current ) as $rate_id ) {
			if ( ! $this->is_scaled( $recorded[ $rate_id ] ?? 0, ( isset( $current[ $rate_id ] ) && '' !== $current[ $rate_id ] ) ? $current[ $rate_id ] : 0, $scale ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Convert a discount to minor units: whole units when tax is rounded per line, unrounded otherwise.
	 *
	 * @param float $amount Discount.
	 * @return int|float
	 */
	private function discount_to_minor( float $amount ) {
		$minor = $amount * ( 10 ** wc_get_price_decimals() );

		return $this->rounds_per_line() ? (int) round( $minor ) : $minor;
	}

	/**
	 * Convert minor units to an amount, as a decimal string (never in exponent form).
	 *
	 * A whole number of minor units keeps the price decimals; an unrounded amount keeps the rounding precision.
	 *
	 * @param int|float $minor Amount in minor units.
	 * @return string
	 */
	private function from_minor( $minor ): string {
		$decimals = wc_get_price_decimals();
		$places   = is_int( $minor ) ? $decimals : wc_get_rounding_precision();

		return wc_format_decimal( $minor / ( 10 ** $decimals ), $places, ! is_int( $minor ) );
	}

	/**
	 * Convert taxes in minor units to amounts.
	 *
	 * @param array $taxes Taxes in minor units keyed by rate ID.
	 * @return array
	 */
	private function taxes_from_minor( array $taxes ): array {
		return array_map( array( $this, 'from_minor' ), $taxes );
	}
}
