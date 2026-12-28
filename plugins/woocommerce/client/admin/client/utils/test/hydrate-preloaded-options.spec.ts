/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { resolveSelect } from '@wordpress/data';
import { optionsStore } from '@woocommerce/data';
import { STORE_KEY as CES_STORE_KEY } from '@woocommerce/customer-effort-score';

/**
 * Internal dependencies
 */
import { hydratePreloadedOptions } from '../hydrate-preloaded-options';

jest.mock( '@wordpress/api-fetch', () =>
	jest.fn( () => Promise.resolve( {} ) )
);

jest.mock( '~/utils/admin-settings', () => ( {
	getAdminSetting: jest.fn( ( name: string, fallback: unknown ) =>
		name === 'preloadOptions'
			? {
					woocommerce_admin_transient_notices_queue: { a: 1 },
					woocommerce_allow_tracking: false,
					woocommerce_ces_tracks_queue: [
						{ action: 'product_update' },
						null,
					],
				}
			: fallback
	),
} ) );

describe( 'hydratePreloadedOptions', () => {
	it( 'serves preloaded options and the valid CES queue entries, and holds back queued notices, without requesting them', async () => {
		// Order screens hydrate twice: the embedded page, then the exit script.
		hydratePreloadedOptions();
		hydratePreloadedOptions();

		const { getOption } = resolveSelect( optionsStore );
		await expect(
			getOption( 'woocommerce_admin_transient_notices_queue' )
		).resolves.toBeUndefined();
		await expect( getOption( 'woocommerce_allow_tracking' ) ).resolves.toBe(
			false
		);
		await expect(
			resolveSelect( CES_STORE_KEY ).getCesSurveyQueue()
		).resolves.toEqual( [
			expect.objectContaining( { action: 'product_update' } ),
		] );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
