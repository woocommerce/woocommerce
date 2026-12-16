/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const PUBLISH_CLI = path.join( import.meta.dirname, 'publish.mjs' );
const LABELS = [ '11.6-rc-0123abc', '11.6', 'latest' ];

// Records each call's arguments, fails the call that matches STUB_FAIL, and lists the package ids in STUB_LISTED as
// `package:list` table rows.
const STUB_QIT = `<?php
$args = array_slice( $argv, 1 );
file_put_contents( getenv( 'STUB_LOG' ), json_encode( $args ) . "\\n", FILE_APPEND );
if ( implode( ' ', $args ) === getenv( 'STUB_FAIL' ) ) {
	fwrite( STDERR, "stub: failing as asked\\n" );
	exit( 1 );
}
if ( 'package:list' === $args[0] ) {
	foreach ( array_filter( explode( "\\n", (string) getenv( 'STUB_LISTED' ) ) ) as $id ) {
		echo "| {$id}   | woocommerce | 1.0 | 2.1 MB | Public | 2026-12-16 |\\n";
	}
}
`;

let workPath;
let qitPath;
let logPath;
let packagesPath;

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'qit-publish-test-' ) );
	qitPath = path.join( workPath, 'qit' );
	logPath = path.join( workPath, 'calls.log' );
	packagesPath = path.join( workPath, 'packages' );
	writeFileSync( qitPath, STUB_QIT );
	writeFileSync( logPath, '' );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const allListed = ( labels ) =>
	labels.flatMap( ( label ) => [
		`woocommerce/core-e2e-tests:${ label }`,
		`woocommerce/core-api-tests:${ label }`,
	] );

const publish = ( {
	labels = LABELS,
	listed = allListed( labels ),
	fail = '',
} = {} ) => {
	const result = spawnSync(
		process.execPath,
		[ PUBLISH_CLI, qitPath, packagesPath, ...labels ],
		{
			encoding: 'utf-8',
			env: {
				...process.env,
				STUB_LOG: logPath,
				STUB_FAIL: fail,
				STUB_LISTED: listed.join( '\n' ),
			},
		}
	);
	const calls = readFileSync( logPath, 'utf-8' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) );
	return { ...result, calls };
};

const callsFor = ( label ) => [
	[ 'package:publish', path.join( packagesPath, 'core-e2e-tests' ), label ],
	[ 'package:publish', path.join( packagesPath, 'core-api-tests' ), label ],
	[
		'package:list',
		'--namespace=woocommerce',
		'--test-type=e2e',
		'--no-pagination',
	],
	[
		'package:list',
		'--namespace=woocommerce',
		'--test-type=api',
		'--no-pagination',
	],
];

test( 'publishes both packages, then confirms both, for each label in order', () => {
	const result = publish();

	assert.equal( result.status, 0, result.stderr );
	assert.deepEqual( result.calls, LABELS.flatMap( callsFor ) );
} );

test( 'a failed publish stops the run before the next label', () => {
	const result = publish( {
		fail: `package:publish ${ path.join( packagesPath, 'core-api-tests' ) } 11.6`,
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [
		...callsFor( '11.6-rc-0123abc' ),
		...callsFor( '11.6' ).slice( 0, 2 ),
	] );
	assert.match(
		result.stderr,
		/package:publish .*core-api-tests 11\.6 exited with 1/
	);
} );

test( 'a missing listing stops the run before the next label', () => {
	const result = publish( {
		// Only the candidate is listed for the API package: `11.6` must not match `11.6-rc-0123abc`.
		listed: allListed( LABELS ).filter(
			( id ) => id !== 'woocommerce/core-api-tests:11.6'
		),
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [
		...callsFor( '11.6-rc-0123abc' ),
		...callsFor( '11.6' ),
	] );
	assert.match(
		result.stderr,
		/woocommerce\/core-api-tests:11\.6 is not in package:list/
	);
} );

test( 'a failed listing stops the run before the next label', () => {
	const result = publish( {
		fail: 'package:list --namespace=woocommerce --test-type=e2e --no-pagination',
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual(
		result.calls,
		callsFor( '11.6-rc-0123abc' ).slice( 0, 3 )
	);
	assert.match(
		result.stdout,
		/Uploaded woocommerce\/core-api-tests:11\.6-rc-0123abc/
	);
	assert.match(
		result.stderr,
		/qit package:list --namespace=woocommerce --test-type=e2e .*exited with 1/
	);
} );

test( 'refuses to run without a label', () => {
	const result = publish( { labels: [] } );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [] );
	assert.match( result.stderr, /Usage/ );
} );
