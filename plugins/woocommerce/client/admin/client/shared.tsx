/**
 * This file is shared between the index.tsx and embed.tsx files.
 */

/**
 * External dependencies
 */
import { CustomerEffortScoreTracksContainer } from '@woocommerce/customer-effort-score';
import { withOptionsHydration } from '@woocommerce/data';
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

	// This root renders separately from the page layout, so it hydrates the preloaded
	// options (including the survey queue) itself.
	const HydratedTracksContainer = withOptionsHydration(
		getAdminSetting( 'preloadOptions', {} )
	)( CustomerEffortScoreTracksContainer );

	createRoot(
		root.insertBefore( document.createElement( 'div' ), null )
	).render( <HydratedTracksContainer /> );
};
