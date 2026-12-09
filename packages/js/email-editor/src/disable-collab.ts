/**
 * External dependencies
 */
import { addFilter, hasFilter } from '@wordpress/hooks';

/**
 * WordPress 7.0 introduces Real-time Collaboration. The email editor does not
 * yet fully support it, so we temporarily opt out by clearing sync providers.
 */
export function disableCollab() {
	if (
		hasFilter( 'sync.providers', 'woocommerce/email-editor/disable-collab' )
	) {
		return;
	}

	if ( window._wpCollaborationEnabled ) {
		window._wpCollaborationEnabled = false;
	}

	addFilter(
		'sync.providers',
		'woocommerce/email-editor/disable-collab',
		() => [],
		1000
	);
}
