/**
 * External dependencies
 */
import { select } from '@wordpress/data';
import { doAction, removeAllActions } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { modifyMoveToTrashAction } from '../move-to-trash';
import {
	registerEntityAction,
	unregisterEntityAction,
} from '../../private-apis';

jest.mock( '@wordpress/data', () => ( { select: jest.fn() } ) );
// The store barrel pulls in `@wordpress/components` through the events module,
// which Jest cannot transform.
jest.mock( '../../store', () => ( { storeName: 'email-editor/editor' } ) );
jest.mock( '../../private-apis', () => ( {
	registerEntityAction: jest.fn(),
	unregisterEntityAction: jest.fn(),
} ) );
jest.mock( '../../components/header/trash-email-post', () =>
	jest.fn( () => ( { id: 'trash-email-post' } ) )
);

describe( 'modifyMoveToTrashAction', () => {
	beforeEach( () => {
		( select as jest.Mock ).mockReturnValue( {
			getEmailPostType: () => 'woo_email',
		} );
		modifyMoveToTrashAction();
	} );

	afterEach( () => {
		removeAllActions( 'core.registerPostTypeSchema' );
		jest.clearAllMocks();
	} );

	it( 'replaces the trash action for the email post type', () => {
		doAction( 'core.registerPostTypeSchema', 'woo_email' );

		expect( unregisterEntityAction ).toHaveBeenCalledWith(
			'postType',
			'woo_email',
			'move-to-trash'
		);
		expect( registerEntityAction ).toHaveBeenCalledWith(
			'postType',
			'woo_email',
			{ id: 'trash-email-post' }
		);
	} );

	it( 'keeps the core trash action for other post types', () => {
		doAction( 'core.registerPostTypeSchema', 'attachment' );

		expect( unregisterEntityAction ).not.toHaveBeenCalled();
		expect( registerEntityAction ).not.toHaveBeenCalled();
	} );
} );
