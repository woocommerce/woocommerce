/**
 * Internal dependencies
 */
import {
	createInitialState,
	hasAllRequiredColumns,
	importerReducer,
} from '../use-importer-state';
import type {
	ImporterSummary,
	PrepareResponse,
	RunChunkResponse,
} from '../../data/types';

const prepareResponse: PrepareResponse = {
	token: 'abc',
	headers: [ 'Order ID', 'Tracking', 'Carrier' ],
	sample: [ '12345', '1Z999', 'UPS' ],
	total: 25,
	detected_mapping: {
		'0': 'order_number',
		'1': 'tracking_number',
		'2': 'shipment_provider',
	},
	delimiter: ',',
};

const chunkResponse: RunChunkResponse = {
	processed: 10,
	total: 25,
	done: false,
	counts: { created: 8, updated: 1, skipped: 1, failed: 0, notified: 0 },
	rows: [],
};

const summary: ImporterSummary = {
	created: 22,
	updated: 1,
	skipped: 1,
	failed: 1,
	notified: 0,
	rows: [],
};

describe( 'importerReducer', () => {
	it( 'transitions upload → mapping → import → summary on the happy path', () => {
		let state = createInitialState();
		expect( state.step ).toBe( 'upload' );

		state = importerReducer( state, {
			type: 'SET_FILE',
			file: new File( [ 'a,b' ], 'a.csv' ),
		} );
		expect( state.file?.name ).toBe( 'a.csv' );

		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		expect( state.step ).toBe( 'mapping' );
		expect( state.token ).toBe( 'abc' );
		expect( state.mapping[ 0 ] ).toBe( 'order_number' );

		state = importerReducer( state, { type: 'GO_IMPORT' } );
		expect( state.step ).toBe( 'import' );

		state = importerReducer( state, {
			type: 'CHUNK_OK',
			payload: chunkResponse,
		} );
		expect( state.processed ).toBe( 10 );
		expect( state.counts.created ).toBe( 8 );

		state = importerReducer( state, { type: 'FINISH', summary } );
		expect( state.step ).toBe( 'summary' );
		expect( state.summary?.created ).toBe( 22 );
	} );

	it( 'refuses to leave mapping when required columns are not mapped', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 2,
			value: '',
		} );

		const before = state.step;
		state = importerReducer( state, { type: 'GO_IMPORT' } );
		expect( state.step ).toBe( before );
		expect( state.step ).toBe( 'mapping' );
	} );

	it( 'ERROR clears busy and stores the message; RESET wipes everything', () => {
		let state = createInitialState();
		state = importerReducer( state, { type: 'SET_BUSY', value: true } );
		state = importerReducer( state, {
			type: 'ERROR',
			message: 'Upload failed',
		} );

		expect( state.isBusy ).toBe( false );
		expect( state.error ).toBe( 'Upload failed' );

		state = importerReducer( state, { type: 'RESET' } );
		expect( state ).toEqual( { ...createInitialState(), generation: 1 } );
	} );

	it( 'notes a created or updated fulfillment and keeps that through a new import', () => {
		let state = createInitialState();
		expect( state.mayHaveImported ).toBe( false );

		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, { type: 'GO_IMPORT' } );
		state = importerReducer( state, {
			type: 'CHUNK_OK',
			payload: {
				...chunkResponse,
				counts: {
					created: 0,
					updated: 1,
					skipped: 0,
					failed: 0,
					notified: 0,
				},
			},
		} );
		expect( state.mayHaveImported ).toBe( true );

		state = importerReducer( state, { type: 'RESET' } );
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, { type: 'GO_IMPORT' } );
		expect( state.mayHaveImported ).toBe( true );
	} );

	it( 'does not note an import in which no row was created or updated', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, { type: 'GO_IMPORT' } );
		state = importerReducer( state, {
			type: 'CHUNK_OK',
			payload: {
				...chunkResponse,
				counts: {
					created: 0,
					updated: 0,
					skipped: 4,
					failed: 6,
					notified: 0,
				},
			},
		} );
		state = importerReducer( state, {
			type: 'FINISH',
			summary: { ...summary, created: 0, updated: 0 },
		} );

		expect( state.mayHaveImported ).toBe( false );
	} );

	it( 'notes an import whose summary reports a created fulfillment', () => {
		const state = importerReducer( createInitialState(), {
			type: 'FINISH',
			summary,
		} );

		expect( state.mayHaveImported ).toBe( true );
	} );

	it( 'notes an import that stopped with an error, and keeps that through Retry and RESET', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, { type: 'GO_IMPORT' } );
		state = importerReducer( state, {
			type: 'ERROR',
			message: 'No response',
		} );
		expect( state.mayHaveImported ).toBe( true );

		state = importerReducer( state, { type: 'CLEAR_ERROR' } );
		expect( state.mayHaveImported ).toBe( true );

		state = importerReducer( state, { type: 'RESET' } );
		expect( state.mayHaveImported ).toBe( true );
	} );

	it( 'does not note an error before the import starts', () => {
		let state = importerReducer( createInitialState(), {
			type: 'ERROR',
			message: 'Upload failed',
		} );
		expect( state.mayHaveImported ).toBe( false );

		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, {
			type: 'ERROR',
			message: 'Mapping failed',
		} );
		expect( state.mayHaveImported ).toBe( false );
	} );

	it( 'RESET and BACK_TO_UPLOAD start a new generation', () => {
		let state = createInitialState();
		expect( state.generation ).toBe( 0 );

		state = importerReducer( state, { type: 'RESET' } );
		expect( state.generation ).toBe( 1 );

		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		expect( state.generation ).toBe( 1 );

		state = importerReducer( state, { type: 'BACK_TO_UPLOAD' } );
		expect( state.generation ).toBe( 2 );
	} );

	it( 'a new file and a new session clear sessionEnded and the old summary', () => {
		let state = importerReducer( createInitialState(), {
			type: 'FINISH',
			summary,
		} );
		state = importerReducer( state, {
			type: 'ERROR',
			message: 'The import session expired.',
			sessionEnded: true,
		} );

		state = importerReducer( state, {
			type: 'SET_FILE',
			file: new File( [ 'a,b' ], 'a.csv' ),
		} );
		expect( state.sessionEnded ).toBe( false );

		state = importerReducer( state, {
			type: 'ERROR',
			message: 'The import session expired.',
			sessionEnded: true,
		} );
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		expect( state.step ).toBe( 'mapping' );
		expect( state.error ).toBeNull();
		expect( state.sessionEnded ).toBe( false );
		expect( state.summary ).toBeNull();
	} );

	it( 'CHUNK_OK lists a row only once when a chunk is sent again', () => {
		const failedRow = {
			row: 2,
			status: 'failed' as const,
			code: 'order_not_found',
			message: 'Order not found.',
		};
		const createdRow = {
			row: 3,
			status: 'created' as const,
			message: '',
		};
		const chunk: RunChunkResponse = {
			...chunkResponse,
			processed: 2,
			total: 2,
			counts: {
				created: 1,
				updated: 0,
				skipped: 0,
				failed: 1,
				notified: 0,
			},
			rows: [ failedRow, createdRow ],
		};

		let state = importerReducer( createInitialState(), {
			type: 'CHUNK_OK',
			payload: chunk,
		} );
		state = importerReducer( state, { type: 'CHUNK_OK', payload: chunk } );
		expect( state.rows ).toEqual( [ failedRow, createdRow ] );

		state = importerReducer( state, {
			type: 'FINISH',
			summary: { ...summary, created: 1, failed: 1 },
		} );
		expect( state.summary?.rows ).toHaveLength( 2 );
	} );

	it( 'SET_FILE ends the busy state of a preparation in flight', () => {
		let state = createInitialState();
		state = importerReducer( state, { type: 'SET_BUSY', value: true } );
		state = importerReducer( state, {
			type: 'SET_FILE',
			file: new File( [ '' ], 'b.csv', { type: 'text/csv' } ),
		} );

		expect( state.isBusy ).toBe( false );
	} );

	it( 'SET_MAPPING_FOR_COL clears any other column mapped to the same field', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );

		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 2,
			value: 'tracking_number',
		} );

		expect( state.mapping[ 2 ] ).toBe( 'tracking_number' );
		expect( state.mapping[ 1 ] ).toBe( '' );
		expect( state.mapping[ 0 ] ).toBe( 'order_number' );
	} );

	it( 'SET_MAPPING_FOR_COL treats unknown values as "do not import"', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );

		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 1,
			value: 'not_a_column' as never,
		} );

		expect( state.mapping[ 1 ] ).toBe( '' );
	} );

	it( 'SET_MAPPING_FOR_COL allows several columns set to "Do not import"', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );

		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 1,
			value: 'skip',
		} );
		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 2,
			value: 'skip',
		} );

		expect( state.mapping[ 1 ] ).toBe( 'skip' );
		expect( state.mapping[ 2 ] ).toBe( 'skip' );
	} );

	it( 'SET_FILE clears the cached file bytes', () => {
		const bytes = new Uint8Array( [ 0x61, 0x2c, 0xe4, 0x0a ] ).buffer;
		let state = createInitialState();
		state = importerReducer( state, { type: 'SET_FILE_BYTES', bytes } );
		expect( state.fileBytes ).toBe( bytes );

		// A newly chosen file must never export rows from the old one.
		state = importerReducer( state, {
			type: 'SET_FILE',
			file: new File( [ 'x,y' ], 'other.csv' ),
		} );
		expect( state.fileBytes ).toBeNull();
	} );

	it( 'PREPARE_OK stores the delimiter the server parsed with', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: { ...prepareResponse, delimiter: ';' },
		} );
		expect( state.delimiter ).toBe( ';' );

		// An empty delimiter in the response keeps the current one.
		state = importerReducer( state, { type: 'BACK_TO_UPLOAD' } );
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: { ...prepareResponse, delimiter: '' },
		} );
		expect( state.delimiter ).toBe( ';' );
	} );

	it( 'BACK_TO_UPLOAD returns to the upload step and keeps the mapping', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, { type: 'BACK_TO_UPLOAD' } );

		expect( state.step ).toBe( 'upload' );
		expect( state.mapping[ 0 ] ).toBe( 'order_number' );
	} );

	it( 'PREPARE_OK keeps manual mapping edits when the headers are unchanged', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );
		state = importerReducer( state, {
			type: 'SET_MAPPING_FOR_COL',
			col: 2,
			value: 'skip',
		} );
		state = importerReducer( state, { type: 'BACK_TO_UPLOAD' } );
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: prepareResponse,
		} );

		expect( state.mapping[ 2 ] ).toBe( 'skip' );

		// A file with different headers resets to the fresh detection.
		state = importerReducer( state, { type: 'BACK_TO_UPLOAD' } );
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: {
				...prepareResponse,
				headers: [ 'Other', 'Headers', 'Here' ],
			},
		} );
		expect( state.mapping[ 2 ] ).toBe( 'shipment_provider' );
	} );

	it( 'PREPARE_OK drops duplicate detected fields, first column wins', () => {
		let state = createInitialState();
		state = importerReducer( state, {
			type: 'PREPARE_OK',
			payload: {
				...prepareResponse,
				detected_mapping: {
					'0': 'order_number',
					'1': 'tracking_number',
					'2': 'tracking_number',
				},
			},
		} );

		expect( state.mapping ).toEqual( {
			0: 'order_number',
			1: 'tracking_number',
			2: '',
		} );
	} );

	it( 'hasAllRequiredColumns is true only when every required column is mapped', () => {
		expect( hasAllRequiredColumns( {} ) ).toBe( false );
		expect(
			hasAllRequiredColumns( {
				0: 'order_number',
				1: 'tracking_number',
			} )
		).toBe( false );
		expect(
			hasAllRequiredColumns( {
				0: 'order_number',
				1: 'tracking_number',
				2: 'shipment_provider',
			} )
		).toBe( true );
	} );
} );
