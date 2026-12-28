/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { resolveSelect } from '@wordpress/data';
import { STORE_KEY as CES_STORE_KEY } from '@woocommerce/customer-effort-score';

/**
 * Internal dependencies
 */
import { hydratePreloadedOptions } from '../hydrate-preloaded-options';

jest.mock( '@wordpress/api-fetch', () =>
	jest.fn( () => Promise.resolve( {} ) )
);

// The server preloads `false` for options the user can't read.
jest.mock( '~/utils/admin-settings', () => ( {
	getAdminSetting: jest.fn( ( name: string, fallback: unknown ) =>
		name === 'preloadOptions'
			? { woocommerce_ces_tracks_queue: false }
			: fallback
	),
} ) );

describe( 'hydratePreloadedOptions for a user who cannot read the CES queue', () => {
	it( 'serves an empty survey queue without requesting it', async () => {
		hydratePreloadedOptions();

		await expect(
			resolveSelect( CES_STORE_KEY ).getCesSurveyQueue()
		).resolves.toEqual( [] );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
