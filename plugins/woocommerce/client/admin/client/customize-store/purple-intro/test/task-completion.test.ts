/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import type { MouseEvent } from 'react';

/**
 * Internal dependencies
 */
import { completeTaskThenNavigate } from '../task-completion';

jest.mock( '@wordpress/api-fetch' );

const createClick = ( keys = {} ) =>
	( {
		preventDefault: jest.fn(),
		metaKey: false,
		ctrlKey: false,
		shiftKey: false,
		...keys,
	} as unknown as MouseEvent< HTMLElement > );

const expectTaskSaved = () =>
	expect( apiFetch ).toHaveBeenCalledWith(
		expect.objectContaining( {
			method: 'POST',
			data: { woocommerce_admin_customize_store_completed: 'yes' },
		} )
	);

describe( 'completeTaskThenNavigate', () => {
	beforeEach( () => {
		jest.mocked( apiFetch ).mockReset().mockResolvedValue( {} );
		// jsdom only supports navigating to a hash.
		window.location.hash = '';
	} );

	it( 'waits for the task to save before navigating', async () => {
		let finishSaving: ( value: unknown ) => void = () => {};
		jest.mocked( apiFetch ).mockReturnValue(
			new Promise( ( resolve ) => {
				finishSaving = resolve;
			} )
		);
		const event = createClick();

		const navigation = completeTaskThenNavigate( event, '#editor' );
		await new Promise( ( resolve ) => setTimeout( resolve ) );

		expect( event.preventDefault ).toHaveBeenCalled();
		expectTaskSaved();
		expect( window.location.hash ).toBe( '' );

		finishSaving( {} );
		await navigation;

		expect( window.location.hash ).toBe( '#editor' );
	} );

	it( 'still navigates when saving fails', async () => {
		jest.mocked( apiFetch ).mockRejectedValue( { message: 'Offline' } );

		await completeTaskThenNavigate( createClick(), '#editor' );

		expect( window.location.hash ).toBe( '#editor' );
	} );

	it.each( [ 'metaKey', 'ctrlKey', 'shiftKey' ] )(
		'saves the task and leaves this page open on a %s click',
		async ( key ) => {
			const event = createClick( { [ key ]: true } );

			await completeTaskThenNavigate( event, '#editor' );
			await new Promise( ( resolve ) => setTimeout( resolve ) );

			expectTaskSaved();
			expect( event.preventDefault ).not.toHaveBeenCalled();
			expect( window.location.hash ).toBe( '' );
		}
	);
} );
