/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { createElement } from '@wordpress/element';

/**
 * Internal dependencies
 */
import ReportSummary from '../';

const mockSelect = () => ( {
	getSetting: () => ( {
		woocommerce_default_date_range: 'period=year&compare=previous_period',
	} ),
} );

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	withSelect: ( mapSelect ) => ( WrappedComponent ) => ( props ) => (
		<WrappedComponent { ...props } { ...mapSelect( mockSelect, props ) } />
	),
} ) );

describe( 'ReportSummary with a search that matched nothing', () => {
	it( "names the comparison from the store's default date range", () => {
		const chart = { key: 'amount', label: 'Discounted', type: 'currency' };
		render(
			<ReportSummary
				charts={ [ chart ] }
				endpoint="coupons"
				query={ { search: 'no-such-coupon' } }
				selectedChart={ chart }
			/>
		);

		expect(
			screen.getByRole( 'menuitem', { name: /from Previous year:/ } )
		).toBeInTheDocument();
	} );
} );
