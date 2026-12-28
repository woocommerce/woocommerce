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

	// The listener reads woocommerce_allow_tracking straight away. Without the WooCommerce header
	// nothing else hydrates options on this page; where it does, this call does nothing.
	hydratePreloadedOptions();
	void addExitPage( ACTION_NAME );
} )();
