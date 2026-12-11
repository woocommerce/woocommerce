/**
 * Internal dependencies
 */
import { config } from './config';

/**
 * Ask an admin request to collect the settings screens when what is stored is out of date, so that the search
 * box and the abilities find what only exists in admin screens. The page asks once it has loaded, so that it
 * doesn't wait for the collection.
 */
export const requestCollection = () => {
	if ( ! config.needsCollection ) {
		return;
	}

	window
		.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams( {
				action: config.collectAction,
				_ajax_nonce: config.collectNonce,
			} ),
		} )
		// Searches still work without it: they collect what they can see.
		.catch( () => undefined );
};
