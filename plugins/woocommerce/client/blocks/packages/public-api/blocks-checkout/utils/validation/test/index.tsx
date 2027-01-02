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
	it( 'Lowercases a label without uppercase words', () => {
		expect( getFieldLabel( 'First name' ) ).toBe( 'first name' );
		expect( getFieldLabel( 'Town / City' ) ).toBe( 'town / city' );
	} );
	it( 'Keeps the casing of a label written entirely in uppercase', () => {
		expect( getFieldLabel( 'CEP' ) ).toBe( 'CEP' );
		expect( getFieldLabel( 'CPF / CNPJ' ) ).toBe( 'CPF / CNPJ' );
	} );
	it( 'Keeps uppercase words and lowercases the rest of the label', () => {
		expect( getFieldLabel( 'ZIP Code' ) ).toBe( 'ZIP code' );
		expect( getFieldLabel( 'VAT Number' ) ).toBe( 'VAT number' );
		expect( getFieldLabel( 'Government ID' ) ).toBe( 'government ID' );
		expect( getFieldLabel( 'CEP (optional)' ) ).toBe( 'CEP (optional)' );
	} );
	it( 'Treats a non-breaking space as a word separator and keeps it', () => {
		expect( getFieldLabel( 'Government\u00a0ID' ) ).toBe(
			'government\u00a0ID'
		);
	} );
	it( 'Lowercases a single uppercase letter', () => {
		expect( getFieldLabel( 'Plan A' ) ).toBe( 'plan a' );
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

		expect( validityMessage ).toBe( 'Please enter a valid test' );
	} );
	it( 'Keeps an uppercase label as displayed in the error message', async () => {
		render( <input type="text" required data-testid="custom-input" /> );

		const textInputElement = screen.getByTestId(
			'custom-input'
		) as HTMLInputElement;

		const validityMessage = getValidityMessageForInput(
			'CEP',
			textInputElement
		);

		expect( validityMessage ).toBe( 'Please enter a valid CEP' );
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
