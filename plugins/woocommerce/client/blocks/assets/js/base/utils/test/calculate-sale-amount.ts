/**
 * External dependencies
 */
import { previewCart } from '@woocommerce/resource-previews';

/**
 * Internal dependencies
 */
import { calculateLineSaleAmount } from '../calculate-sale-amount';

// The prices shown are the raw prices (6 decimals) rounded to the prices' minor unit, as the Store API returns them.
const shown = ( raw: string, minorUnit: number ) =>
	String( Math.round( parseInt( raw, 10 ) / 10 ** ( 6 - minorUnit ) ) );

const pricesFor = ( regular: string, price: string, minorUnit = 2 ) => ( {
	...previewCart.items[ 0 ].prices,
	currency_minor_unit: minorUnit,
	price: shown( price, minorUnit ),
	regular_price: shown( regular, minorUnit ),
	sale_price: shown( price, minorUnit ),
	raw_prices: {
		precision: 6,
		regular_price: regular,
		price,
		sale_price: price,
	},
} );

describe( 'calculateLineSaleAmount', () => {
	it( 'works out the saving from the line, not a rounded per-unit saving', () => {
		// 2 × £2.10 at 5% off: the line is £3.99, so the saving is £0.21 (not 2 × £0.10).
		expect(
			calculateLineSaleAmount(
				pricesFor( '2100000', '1995000' ),
				2,
				399,
				2
			)
		).toBe( 21 );
	} );

	it( 'compares unit prices in their own minor unit and returns the saving in the totals’ minor unit', () => {
		// 200 × £0.207, down from £0.21: the prices have 3 decimals, the line £41.40 has 2, so the saving is £0.60.
		expect(
			calculateLineSaleAmount(
				pricesFor( '210000', '207000', 3 ),
				200,
				4140,
				2
			)
		).toBe( 60 );
	} );

	it( 'is zero when the unit prices only differ beyond their minor unit', () => {
		expect(
			calculateLineSaleAmount(
				pricesFor( '207400', '207000', 3 ),
				200,
				4140,
				2
			)
		).toBe( 0 );
	} );

	it( 'counts a discount whenever the prices shown differ, however small the exact difference', () => {
		// £1.236 and £1.234 show as £1.24 and £1.23: 200 cost £246.80 against £247.20 regular, a saving of £0.40.
		expect(
			calculateLineSaleAmount(
				pricesFor( '1236000', '1234000' ),
				200,
				24680,
				2
			)
		).toBe( 40 );
	} );

	it( 'handles a fractional quantity, which some extensions allow', () => {
		// £1.510001 × 0.5 is £0.7550005, so £0.76 against a £0.50 line.
		expect(
			calculateLineSaleAmount(
				pricesFor( '1510001', '1000000' ),
				0.5,
				50,
				2
			)
		).toBe( 26 );
	} );
} );
