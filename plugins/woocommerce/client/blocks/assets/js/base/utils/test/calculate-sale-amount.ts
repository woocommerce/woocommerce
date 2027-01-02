/**
 * External dependencies
 */
import type { CartItem } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { calculateSaleAmount } from '../calculate-sale-amount';

const pricesFor = ( regularPrice: string, price: string ) =>
	( {
		raw_prices: {
			precision: 6,
			price,
			regular_price: regularPrice,
			sale_price: price,
		},
	} ) as unknown as CartItem[ 'prices' ];

describe( 'calculateSaleAmount', () => {
	it( 'returns the difference between the prices shown', () => {
		// $1.548 shows as $1.55 and $1.29 as $1.29, so the saving shown is $0.26 (not $0.258 rounded down).
		expect(
			calculateSaleAmount( pricesFor( '1548000', '1290000' ), 2 )
		).toBe( 26 );
	} );

	it( 'returns 0 when the item is not on sale', () => {
		expect(
			calculateSaleAmount( pricesFor( '1995000', '1995000' ), 2 )
		).toBe( 0 );
	} );
} );
