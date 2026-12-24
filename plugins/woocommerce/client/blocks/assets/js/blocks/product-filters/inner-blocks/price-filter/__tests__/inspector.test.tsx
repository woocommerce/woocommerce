/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from '@wordpress/element';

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

	it( 'keeps the saved price when a price below 1 is typed', async () => {
		const onChange = jest.fn();
		render(
			<PriceRangesControl
				priceRanges={ [ 10, 25, 50 ] }
				onChange={ onChange }
				onSuggest={ jest.fn() }
			/>
		);
		const input = screen.getByRole( 'spinbutton', {
			name: 'Range 2 ends at',
		} );

		const user = userEvent.setup();
		await act( () => user.type( input, '{Backspace}{Backspace}-5' ) );
		await act( () =>
			user.click(
				screen.getByRole( 'spinbutton', { name: 'Range 3 ends at' } )
			)
		);

		// Nothing is saved, box 2 shows its saved price again, and the clicked box keeps focus.
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'spinbutton', { name: 'Range 2 ends at' } )
		).toHaveValue( 25 );
		expect(
			screen.getByRole( 'spinbutton', { name: 'Range 3 ends at' } )
		).toHaveFocus();
	} );

	it( 'keeps focus on the box when Enter is pressed on a price below 1', async () => {
		const onChange = jest.fn();
		render(
			<PriceRangesControl
				priceRanges={ [ 10, 25, 50 ] }
				onChange={ onChange }
				onSuggest={ jest.fn() }
			/>
		);
		const input = screen.getByRole( 'spinbutton', {
			name: 'Range 2 ends at',
		} );

		const user = userEvent.setup();
		await act( () =>
			user.type( input, '{Backspace}{Backspace}-5{Enter}' )
		);

		const box = screen.getByRole( 'spinbutton', {
			name: 'Range 2 ends at',
		} );
		expect( onChange ).not.toHaveBeenCalled();
		expect( box ).toHaveValue( 25 );
		expect( box ).toHaveFocus();
	} );

	it( 'shows the saved prices after a typed price moves up the list', async () => {
		const SavedRanges = () => {
			const [ priceRanges, setPriceRanges ] = useState( [ 10, 25, 50 ] );
			return (
				<PriceRangesControl
					priceRanges={ priceRanges }
					onChange={ setPriceRanges }
					onSuggest={ jest.fn() }
				/>
			);
		};
		render( <SavedRanges /> );

		const user = userEvent.setup();
		await act( () =>
			user.type(
				screen.getByRole( 'spinbutton', { name: 'Range 3 ends at' } ),
				'{Backspace}{Backspace}20{Enter}'
			)
		);

		// 20 sorts into the middle, and the box it moved to keeps focus.
		expect(
			screen
				.getAllByRole( 'spinbutton' )
				.map( ( input ) => input.getAttribute( 'value' ) )
		).toEqual( [ '10', '20', '25' ] );
		expect(
			screen.getByRole( 'spinbutton', { name: 'Range 2 ends at' } )
		).toHaveFocus();
	} );

	it( 'keeps focus on the clicked price when a typed price moves down the list', async () => {
		const SavedRanges = () => {
			const [ priceRanges, setPriceRanges ] = useState( [ 10, 25, 50 ] );
			return (
				<PriceRangesControl
					priceRanges={ priceRanges }
					onChange={ setPriceRanges }
					onSuggest={ jest.fn() }
				/>
			);
		};
		render( <SavedRanges /> );

		const user = userEvent.setup();
		await act( () =>
			user.type(
				screen.getByRole( 'spinbutton', { name: 'Range 1 ends at' } ),
				'{Backspace}{Backspace}30'
			)
		);
		await act( () =>
			user.click(
				screen.getByRole( 'spinbutton', { name: 'Range 2 ends at' } )
			)
		);

		// 30 sorts into the middle, and the clicked price, 25, moves up and keeps focus.
		expect(
			screen
				.getAllByRole( 'spinbutton' )
				.map( ( input ) => input.getAttribute( 'value' ) )
		).toEqual( [ '25', '30', '50' ] );
		expect(
			screen.getByRole( 'spinbutton', { name: 'Range 1 ends at' } )
		).toHaveFocus();
	} );
} );
