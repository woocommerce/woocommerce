/**
 * External dependencies
 */
import { dispatch, resolveSelect } from '@wordpress/data';
import { optionsStore } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import store, { QUEUE_OPTION_NAME } from '..';

describe( 'getCesSurveyQueue', () => {
	// Store state persists between tests, so the failed read runs before a queue is received.
	beforeEach( async () => {
		await dispatch( store ).invalidateResolutionForStore();
	} );

	it( 'leaves the queue empty when reading the option failed', async () => {
		const { startResolution, setRequestingError, finishResolution } =
			dispatch( optionsStore );
		await startResolution( 'getOption', [ QUEUE_OPTION_NAME ] );
		await setRequestingError(
			{ code: 'woocommerce_rest_cannot_view' },
			QUEUE_OPTION_NAME
		);
		await finishResolution( 'getOption', [ QUEUE_OPTION_NAME ] );

		await expect(
			resolveSelect( store ).getCesSurveyQueue()
		).resolves.toEqual( [] );
	} );

	it( 'uses a queue preloaded into the options store', async () => {
		const queue = [ { action: 'product_update' } ];
		const { startResolution, receiveOptions, finishResolution } =
			dispatch( optionsStore );
		await dispatch( optionsStore ).invalidateResolutionForStore();
		await startResolution( 'getOption', [ QUEUE_OPTION_NAME ] );
		await receiveOptions( { [ QUEUE_OPTION_NAME ]: queue } );
		await finishResolution( 'getOption', [ QUEUE_OPTION_NAME ] );

		await expect(
			resolveSelect( store ).getCesSurveyQueue()
		).resolves.toEqual( queue );
	} );
} );
