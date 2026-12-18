/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getReviewUrl } from '../functions';
import { Subscription } from '../../components/my-subscriptions/types';

jest.mock( '~/utils/admin-settings', () => ( {
	getAdminSetting: () => ( {} ),
} ) );

jest.mock( '@wordpress/api-fetch', () =>
	jest.fn( () =>
		Promise.resolve( { url: 'https://woocommerce.com/products/test/' } )
	)
);

describe( 'getReviewUrl', () => {
	it( 'posts the product key to the review-url route and resolves to its url', async () => {
		const url = await getReviewUrl( {
			product_key: 'test-key',
		} as Subscription );

		expect( url ).toBe( 'https://woocommerce.com/products/test/' );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/wc/v3/marketplace/subscriptions/review-url',
				method: 'POST',
			} )
		);
		const { body } = jest.mocked( apiFetch ).mock.calls[ 0 ][ 0 ];
		expect( ( body as URLSearchParams ).get( 'product_key' ) ).toBe(
			'test-key'
		);
	} );
} );
