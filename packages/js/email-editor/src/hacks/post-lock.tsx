/**
 * External dependencies
 */
import { useEffect } from '@wordpress/element';
import { select, useSelect } from '@wordpress/data';
import { addAction, removeAction } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { storeName } from '../store';

type HeartbeatData = Record< string, unknown > & {
	'wp-refresh-post-lock'?: { post_id?: number | string };
};

const HOOK_NAMESPACE = 'woocommerce/email-editor/post-lock';

/**
 * Keeps the email's post lock while its template is open, and sends "Exit editor" in core's
 * "already being edited" dialog to the email listing.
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

		return () => {
			removeAction( 'heartbeat.send', HOOK_NAMESPACE );
		};
	}, [] );

	useEffect( () => {
		if ( ! listingsUrl ) {
			return undefined;
		}
		// Core's dialog links "Exit editor" to the WordPress post list, which email post types don't use.
		const goToListings = ( event: Event ) => {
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
			// The browser then opens the link as usual, also in a new tab or from its context menu.
			link.href = listingsUrl;
		};
		// `pointerdown` fires for every mouse button, before a middle-click or the context menu
		// opens the link, and `click` covers the keyboard.
		document.addEventListener( 'pointerdown', goToListings, true );
		document.addEventListener( 'click', goToListings, true );
		return () => {
			document.removeEventListener( 'pointerdown', goToListings, true );
			document.removeEventListener( 'click', goToListings, true );
		};
	}, [ listingsUrl ] );

	return null;
}
