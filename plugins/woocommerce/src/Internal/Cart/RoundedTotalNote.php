<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Cart;

use Automattic\WooCommerce\Utilities\NumberUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Explains line totals in the Cart, Checkout and Mini-Cart blocks that don't add up from the unit price shown.
 *
 * Unit prices are rounded for display, so unit price × quantity can differ from the line total (for example £1.66 + 20%
 * VAT shows as £1.99, but three cost £5.98). The Store API returns the notes (see get_notes()), and the blocks show
 * them in a tooltip on the total, e.g. "Rounded to £5.98 from 3 units priced £1.992 (incl. VAT), shown as £1.99 in your cart."
 *
 * @since 11.5.0
 */
class RoundedTotalNote {

	/**
	 * Most decimals an exact price is shown with.
	 */
	private const MAX_EXACT_DECIMALS = 6;

	/**
	 * Get a note for each line total that doesn't add up from the unit price shown.
	 *
	 * The Store API returns these as the experimental `__experimentalNotes` cart property for the blocks.
	 *
	 * @internal
	 * @param \WC_Cart $cart Cart.
	 * @return array<int, array{code: string, message: string, target: string}> Each note's code, plain text message and
	 *                                                                         target (a cart item key).
	 */
	public function get_notes( \WC_Cart $cart ): array {
		$incl     = $cart->display_prices_including_tax();
		$decimals = wc_get_price_decimals();
		$notes    = array();

		foreach ( $cart->get_cart() as $key => $cart_item ) {
			$message = $this->get_line_note( $cart_item, $incl, $decimals );

			if ( null !== $message ) {
				$notes[] = array(
					'code'    => 'rounded_line_total',
					'message' => $message,
					'target'  => (string) $key,
				);
			}
		}

		return $notes;
	}

	/**
	 * Get the note for a line total that doesn't equal the shown unit price × quantity.
	 *
	 * @param array $cart_item Cart item.
	 * @param bool  $incl      Whether the cart shows prices including tax.
	 * @param int   $decimals  Price decimals.
	 * @return string|null Plain text note, or null when the line adds up.
	 */
	private function get_line_note( array $cart_item, bool $incl, int $decimals ): ?string {
		$product = $cart_item['data'] ?? null;
		$qty     = (float) ( $cart_item['quantity'] ?? 0 );

		if ( ! $product instanceof \WC_Product || $qty <= 0 ) {
			return null;
		}

		// The unit price and line total as the blocks show them (the Store API price and the line subtotal).
		$unit = NumberUtil::round_amount( $this->get_price( $product, $incl, array( 'round_tax' => true ) ), $decimals );
		$line = NumberUtil::round_amount( (float) ( $cart_item['line_subtotal'] ?? 0 ) + ( $incl ? (float) ( $cart_item['line_subtotal_tax'] ?? 0 ) : 0 ), $decimals );

		if ( $this->to_micro( $unit * $qty ) === $this->to_micro( $line ) ) {
			return null;
		}

		$exact     = $this->get_exact_unit_price( $product, $incl );
		$line_text = $this->format( $line, $decimals );

		if ( $this->to_micro( NumberUtil::round_amount( $exact * $qty, $decimals ) ) !== $this->to_micro( $line ) ) {
			// Only tax makes the line differ from the exact price × quantity, so say that, not a unit price that doesn't add up.
			/* translators: 1: line total, e.g. £24.97. 2: "VAT" or "Tax". */
			return sprintf( __( 'Rounded to %1$s after working out %2$s on the whole line.', 'woocommerce' ), $line_text, $this->plain_label( WC()->countries->tax_or_vat() ) );
		}

		$exact_text = $this->format( $exact, $this->count_decimals( $exact, $decimals ) );

		if ( $this->to_micro( $cart_item['line_subtotal_tax'] ?? 0 ) > 0 ) {
			$exact_text .= ' ' . $this->plain_label( $incl ? WC()->countries->inc_tax_or_vat() : WC()->countries->ex_tax_or_vat() );
		}

		return sprintf(
			/* translators: 1: line total, e.g. £5.98. 2: quantity. 3: exact unit price, e.g. "£1.992 (incl. VAT)". 4: unit price the cart shows, e.g. £1.99. */
			_n( 'Rounded to %1$s from %2$s unit priced %3$s, shown as %4$s in your cart.', 'Rounded to %1$s from %2$s units priced %3$s, shown as %4$s in your cart.', (int) ceil( $qty ), 'woocommerce' ),
			$line_text,
			wc_stock_amount( $qty ),
			$exact_text,
			$this->format( $unit, $decimals )
		);
	}

	/**
	 * Get the exact unit price, with the cart's tax rules but no rounding. Those functions round the line total, so
	 * this gets the price of a large quantity and divides it back, which puts the rounding below the decimals shown.
	 *
	 * @param \WC_Product $product Product.
	 * @param bool        $incl    Whether the cart shows prices including tax.
	 * @return float Rounded to MAX_EXACT_DECIMALS.
	 */
	private function get_exact_unit_price( \WC_Product $product, bool $incl ): float {
		$qty = 10 ** ( self::MAX_EXACT_DECIMALS + 2 );

		return NumberUtil::round( $this->get_price( $product, $incl, array( 'qty' => $qty ) ) / $qty, self::MAX_EXACT_DECIMALS );
	}

	/**
	 * Get a product price including or excluding tax, as the cart shows it.
	 *
	 * @param \WC_Product $product Product.
	 * @param bool        $incl    Whether the cart shows prices including tax.
	 * @param array       $args    Arguments for wc_get_price_including_tax() or wc_get_price_excluding_tax().
	 * @return float
	 */
	private function get_price( \WC_Product $product, bool $incl, array $args ): float {
		return (float) ( $incl ? wc_get_price_including_tax( $product, $args ) : wc_get_price_excluding_tax( $product, $args ) );
	}

	/**
	 * Get a tax label ("VAT", "(incl. VAT)") as plain text. Its filters can return HTML, which a note would show as tags.
	 *
	 * @param mixed $label Label.
	 * @return string
	 */
	private function plain_label( $label ): string {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $label ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
	}

	/**
	 * Convert an amount to an integer at the rounding precision, so amounts with different decimals compare exactly.
	 *
	 * @param mixed $amount Amount.
	 * @return int
	 */
	private function to_micro( $amount ): int {
		return (int) NumberUtil::round( (float) $amount * ( 10 ** wc_get_rounding_precision() ), 0 );
	}

	/**
	 * Count the decimals an exact price needs: trailing zeros removed, at least the store's decimals, at most 6.
	 *
	 * @param float $amount   Amount, rounded to 6 decimals.
	 * @param int   $decimals Price decimals.
	 * @return int
	 */
	private function count_decimals( float $amount, int $decimals ): int {
		$digits = rtrim( number_format( $amount, self::MAX_EXACT_DECIMALS, '.', '' ), '0' );

		return max( $decimals, strlen( substr( (string) strrchr( $digits, '.' ), 1 ) ) );
	}

	/**
	 * Format an amount as plain text.
	 *
	 * @param float $amount   Amount.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	private function format( float $amount, int $decimals ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'decimals' => $decimals ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
