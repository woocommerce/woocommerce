/**
 * External dependencies
 */
import { hasAction, removeAllActions } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { initHacks } from '..';

let mockEntityActionApi: Record< string, unknown > = {};
jest.mock( '../../private-apis', () => ( {
	get registerEntityAction() {
		return mockEntityActionApi.registerEntityAction;
	},
	get unregisterEntityAction() {
		return mockEntityActionApi.unregisterEntityAction;
	},
} ) );
// The store barrel pulls in `@wordpress/components` through the events module,
// which Jest cannot transform.
jest.mock( '../../store', () => ( { storeName: 'email-editor/editor' } ) );
jest.mock( '../../components/header/trash-email-post', () => jest.fn() );
jest.mock( '../../components/sidebar/reset-email-template', () => jest.fn() );

describe( 'initHacks', () => {
	afterEach( () => {
		mockEntityActionApi = {};
		removeAllActions( 'core.registerPostTypeSchema' );
	} );

	it( 'skips the entity action hacks when the editor has no entity action API', () => {
		initHacks();

		expect( hasAction( 'core.registerPostTypeSchema' ) ).toBe( false );
	} );

	it( 'adds the entity action hacks when the editor has the entity action API', () => {
		mockEntityActionApi = {
			registerEntityAction: jest.fn(),
			unregisterEntityAction: jest.fn(),
		};

		initHacks();

		expect( hasAction( 'core.registerPostTypeSchema' ) ).toBe( true );
	} );
} );
