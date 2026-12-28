/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import type { StepComponentProps } from '../steps/types';

const PREPARED = {
	token: 'tok',
	headers: [ 'order', 'tracking', 'carrier' ],
	sample: [ '1', 'T-1', 'UPS' ],
	total: 1,
	detected_mapping: {
		'0': 'order_number' as const,
		'1': 'tracking_number' as const,
		'2': 'shipment_provider' as const,
	},
	delimiter: ',',
};

const SUMMARY = {
	created: 1,
	updated: 0,
	skipped: 0,
	failed: 0,
	notified: 0,
	rows: [],
};

jest.mock( '../../utils/leave-importer' );

// The step stubs carry the class and heading the real steps render, and
// buttons that drive the reducer, so the screen's own rules are tested alone.
jest.mock(
	'../steps/upload-step',
	() =>
		( { dispatch }: StepComponentProps ) => (
			<div className="woocommerce-fulfillment-importer-step">
				<h2 tabIndex={ -1 }>Upload stub</h2>
				<button
					onClick={ () =>
						dispatch( { type: 'PREPARE_OK', payload: PREPARED } )
					}
				>
					Go to mapping
				</button>
			</div>
		)
);
jest.mock(
	'../steps/mapping-step',
	() =>
		( { dispatch }: StepComponentProps ) => (
			<div className="woocommerce-fulfillment-importer-step">
				<h2 tabIndex={ -1 }>Mapping stub</h2>
				<button onClick={ () => dispatch( { type: 'GO_IMPORT' } ) }>
					Go to import
				</button>
			</div>
		)
);
jest.mock(
	'../steps/import-step',
	() =>
		( { dispatch }: StepComponentProps ) => (
			<div className="woocommerce-fulfillment-importer-step">
				<h2 tabIndex={ -1 }>Import stub</h2>
				<button
					onClick={ () =>
						dispatch( { type: 'ERROR', message: 'Chunk failed.' } )
					}
				>
					Fail
				</button>
				<button onClick={ () => dispatch( { type: 'CLEAR_ERROR' } ) }>
					Retry
				</button>
				<button
					onClick={ () =>
						dispatch( { type: 'FINISH', summary: SUMMARY } )
					}
				>
					Finish
				</button>
			</div>
		)
);
jest.mock(
	'../steps/summary-step',
	() =>
		( { onClose }: StepComponentProps ) => (
			<div className="woocommerce-fulfillment-importer-step">
				<h2 tabIndex={ -1 }>Summary stub</h2>
				<button onClick={ onClose }>Done</button>
			</div>
		)
);

/**
 * Internal dependencies
 */
import FulfillmentsImporterPage from '../fulfillments-importer-page';
import { leaveImporter } from '../../utils/leave-importer';

function goToImportStep() {
	fireEvent.click( screen.getByRole( 'button', { name: 'Go to mapping' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Go to import' } ) );
}

describe( 'FulfillmentsImporterPage', () => {
	beforeEach( () => {
		jest.mocked( leaveImporter ).mockClear();
	} );

	it( 'opens on the upload step, with no dialog around it', () => {
		render( <FulfillmentsImporterPage /> );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'Upload stub' } )
		).toBeInTheDocument();
		const steps = within(
			screen.getByRole( 'list', { name: 'Import steps' } )
		).getAllByRole( 'listitem' );
		expect( steps[ 0 ] ).toHaveAttribute( 'aria-current', 'step' );
		expect( steps[ 0 ] ).toHaveTextContent( 'Upload' );
		// The screen sets no focus of its own. Only a step change moves it.
		expect(
			screen.getByRole( 'heading', { name: 'Upload stub' } )
		).not.toHaveFocus();
	} );

	it( 'moves focus to the heading of the step it switches to', () => {
		render( <FulfillmentsImporterPage /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Go to mapping' } )
		);

		expect(
			screen.getByRole( 'heading', { name: 'Mapping stub' } )
		).toHaveFocus();
	} );

	it( 'moves focus to the summary heading when the import finishes, and leaves from the step button', () => {
		render( <FulfillmentsImporterPage /> );

		goToImportStep();
		fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );

		expect(
			screen.getByRole( 'heading', { name: 'Summary stub' } )
		).toHaveFocus();

		fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) );
		expect( leaveImporter ).toHaveBeenCalledTimes( 1 );
	} );

	describe( 'warning before the page is left', () => {
		// True when a listener asked the browser to confirm leaving the page.
		function leavingIsBlocked() {
			const event = new Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( event );
			return event.defaultPrevented;
		}

		it( 'does not warn before the import starts', () => {
			render( <FulfillmentsImporterPage /> );
			expect( leavingIsBlocked() ).toBe( false );

			fireEvent.click(
				screen.getByRole( 'button', { name: 'Go to mapping' } )
			);
			expect( leavingIsBlocked() ).toBe( false );
		} );

		it( 'warns while the import runs, and stops once it finishes', () => {
			render( <FulfillmentsImporterPage /> );
			goToImportStep();
			expect( leavingIsBlocked() ).toBe( true );

			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			expect( leavingIsBlocked() ).toBe( false );
		} );

		it( 'stops warning when the import fails, and warns again on retry', () => {
			render( <FulfillmentsImporterPage /> );
			goToImportStep();

			fireEvent.click( screen.getByRole( 'button', { name: 'Fail' } ) );
			expect( leavingIsBlocked() ).toBe( false );

			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
			expect( leavingIsBlocked() ).toBe( true );
		} );

		it( 'stops warning when the wizard goes away during an import', () => {
			const { unmount } = render( <FulfillmentsImporterPage /> );
			goToImportStep();
			expect( leavingIsBlocked() ).toBe( true );

			unmount();
			expect( leavingIsBlocked() ).toBe( false );
		} );
	} );
} );
