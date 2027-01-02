/**
 * @jest-environment jsdom
 */
/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import type { ChangeEvent } from 'react';

/**
 * Internal dependencies
 */
import AttributeFilter from '../attribute-filter';
import type { FilterConfig } from '../types';

jest.mock( '@wordpress/api-fetch' );

// Isolate the attribute filter's requests from the search autocomplete.
jest.mock( '../../search', () => {
	const { createElement: create } =
		jest.requireActual( '@wordpress/element' );
	return ( {
		selected,
		onChange,
		placeholder,
	}: {
		selected: { key: string; label: string }[];
		onChange: ( value: { key: string; label: string }[] ) => void;
		placeholder: string;
	} ) =>
		create(
			'select',
			{
				'aria-label': placeholder,
				value: selected[ 0 ]?.key ?? '',
				onChange: ( event: ChangeEvent< HTMLSelectElement > ) =>
					onChange( [
						{
							key: event.target.value,
							label: event.target.selectedOptions[ 0 ].label,
						},
					] ),
			},
			create( 'option', { value: '' }, 'Choose an attribute' ),
			create( 'option', { value: '11' }, 'Spinner Color' ),
			create( 'option', { value: '12' }, 'Material' )
		);
} );

jest.mock( '../../select-control', () => {
	const { createElement: create } =
		jest.requireActual( '@wordpress/element' );
	return ( {
		selected,
		options,
		onChange,
		placeholder,
	}: {
		selected: string;
		options: { key: string; label: string }[];
		onChange: ( value: string ) => void;
		placeholder: string;
	} ) =>
		create(
			'select',
			{
				'aria-label': placeholder,
				value: selected,
				onChange: ( event: ChangeEvent< HTMLSelectElement > ) =>
					onChange( event.target.value ),
			},
			create( 'option', { value: '' }, 'Choose a value' ),
			options.map( ( { key, label } ) =>
				create( 'option', { key, value: key }, label )
			)
		);
} );

const config: FilterConfig = {
	labels: {
		add: 'Product attribute',
		rule: 'Select a product attribute filter match',
		title: '<title>Product attribute</title> <rule/> <filter/>',
	},
	rules: [ { value: 'is', label: 'Is' } ],
	input: { component: 'ProductAttribute' },
};

const savedFilter = {
	key: 'attribute',
	rule: 'is',
	value: [ '11', '21' ],
};

const lookupError = {
	code: 'woocommerce_rest_taxonomy_invalid',
	message: 'Resource does not exist.',
	data: { status: 404 },
};

const mockApiFetch = jest.mocked( apiFetch );

describe( 'AttributeFilter', () => {
	beforeEach( () => {
		mockApiFetch.mockReset();
	} );

	test( 'recovers from a missing saved attribute without clearing the filter', async () => {
		mockApiFetch
			.mockRejectedValueOnce( lookupError )
			.mockResolvedValueOnce( [ { id: 31, name: 'Cotton' } ] );
		const onFilterChange = jest.fn();
		const { container, rerender } = render(
			<AttributeFilter
				config={ config }
				filter={ savedFilter }
				onFilterChange={ onFilterChange }
			/>
		);

		expect(
			container.querySelector( '.components-spinner' )
		).not.toBeNull();
		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'The selected product attribute is unavailable.'
		);
		expect( screen.getByLabelText( 'Attribute name' ) ).toBeEnabled();
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: '/wc-analytics/products/attributes/11',
		} );
		expect( onFilterChange ).not.toHaveBeenCalled();

		// A rerender of the same saved query must not repeat the failed request.
		rerender(
			<AttributeFilter
				config={ config }
				filter={ { ...savedFilter, value: [ ...savedFilter.value ] } }
				onFilterChange={ onFilterChange }
			/>
		);
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );

		fireEvent.change( screen.getByLabelText( 'Attribute name' ), {
			target: { value: '12' },
		} );
		expect( onFilterChange ).toHaveBeenCalledWith( {
			property: 'value',
			value: [ '12' ],
		} );

		const value = await screen.findByLabelText( 'Attribute value' );
		expect( value ).toHaveTextContent( 'Cotton' );
		expect( mockApiFetch ).toHaveBeenLastCalledWith( {
			path: '/wc-analytics/products/attributes/12/terms?per_page=100',
		} );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();

		fireEvent.change( value, { target: { value: '31' } } );
		expect( onFilterChange ).toHaveBeenLastCalledWith( {
			property: 'value',
			value: [ '12', '31' ],
		} );
	} );

	test( 'recovers from an invalid saved attribute ID without requesting it', async () => {
		mockApiFetch.mockResolvedValueOnce( [ { id: 31, name: 'Cotton' } ] );
		const onFilterChange = jest.fn();
		const { container } = render(
			<AttributeFilter
				config={ config }
				filter={ { ...savedFilter, value: [ 'Shoe size', '21' ] } }
				onFilterChange={ onFilterChange }
			/>
		);

		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'The selected product attribute is unavailable.'
		);
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( screen.getByLabelText( 'Attribute name' ) ).toBeEnabled();
		expect( onFilterChange ).not.toHaveBeenCalled();

		fireEvent.change( screen.getByLabelText( 'Attribute name' ), {
			target: { value: '12' },
		} );

		expect( onFilterChange ).toHaveBeenCalledWith( {
			property: 'value',
			value: [ '12' ],
		} );
		expect(
			await screen.findByLabelText( 'Attribute value' )
		).toHaveTextContent( 'Cotton' );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: '/wc-analytics/products/attributes/12/terms?per_page=100',
		} );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	test( 'restores an existing saved attribute and term', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { id: 11, name: 'Spinner Color' } )
			.mockResolvedValueOnce( [ { id: 21, name: 'Indigo' } ] );
		const onFilterChange = jest.fn();
		const { container } = render(
			<AttributeFilter
				config={ config }
				filter={ savedFilter }
				onFilterChange={ onFilterChange }
			/>
		);

		expect( await screen.findByLabelText( 'Attribute value' ) ).toHaveValue(
			'21'
		);
		expect( screen.getByLabelText( 'Attribute name' ) ).toHaveValue( '11' );
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
		expect( onFilterChange ).not.toHaveBeenCalled();
	} );

	test( 'stops loading and offers recovery if the attribute terms request fails', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { id: 11, name: 'Spinner Color' } )
			.mockRejectedValueOnce( lookupError )
			.mockResolvedValueOnce( [ { id: 31, name: 'Cotton' } ] );
		const onFilterChange = jest.fn();
		const { container } = render(
			<AttributeFilter
				config={ config }
				filter={ savedFilter }
				onFilterChange={ onFilterChange }
			/>
		);

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'The selected product attribute is unavailable.'
		);
		expect( screen.getByLabelText( 'Attribute name' ) ).toHaveValue( '11' );
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( onFilterChange ).not.toHaveBeenCalled();

		fireEvent.change( screen.getByLabelText( 'Attribute name' ), {
			target: { value: '12' },
		} );
		expect(
			await screen.findByLabelText( 'Attribute value' )
		).toHaveTextContent( 'Cotton' );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	test( 'does not keep a spinner for an attribute with no terms', async () => {
		mockApiFetch
			.mockResolvedValueOnce( { id: 11, name: 'Spinner Color' } )
			.mockResolvedValueOnce( [] );
		const { container } = render(
			<AttributeFilter
				config={ config }
				filter={ savedFilter }
				onFilterChange={ jest.fn() }
			/>
		);

		expect(
			await screen.findByText( 'This attribute has no values.' )
		).toBeInTheDocument();
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
	} );

	test( 'ignores a failed lookup for an earlier saved attribute', async () => {
		let rejectFirstRequest: ( reason: unknown ) => void = () => {};
		const firstRequest = new Promise( ( _resolve, reject ) => {
			rejectFirstRequest = reject;
		} );
		mockApiFetch
			.mockReturnValueOnce( firstRequest )
			.mockResolvedValueOnce( { id: 12, name: 'Material' } )
			.mockResolvedValueOnce( [ { id: 21, name: 'Indigo' } ] );
		const onFilterChange = jest.fn();
		const { rerender } = render(
			<AttributeFilter
				config={ config }
				filter={ savedFilter }
				onFilterChange={ onFilterChange }
			/>
		);

		rerender(
			<AttributeFilter
				config={ config }
				filter={ { ...savedFilter, value: [ '12', '21' ] } }
				onFilterChange={ onFilterChange }
			/>
		);

		await screen.findByLabelText( 'Attribute value' );
		await act( async () => {
			rejectFirstRequest( lookupError );
		} );

		expect( screen.getByLabelText( 'Attribute name' ) ).toHaveValue( '12' );
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	test( 'does not fetch anything when no attribute is selected', () => {
		const { container } = render(
			<AttributeFilter
				config={ config }
				filter={ { ...savedFilter, value: [] } }
				onFilterChange={ jest.fn() }
			/>
		);

		expect( screen.getByLabelText( 'Attribute name' ) ).toBeEnabled();
		expect( container.querySelector( '.components-spinner' ) ).toBeNull();
		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );
} );
