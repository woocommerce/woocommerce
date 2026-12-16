/**
 * Publishes the built QIT test packages under each label, in order, and confirms QIT lists them.
 *
 * Usage: node publish.mjs <qit-cli-phar> <packages-dir> <label>...
 * Stops at the first failed publish or missing listing, so later labels keep what they had.
 */

/**
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import path from 'node:path';

const NAMESPACE = 'woocommerce';
const PACKAGES = [
	{ name: 'core-e2e-tests', testType: 'e2e' },
	{ name: 'core-api-tests', testType: 'api' },
];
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

const escapeRegExp = ( text ) => text.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );

// Like QIT's own publish workflows, the id must be followed by whitespace, so `11.6` never matches `11.6-rc-…`.
const isListed = ( listOutput, packageId ) =>
	new RegExp( `(^|\\s)${ escapeRegExp( packageId ) }\\s`, 'm' ).test(
		listOutput
	);

const [ qitPath, packagesPath, ...labels ] = process.argv.slice( 2 );
if ( ! qitPath || ! packagesPath || labels.length === 0 ) {
	fail( 'Usage: node publish.mjs <qit-cli-phar> <packages-dir> <label>...' );
}

for ( const label of labels ) {
	for ( const { name } of PACKAGES ) {
		runQit( qitPath, [
			'package:publish',
			path.join( packagesPath, name ),
			label,
		] );
		console.log( `Uploaded ${ NAMESPACE }/${ name }:${ label }` );
	}
	for ( const { name, testType } of PACKAGES ) {
		const packageId = `${ NAMESPACE }/${ name }:${ label }`;
		const listOutput = runQit(
			qitPath,
			[
				'package:list',
				`--namespace=${ NAMESPACE }`,
				`--test-type=${ testType }`,
				'--no-pagination',
			],
			{ captureOutput: true }
		);
		if ( ! isListed( listOutput, packageId ) ) {
			process.stdout.write( listOutput );
			fail(
				`${ packageId } is not in package:list after publishing it.`
			);
		}
		console.log( `Published ${ packageId }` );
	}
}
