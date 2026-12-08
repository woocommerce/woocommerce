/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { PriceRangesControl } from '../inspector';

describe( 'PriceRangesControl', () => {
	it( 'shows the saved ranges when a saved entry is not a price', () => {
		render(
			<PriceRangesControl
				priceRanges={
					[ 10, { toString: 0 }, 25 ] as unknown as number[]
				}
				onChange={ jest.fn() }
				onSuggest={ jest.fn() }
			/>
		);

		expect(
			screen
				.getAllByRole( 'spinbutton' )
				.map( ( input ) => input.getAttribute( 'value' ) )
		).toEqual( [ '10', '25' ] );
	} );
} );
