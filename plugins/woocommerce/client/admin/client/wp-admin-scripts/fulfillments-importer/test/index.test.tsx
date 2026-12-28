/**
 * External dependencies
 */
import { screen } from '@testing-library/react';

// The factory requires React itself so the stub belongs to the same React
// copy as the isolated script that renders it.
jest.mock( '../components/fulfillments-importer-page', () => {
	const { createElement } = jest.requireActual( 'react' );
	return () => createElement( 'div', null, 'Import wizard' );
} );

// Every isolated registry gets its own copy of the mock module, so they all
// report to this one function.
const mockRecordEvent = jest.fn();
jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: ( ...args: unknown[] ) => mockRecordEvent( ...args ),
} ) );

const MOUNT_POINT = '<div id="wc_fulfillments_importer_panel_container"></div>';
const ORDERS_HEADING =
	'<div class="wrap"><h1>Orders</h1><a class="page-title-action" href="#">Add order</a><hr class="wp-header-end"></div>';
const IMPORTER_URL =
	'/wp-admin/admin.php?page=wc-fulfillments-importer&source=orders_list';

/**
 * The script runs when it is imported, so load it in a fresh module registry
 * for every test and drive React through the act() of that same registry.
 */
function loadScript() {
	jest.isolateModules( () => {
		const { act } = jest.requireActual( 'react' );
		act( () => {
			jest.requireActual( '../index' );
		} );
	} );
}

describe( 'fulfillments importer script', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		delete window.wcFulfillmentsImporterSettings;
		mockRecordEvent.mockClear();
	} );

	describe( 'on the import screen', () => {
		it( 'renders the wizard into the mount point', () => {
			document.body.innerHTML = MOUNT_POINT;

			loadScript();

			expect( screen.getByText( 'Import wizard' ) ).toBeInTheDocument();
		} );

		it.each( [ [ 'orders_list' ], [ 'tools_import' ], [ 'direct' ] ] )(
			'records one opened event naming the %s source',
			( source ) => {
				window.wcFulfillmentsImporterSettings = { source };
				document.body.innerHTML = MOUNT_POINT;

				loadScript();

				expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
				expect( mockRecordEvent ).toHaveBeenCalledWith(
					'fulfillment_import_opened',
					{ source }
				);
			}
		);

		it( 'records the event as direct when the server named no source', () => {
			document.body.innerHTML = MOUNT_POINT;

			loadScript();

			expect( mockRecordEvent ).toHaveBeenCalledWith(
				'fulfillment_import_opened',
				{ source: 'direct' }
			);
		} );

		it( 'still renders the wizard when recording the event throws', () => {
			mockRecordEvent.mockImplementation( () => {
				throw new Error( 'A Tracks filter failed.' );
			} );
			document.body.innerHTML = MOUNT_POINT;

			loadScript();

			expect( screen.getByText( 'Import wizard' ) ).toBeInTheDocument();
			mockRecordEvent.mockReset();
		} );
	} );

	describe( 'on the orders list', () => {
		beforeEach( () => {
			window.wcFulfillmentsImporterSettings = {
				importerUrl: IMPORTER_URL,
			};
		} );

		it( 'adds the link right after the "Add order" link, without the wizard', () => {
			document.body.innerHTML = ORDERS_HEADING;

			loadScript();

			const link = screen.getByRole( 'link', {
				name: 'Import fulfillments',
			} );
			expect(
				screen.getByRole( 'link', { name: 'Add order' } )
					.nextElementSibling
			).toBe( link );
			expect( link ).toHaveAttribute( 'href', IMPORTER_URL );
			expect( link ).toHaveClass( 'page-title-action' );
			expect(
				screen.queryByText( 'Import wizard' )
			).not.toBeInTheDocument();
			expect( mockRecordEvent ).not.toHaveBeenCalled();
		} );

		it( 'adds no link on a screen without one that adds an order', () => {
			document.body.innerHTML = '<div class="wrap"><h1>Orders</h1></div>';

			loadScript();

			expect(
				screen.queryByRole( 'link', { name: 'Import fulfillments' } )
			).not.toBeInTheDocument();
		} );
	} );

	it( 'does nothing on a screen the server sent no settings for', () => {
		document.body.innerHTML = ORDERS_HEADING;

		loadScript();

		expect(
			screen.queryByRole( 'link', { name: 'Import fulfillments' } )
		).not.toBeInTheDocument();
		expect( screen.queryByText( 'Import wizard' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Add order' } ).nextElementSibling
		).toHaveClass( 'wp-header-end' );
	} );
} );
