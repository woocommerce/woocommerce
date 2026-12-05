/**
 * External dependencies
 */
import type { WCStoreV1ProductsCollectionProps } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { getPriceFilterData } from '../utils';

const eurPriceRange = {
	currency_code: 'EUR',
	currency_symbol: '€',
	currency_minor_unit: 2,
	currency_decimal_separator: ',',
	currency_thousand_separator: '.',
	currency_prefix: '€',
	currency_suffix: '',
	min_price: '1000',
	max_price: '12000',
};

describe( 'getPriceFilterData', () => {
	it( 'returns the amounts and the currency of the price range', () => {
		const data = getPriceFilterData( {
			price_range: eurPriceRange,
		} as unknown as WCStoreV1ProductsCollectionProps );

		expect( data ).toMatchObject( {
			currentMin: 10,
			currentMax: 120,
			min: 10,
			max: 120,
		} );
		expect( data.currency ).toMatchObject( {
			code: 'EUR',
			symbol: '€',
			prefix: '€',
			suffix: '',
			minorUnit: 2,
			decimalSeparator: ',',
			thousandSeparator: '.',
		} );
	} );

	it( 'returns no currency when the response has no price range', () => {
		const data = getPriceFilterData(
			{} as unknown as WCStoreV1ProductsCollectionProps
		);

		expect( data ).toEqual( {
			currentMin: 0,
			currentMax: 0,
			min: 0,
			max: 0,
		} );
	} );
} );
