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
// The store barrel pulls in `@wordpress/components` through the events module,
// which Jest cannot transform.
jest.mock( '../../store', () => ( { storeName: 'email-editor/editor' } ) );

const mockedSelect = select as unknown as jest.Mock;

function mockStores( listingsUrl = '' ) {
	mockedSelect.mockImplementation( () => ( {
		getEmailPostId: () => 12,
		getUrls: () => ( { listings: listingsUrl } ),
	} ) );
}

describe( 'PostLock', () => {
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

	it( 'sends "Exit editor" in the locked dialog to the email listing', () => {
		mockStores( '/wp-admin/admin.php?page=emails' );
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
		expect( exitClick.defaultPrevented ).toBe( false );
		expect( exitEditor.getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=emails'
		);
		unmount();
	} );

	it( 'sends "Exit editor" to the email listing before a middle-click or the context menu opens it', () => {
		mockStores( '/wp-admin/admin.php?page=emails' );
		const { unmount } = render( <PostLock /> );
		document.body.innerHTML =
			'<div class="editor-post-locked-modal"><a href="/wp-admin/edit.php?post_type=email">Exit editor</a></div>';
		const [ exitEditor ] = Array.from( document.querySelectorAll( 'a' ) );

		exitEditor.dispatchEvent(
			new window.Event( 'pointerdown', { bubbles: true } )
		);

		expect( exitEditor.getAttribute( 'href' ) ).toBe(
			'/wp-admin/admin.php?page=emails'
		);
		unmount();
	} );
} );
