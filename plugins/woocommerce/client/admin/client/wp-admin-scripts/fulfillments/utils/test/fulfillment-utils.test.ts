/**
 * External dependencies
 */
import { resolveSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import '../../test-helper/global-mock';
import { refreshOrderFulfillmentStatus } from '../fulfillment-utils';

jest.mock( '@wordpress/data', () => ( {
	dispatch: () => ( { invalidateResolution: jest.fn() } ),
	resolveSelect: jest.fn(),
} ) );

jest.mock( '../../data/store', () => ( { store: {} } ) );

describe( 'refreshOrderFulfillmentStatus', () => {
	it( 'updates the label and the status of the badge together', async () => {
		document.body.innerHTML = `<table><tbody><tr class="order-7"><td class="fulfillment_status">
			<mark data-fulfillment-status="no_fulfillments"><span>No fulfillments</span></mark>
		</td></tr></tbody></table>`;
		( resolveSelect as jest.Mock ).mockReturnValue( {
			getOrder: async () => ( {
				meta_data: [
					{ key: '_fulfillment_status', value: 'fulfilled' },
				],
			} ),
		} );

		await refreshOrderFulfillmentStatus( 7 );

		const badge = document.querySelector( 'mark' );
		expect( badge ).toHaveTextContent( 'Fulfilled' );
		expect( badge ).toHaveAttribute(
			'data-fulfillment-status',
			'fulfilled'
		);
	} );
} );
