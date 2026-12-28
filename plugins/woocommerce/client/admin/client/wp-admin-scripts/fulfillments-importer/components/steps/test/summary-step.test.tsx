/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { recordEvent } from '@woocommerce/tracks';

jest.mock( '../../importer-summary', () => () => (
	<div>SUMMARY_PANEL_STUB</div>
) );

jest.mock( '../../../utils/csv', () => ( {
	downloadCsv: jest.fn(),
	buildFailedRowsCsv: jest.fn( () => 'CSV_CONTENT' ),
} ) );

jest.mock( '../../../data/api', () => ( {
	prepare: jest.fn(),
} ) );

jest.mock( '@woocommerce/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import SummaryStep from '../summary-step';
import { prepare } from '../../../data/api';
import { buildFailedRowsCsv, downloadCsv } from '../../../utils/csv';
import {
	createInitialState,
	importerReducer,
	type ImporterAction,
	type ImporterState,
} from '../../../hooks/use-importer-state';
import type { ImporterRowResult } from '../../../data/types';

const mockedPrepare = prepare as jest.MockedFunction< typeof prepare >;
const mockedDownloadCsv = downloadCsv as jest.MockedFunction<
	typeof downloadCsv
>;
const mockedBuildFailedRowsCsv = buildFailedRowsCsv as jest.MockedFunction<
	typeof buildFailedRowsCsv
>;
const mockedRecordEvent = recordEvent as jest.MockedFunction<
	typeof recordEvent
>;

const FAILED_ROWS: ImporterRowResult[] = [
	{
		row: 3,
		status: 'failed',
		code: 'order_not_found',
		message: 'Order not found for order number "x".',
		order_number: 'x',
	},
	{
		row: 5,
		status: 'failed',
		code: 'order_not_found',
		message: 'Order not found for order number "y".',
		order_number: 'y',
	},
];

// One byte per char code, so a test can hold bytes that are not UTF-8.
function bytesOf( text: string ): ArrayBuffer {
	return Uint8Array.from( text, ( char ) => char.charCodeAt( 0 ) ).buffer;
}

function buildFailedState( overrides: Partial< ImporterState > = {} ) {
	const state = createInitialState();
	state.step = 'summary';
	state.file = new File( [ 'a,b,c' ], 'orders.csv' );
	state.fileBytes = bytesOf( 'a,b,c\n1,2,3\n' );
	state.delimiter = ',';
	state.summary = {
		created: 0,
		updated: 0,
		skipped: 0,
		failed: 2,
		notified: 0,
		rows: FAILED_ROWS,
	};
	return Object.assign( state, overrides );
}

function renderStep(
	state: ImporterState,
	dispatched: ImporterAction[] = [],
	onClose = jest.fn()
) {
	const step = ( next: ImporterState ) => (
		<SummaryStep
			state={ next }
			dispatch={ ( action: ImporterAction ) => {
				dispatched.push( action );
			} }
			onClose={ onClose }
		/>
	);
	const { rerender, unmount } = render( step( state ) );
	return {
		unmount,
		rerender: ( next: ImporterState ) => rerender( step( next ) ),
	};
}

const PREPARED = {
	token: 'fresh',
	headers: [ 'a', 'b', 'c' ],
	sample: [ '1', '2', '3' ],
	total: 2,
	detected_mapping: {},
	delimiter: ',',
};

/**
 * Queue a prepare call that stays pending until resolved here. With
 * rejectOnAbort it rejects with an AbortError when its signal is aborted,
 * like apiFetch does.
 */
function deferredPrepare( rejectOnAbort = false ) {
	let resolve!: ( response: typeof PREPARED ) => void;
	let reject!: ( error: unknown ) => void;
	const seen: { signal?: AbortSignal } = {};
	const promise = new Promise< typeof PREPARED >( ( res, rej ) => {
		resolve = res;
		reject = rej;
	} );
	mockedPrepare.mockImplementationOnce( ( args ) => {
		seen.signal = args.signal;
		if ( rejectOnAbort ) {
			args.signal?.addEventListener( 'abort', () =>
				reject( new DOMException( 'Aborted', 'AbortError' ) )
			);
		}
		return promise;
	} );
	return { resolve, seen, promise };
}

/**
 * Wait until the step has handled the pending prepare. The step awaited the
 * same promise first, so its continuation runs before this one.
 */
async function settle( promise: Promise< unknown > ) {
	await act( async () => {
		await promise.catch( () => undefined );
	} );
}

// The Blob of jsdom has no arrayBuffer().
function readBytes( file: File ): Promise< number[] > {
	return new Promise( ( resolve ) => {
		const reader = new window.FileReader();
		reader.onload = () =>
			resolve(
				Array.from( new Uint8Array( reader.result as ArrayBuffer ) )
			);
		reader.readAsArrayBuffer( file );
	} );
}

describe( 'SummaryStep', () => {
	beforeEach( () => {
		mockedPrepare.mockReset();
		mockedDownloadCsv.mockClear();
		mockedBuildFailedRowsCsv.mockClear();
		mockedRecordEvent.mockClear();
	} );

	it( 'records the download with the number of failed rows in the file', async () => {
		const state = buildFailedState();
		state.summary = {
			...state.summary!,
			created: 4,
			failed: 3,
			rows: [
				...FAILED_ROWS,
				{
					row: 2,
					status: 'created',
					message: 'Fulfillment created.',
					order_number: '10',
					order_id: 10,
				},
			],
		};

		renderStep( state );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		await waitFor( () => {
			expect( mockedDownloadCsv ).toHaveBeenCalledTimes( 1 );
		} );
		expect( mockedRecordEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockedRecordEvent ).toHaveBeenCalledWith(
			'fulfillment_import_failed_rows_downloaded',
			{ failed_rows: 2 }
		);
	} );

	it( 'records no download when the file cannot be read', async () => {
		const state = buildFailedState( { fileBytes: null } );
		state.file = {
			name: 'orders.csv',
			arrayBuffer: () => Promise.reject( new Error( 'gone' ) ),
		} as unknown as File;

		const dispatched: ImporterAction[] = [];
		renderStep( state, dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		await waitFor( () => {
			expect(
				dispatched.find( ( a ) => a.type === 'ERROR' )
			).toBeTruthy();
		} );
		expect( mockedRecordEvent ).not.toHaveBeenCalled();
	} );

	it( 'shows no error after a download when recording the event throws', async () => {
		mockedRecordEvent.mockImplementationOnce( () => {
			throw new Error( 'A Tracks filter failed.' );
		} );
		const dispatched: ImporterAction[] = [];

		renderStep( buildFailedState(), dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		await waitFor( () => {
			expect( mockedRecordEvent ).toHaveBeenCalledTimes( 1 );
		} );
		expect( mockedDownloadCsv ).toHaveBeenCalledTimes( 1 );
		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
	} );

	it( 'renders the summary panel and resets when "Import another file" is clicked', () => {
		const state = createInitialState();
		state.step = 'summary';
		state.summary = {
			created: 3,
			updated: 1,
			skipped: 0,
			failed: 0,
			notified: 0,
			rows: [],
		};

		const dispatched: ImporterAction[] = [];
		const onClose = jest.fn();
		renderStep( state, dispatched, onClose );

		expect( screen.getByText( 'SUMMARY_PANEL_STUB' ) ).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: /import another file/i } )
		);
		expect( dispatched ).toContainEqual( { type: 'RESET' } );

		fireEvent.click( screen.getByRole( 'button', { name: /^done$/i } ) );
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'offers "Download failed rows" as the main action when some rows failed, and still a way out', () => {
		const state = buildFailedState();
		state.summary = { ...state.summary!, created: 2 };
		const onClose = jest.fn();

		renderStep( state, [], onClose );

		expect(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		).toBeEnabled();
		expect(
			screen.queryByRole( 'button', { name: /back to mapping/i } )
		).not.toBeInTheDocument();

		// The screen is a page, so every summary needs its own way back.
		fireEvent.click( screen.getByRole( 'button', { name: /^done$/i } ) );
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'disables the download when the row details are missing', () => {
		const state = buildFailedState();
		state.summary = { ...state.summary!, created: 2, rows: [] };

		renderStep( state );

		expect(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		).toBeDisabled();
	} );

	it( 'builds the export from the cached file bytes and the failed rows only', async () => {
		const state = buildFailedState();
		state.summary = {
			...state.summary!,
			rows: [
				...FAILED_ROWS,
				{
					row: 2,
					status: 'created',
					message: 'Fulfillment created.',
					order_number: '10',
					order_id: 10,
				},
			],
		};

		renderStep( state );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		await waitFor( () => {
			expect( mockedBuildFailedRowsCsv ).toHaveBeenCalledWith(
				state.fileBytes,
				',',
				FAILED_ROWS
			);
			expect( mockedDownloadCsv ).toHaveBeenCalledWith(
				'orders-failed-rows.csv',
				'CSV_CONTENT'
			);
		} );
	} );

	it( 'dispatches ERROR when reading the file for the export fails', async () => {
		const state = buildFailedState( { fileBytes: null } );
		state.file = {
			name: 'orders.csv',
			arrayBuffer: () => Promise.reject( new Error( 'gone' ) ),
		} as unknown as File;

		const dispatched: ImporterAction[] = [];
		renderStep( state, dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		await waitFor( () => {
			expect(
				dispatched.find( ( a ) => a.type === 'ERROR' )
			).toBeTruthy();
		} );
		expect( mockedDownloadCsv ).not.toHaveBeenCalled();
	} );

	it( 'drops a failed export read when the wizard was reset meanwhile', async () => {
		let rejectRead!: ( error: Error ) => void;
		const read = new Promise< ArrayBuffer >( ( _resolve, reject ) => {
			rejectRead = reject;
		} );
		const state = buildFailedState( { fileBytes: null } );
		state.file = {
			name: 'orders.csv',
			arrayBuffer: () => read,
		} as unknown as File;

		const dispatched: ImporterAction[] = [];
		const { rerender } = renderStep( state, dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		rerender( importerReducer( state, { type: 'RESET' } ) );
		rejectRead( new Error( 'gone' ) );
		await settle( read );

		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
		expect( mockedDownloadCsv ).not.toHaveBeenCalled();
	} );

	it( 'drops a failed export read when the step unmounted meanwhile', async () => {
		let rejectRead!: ( error: Error ) => void;
		const read = new Promise< ArrayBuffer >( ( _resolve, reject ) => {
			rejectRead = reject;
		} );
		const state = buildFailedState( { fileBytes: null } );
		state.file = {
			name: 'orders.csv',
			arrayBuffer: () => read,
		} as unknown as File;

		const dispatched: ImporterAction[] = [];
		const { unmount } = renderStep( state, dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);

		// "Import another file" swaps this step for the upload step.
		unmount();
		rejectRead( new Error( 'gone' ) );
		await settle( read );

		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
	} );

	it( 'leaves a running restage busy when a pending export read fails', async () => {
		let rejectRead!: ( error: Error ) => void;
		const read = new Promise< ArrayBuffer >( ( _resolve, reject ) => {
			rejectRead = reject;
		} );
		const state = buildFailedState( { fileBytes: null } );
		state.file = {
			name: 'orders.csv',
			type: 'text/csv',
			arrayBuffer: () => read,
		} as unknown as File;
		deferredPrepare();

		const dispatched: ImporterAction[] = [];
		renderStep( state, dispatched );
		fireEvent.click(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);
		await waitFor( () => expect( mockedPrepare ).toHaveBeenCalled() );

		rejectRead( new Error( 'gone' ) );
		await settle( read );

		// ERROR would clear the busy state of the restage still running.
		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
	} );

	it( 'offers "Back to mapping" and an explanatory notice when nothing imported', () => {
		renderStep( buildFailedState() );

		expect(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /download failed rows/i } )
		).toBeEnabled();
		// All failures are order_not_found, so the mapping hint shows.
		expect(
			screen.getByText(
				'No matching order was found for the failed rows. A column may be mapped to the wrong field.',
				{ selector: '.components-notice__content' }
			)
		).toBeInTheDocument();
	} );

	it( 'shows the generic notice when failures are not all order_not_found', () => {
		const state = buildFailedState();
		state.summary = {
			...state.summary!,
			rows: [
				FAILED_ROWS[ 0 ],
				{
					row: 4,
					status: 'failed',
					code: 'missing_tracking_number',
					message: 'Missing tracking number.',
					order_number: '12',
				},
			],
		};

		renderStep( state );

		expect(
			screen.getAllByText( /fix the file or the mapping/ ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.queryByText( /No matching order/ )
		).not.toBeInTheDocument();
	} );

	it( 'restages the kept file when "Back to mapping" is clicked', async () => {
		mockedPrepare.mockResolvedValue( {
			token: 'fresh',
			headers: [ 'a', 'b', 'c' ],
			sample: [ '1', '2', '3' ],
			total: 2,
			detected_mapping: {},
			delimiter: ',',
		} );

		const state = buildFailedState( {
			notifyCustomer: true,
			updateExisting: false,
		} );
		const dispatched: ImporterAction[] = [];
		renderStep( state, dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);

		await waitFor( () => {
			expect( mockedPrepare ).toHaveBeenCalledWith( {
				file: expect.any( File ),
				delimiter: ',',
				notifyCustomer: true,
				updateExisting: false,
				signal: expect.any( AbortSignal ),
			} );
			expect(
				dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
			).toBeTruthy();
		} );
		expect( dispatched[ 0 ] ).toEqual( { type: 'SET_BUSY', value: true } );

		// The bytes read at upload time are sent, not the on-disk file, which
		// may have been edited since.
		const sent = mockedPrepare.mock.calls[ 0 ][ 0 ].file;
		expect( sent.name ).toBe( 'orders.csv' );
		expect( await readBytes( sent ) ).toEqual(
			Array.from( new Uint8Array( state.fileBytes! ) )
		);
	} );

	it( 'sends the uploaded bytes of a Windows-1252 file unchanged on Back to mapping', async () => {
		mockedPrepare.mockResolvedValue( PREPARED );
		// "Kaefer Versand" with the a-umlaut as the Windows-1252 byte 0xE4.
		const bytes = [
			...'provider\nK'.split( '' ).map( ( c ) => c.charCodeAt( 0 ) ),
			0xe4,
			...'fer Versand\n'.split( '' ).map( ( c ) => c.charCodeAt( 0 ) ),
		];
		const state = buildFailedState( {
			file: new File( [ 'stale' ], 'orders.csv', { type: 'text/csv' } ),
			fileBytes: new Uint8Array( bytes ).buffer,
		} );
		renderStep( state );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);

		await waitFor( () => expect( mockedPrepare ).toHaveBeenCalled() );
		const sent = mockedPrepare.mock.calls[ 0 ][ 0 ].file;
		expect( sent.name ).toBe( 'orders.csv' );
		expect( sent.type ).toBe( 'text/csv' );
		expect( await readBytes( sent ) ).toEqual( bytes );
	} );

	it( 'keeps "Back to mapping" focusable but inactive while restaging', () => {
		renderStep( buildFailedState( { isBusy: true } ) );
		const button = screen.getByRole( 'button', {
			name: /back to mapping/i,
		} );

		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.click( button );
		expect( mockedPrepare ).not.toHaveBeenCalled();
	} );

	it( 'shows no error when the restage is aborted by an unmount', async () => {
		const pending = deferredPrepare( true );
		const dispatched: ImporterAction[] = [];
		const { unmount } = renderStep( buildFailedState(), dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);
		await waitFor( () => expect( mockedPrepare ).toHaveBeenCalled() );
		unmount();
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
	} );

	it( 'shows the generic notice when the failed rows have no details', () => {
		const state = buildFailedState();
		state.summary = { ...state.summary!, rows: [] };

		renderStep( state );

		expect(
			screen.getByText(
				'Check the messages below, then fix the file or the mapping and try again.',
				{ selector: '.components-notice__content' }
			)
		).toBeInTheDocument();
	} );

	it( 'resets from "Import another file" after a partial import', () => {
		const state = buildFailedState();
		state.summary = { ...state.summary!, created: 1 };
		const dispatched: ImporterAction[] = [];
		renderStep( state, dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /import another file/i } )
		);

		expect( dispatched ).toContainEqual( { type: 'RESET' } );
	} );

	it( 'closes from Done when nothing was imported', () => {
		const onClose = jest.fn();
		renderStep( buildFailedState(), [], onClose );

		fireEvent.click( screen.getByRole( 'button', { name: /^done$/i } ) );

		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'dispatches ERROR when restaging fails', async () => {
		mockedPrepare.mockRejectedValue( {
			code: 'err',
			message: 'Upload failed',
			data: { status: 500 },
		} );

		const dispatched: ImporterAction[] = [];
		renderStep( buildFailedState(), dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);

		await waitFor( () => {
			const error = dispatched.find( ( a ) => a.type === 'ERROR' ) as
				Extract< ImporterAction, { type: 'ERROR' } > | undefined;
			expect( error?.message ).toBe( 'Upload failed' );
		} );
	} );
	it.each( [
		[ 'Import complete', { created: 2, failed: 0 } ],
		[ 'Import finished with errors', { created: 2, failed: 1 } ],
		[ 'Import finished with errors', { updated: 2, failed: 1 } ],
		[ 'Nothing was imported', { created: 0, failed: 2 } ],
	] )( 'names the outcome in the heading: %s', ( heading, counts ) => {
		const state = buildFailedState();
		state.summary = {
			created: counts.created ?? 0,
			updated: counts.updated ?? 0,
			skipped: 0,
			failed: counts.failed,
			notified: 0,
			rows: [],
		};
		renderStep( state );

		expect( screen.getByRole( 'heading', { level: 2 } ) ).toHaveTextContent(
			heading
		);
	} );

	it( 'drops the restaged session when the step unmounts first', async () => {
		const pending = deferredPrepare();
		const dispatched: ImporterAction[] = [];
		const { unmount } = renderStep( buildFailedState(), dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);
		await waitFor( () => expect( mockedPrepare ).toHaveBeenCalled() );

		unmount();
		expect( pending.seen.signal?.aborted ).toBe( true );

		pending.resolve( PREPARED );
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
		).toBeUndefined();
	} );

	it( 'drops the restaged session when the wizard was reset meanwhile', async () => {
		const pending = deferredPrepare();
		const dispatched: ImporterAction[] = [];
		const state = buildFailedState();
		const { rerender } = renderStep( state, dispatched );

		fireEvent.click(
			screen.getByRole( 'button', { name: /back to mapping/i } )
		);
		await waitFor( () => expect( mockedPrepare ).toHaveBeenCalled() );

		rerender( importerReducer( state, { type: 'RESET' } ) );

		pending.resolve( PREPARED );
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
		).toBeUndefined();
	} );

	it( 'moves focus to the step heading when the error is dismissed', () => {
		const dispatched: ImporterAction[] = [];
		renderStep(
			buildFailedState( { error: 'Upload failed' } ),
			dispatched
		);

		const dismiss = screen.getByRole( 'button', { name: /close/i } );
		dismiss.focus();
		fireEvent.click( dismiss );

		expect( dispatched ).toContainEqual( { type: 'CLEAR_ERROR' } );
		expect( screen.getByRole( 'heading', { level: 2 } ) ).toHaveFocus();
	} );
} );
