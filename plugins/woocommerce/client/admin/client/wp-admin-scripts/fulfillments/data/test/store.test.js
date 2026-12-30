/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { store, FULFILLMENT_DELETED_MESSAGE } from '../store';

jest.mock( '@wordpress/api-fetch' );

const ORDER_ID = 123;

const updateFulfillment = () =>
	dispatch( store ).updateFulfillment( ORDER_ID, { id: 456 }, false, '' );
const deleteFulfillment = () =>
	dispatch( store ).deleteFulfillment( ORDER_ID, 456, false );

describe( 'Fulfillments store errors', () => {
	it.each( [
		{
			name: 'explains that an updated fulfillment was deleted',
			request: updateFulfillment,
			code: 'woocommerce_rest_fulfillment_not_found',
			expected: FULFILLMENT_DELETED_MESSAGE,
		},
		{
			name: 'explains that a removed fulfillment was already deleted',
			request: deleteFulfillment,
			code: 'woocommerce_rest_fulfillment_not_found',
			expected: FULFILLMENT_DELETED_MESSAGE,
		},
		{
			name: 'shows the message of a fulfillment error',
			request: updateFulfillment,
			code: 'woocommerce_fulfillment_error',
			expected: 'API message',
		},
		{
			name: 'shows the default message for other errors',
			request: updateFulfillment,
			code: 'other_error',
			expected: 'Failed to update fulfillment',
		},
	] )( '$name', async ( { request, code, expected } ) => {
		apiFetch.mockRejectedValueOnce( { code, message: 'API message' } );

		await request();

		expect( select( store ).getError( ORDER_ID ) ).toBe( expected );
	} );
} );
