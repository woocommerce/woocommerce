/**
 * Internal dependencies
 */
import { getPriceRanges, nextSplitPoint } from '../utils';

describe( 'nextSplitPoint', () => {
	it( 'returns the next round price', () => {
		expect( nextSplitPoint( 10 ) ).toBe( 25 );
		expect( nextSplitPoint( 100 ) ).toBe( 250 );
	} );

	it( 'returns the same price when no bigger round price exists', () => {
		expect( nextSplitPoint( 1e308 ) ).toBe( 1e308 );
	} );
} );

describe( 'getPriceRanges', () => {
	it( 'skips end prices that are not numbers', () => {
		expect( getPriceRanges( [ 10, { toString: 0 }, null ] ) ).toEqual( [
			{ min: 0, max: 10 },
			{ min: 10, max: 0 },
		] );
	} );

	it( 'skips end prices that are too big', () => {
		expect( getPriceRanges( [ 10, 1e308 ] ) ).toEqual( [
			{ min: 0, max: 10 },
			{ min: 10, max: 0 },
		] );
	} );
} );
