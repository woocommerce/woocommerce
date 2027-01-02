/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getCustomerLabels, getVariationLabels } from '../index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'getCustomerLabels', () => {
	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'labels a customer with their name', async () => {
		apiFetch.mockResolvedValue( [
			{
				id: 1,
				name: 'Zoe Bloggs',
				username: 'bloggs',
				email: 'zoe@example.test',
			},
		] );

		await expect( getCustomerLabels( '1' ) ).resolves.toEqual( [
			{ key: 1, label: 'Zoe Bloggs' },
		] );
	} );

	it( 'falls back to the username, then the email, for customers with no name', async () => {
		apiFetch.mockResolvedValue( [
			{
				id: 2,
				name: '',
				username: 'zoemarketing',
				email: 'hello@zoeshop.test',
			},
			{ id: 3, name: '', username: '', email: 'nobody@zoeshop.test' },
		] );

		await expect( getCustomerLabels( '2,3' ) ).resolves.toEqual( [
			{ key: 2, label: 'zoemarketing' },
			{ key: 3, label: 'nobody@zoeshop.test' },
		] );
	} );

	it( 'does not call the API when there are no ids', async () => {
		await expect( getCustomerLabels( '' ) ).resolves.toEqual( [] );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );

describe( 'getVariationLabels', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( [] );
	} );

	it( "requests a single product's variations", async () => {
		await getVariationLabels( '11', { products: '42' } );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc-analytics/products/42/variations?include=11&per_page=1',
		} );
	} );

	it.each( [
		[ 'a path traversal', '10/../../../wp/v2/settings' ],
		[ 'a method override', '10?_method=POST&title=x' ],
		[ 'a list of IDs', '1,2' ],
		[ 'a trailing newline', '42\n' ],
		[ 'a fullwidth digit', '\uFF14\uFF12' ],
		[ 'an array of IDs', [ '1', '2' ] ],
		[ 'a non-numeric string', 'abc' ],
		[ 'an empty string', '' ],
		[ 'no value', undefined ],
	] )(
		'requests all variations when products is %s',
		async ( _, products ) => {
			await getVariationLabels( '11', { products } );

			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/wc-analytics/variations?include=11&per_page=1',
			} );
		}
	);
} );
