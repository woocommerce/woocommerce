/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';
import { optionsStore } from '@woocommerce/data';
import {
	QUEUE_OPTION_NAME,
	STORE_KEY as CES_STORE_KEY,
} from '@woocommerce/customer-effort-score';

/**
 * Internal dependencies
 */
import { getAdminSetting } from '~/utils/admin-settings';
import { QUEUE_OPTION as TRANSIENT_NOTICES_QUEUE } from '~/layout/transient-notices/constants';

/**
 * Put the options the server preloaded into the data stores before anything reads them.
 *
 * Call it before rendering or registering listeners: a read that starts first requests the
 * option even if it's hydrated afterwards. The server preloads `false` for options the user
 * can't read, so those aren't requested either.
 */
export const hydratePreloadedOptions = () => {
	const preloaded: unknown = getAdminSetting( 'preloadOptions', {} );
	// A filter can replace the setting; don't let a bad value stop the page rendering.
	const options =
		preloaded && typeof preloaded === 'object'
			? ( preloaded as Record< string, unknown > )
			: {};
	const { hasStartedResolution } = select( optionsStore );
	const { startResolution, receiveOptions, finishResolution } =
		dispatch( optionsStore );

	Object.entries( options ).forEach( ( [ name, value ] ) => {
		if ( hasStartedResolution( 'getOption', [ name ] ) ) {
			return;
		}
		void startResolution( 'getOption', [ name ] );
		// Queued notices stay hidden for now; showing them needs its own change. Mark the
		// queue resolved without handing over its value, so nothing requests or shows it.
		if ( name !== TRANSIENT_NOTICES_QUEUE ) {
			void receiveOptions( { [ name ]: value } );
		}
		void finishResolution( 'getOption', [ name ] );
	} );

	// The CES store loads its survey queue itself, not through the options store.
	if (
		! ( QUEUE_OPTION_NAME in options ) ||
		select( CES_STORE_KEY ).hasStartedResolution( 'getCesSurveyQueue', [] )
	) {
		return;
	}
	const queue = options[ QUEUE_OPTION_NAME ];
	const cesActions = dispatch( CES_STORE_KEY );
	void cesActions.startResolution( 'getCesSurveyQueue', [] );
	// This runs before render, so drop entries the store can't take rather than throw.
	void cesActions.setCesSurveyQueue(
		Array.isArray( queue )
			? queue.filter( ( item ) => item && typeof item === 'object' )
			: []
	);
	void cesActions.finishResolution( 'getCesSurveyQueue', [] );
};
