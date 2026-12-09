/**
 * External dependencies
 */
import { lazy, Suspense } from '@wordpress/element';

/**
 * Internal dependencies
 */
import type { EmbeddedBodyProps } from '../embedded-body-layout/embedded-body-props';

const SalesReadiness = lazy(
	() => import( /* webpackChunkName: "sales-readiness" */ './index' )
);

/**
 * WooCommerce > Status > AI shopping health. The PHP tab prints nothing, so the page renders below the tabs.
 */
export const SalesReadinessStatusTab = ( { page, tab }: EmbeddedBodyProps ) => {
	if ( page !== 'wc-status' || tab !== 'ai-shopping-health' ) {
		return null;
	}

	return (
		<Suspense fallback={ null }>
			<SalesReadiness />
		</Suspense>
	);
};
