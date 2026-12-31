/**
 * External dependencies
 */
import { render, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import Report from '../index';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getQuery: jest.fn(),
} ) );

const mockContainer = jest.fn( () => null );

jest.mock( '../use-reports', () => ( {
	useReports: () => [ { report: 'coupons', component: mockContainer } ],
} ) );

jest.mock( '~/layout/NoMatch', () => ( {
	NoMatch: () => null,
} ) );

describe( 'Report search', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		// The items store fetches with `parse: false`, so it expects a Response.
		apiFetch.mockResolvedValue( {
			status: 200,
			headers: { get: () => '1' },
			json: () => Promise.resolve( [ { id: 7, code: 'x' } ] ),
		} );
		getQuery.mockReturnValue( { search: 'x' } );
	} );

	it( 'searches the items of a registered report', async () => {
		render( <Report params={ { report: 'coupons' } } query={ {} } /> );

		await waitFor( () =>
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: expect.stringMatching( /^\/wc-analytics\/coupons\?/ ),
				} )
			)
		);
		await waitFor( () =>
			expect( mockContainer ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					query: expect.objectContaining( { coupons: '7' } ),
				} ),
				expect.anything()
			)
		);
	} );

	it.each( [
		[ 'a path traversal', '../wp/v2/settings?_method=POST&title=x' ],
		[ 'an unregistered report', 'unknown' ],
	] )( 'does not request anything for %s', async ( _, report ) => {
		render( <Report params={ { report } } query={ {} } /> );

		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
