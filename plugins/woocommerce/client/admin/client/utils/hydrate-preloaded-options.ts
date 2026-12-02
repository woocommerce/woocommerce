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

/**
 * Put the options the server preloaded into the data stores before anything reads them.
 *
 * Call it before rendering or registering listeners: a read that starts first requests the
 * option even if it's hydrated afterwards. The server preloads `false` for options the user
 * can't read, so those aren't requested either.
 */
export const hydratePreloadedOptions = () => {
	const options: Record< string, unknown > = getAdminSetting(
		'preloadOptions',
		{}
	);
	const { isResolving, hasFinishedResolution } = select( optionsStore );
	const { startResolution, receiveOptions, finishResolution } =
		dispatch( optionsStore );

	Object.entries( options ).forEach( ( [ name, value ] ) => {
		if (
			isResolving( 'getOption', [ name ] ) ||
			hasFinishedResolution( 'getOption', [ name ] )
		) {
			return;
		}
		void startResolution( 'getOption', [ name ] );
		void receiveOptions( { [ name ]: value } );
		void finishResolution( 'getOption', [ name ] );
	} );

	// The CES store loads its survey queue itself, not through the options store.
	const cesStore = select( CES_STORE_KEY );
	if (
		! ( QUEUE_OPTION_NAME in options ) ||
		cesStore.isResolving( 'getCesSurveyQueue', [] ) ||
		cesStore.hasFinishedResolution( 'getCesSurveyQueue', [] )
	) {
		return;
	}
	const queue = options[ QUEUE_OPTION_NAME ];
	const cesActions = dispatch( CES_STORE_KEY );
	void cesActions.startResolution( 'getCesSurveyQueue', [] );
	void cesActions.setCesSurveyQueue( Array.isArray( queue ) ? queue : [] );
	void cesActions.finishResolution( 'getCesSurveyQueue', [] );
};
