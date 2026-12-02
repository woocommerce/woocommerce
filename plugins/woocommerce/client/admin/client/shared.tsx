/**
 * This file is shared between the index.tsx and embed.tsx files.
 */

/**
 * External dependencies
 */
import { CustomerEffortScoreTracksContainer } from '@woocommerce/customer-effort-score';
import { createRoot } from '@wordpress/element';
import debugFactory from 'debug';

/**
 * Internal dependencies
 */
import { getAdminSetting } from '~/utils/admin-settings';

const debug = debugFactory( 'wc-admin:client' );

export const renderCustomerEffortScoreTracks = ( root: HTMLElement ) => {
	if ( ! root ) {
		debug( 'Customer Effort Score Tracks root not found' );
		return;
	}

	// The survey queue is read from the options endpoint, which requires manage_woocommerce.
	const user = getAdminSetting( 'currentUserData' );
	if ( ! user?.is_super_admin && ! user?.capabilities?.manage_woocommerce ) {
		return;
	}

	createRoot(
		root.insertBefore( document.createElement( 'div' ), null )
	).render( <CustomerEffortScoreTracksContainer /> );
};
