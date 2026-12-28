/**
 * External dependencies
 */
import {
	addExitPage,
	removeExitPage,
} from '@woocommerce/customer-effort-score';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { hydratePreloadedOptions } from '~/utils/hydrate-preloaded-options';

const ACTION_NAME = 'import_products';

( () => {
	const query: { step?: string; page?: string } = getQuery();

	if ( query.page !== 'product_importer' ) {
		return;
	}

	if ( query.step === 'done' ) {
		removeExitPage( ACTION_NAME );
		return;
	}

	// addExitPage reads woocommerce_allow_tracking straight away. Without the WooCommerce header
	// nothing else hydrates options on this page. With it, whichever call runs first does the work.
	hydratePreloadedOptions();
	void addExitPage( ACTION_NAME );
} )();
