/**
 * External dependencies
 */
import type { CartItem } from '@woocommerce/types';
import {
	dinero,
	halfUp,
	subtract,
	transformScale,
	toSnapshot,
} from 'dinero.js';
import { USD } from 'dinero.js/currencies'; // USD is used as a placeholder currency for arithmetic; actual formatting is handled elsewhere.

/**
 * Calculate the per-unit sale amount from raw prices.
 *
 * Rounds each price half up to the target precision before subtracting, so the amount saved is the difference between
 * the prices shown.
 *
 * @param prices          Cart item prices containing raw_prices.
 * @param targetPrecision The target currency minor unit precision.
 * @return Per-unit sale amount as a number, or 0 if no discount.
 */
export function calculateSaleAmount(
	prices: CartItem[ 'prices' ],
	targetPrecision: number
): number {
	const rawPrecision =
		typeof prices.raw_prices.precision === 'string'
			? parseInt( prices.raw_prices.precision, 10 )
			: prices.raw_prices.precision;

	const toTargetPrecision = ( amount: string ) =>
		transformScale(
			dinero( {
				amount: parseInt( amount, 10 ),
				currency: USD,
				scale: rawPrecision,
			} ),
			targetPrecision,
			halfUp
		);

	return toSnapshot(
		subtract(
			toTargetPrecision( prices.raw_prices.regular_price ),
			toTargetPrecision( prices.raw_prices.price )
		)
	).amount;
}
