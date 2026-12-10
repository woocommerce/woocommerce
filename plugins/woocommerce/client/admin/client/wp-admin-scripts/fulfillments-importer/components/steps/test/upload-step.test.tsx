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

jest.mock( '../../../data/api', () => ( {
	prepare: jest.fn(),
} ) );

// The real DropZone needs drag events jsdom cannot deliver; capture its
// handler so tests can hand it files directly.
const mockDropZone: { onFilesDrop?: ( files: File[] ) => void } = {};
jest.mock( '@wordpress/components', () => {
	const actual = jest.requireActual( '@wordpress/components' );
	return {
		...actual,
		DropZone: ( props: { onFilesDrop: ( files: File[] ) => void } ) => {
			mockDropZone.onFilesDrop = props.onFilesDrop;
			return null;
		},
	};
} );

/**
 * Internal dependencies
 */
import { prepare } from '../../../data/api';
import UploadStep from '../upload-step';
import {
	createInitialState,
	importerReducer,
	type ImporterAction,
	type ImporterState,
} from '../../../hooks/use-importer-state';
import type { PrepareResponse } from '../../../data/types';

const mockedPrepare = prepare as jest.MockedFunction< typeof prepare >;

const INVALID_TYPE_MESSAGE =
	'Invalid file type. The importer supports CSV and TXT file formats.';

// Notice also announces its text through the a11y speak region, so scope the
// lookup to the notice itself.
function queryError() {
	return screen.queryByText( INVALID_TYPE_MESSAGE, {
		selector: '.components-notice__content',
	} );
}

function renderStep( state = createInitialState() ) {
	const dispatched: ImporterAction[] = [];
	const dispatch = jest.fn( ( action: ImporterAction ) =>
		dispatched.push( action )
	);
	const step = ( next: ImporterState ) => (
		<UploadStep
			state={ next }
			dispatch={ dispatch }
			onClose={ jest.fn() }
		/>
	);
	const { rerender, unmount } = render( step( state ) );
	return {
		dispatch,
		dispatched,
		unmount,
		rerender: ( next: ImporterState ) => rerender( step( next ) ),
	};
}

// One byte per char code, so a test can hold bytes that are not UTF-8.
function bytesOf( text: string ): ArrayBuffer {
	return Uint8Array.from( text, ( char ) => char.charCodeAt( 0 ) ).buffer;
}

// jsdom's File lacks arrayBuffer(), so stub the parts the step uses.
function stateWithFile( content = 'a,b,c\n1,2,3' ): ImporterState {
	const state = createInitialState();
	state.file = {
		name: 'a.csv',
		size: 11,
		arrayBuffer: () => Promise.resolve( bytesOf( content ) ),
	} as unknown as File;
	return state;
}

const PREPARED: PrepareResponse = {
	token: 'tok',
	headers: [ 'a', 'b', 'c' ],
	sample: [ '1', '2', '3' ],
	total: 1,
	detected_mapping: { '0': 'order_number' },
	delimiter: ',',
};

/**
 * Queue a prepare call that stays pending until resolved here. With
 * rejectOnAbort it rejects with an AbortError when its signal is aborted,
 * like apiFetch does.
 */
function deferredPrepare( rejectOnAbort = false ) {
	let resolve!: ( response: PrepareResponse ) => void;
	const seen: { signal?: AbortSignal } = {};
	const promise = new Promise< PrepareResponse >( ( res, rej ) => {
		resolve = res;
		mockedPrepare.mockImplementationOnce( ( args ) => {
			seen.signal = args.signal;
			if ( rejectOnAbort ) {
				args.signal?.addEventListener( 'abort', () =>
					rej( new DOMException( 'Aborted', 'AbortError' ) )
				);
			}
			return promise;
		} );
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

async function clickContinue() {
	fireEvent.click( screen.getByRole( 'button', { name: /continue/i } ) );
	await waitFor( () => expect( mockedPrepare ).toHaveBeenCalledTimes( 1 ) );
}

function pickFile( file: File ) {
	const input = document.querySelector( 'input[type="file"]' );
	if ( ! input ) {
		throw new Error( 'The file input did not render.' );
	}
	fireEvent.change( input, { target: { files: [ file ] } } );
}

const PNG = new File( [ '' ], 'image.png', { type: 'image/png' } );
const CSV = new File( [ 'a,b\n1,2' ], 'rows.csv', { type: 'text/csv' } );

describe( 'UploadStep', () => {
	beforeEach( () => {
		mockedPrepare.mockReset();
	} );

	afterEach( () => {
		delete window.wcFulfillmentsImporterSettings;
	} );

	it( 'disables Continue when no file is chosen', () => {
		const { dispatched } = renderStep();
		const button = screen.getByRole( 'button', { name: /continue/i } );

		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.click( button );
		expect( dispatched ).toEqual( [] );
	} );

	it( 'rejects a non-CSV file from the picker', () => {
		const { dispatched } = renderStep();

		pickFile( PNG );

		expect( queryError() ).toBeInTheDocument();
		expect(
			dispatched.find( ( a ) => a.type === 'SET_FILE' )
		).toBeUndefined();
		expect( mockedPrepare ).not.toHaveBeenCalled();
	} );

	it( 'stages a CSV file from the picker', () => {
		const { dispatched } = renderStep();

		pickFile( CSV );

		expect( queryError() ).toBeNull();
		expect( dispatched ).toContainEqual( { type: 'SET_FILE', file: CSV } );
	} );

	it( 'rejects a non-CSV file dropped on the drop zone', () => {
		const { dispatched } = renderStep();

		act( () => {
			mockDropZone.onFilesDrop?.( [ PNG ] );
		} );

		expect( queryError() ).toBeInTheDocument();
		expect(
			dispatched.find( ( a ) => a.type === 'SET_FILE' )
		).toBeUndefined();
		expect( mockedPrepare ).not.toHaveBeenCalled();
	} );

	it( 'stages a CSV file dropped on the drop zone', () => {
		const { dispatched } = renderStep();

		act( () => {
			mockDropZone.onFilesDrop?.( [ CSV ] );
		} );

		expect( dispatched ).toContainEqual( { type: 'SET_FILE', file: CSV } );
	} );

	it( 'calls prepare and dispatches PREPARE_OK on success', async () => {
		mockedPrepare.mockResolvedValue( PREPARED );

		const { dispatched } = renderStep( stateWithFile() );

		expect( screen.getByText( 'a.csv (11 B)' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: /continue/i } ) );

		await waitFor( () => {
			expect( mockedPrepare ).toHaveBeenCalledTimes( 1 );
			expect(
				dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
			).toBeTruthy();
		} );

		// The file bytes are cached for Back to mapping and the export.
		const cached = dispatched.find(
			( a ) => a.type === 'SET_FILE_BYTES'
		) as Extract< ImporterAction, { type: 'SET_FILE_BYTES' } > | undefined;
		expect( Array.from( new Uint8Array( cached!.bytes! ) ) ).toEqual(
			Array.from( new Uint8Array( bytesOf( 'a,b,c\n1,2,3' ) ) )
		);
	} );

	it( 'caches a Windows-1252 file byte for byte', async () => {
		mockedPrepare.mockResolvedValue( PREPARED );
		// "Kaefer Versand" with the a-umlaut as the Windows-1252 byte 0xE4.
		const content = 'provider\nK\xe4fer Versand\n';
		const { dispatched } = renderStep( stateWithFile( content ) );

		await clickContinue();

		const cached = dispatched.find(
			( a ) => a.type === 'SET_FILE_BYTES'
		) as Extract< ImporterAction, { type: 'SET_FILE_BYTES' } > | undefined;
		const bytes = Array.from( new Uint8Array( cached!.bytes! ) );
		expect( bytes ).toEqual(
			Array.from( new Uint8Array( bytesOf( content ) ) )
		);
		expect( bytes ).toContain( 0xe4 );
	} );

	it( 'ignores a prepare response that arrives after the step unmounted', async () => {
		const pending = deferredPrepare();
		const { dispatched, unmount } = renderStep( stateWithFile() );

		await clickContinue();
		expect( pending.seen.signal?.aborted ).toBe( false );

		unmount();
		expect( pending.seen.signal?.aborted ).toBe( true );

		pending.resolve( PREPARED );
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
		).toBeUndefined();
	} );

	it( 'ignores a prepare response that arrives after the wizard was reset', async () => {
		const pending = deferredPrepare();
		const state = stateWithFile();
		const { dispatched, rerender } = renderStep( state );

		await clickContinue();

		// The modal dispatched RESET while this step stayed mounted.
		rerender( importerReducer( state, { type: 'RESET' } ) );

		pending.resolve( PREPARED );
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
		).toBeUndefined();
	} );

	it( 'does not surface an error for an aborted prepare', async () => {
		const pending = deferredPrepare( true );
		const { dispatched, unmount } = renderStep( stateWithFile() );

		await clickContinue();

		unmount();
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'ERROR' )
		).toBeUndefined();
	} );

	it( 'aborts the pending prepare when a different file is picked', async () => {
		const pending = deferredPrepare();
		const { dispatched } = renderStep( stateWithFile() );

		await clickContinue();

		pickFile( CSV );
		expect( pending.seen.signal?.aborted ).toBe( true );
		expect( dispatched ).toContainEqual( { type: 'SET_FILE', file: CSV } );

		pending.resolve( PREPARED );
		await settle( pending.promise );

		expect(
			dispatched.find( ( a ) => a.type === 'PREPARE_OK' )
		).toBeUndefined();
	} );

	it.each( [
		[ 'drop.csv', '' ],
		// Core's product and tax importers accept .txt as well.
		[ 'notes.txt', '' ],
		[ 'export', 'text/csv' ],
	] )( 'stages %p (type %p)', ( name, type ) => {
		const file = new File( [ '' ], name, { type } );
		const { dispatched } = renderStep();

		pickFile( file );

		expect( queryError() ).toBeNull();
		expect( dispatched ).toContainEqual( { type: 'SET_FILE', file } );
	} );

	it( 'rejects a PDF', () => {
		const { dispatched } = renderStep();

		pickFile( new File( [ '' ], 'doc.pdf', { type: 'application/pdf' } ) );

		expect( queryError() ).toBeInTheDocument();
		expect(
			dispatched.find( ( a ) => a.type === 'SET_FILE' )
		).toBeUndefined();
	} );

	it.each( [
		[ 1536, 'a.csv (1.5 KB)' ],
		[ 2.5 * 1024 * 1024, 'a.csv (2.5 MB)' ],
	] )( 'shows a %p byte file as %p', ( size, label ) => {
		const state = stateWithFile();
		state.file = { ...state.file, name: 'a.csv', size } as File;
		renderStep( state );

		expect( screen.getByText( label ) ).toBeInTheDocument();
	} );

	it( 'shows the default row limit until the server localizes one', () => {
		renderStep();

		expect(
			screen.getByText( 'Up to 5,000 rows per file' )
		).toBeInTheDocument();
	} );

	it( 'shows the localized row limit, coercing the string wp_localize_script sends', () => {
		window.wcFulfillmentsImporterSettings = {
			importRoute: '/wc/v3/fulfillments/import',
			maxRows: '2500',
			providers: [],
		};

		renderStep();

		expect(
			screen.getByText( 'Up to 2,500 rows per file' )
		).toBeInTheDocument();
	} );

	it( 'surfaces the server error message from an apiFetch rejection', async () => {
		const state = createInitialState();
		state.file = new File( [ 'a,b,c\n1,2,3' ], 'a.csv', {
			type: 'text/csv',
		} );

		// apiFetch rejects with a plain object, not an Error instance.
		mockedPrepare.mockRejectedValue( {
			code: 'woocommerce_fulfillments_import_file_too_large',
			message:
				'The uploaded file is larger than the allowed maximum of 8 MB.',
			data: { status: 413 },
		} );

		const { dispatched } = renderStep( state );

		fireEvent.click( screen.getByRole( 'button', { name: /continue/i } ) );

		await waitFor( () => {
			const errorAction = dispatched.find(
				( a ) => a.type === 'ERROR'
			) as Extract< ImporterAction, { type: 'ERROR' } > | undefined;
			expect( errorAction?.message ).toBe(
				'The uploaded file is larger than the allowed maximum of 8 MB.'
			);
		} );
	} );

	it( 'shows the error the server returned', () => {
		const state = stateWithFile();
		state.error = 'The importer supports up to 5,000 rows per file.';
		renderStep( state );

		expect(
			screen.getByText(
				'The importer supports up to 5,000 rows per file.',
				{ selector: '.components-notice__content' }
			)
		).toBeInTheDocument();
	} );

	it( 'keeps Continue focusable but inactive while the file is checked', () => {
		const state = stateWithFile();
		state.isBusy = true;
		renderStep( state );
		const button = screen.getByRole( 'button', { name: /continue/i } );

		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.click( button );
		expect( mockedPrepare ).not.toHaveBeenCalled();
	} );

	it( 'sends the file and the options to the server', async () => {
		mockedPrepare.mockResolvedValue( PREPARED );
		const state = stateWithFile();
		state.delimiter = ';';
		state.notifyCustomer = true;
		state.updateExisting = false;
		const { dispatched } = renderStep( state );

		await clickContinue();

		expect( dispatched[ 0 ] ).toEqual( { type: 'SET_BUSY', value: true } );
		expect( mockedPrepare ).toHaveBeenCalledWith( {
			file: state.file,
			delimiter: ';',
			notifyCustomer: true,
			updateExisting: false,
			signal: expect.any( AbortSignal ),
		} );
	} );

	it( 'dispatches the update option when the box is unticked', () => {
		const { dispatched } = renderStep( stateWithFile() );

		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Update existing fulfillments when the tracking number matches.',
			} )
		);

		expect( dispatched ).toContainEqual( {
			type: 'SET_UPDATE_EXISTING',
			value: false,
		} );
	} );

	it( 'stops when the step unmounts while the file is read', async () => {
		let finishRead!: ( bytes: ArrayBuffer ) => void;
		const read = new Promise< ArrayBuffer >( ( res ) => {
			finishRead = res;
		} );
		const state = stateWithFile();
		state.file = {
			name: 'a.csv',
			size: 11,
			arrayBuffer: () => read,
		} as unknown as File;
		const { dispatched, unmount } = renderStep( state );

		fireEvent.click( screen.getByRole( 'button', { name: /continue/i } ) );
		unmount();
		finishRead( bytesOf( 'a,b,c' ) );
		await settle( read );

		expect(
			dispatched.find( ( a ) => a.type === 'SET_FILE_BYTES' )
		).toBeUndefined();
		expect( mockedPrepare ).not.toHaveBeenCalled();
	} );

	it( 'keeps a typed tab character as the delimiter', () => {
		const { dispatched } = renderStep( stateWithFile() );

		fireEvent.click(
			screen.getByRole( 'button', { name: /advanced options/i } )
		);
		fireEvent.change( screen.getByLabelText( 'CSV delimiter' ), {
			target: { value: '\t' },
		} );

		expect( dispatched ).toContainEqual( {
			type: 'SET_DELIMITER',
			delimiter: '\t',
		} );
	} );

	it( 'shows "tab" when the server sent back a tab character', () => {
		const state = stateWithFile();
		state.delimiter = '\t';
		renderStep( state );

		fireEvent.click(
			screen.getByRole( 'button', { name: /advanced options/i } )
		);

		expect( screen.getByLabelText( 'CSV delimiter' ) ).toHaveValue( 'tab' );
	} );

	it( 'shows the comma default and does not cut a longer value', () => {
		renderStep( stateWithFile() );

		fireEvent.click(
			screen.getByRole( 'button', { name: /advanced options/i } )
		);
		const field = screen.getByLabelText( 'CSV delimiter' );

		expect( field ).toHaveValue( ',' );
		expect( field ).not.toHaveAttribute( 'maxlength' );
		expect(
			screen.getByText(
				'The character between the columns. Comma is the default. Enter "tab" for a tab-separated file.'
			)
		).toBeInTheDocument();
	} );

	// The server also takes the spellings \t and \\t for a tab.
	it.each( [ '', ';', '|', 'tab', 'TAB', '\t', '\\t', '\\\\t' ] )(
		'sends the delimiter %p to the server',
		async ( delimiter ) => {
			mockedPrepare.mockResolvedValue( PREPARED );
			const state = stateWithFile();
			state.delimiter = delimiter;
			renderStep( state );

			await clickContinue();

			expect( mockedPrepare.mock.calls[ 0 ][ 0 ].delimiter ).toBe(
				delimiter
			);
		}
	);

	it.each( [ 'ab', '"', '\r', '\n', '\u00a7' ] )(
		'refuses the delimiter %p without calling the server',
		async ( delimiter ) => {
			const state = stateWithFile();
			state.delimiter = delimiter;
			renderStep( state );

			fireEvent.click(
				screen.getByRole( 'button', { name: /continue/i } )
			);

			expect(
				await screen.findByText(
					'Enter one character, such as a comma or a semicolon, or enter "tab".',
					{ selector: '.components-notice__content' }
				)
			).toBeInTheDocument();
			expect( mockedPrepare ).not.toHaveBeenCalled();
		}
	);

	it( 'marks the delimiter field invalid and describes it with the error', () => {
		const state = stateWithFile();
		state.delimiter = 'ab';
		const { rerender } = renderStep( state );

		fireEvent.click( screen.getByRole( 'button', { name: /continue/i } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: /advanced options/i } )
		);
		const field = screen.getByLabelText( 'CSV delimiter' );

		expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( field ).toHaveAccessibleDescription(
			'Enter one character, such as a comma or a semicolon, or enter "tab".'
		);

		// A new value clears the invalid state until the next Continue.
		rerender( { ...state, delimiter: ';' } );
		expect( field ).not.toHaveAttribute( 'aria-invalid', 'true' );
	} );

	it( 'locks the delimiter while the file is checked', () => {
		const state = stateWithFile();
		state.isBusy = true;
		renderStep( state );

		fireEvent.click(
			screen.getByRole( 'button', { name: /advanced options/i } )
		);

		expect( screen.getByLabelText( 'CSV delimiter' ) ).toBeDisabled();
	} );

	it( 'clears a file error when the wizard restarts with the step mounted', () => {
		const state = stateWithFile();
		const { rerender } = renderStep( state );
		pickFile( PNG );
		expect( queryError() ).toBeInTheDocument();

		rerender( importerReducer( state, { type: 'RESET' } ) );

		expect( queryError() ).not.toBeInTheDocument();
	} );

	it( 'moves focus to the step heading when the error is dismissed', () => {
		renderStep( stateWithFile() );
		pickFile( PNG );

		const dismiss = screen.getByRole( 'button', { name: /close/i } );
		dismiss.focus();
		fireEvent.click( dismiss );

		expect( queryError() ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'Upload a CSV file' } )
		).toHaveFocus();
	} );
} );
