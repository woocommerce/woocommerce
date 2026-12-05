/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { select } from '@wordpress/data';
import { doAction } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { PostLock } from '../post-lock';

jest.mock( '@wordpress/data', () => {
	const mockSelect = jest.fn();
	return {
		select: mockSelect,
		useSelect: ( callback: ( sel: typeof mockSelect ) => unknown ) =>
			callback( mockSelect ),
	};
} );
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ) );
// The store barrel pulls in `@wordpress/components` through the events module,
// which Jest cannot transform.
jest.mock( '../../store', () => ( { storeName: 'email-editor/editor' } ) );

const mockedSelect = select as unknown as jest.Mock;

function mockStores( {
	activePostLock = '',
	isPostLocked = false,
	listingsUrl = '',
}: {
	activePostLock?: string;
	isPostLocked?: boolean;
	listingsUrl?: string;
} = {} ) {
	mockedSelect.mockImplementation( ( store: string ) =>
		store === 'core/editor'
			? {
					getActivePostLock: () => activePostLock,
					isPostLocked: () => isPostLocked,
				}
			: {
					getEmailPostId: () => 12,
					getUrls: () => ( { listings: listingsUrl } ),
					getInitialEditorSettings: () => ( {
						initialActivePostLock: '1700000000:1',
						postLockUtils: {
							unlockNonce: 'nonce',
							ajaxUrl: '/wp-admin/admin-ajax.php',
						},
					} ),
				}
	);
}

function pageHide( persisted = false ) {
	const event = new Event( 'pagehide' );
	Object.defineProperty( event, 'persisted', { value: persisted } );
	window.dispatchEvent( event );
}

describe( 'PostLock', () => {
	const sendBeacon = jest.fn();

	beforeEach( () => {
		sendBeacon.mockReset();
		Object.defineProperty( window.navigator, 'sendBeacon', {
			value: sendBeacon,
			configurable: true,
		} );
	} );

	it( 'refreshes the email lock while the template is open', () => {
		mockStores();
		const { unmount } = render( <PostLock /> );
		const data = {
			'wp-refresh-post-lock': { post_id: 'theme//email-template' },
		};

		doAction( 'heartbeat.send', data );

		expect( data[ 'wp-refresh-post-lock' ].post_id ).toBe( 12 );
		unmount();
	} );

	it( 'releases the latest lock only when the page is left', () => {
		mockStores();
		const { unmount } = render( <PostLock /> );

		pageHide( true );
		expect( sendBeacon ).not.toHaveBeenCalled();

		// Before the first heartbeat, the lock taken on load is released.
		pageHide();
		expect( sendBeacon ).toHaveBeenCalledTimes( 1 );
		const [ url, data ] = sendBeacon.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-admin/admin-ajax.php' );
		expect( Object.fromEntries( data ) ).toEqual( {
			action: 'wp-remove-post-lock',
			_wpnonce: 'nonce',
			post_ID: '12',
			active_post_lock: '1700000000:1',
		} );

		// After a heartbeat, the lock it refreshed is released.
		mockStores( { activePostLock: '1700000100:1' } );
		pageHide();
		expect(
			Object.fromEntries( sendBeacon.mock.calls[ 1 ][ 1 ] )
				.active_post_lock
		).toBe( '1700000100:1' );
		unmount();
	} );

	it( 'keeps a lock that another user holds', () => {
		mockStores( { isPostLocked: true } );
		const { unmount } = render( <PostLock /> );

		pageHide();

		expect( sendBeacon ).not.toHaveBeenCalled();
		unmount();
	} );

	it( 'sends "Exit editor" in the locked dialog to the email listing', () => {
		// jsdom navigates only within the page, so the listing is a hash here.
		mockStores( { listingsUrl: '#emails' } );
		const originalUrl = window.location.href;
		const { unmount } = render( <PostLock /> );
		document.body.innerHTML =
			'<div class="editor-post-locked-modal"><a href="/wp-admin/post.php?get-post-lock=1">Take over</a><a href="/wp-admin/edit.php?post_type=email">Exit editor</a></div>';
		const [ takeOver, exitEditor ] = Array.from(
			document.querySelectorAll( 'a' )
		);
		const takeOverClick = new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		const exitClick = new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );

		takeOver.dispatchEvent( takeOverClick );
		exitEditor.dispatchEvent( exitClick );

		expect( takeOverClick.defaultPrevented ).toBe( false );
		expect( exitClick.defaultPrevented ).toBe( true );
		expect( window.location.hash ).toBe( '#emails' );
		window.history.replaceState( null, '', originalUrl );
		unmount();
	} );
} );
