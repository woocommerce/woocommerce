/**
 * External dependencies
 */
import { useEffect } from '@wordpress/element';
import { select, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { addAction, removeAction } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { storeName } from '../store';

type PostLockUtils = { unlockNonce?: string; ajaxUrl?: string };

type HeartbeatData = Record< string, unknown > & {
	'wp-refresh-post-lock'?: { post_id?: number | string };
};

const HOOK_NAMESPACE = 'woocommerce/email-editor/post-lock';

/**
 * Keeps the email's post lock while the email is open, releases it when the person leaves the editor,
 * and sends "Exit editor" in core's "already being edited" dialog to the email listing.
 *
 * Core's editor releases the lock on `beforeunload`, which also fires when the person then cancels
 * leaving the page, so the editor doesn't give it the lock taken on load (`initialActivePostLock`)
 * and releases the lock on `pagehide` instead.
 */
export function PostLock() {
	const listingsUrl = useSelect(
		( sel ) => sel( storeName ).getUrls()?.listings,
		[]
	);

	useEffect( () => {
		// After the person opens the template, core's editor asks the heartbeat to refresh
		// the template's lock instead of the email's, even once they're back on the email.
		addAction(
			'heartbeat.send',
			HOOK_NAMESPACE,
			( data: HeartbeatData ) => {
				const refresh = data[ 'wp-refresh-post-lock' ];
				const emailPostId = select( storeName ).getEmailPostId();
				if ( refresh && emailPostId ) {
					refresh.post_id = emailPostId;
				}
			},
			// After core's editor adds the lock it refreshes.
			20
		);

		const releasePostLock = ( event: PageTransitionEvent ) => {
			// The page may come back from the back/forward cache with the editor still open.
			if ( event.persisted ) {
				return;
			}
			const editor = select( editorStore );
			const settings = select( storeName ).getInitialEditorSettings() as {
				initialActivePostLock?: string;
				postLockUtils?: PostLockUtils;
			};
			const emailPostId = select( storeName ).getEmailPostId();
			const activePostLock = editor.getActivePostLock();
			const lock =
				typeof activePostLock === 'string' && activePostLock
					? activePostLock
					: settings.initialActivePostLock;
			const { unlockNonce, ajaxUrl } = settings.postLockUtils ?? {};
			if (
				! lock ||
				! unlockNonce ||
				! ajaxUrl ||
				! emailPostId ||
				editor.isPostLocked()
			) {
				return;
			}
			const data = new window.FormData();
			data.append( 'action', 'wp-remove-post-lock' );
			data.append( '_wpnonce', unlockNonce );
			data.append( 'post_ID', String( emailPostId ) );
			data.append( 'active_post_lock', lock );
			window.navigator.sendBeacon( ajaxUrl, data );
		};
		window.addEventListener( 'pagehide', releasePostLock );

		return () => {
			removeAction( 'heartbeat.send', HOOK_NAMESPACE );
			window.removeEventListener( 'pagehide', releasePostLock );
		};
	}, [] );

	useEffect( () => {
		if ( ! listingsUrl ) {
			return undefined;
		}
		// Core's dialog links "Exit editor" to the WordPress post list, which email post types don't use.
		const goToListings = ( event: MouseEvent ) => {
			const link =
				event.target instanceof Element
					? event.target.closest< HTMLAnchorElement >(
							'.editor-post-locked-modal a[href]'
						)
					: null;
			if (
				! link ||
				new URL( link.href, window.location.href ).pathname.endsWith(
					'/edit.php'
				) === false
			) {
				return;
			}
			// The browser then opens the link as usual, also in a new tab on a modified click.
			link.href = listingsUrl;
		};
		document.addEventListener( 'click', goToListings, true );
		return () => {
			document.removeEventListener( 'click', goToListings, true );
		};
	}, [ listingsUrl ] );

	return null;
}
