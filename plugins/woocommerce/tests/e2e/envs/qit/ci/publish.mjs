/**
 * Publishes the zipped QIT test packages under each label, in order, and confirms QIT serves each zip it was sent.
 *
 * Usage: node publish.mjs <qit-cli-phar> <packages-dir> <label>...
 * Reads <packages-dir>/<name>.zip, as zip-packages.sh writes them. Stops at the first failed publish or check, so
 * later labels keep what they had.
 */

/**
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const NAMESPACE = 'woocommerce';
const PACKAGE_NAMES = [ 'core-e2e-tests', 'core-api-tests' ];
// Bounds each QIT call; the job's own timeout bounds the run.
const CALL_TIMEOUT_MS = 10 * 60 * 1000;

const fail = ( message ) => {
	console.error( `publish: ${ message }` );
	process.exit( 1 );
};

const runQit = ( qitPath, args, { captureOutput = false } = {} ) => {
	const result = spawnSync( 'php', [ qitPath, ...args ], {
		encoding: 'utf-8',
		stdio: [ 'ignore', captureOutput ? 'pipe' : 'inherit', 'inherit' ],
		timeout: CALL_TIMEOUT_MS,
	} );
	if ( result.error ) {
		fail( `qit ${ args.join( ' ' ) } failed: ${ result.error.message }` );
	}
	if ( result.status !== 0 ) {
		if ( captureOutput ) {
			process.stdout.write( result.stdout );
		}
		fail(
			`qit ${ args.join( ' ' ) } exited with ${
				result.status ?? `signal ${ result.signal }`
			}.`
		);
	}
	return result.stdout;
};

// `package:show --json` prints a progress line before the JSON.
const parseShowOutput = ( output ) => {
	try {
		return JSON.parse( output.slice( output.indexOf( '{' ) ) );
	} catch {
		return null;
	}
};

const [ qitPath, packagesPath, ...labels ] = process.argv.slice( 2 );
if ( ! qitPath || ! packagesPath || labels.length === 0 ) {
	fail( 'Usage: node publish.mjs <qit-cli-phar> <packages-dir> <label>...' );
}

const packages = PACKAGE_NAMES.map( ( name ) => {
	const zipPath = path.join( packagesPath, `${ name }.zip` );
	let checksum;
	try {
		checksum = createHash( 'sha256' )
			.update( readFileSync( zipPath ) )
			.digest( 'hex' );
	} catch ( error ) {
		fail( `cannot read ${ zipPath }: ${ error.message }` );
	}
	return { name, zipPath, checksum };
} );

for ( const label of labels ) {
	for ( const { name, zipPath } of packages ) {
		runQit( qitPath, [ 'package:publish', zipPath, label ] );
		console.log( `Uploaded ${ NAMESPACE }/${ name }:${ label }` );
	}
	// A publish that exits 0 without replacing an existing label would leave the old zip in place.
	for ( const { name, checksum } of packages ) {
		const packageId = `${ NAMESPACE }/${ name }:${ label }`;
		const output = runQit(
			qitPath,
			[ 'package:show', packageId, '--json' ],
			{ captureOutput: true }
		);
		const shown = parseShowOutput( output );
		if (
			! shown?.success ||
			shown.package?.package_id !== packageId ||
			shown.package?.checksum !== checksum
		) {
			process.stdout.write( output );
			fail(
				`QIT does not serve the zip just published as ${ packageId }: expected checksum ${ checksum }, got ${
					shown?.package?.checksum ?? 'none'
				} under ${ shown?.package?.package_id ?? 'no id' }.`
			);
		}
		console.log( `Published ${ packageId } (sha256 ${ checksum })` );
	}
}
