/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { ImporterRowResult } from '../data/types';

/**
 * Trigger a browser download for a CSV text.
 *
 * The file starts with a UTF-8 byte order mark. Without it Excel on Windows
 * reads the file in the system code page and breaks non-ASCII text.
 */
export function downloadCsv( filename: string, content: string ): void {
	const blob = new Blob( [ '\uFEFF', content ], {
		type: 'text/csv;charset=utf-8',
	} );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	document.body.removeChild( link );
	// Revoking in the same tick can cancel the download in Safari and Firefox.
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

// What fgetcsv() treats as space in front of an opening quote (C isspace()).
const SPACE = [ ' ', '\t', '\n', '\v', '\f', '\r' ];

/**
 * Length of the UTF-8 character at `at`, or 0 when the bytes there are not a
 * whole valid one, like mbrlen() in the C.UTF-8 locale PHP starts with.
 */
function utf8Length( text: string, at: number, end: number ): number {
	const lead = text.charCodeAt( at );
	if ( lead < 0x80 ) {
		return 1;
	}
	let length = 0;
	let low = 0x80;
	let high = 0xbf;
	if ( lead >= 0xc2 && lead <= 0xdf ) {
		length = 2;
	} else if ( lead >= 0xe0 && lead <= 0xef ) {
		length = 3;
		low = lead === 0xe0 ? 0xa0 : low;
		high = lead === 0xed ? 0x9f : high;
	} else if ( lead >= 0xf0 && lead <= 0xf4 ) {
		length = 4;
		low = lead === 0xf0 ? 0x90 : low;
		high = lead === 0xf4 ? 0x8f : high;
	} else {
		return 0;
	}
	for ( let i = 1; i < length; i++ ) {
		const byte = text.charCodeAt( at + i );
		if (
			at + i >= end ||
			byte < ( i === 1 ? low : 0x80 ) ||
			byte > ( i === 1 ? high : 0xbf )
		) {
			return 0;
		}
	}
	return length;
}

/**
 * End of a line or an unquoted field without its line ending, as
 * php_fgetcsv_lookup_trailing_spaces() finds it: it looks at the last two
 * valid characters, skipping bytes that are not valid UTF-8, and then cuts
 * two bytes for CRLF or one for LF or CR from the end.
 */
function withoutLineEnd( text: string, start: number, end: number ): number {
	let last = '';
	let beforeLast = '';
	for ( let at = start; at < end; ) {
		const length = utf8Length( text, at, end );
		if ( length === 0 ) {
			at++;
			continue;
		}
		beforeLast = last;
		last = text[ at ];
		at += length;
	}
	if ( last === '\n' ) {
		return beforeLast === '\r' ? end - 2 : end - 1;
	}
	return last === '\r' ? end - 1 : end;
}

/**
 * Split CSV text into records the way the importer's fgetcsv() calls do, so
 * indexes match the importer's physical record numbers and blank lines stay
 * in the result. Only LF ends a line: a lone CR stays in the cell, except
 * that one CR or CRLF at the end of a line or an unquoted field is dropped.
 * The split is exact for text that holds one byte per char.
 */
export function parseCsvRecords( text: string, delimiter: string ): string[][] {
	// A quote delimiter would collide with the quoting rules below.
	if ( delimiter === '"' ) {
		delimiter = ',';
	}
	// Strip a UTF-8 BOM so the first header cell round-trips clean.
	if ( text.charCodeAt( 0 ) === 0xfeff ) {
		text = text.slice( 1 );
	}

	const records: string[][] = [];
	let next = 0;
	// Bounds of the next line, LF included, like php_stream_get_line().
	const readLine = (): [ number, number ] | null => {
		if ( next >= text.length ) {
			return null;
		}
		const start = next;
		const lf = text.indexOf( '\n', start );
		next = lf === -1 ? text.length : lf + 1;
		return [ start, next ];
	};

	for ( let line = readLine(); line; line = readLine() ) {
		let [ start, end ] = line;
		let limit = withoutLineEnd( text, start, end );
		if ( limit === start ) {
			// fgetcsv() returns [ null ] for a blank line.
			records.push( [ '' ] );
			continue;
		}

		const record: string[] = [];
		let at = start;
		let more = true;
		while ( more ) {
			if ( at < limit ) {
				// Space in front of an opening quote is dropped.
				let probe = at;
				while (
					probe < end &&
					text[ probe ] !== delimiter &&
					SPACE.includes( text[ probe ] )
				) {
					probe++;
				}
				if ( probe < limit && text[ probe ] === '"' ) {
					at = probe;
				}
			}

			let field = '';
			if ( at < limit && text[ at ] === '"' ) {
				at++;
				let from = at;
				let afterQuote = false;
				for (;;) {
					if ( at >= limit ) {
						if ( afterQuote ) {
							field += text.slice( from, at - 1 );
							from = at;
							break;
						}
						// The quoted field goes on: keep the line end and read on.
						field += text.slice( from, end );
						const following = readLine();
						if ( ! following ) {
							from = at = limit;
							break;
						}
						[ start, end ] = following;
						limit = withoutLineEnd( text, start, end );
						from = at = start;
						continue;
					}
					if ( afterQuote ) {
						if ( text[ at ] !== '"' ) {
							field += text.slice( from, at - 1 );
							from = at;
							break;
						}
						// A doubled quote is one quote.
						field += text.slice( from, at );
						at++;
						from = at;
						afterQuote = false;
					} else {
						afterQuote = text[ at ] === '"';
						at++;
					}
				}
				// Text between the closing quote and the delimiter is kept.
				while ( at < limit && text[ at ] !== delimiter ) {
					at++;
				}
				field += text.slice( from, at );
			} else {
				const from = at;
				while ( at < limit && text[ at ] !== delimiter ) {
					at++;
				}
				field = text.slice( from, withoutLineEnd( text, from, at ) );
			}
			record.push( field );
			if ( at < limit ) {
				// Past the delimiter.
				at++;
			} else {
				more = false;
			}
		}
		records.push( record );
	}
	return records;
}

const utf8Decoder = new TextDecoder( 'utf-8', {
	fatal: true,
	ignoreBOM: true,
} );
const windows1252Decoder = new TextDecoder( 'windows-1252' );

/**
 * Decode one cell the way the importer does: valid UTF-8 is kept and
 * anything else is read as Windows-1252. The cell holds one byte per char.
 */
function decodeCell( cell: string ): string {
	let isAscii = true;
	for ( let i = 0; i < cell.length && isAscii; i++ ) {
		isAscii = cell.charCodeAt( i ) < 0x80;
	}
	if ( isAscii ) {
		return cell;
	}
	const bytes = Uint8Array.from( cell, ( char ) => char.charCodeAt( 0 ) );
	try {
		return utf8Decoder.decode( bytes );
	} catch {
		// Same table as mb_convert_encoding(), which maps 0x81, 0x8D, 0x8F,
		// 0x90 and 0x9D to the C1 controls of the same number.
		return windows1252Decoder.decode( bytes );
	}
}

/**
 * Split the bytes of a CSV file into records and decode each cell like the
 * importer, so a file that is not UTF-8 reads the same as on the server.
 */
export function parseCsvBytes(
	buffer: ArrayBuffer,
	delimiter: string
): string[][] {
	let bytes = new Uint8Array( buffer );
	if ( bytes[ 0 ] === 0xef && bytes[ 1 ] === 0xbb && bytes[ 2 ] === 0xbf ) {
		bytes = bytes.subarray( 3 );
	}
	// One char per byte. The delimiter, quote and line breaks are ASCII, so
	// the split falls on the same bytes as fgetcsv().
	let text = '';
	for ( let i = 0; i < bytes.length; i += 0x8000 ) {
		text += String.fromCharCode( ...bytes.subarray( i, i + 0x8000 ) );
	}
	return parseCsvRecords( text, delimiter ).map( ( record ) =>
		record.map( decodeCell )
	);
}

// A leading trigger character can run as a formula when the file is opened in
// a spreadsheet. Unlike WC_CSV_Exporter::escape_data(), numeric text such as
// `-12.5` is left alone, so negative numbers stay numbers.
const ACTIVE_CONTENT_TRIGGERS = [ '=', '+', '-', '@', '\t', '\r' ];

function escapeCsvField( value: string, delimiter: string ): string {
	if (
		ACTIVE_CONTENT_TRIGGERS.includes( value[ 0 ] ) &&
		Number.isNaN( Number( value ) )
	) {
		value = `'${ value }`;
	}
	if (
		value.includes( '"' ) ||
		value.includes( delimiter ) ||
		value.includes( '\n' ) ||
		value.includes( '\r' )
	) {
		return `"${ value.replace( /"/g, '""' ) }"`;
	}
	return value;
}

// What PHP's trim() removes by default.
const TRIMMED = [ ' ', '\t', '\n', '\r', '\0', '\v' ];

/**
 * A record is blank when every cell is empty once trimmed like the server
 * reader does, including a line of commas (`,,,`) or whitespace.
 */
function isBlankRecord( record: string[] ): boolean {
	return record.every( ( cell ) =>
		Array.from( cell ).every( ( char ) => TRIMMED.includes( char ) )
	);
}

/**
 * Build a CSV of the failed rows in their original columns plus a reason
 * column, ready to send back to whoever produced the file. `row` is the
 * 1-based physical record number, including blank records. The header is
 * the first record that is not blank. `fileBytes` is the uploaded file.
 */
export function buildFailedRowsCsv(
	fileBytes: ArrayBuffer,
	delimiter: string,
	failedRows: ImporterRowResult[]
): string {
	const effectiveDelimiter = delimiter || ',';
	const records = parseCsvBytes( fileBytes, effectiveDelimiter );
	const header =
		records.find( ( record ) => ! isBlankRecord( record ) ) ?? [];

	// Physical index, including blank records. A missing index means the
	// report names a row the file does not have.
	const failedRecords = failedRows.map( ( row ) => ( {
		record: records[ row.row - 1 ] ?? [
			__( '(original row unavailable)', 'woocommerce' ),
		],
		message: row.message,
	} ) );

	// Pad every record to the widest one so the reason always lands in the
	// "Import error" column, also for rows shorter or wider than the header.
	const width = Math.max(
		header.length,
		...failedRecords.map( ( { record } ) => record.length )
	);
	const pad = ( record: string[] ): string[] => [
		...record,
		...Array< string >( width - record.length ).fill( '' ),
	];

	const out: string[][] = [
		[ ...pad( header ), __( 'Import error', 'woocommerce' ) ],
		...failedRecords.map( ( { record, message } ) => [
			...pad( record ),
			message,
		] ),
	];

	return out
		.map( ( record ) =>
			record
				.map( ( field ) => escapeCsvField( field, effectiveDelimiter ) )
				.join( effectiveDelimiter )
		)
		.join( '\r\n' );
}
