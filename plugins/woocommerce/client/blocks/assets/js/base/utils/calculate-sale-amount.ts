/**
 * External dependencies
 */
import type { CartItem } from '@woocommerce/types';
import {
	dinero,
	multiply,
	transformScale,
	toSnapshot,
	halfUp,
} from 'dinero.js';
import { USD } from 'dinero.js/currencies'; // USD is used as a placeholder currency for arithmetic; actual formatting is handled elsewhere.

/**
 * How much a cart line saves: its regular price for the whole quantity minus the line total shown. Working from the line,
 * not a rounded unit saving, keeps the two consistent (2 × £2.10 at 5% off saves £0.21, not 2 × £0.10). A line only
 * counts as discounted when its shown unit prices differ, so a crossed-out price always comes with a saving.
 *
 * @param prices          Item prices, including raw prices.
 * @param quantity        Item quantity.
 * @param lineSubtotal    The line total shown, in the totals' minor unit.
 * @param targetPrecision The minor unit of the line totals.
 * @return Line saving in the totals' minor unit, or 0 if the item isn't discounted.
 */
export function calculateLineSaleAmount(
	prices: CartItem[ 'prices' ],
	quantity: number,
	lineSubtotal: number,
	targetPrecision: number
): number {
	if (
		parseInt( prices.regular_price, 10 ) <= parseInt( prices.price, 10 )
	) {
		return 0;
	}

	const { raw_prices: rawPrices } = prices;
	// Dinero only multiplies by whole numbers, so pass a fractional quantity (allowed by some extensions) as a scaled amount.
	const quantityScale = ( String( quantity ).split( '.' )[ 1 ] || '' ).length;
	const regularLine = toSnapshot(
		transformScale(
			multiply(
				dinero( {
					amount: parseInt( rawPrices.regular_price, 10 ),
					currency: USD,
					scale:
						typeof rawPrices.precision === 'string'
							? parseInt( rawPrices.precision, 10 )
							: rawPrices.precision,
				} ),
				{
					amount: Math.round( quantity * 10 ** quantityScale ),
					scale: quantityScale,
				}
			),
			targetPrecision,
			halfUp
		)
	).amount;

	return Math.max( 0, regularLine - lineSubtotal );
}
