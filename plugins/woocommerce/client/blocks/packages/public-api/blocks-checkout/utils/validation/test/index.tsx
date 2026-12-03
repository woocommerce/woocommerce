/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { getFieldLabel, getValidityMessageForInput } from '../index';

describe( 'getFieldLabel', () => {
	it( 'Returns the label as displayed', () => {
		expect( getFieldLabel( 'First name' ) ).toBe( 'First name' );
		expect( getFieldLabel( 'ZIP Code' ) ).toBe( 'ZIP Code' );
		expect( getFieldLabel( 'CEP' ) ).toBe( 'CEP' );
	} );
	it( 'Returns a generic label when there is no label', () => {
		expect( getFieldLabel( undefined ) ).toBe( 'field' );
		expect( getFieldLabel( '' ) ).toBe( 'field' );
	} );
} );

describe( 'getValidityMessageForInput', () => {
	it( 'Returns nothing if the input is valid', async () => {
		render( <input type="text" data-testid="custom-input" /> );

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		const validityMessage = getValidityMessageForInput(
			'Test',
			textInputElement
		);
		expect( validityMessage ).toBe( '' );
	} );
	it( 'Returns error message if a required input is empty', async () => {
		render( <input type="text" required data-testid="custom-input" /> );

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		const validityMessage = getValidityMessageForInput(
			'Test',
			textInputElement
		);

		expect( validityMessage ).toBe( 'Please enter a valid Test' );
	} );
	it( 'Shows the label as displayed in the error message', async () => {
		render( <input type="text" required data-testid="custom-input" /> );

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		expect( getValidityMessageForInput( 'CEP', textInputElement ) ).toBe(
			'Please enter a valid CEP'
		);
		expect(
			getValidityMessageForInput( 'ZIP Code', textInputElement )
		).toBe( 'Please enter a valid ZIP Code' );
	} );
	it( 'Uses a generic label when the field has no label', async () => {
		render( <input type="text" required data-testid="custom-input" /> );

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		expect(
			getValidityMessageForInput( undefined, textInputElement )
		).toBe( 'Please enter a valid field' );
	} );
	it( 'Returns a custom error if set, rather than a new message', async () => {
		render(
			<input
				type="text"
				required
				onChange={ ( event ) => {
					event.target.setCustomValidity( 'Custom error' );
				} }
				data-testid="custom-input"
			/>
		);

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		await act( async () => {
			await userEvent.type( textInputElement, 'Invalid Value' );
		} );

		const validityMessage = getValidityMessageForInput(
			'Test',
			textInputElement
		);
		expect( validityMessage ).toBe( 'Custom error' );
	} );
} );
