/**
 * External dependencies
 */
import React from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';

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

const NOTHING_IMPORTED = { ...SUMMARY, created: 0, failed: 1 };

const ONE_ROW_CREATED = {
	processed: 1,
	total: 2,
	done: false,
	counts: { created: 1, updated: 0, skipped: 0, failed: 0, notified: 0 },
	rows: [],
};

jest.mock( '../../utils/reload-page' );

// The step stubs carry the class and heading the real steps render, and
// buttons that drive the reducer, so the window's own rules are tested alone.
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
						dispatch( {
							type: 'CHUNK_OK',
							payload: ONE_ROW_CREATED,
						} )
					}
				>
					Import a row
				</button>
				<button
					onClick={ () =>
						dispatch( { type: 'FINISH', summary: SUMMARY } )
					}
				>
					Finish
				</button>
				<button
					onClick={ () =>
						dispatch( {
							type: 'FINISH',
							summary: NOTHING_IMPORTED,
						} )
					}
				>
					Finish with nothing imported
				</button>
			</div>
		)
);
jest.mock(
	'../steps/summary-step',
	() =>
		( { dispatch, onClose }: StepComponentProps ) => (
			<div className="woocommerce-fulfillment-importer-step">
				<h2 tabIndex={ -1 }>Summary stub</h2>
				<button onClick={ () => dispatch( { type: 'RESET' } ) }>
					Import another file
				</button>
				<button onClick={ onClose }>Done</button>
			</div>
		)
);

/**
 * Internal dependencies
 */
import FulfillmentsImporterModal from '../fulfillments-importer-modal';
import { reloadPage } from '../../utils/reload-page';

function goToImportStep() {
	fireEvent.click( screen.getByRole( 'button', { name: 'Go to mapping' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Go to import' } ) );
}

function pressEscape() {
	fireEvent.keyDown( screen.getByRole( 'dialog' ), {
		key: 'Escape',
		code: 'Escape',
		keyCode: 27,
	} );
}

// The window asks to close only after its closing animation, which ends on
// a timer when no animation event arrives.
async function finishClosingAnimation() {
	await act( async () => {
		await jest.advanceTimersByTimeAsync( 1000 );
	} );
}

describe( 'FulfillmentsImporterModal', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'opens on the upload step in a dialog named after the wizard', () => {
		render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );

		const dialog = screen.getByRole( 'dialog', {
			name: 'Import fulfillments',
		} );
		expect(
			within( dialog ).getByRole( 'heading', { name: 'Upload stub' } )
		).toBeInTheDocument();
		const steps = within(
			within( dialog ).getByRole( 'list', { name: 'Import steps' } )
		).getAllByRole( 'listitem' );
		expect( steps[ 0 ] ).toHaveAttribute( 'aria-current', 'step' );
		expect( steps[ 0 ] ).toHaveTextContent( 'Upload' );
		// The window sets the first focus itself. Only a step change moves it.
		expect(
			within( dialog ).getByRole( 'heading', { name: 'Upload stub' } )
		).not.toHaveFocus();
	} );

	it( 'closes from the close button before the import starts', async () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );

		fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
		await finishClosingAnimation();

		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'closes from the Escape key before the import starts', async () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );

		pressEscape();
		await finishClosingAnimation();

		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'cannot be closed while the import runs', async () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );

		goToImportStep();

		expect(
			screen.queryByRole( 'button', { name: 'Close' } )
		).not.toBeInTheDocument();
		pressEscape();
		await finishClosingAnimation();
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'stays open when the import starts while the window is closing', async () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Go to mapping' } )
		);

		pressEscape();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Go to import' } )
		);
		await finishClosingAnimation();

		expect( onClose ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'heading', { name: 'Import stub' } )
		).toBeInTheDocument();
	} );

	it( 'can be closed once the import stops with an error', async () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );

		goToImportStep();
		fireEvent.click( screen.getByRole( 'button', { name: 'Fail' } ) );

		fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
		await finishClosingAnimation();
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'moves focus to the heading of the step it switches to', () => {
		render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Go to mapping' } )
		);

		expect(
			screen.getByRole( 'heading', { name: 'Mapping stub' } )
		).toHaveFocus();
	} );

	it( 'moves focus to the summary heading when the import finishes, and closes from the step button', () => {
		const onClose = jest.fn();
		render( <FulfillmentsImporterModal onClose={ onClose } /> );

		goToImportStep();
		fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );

		expect(
			screen.getByRole( 'heading', { name: 'Summary stub' } )
		).toHaveFocus();
		fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) );
		expect( onClose ).toHaveBeenCalledTimes( 1 );
	} );

	describe( 'refreshing the orders list on close', () => {
		beforeEach( () => {
			jest.mocked( reloadPage ).mockClear();
		} );

		it( 'does not reload when the window closes before an import', async () => {
			const onClose = jest.fn();
			render( <FulfillmentsImporterModal onClose={ onClose } /> );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Go to mapping' } )
			);

			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
			await finishClosingAnimation();

			expect( onClose ).toHaveBeenCalledTimes( 1 );
			expect( reloadPage ).not.toHaveBeenCalled();
		} );

		it( 'does not reload after an import that created and updated nothing', () => {
			const onClose = jest.fn();
			render( <FulfillmentsImporterModal onClose={ onClose } /> );
			goToImportStep();
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Finish with nothing imported',
				} )
			);

			fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) );

			expect( onClose ).toHaveBeenCalledTimes( 1 );
			expect( reloadPage ).not.toHaveBeenCalled();
		} );

		it( 'reloads after an import, closed with Done', () => {
			const onClose = jest.fn();
			render( <FulfillmentsImporterModal onClose={ onClose } /> );
			goToImportStep();
			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );

			fireEvent.click( screen.getByRole( 'button', { name: 'Done' } ) );

			expect( onClose ).toHaveBeenCalledTimes( 1 );
			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reloads after an import, closed with the close button', async () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );

			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
			await finishClosingAnimation();

			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reloads after an import, closed with Escape', async () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );

			pressEscape();
			await finishClosingAnimation();

			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reloads when the merchant chose to import another file and then closed', async () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Import another file' } )
			);

			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
			await finishClosingAnimation();

			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reloads when an import stopped with an error before any chunk result arrived', async () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			fireEvent.click( screen.getByRole( 'button', { name: 'Fail' } ) );

			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
			await finishClosingAnimation();

			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'reloads when an import stopped with an error after it created a fulfillment', async () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Import a row' } )
			);
			fireEvent.click( screen.getByRole( 'button', { name: 'Fail' } ) );

			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
			await finishClosingAnimation();

			expect( reloadPage ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'warning before the page is left', () => {
		// True when a listener asked the browser to confirm leaving the page.
		function leavingIsBlocked() {
			const event = new Event( 'beforeunload', { cancelable: true } );
			window.dispatchEvent( event );
			return event.defaultPrevented;
		}

		it( 'does not warn before the import starts', () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			expect( leavingIsBlocked() ).toBe( false );

			fireEvent.click(
				screen.getByRole( 'button', { name: 'Go to mapping' } )
			);
			expect( leavingIsBlocked() ).toBe( false );
		} );

		it( 'warns while the import runs, and stops once it finishes', () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();
			expect( leavingIsBlocked() ).toBe( true );

			fireEvent.click( screen.getByRole( 'button', { name: 'Finish' } ) );
			expect( leavingIsBlocked() ).toBe( false );
		} );

		it( 'stops warning when the import fails, and warns again on retry', () => {
			render( <FulfillmentsImporterModal onClose={ jest.fn() } /> );
			goToImportStep();

			fireEvent.click( screen.getByRole( 'button', { name: 'Fail' } ) );
			expect( leavingIsBlocked() ).toBe( false );

			fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
			expect( leavingIsBlocked() ).toBe( true );
		} );

		it( 'stops warning when the window goes away during an import', () => {
			const { unmount } = render(
				<FulfillmentsImporterModal onClose={ jest.fn() } />
			);
			goToImportStep();
			expect( leavingIsBlocked() ).toBe( true );

			unmount();
			expect( leavingIsBlocked() ).toBe( false );
		} );
	} );
} );
