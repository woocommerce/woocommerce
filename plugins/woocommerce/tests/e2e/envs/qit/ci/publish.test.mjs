/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const PUBLISH_CLI = path.join( import.meta.dirname, 'publish.mjs' );
const LABELS = [ '11.6-rc-0123abc', '11.6' ];
const NAMES = [ 'core-e2e-tests', 'core-api-tests' ];

// Records each call's arguments and fails the call that matches STUB_FAIL. `package:publish` stores the zip's
// checksum under its id, unless the id is in STUB_IGNORED (a publish that leaves the old package in place), and
// `package:show --json` answers like the QIT CLI: a progress line, then the stored package (under STUB_SHOWN_AS's id when
// set) or `success: false`.
const STUB_QIT = `<?php
$args = array_slice( $argv, 1 );
file_put_contents( getenv( 'STUB_LOG' ), json_encode( $args ) . "\\n", FILE_APPEND );
if ( implode( ' ', $args ) === getenv( 'STUB_FAIL' ) ) {
	fwrite( STDERR, "stub: failing as asked\\n" );
	exit( 1 );
}
$state_path = getenv( 'STUB_STATE' );
$state      = json_decode( (string) file_get_contents( $state_path ), true );
if ( 'package:publish' === $args[0] ) {
	$id = 'woocommerce/' . basename( $args[1], '.zip' ) . ':' . $args[2];
	if ( ! in_array( $id, explode( ',', (string) getenv( 'STUB_IGNORED' ) ), true ) ) {
		$state[ $id ] = hash_file( 'sha256', $args[1] );
		file_put_contents( $state_path, json_encode( $state ) );
	}
}
if ( 'package:show' === $args[0] ) {
	echo "📦 Fetching package details...\\n";
	if ( ! isset( $state[ $args[1] ] ) ) {
		echo json_encode( array( 'success' => false, 'error' => 'Package not found' ) ) . "\\n";
		exit( 1 );
	}
	$shown_as = getenv( 'STUB_SHOWN_AS' ) ? getenv( 'STUB_SHOWN_AS' ) : $args[1];
	echo json_encode( array( 'success' => true, 'package' => array( 'package_id' => $shown_as, 'checksum' => $state[ $args[1] ] ) ) ) . "\\n";
}
`;

let workPath;
let qitPath;
let logPath;
let statePath;
let packagesPath;

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'qit-publish-test-' ) );
	qitPath = path.join( workPath, 'qit' );
	logPath = path.join( workPath, 'calls.log' );
	statePath = path.join( workPath, 'state.json' );
	packagesPath = path.join( workPath, 'packages' );
	mkdirSync( packagesPath );
	for ( const name of NAMES ) {
		writeFileSync(
			path.join( packagesPath, `${ name }.zip` ),
			`new ${ name }`
		);
	}
	writeFileSync( qitPath, STUB_QIT );
	writeFileSync( logPath, '' );
	writeFileSync( statePath, '{}' );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const sha256 = ( text ) =>
	createHash( 'sha256' ).update( text ).digest( 'hex' );

// QIT already holds an older zip under these ids.
const alreadyPublished = ( ids ) =>
	writeFileSync(
		statePath,
		JSON.stringify(
			Object.fromEntries( ids.map( ( id ) => [ id, sha256( 'old' ) ] ) )
		)
	);

const publish = ( {
	labels = LABELS,
	fail = '',
	ignored = [],
	shownAs = '',
} = {} ) => {
	const result = spawnSync(
		process.execPath,
		[ PUBLISH_CLI, qitPath, packagesPath, ...labels ],
		{
			encoding: 'utf-8',
			env: {
				...process.env,
				STUB_LOG: logPath,
				STUB_STATE: statePath,
				STUB_FAIL: fail,
				STUB_IGNORED: ignored.join( ',' ),
				STUB_SHOWN_AS: shownAs,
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
	...NAMES.map( ( name ) => [
		'package:publish',
		path.join( packagesPath, `${ name }.zip` ),
		label,
	] ),
	...NAMES.map( ( name ) => [
		'package:show',
		`woocommerce/${ name }:${ label }`,
		'--json',
	] ),
];

test( 'publishes both zips, then confirms both, for each label in order', () => {
	const result = publish();

	assert.equal( result.status, 0, result.stderr );
	assert.deepEqual( result.calls, LABELS.flatMap( callsFor ) );
	assert.match(
		result.stdout,
		new RegExp(
			`Published woocommerce/core-api-tests:11\\.6 \\(sha256 ${ sha256(
				'new core-api-tests'
			) }\\)`
		)
	);
} );

test( 'confirms an overwritten label serves the new zip', () => {
	alreadyPublished( [
		'woocommerce/core-e2e-tests:nightly',
		'woocommerce/core-api-tests:nightly',
	] );

	const result = publish( { labels: [ 'nightly' ] } );

	assert.equal( result.status, 0, result.stderr );
	assert.deepEqual( result.calls, callsFor( 'nightly' ) );
} );

test( 'a publish that leaves the old zip in place stops the run before the next label', () => {
	alreadyPublished( [ 'woocommerce/core-api-tests:11.6-rc-0123abc' ] );

	const result = publish( {
		ignored: [ 'woocommerce/core-api-tests:11.6-rc-0123abc' ],
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, callsFor( '11.6-rc-0123abc' ) );
	assert.match(
		result.stderr,
		new RegExp(
			`woocommerce/core-api-tests:11\\.6-rc-0123abc: expected checksum ${ sha256(
				'new core-api-tests'
			) }, got ${ sha256( 'old' ) }`
		)
	);
} );

test( 'a package shown under another id stops the run', () => {
	const result = publish( { shownAs: 'woocommerce/core-e2e-tests:latest' } );

	assert.equal( result.status, 1 );
	assert.deepEqual(
		result.calls,
		callsFor( '11.6-rc-0123abc' ).slice( 0, 3 )
	);
	assert.match(
		result.stderr,
		/does not serve the zip just published as woocommerce\/core-e2e-tests:11\.6-rc-0123abc: .* under woocommerce\/core-e2e-tests:latest/
	);
} );

test( 'a failed publish stops the run before the next label', () => {
	const result = publish( {
		fail: `package:publish ${ path.join(
			packagesPath,
			'core-api-tests.zip'
		) } 11.6`,
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [
		...callsFor( '11.6-rc-0123abc' ),
		...callsFor( '11.6' ).slice( 0, 2 ),
	] );
	assert.match(
		result.stderr,
		/package:publish .*core-api-tests\.zip 11\.6 exited with 1/
	);
} );

test( 'a package QIT cannot show stops the run before the next label', () => {
	const result = publish( {
		ignored: [ 'woocommerce/core-e2e-tests:11.6-rc-0123abc' ],
	} );

	assert.equal( result.status, 1 );
	assert.deepEqual(
		result.calls,
		callsFor( '11.6-rc-0123abc' ).slice( 0, 3 )
	);
	assert.match(
		result.stderr,
		/package:show woocommerce\/core-e2e-tests:11\.6-rc-0123abc --json exited with 1/
	);
} );

test( 'refuses a missing zip before publishing anything', () => {
	rmSync( path.join( packagesPath, 'core-api-tests.zip' ) );

	const result = publish();

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [] );
	assert.match( result.stderr, /cannot read .*core-api-tests\.zip/ );
} );

test( 'refuses to run without a label', () => {
	const result = publish( { labels: [] } );

	assert.equal( result.status, 1 );
	assert.deepEqual( result.calls, [] );
	assert.match( result.stderr, /Usage/ );
} );
