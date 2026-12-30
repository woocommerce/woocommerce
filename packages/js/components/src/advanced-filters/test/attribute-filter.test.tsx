/**
 * @jest-environment jsdom
 */
/**
 * External dependencies
 */
import { render, waitFor } from '@testing-library/react';
import { createElement } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import AttributeFilter from '../attribute-filter';
import type { FilterConfig } from '../types';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockedApiFetch = apiFetch as unknown as jest.Mock;

const config: FilterConfig = {
	labels: {
		add: 'Product attribute',
		remove: 'Remove product attribute filter',
		rule: 'Select a product attribute filter match',
		title: '<title>Product attribute</title> <rule/> <filter/>',
		filter: 'Select attributes',
	},
	rules: [
		{ value: 'is', label: 'Is' },
		{ value: 'is_not', label: 'Is Not' },
	],
	input: { component: 'ProductAttribute' },
};

const renderFilter = ( value: Array< string | number | string[] > ) =>
	render(
		<AttributeFilter
			config={ config }
			filter={ { key: 'attribute', rule: 'is', value } }
			onFilterChange={ jest.fn() }
		/>
	);

describe( 'AttributeFilter', () => {
	beforeEach( () => {
		mockedApiFetch.mockReset();
		mockedApiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.endsWith( '/terms?per_page=100' )
					? []
					: { id: 1, name: 'Color' }
			)
		);
	} );

	it.each( [
		[ 'a global attribute ID', '1' ],
		[ 'a custom attribute slug', 'size' ],
		[ 'a custom attribute slug with capitals', 'Size' ],
	] )( 'loads the attribute named by %s', async ( _, attribute ) => {
		renderFilter( [ attribute, 'Large' ] );

		await waitFor( () =>
			expect( mockedApiFetch ).toHaveBeenCalledWith( {
				path: `/wc-analytics/products/attributes/${ attribute }`,
			} )
		);
	} );

	it.each( [
		[ 'a path traversal', '1/../../../../wp/v2/settings' ],
		[ 'a method override', '1?_method=POST&title=x' ],
		[ 'a trailing newline', '1\n' ],
		[ 'a fullwidth digit', '１' ],
		[ 'a list of IDs', '1,2' ],
		[ 'an array of IDs', [ '1', '2' ] ],
		[ 'a name with spaces', 'Shoe size' ],
	] )(
		'does not request anything when the attribute is %s',
		async ( _, attribute ) => {
			renderFilter( [ attribute, '16' ] );

			// Let any effect-triggered request settle before asserting.
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			expect( mockedApiFetch ).not.toHaveBeenCalled();
		}
	);

	it( 'does not request anything once the attribute is cleared', async () => {
		renderFilter( [] );

		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( mockedApiFetch ).not.toHaveBeenCalled();
	} );
} );
