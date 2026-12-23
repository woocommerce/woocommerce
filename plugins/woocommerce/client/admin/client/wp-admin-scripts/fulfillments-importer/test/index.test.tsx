/**
 * External dependencies
 */
import { screen } from '@testing-library/react';

// The factory requires React itself so the stub belongs to the same React
// copy as the isolated script that renders it.
jest.mock( '../components/fulfillments-importer-modal', () => {
	const { createElement } = jest.requireActual( 'react' );
	return ( { onClose }: { onClose: () => void } ) =>
		createElement(
			'div',
			{ role: 'dialog' },
			createElement( 'button', { onClick: onClose }, 'Close wizard' )
		);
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

/**
 * The script runs when it is imported, so load it in a fresh module registry
 * for every test and drive React through the act() of that same registry.
 */
function loadScript() {
	let act!: typeof import( 'react' ).act;
	jest.isolateModules( () => {
		( { act } = jest.requireActual( 'react' ) );
		act( () => {
			jest.requireActual( '../index' );
		} );
	} );
	return act;
}

function getImportButton() {
	return screen.getByRole( 'button', { name: 'Import fulfillments' } );
}

describe( 'fulfillments importer script', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		delete window.wcFulfillmentsImporterSettings;
		mockRecordEvent.mockClear();
	} );

	it( 'records one opened event from the orders list for each click on the button', () => {
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;
		const act = loadScript();
		expect( mockRecordEvent ).not.toHaveBeenCalled();

		act( () => getImportButton().click() );
		act( () =>
			screen.getByRole( 'button', { name: 'Close wizard' } ).click()
		);
		act( () => getImportButton().click() );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 );
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			1,
			'fulfillment_import_opened',
			{ source: 'orders_list' }
		);
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			2,
			'fulfillment_import_opened',
			{ source: 'orders_list' }
		);
	} );

	it( 'records one opened event from Tools > Import when the wizard opens on load', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '1',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;
		const act = loadScript();

		// Closing re-renders the script, which must not count as another open.
		act( () =>
			screen.getByRole( 'button', { name: 'Close wizard' } ).click()
		);

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'fulfillment_import_opened',
			{ source: 'tools_import' }
		);

		// A later click is counted as a click, not as another open on load.
		act( () => getImportButton().click() );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 );
		expect( mockRecordEvent ).toHaveBeenLastCalledWith(
			'fulfillment_import_opened',
			{ source: 'orders_list' }
		);
	} );

	it( 'records no opened event when the wizard stays closed on load', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;

		loadScript();

		expect( mockRecordEvent ).not.toHaveBeenCalled();
	} );

	it( 'still opens the wizard on load and on a click when recording the event throws', () => {
		mockRecordEvent.mockImplementation( () => {
			throw new Error( 'A Tracks filter failed.' );
		} );
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '1',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;

		const act = loadScript();
		const closeButton = screen.getByRole( 'button', {
			name: 'Close wizard',
		} );
		act( () => closeButton.click() );
		act( () => getImportButton().click() );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 );
		expect(
			screen.getByRole( 'button', { name: 'Close wizard' } )
		).toBeInTheDocument();
		mockRecordEvent.mockReset();
	} );

	it( 'adds the import button right after the "Add order" link, with the wizard closed', () => {
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;

		loadScript();

		const addOrder = screen.getByRole( 'link', { name: 'Add order' } );
		expect( addOrder.nextElementSibling ).toContainElement(
			getImportButton()
		);
		expect( getImportButton() ).toHaveClass( 'page-title-action' );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'does nothing on a page without the mount point', () => {
		document.body.innerHTML = ORDERS_HEADING;

		loadScript();

		expect(
			screen.queryByRole( 'button', { name: 'Import fulfillments' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Add order' } ).nextElementSibling
		).toHaveClass( 'wp-header-end' );
	} );

	it( 'opens the wizard from the button, and again after it is closed', () => {
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;
		const act = loadScript();

		act( () => getImportButton().click() );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();

		act( () =>
			screen.getByRole( 'button', { name: 'Close wizard' } ).click()
		);
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();

		act( () => getImportButton().click() );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
	} );

	it.each( [
		[ 'is-open', 1 ],
		[ 'is-closed', 0 ],
	] )(
		'opens the wizard, sending Escape to the drawer only when it is open (%s)',
		( drawerState, escapes ) => {
			document.body.innerHTML =
				ORDERS_HEADING +
				MOUNT_POINT +
				`<div class="woocommerce-fulfillment-drawer__panel ${ drawerState }"></div>`;
			const act = loadScript();
			const onKeyDown = jest.fn();
			document.addEventListener( 'keydown', onKeyDown );

			act( () => getImportButton().click() );
			document.removeEventListener( 'keydown', onKeyDown );

			expect( onKeyDown ).toHaveBeenCalledTimes( escapes );
			if ( escapes ) {
				expect( onKeyDown.mock.calls[ 0 ][ 0 ].key ).toBe( 'Escape' );
			}
			expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		}
	);

	it( 'focuses the button on close, even when focus was returned elsewhere', () => {
		document.body.innerHTML =
			ORDERS_HEADING + MOUNT_POINT + '<button>Order row</button>';
		const act = loadScript();
		act( () => getImportButton().click() );
		screen.getByRole( 'button', { name: 'Order row' } ).focus();

		act( () =>
			screen.getByRole( 'button', { name: 'Close wizard' } ).click()
		);

		expect( getImportButton() ).toHaveFocus();
	} );

	it( 'opens the wizard on load when the server asks for it', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '1',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;

		loadScript();

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( getImportButton() ).not.toHaveFocus();
	} );

	it( 'moves focus to the button when a wizard that opened on load is closed', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '1',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;
		const act = loadScript();

		act( () =>
			screen.getByRole( 'button', { name: 'Close wizard' } ).click()
		);

		expect( getImportButton() ).toHaveFocus();
	} );

	it( 'opens the wizard on load even when the screen has no "Add order" link', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '1',
		};
		document.body.innerHTML =
			'<div class="wrap"><h1>Orders</h1></div>' + MOUNT_POINT;

		loadScript();

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Import fulfillments' } )
		).not.toBeInTheDocument();
	} );

	it( 'keeps the wizard closed on load when the server sends an empty flag', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			autoOpen: '',
		};
		document.body.innerHTML = ORDERS_HEADING + MOUNT_POINT;

		loadScript();

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
