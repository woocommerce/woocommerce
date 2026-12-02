/**
 * External dependencies
 */
import { controls } from '@wordpress/data';
import { optionsStore } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { setCesSurveyQueue } from './actions';
import { QUEUE_OPTION_NAME } from './constants';

// Read through the options store so a preloaded queue isn't fetched again. A failed
// read leaves the queue empty.
export function* getCesSurveyQueue() {
	const queue = yield controls.resolveSelect(
		optionsStore,
		'getOption',
		QUEUE_OPTION_NAME
	);

	yield setCesSurveyQueue( Array.isArray( queue ) ? queue : [] );
}
