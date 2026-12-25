/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { execFile, execFileSync, spawnSync } from 'node:child_process';
import {
	chmodSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';
import { promisify } from 'node:util';

const STABLE_VERSION = path.join( import.meta.dirname, 'stable-version.sh' );
const LABELS_CLI = path.join( import.meta.dirname, 'labels.mjs' );
const README_URL =
	'https://plugins.svn.wordpress.org/woocommerce/trunk/readme.txt';

let workPath;

// Writes the readme in $STUB_DIR/readme.txt where curl would, then exits with the code in $STUB_DIR/exit-code, if there is one.
const CURL_STUB = `#!/usr/bin/env bash
echo "$*" >> "$STUB_DIR/calls"
output=/dev/stdout
[[ "$*" =~ --output\\ ([^\\ ]+) ]] && output="\${BASH_REMATCH[1]}"
cat "$STUB_DIR/readme.txt" > "$output"
[[ ! -f "$STUB_DIR/exit-code" ]] || exit "$(< "$STUB_DIR/exit-code")"
`;

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'stable-version-' ) );
	mkdirSync( path.join( workPath, 'bin' ) );
	writeFileSync( path.join( workPath, 'bin/curl' ), CURL_STUB );
	chmodSync( path.join( workPath, 'bin/curl' ), 0o755 );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const serveReadme = ( content, curlExitCode ) => {
	writeFileSync( path.join( workPath, 'readme.txt' ), content );
	if ( curlExitCode ) {
		writeFileSync(
			path.join( workPath, 'exit-code' ),
			String( curlExitCode )
		);
	}
};

const stableVersion = () =>
	spawnSync( 'bash', [ STABLE_VERSION ], {
		encoding: 'utf-8',
		env: {
			...process.env,
			PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
			STUB_DIR: workPath,
		},
	} );

const assertFails = ( result, message ) => {
	assert.equal( result.status, 1 );
	assert.equal( result.stdout, '' );
	assert.match( result.stderr, message );
};

const readme = ( stableTagLine ) =>
	`=== WooCommerce ===\nContributors: automattic\nTested up to: 6.9\n${ stableTagLine }\nLicense: GPLv3\n\n== Description ==\nA store.\n`;

test( 'prints the stable tag of the SVN trunk readme and nothing else', () => {
	serveReadme( readme( 'Stable tag: 11.4.1' ) );

	const result = stableVersion();

	assert.equal( result.status, 0 );
	assert.equal( result.stdout, '11.4.1\n' );
} );

test( 'accepts a stable tag without a patch', () => {
	serveReadme( readme( 'Stable tag: 11.5' ) );

	assert.equal( stableVersion().stdout, '11.5\n' );
} );

test( 'reads the SVN trunk readme and fails on an HTTP error', () => {
	serveReadme( readme( 'Stable tag: 11.4.1' ) );

	stableVersion();

	const calls = readFileSync( path.join( workPath, 'calls' ), 'utf-8' );
	assert.match( calls, /--fail / );
	assert.ok( calls.trim().endsWith( README_URL ), calls );
} );

test( 'tolerates CRLF line endings and whitespace around the value', () => {
	for ( const line of [
		'Stable tag: 11.4.1\r',
		'Stable tag:11.4.1',
		'Stable tag:   11.4.1  \t\r',
	] ) {
		serveReadme( readme( line ).replace( /\n/g, '\r\n' ) );

		assert.equal(
			stableVersion().stdout,
			'11.4.1\n',
			JSON.stringify( line )
		);
	}
} );

test( 'takes the first Stable tag line and ignores mentions inside other lines', () => {
	serveReadme(
		`=== WooCommerce ===\n* Fix the Stable tag: 9.9.9 line\nStable tag: 11.4.1\nStable tag: 12.0.0\n`
	);

	assert.equal( stableVersion().stdout, '11.4.1\n' );
} );

test( 'fails with no output when the download fails', () => {
	serveReadme( '', 22 );

	assertFails( stableVersion(), /^::error::Could not download/m );
} );

test( 'fails when the download is cut short, even at a valid version', () => {
	serveReadme( '=== WooCommerce ===\nStable tag: 11.1', 18 );

	assertFails( stableVersion(), /^::error::Could not download/m );
} );

test( 'ignores what a timed-out attempt left when the retry succeeds', async ( t ) => {
	let attempts = 0;
	const server = createServer( ( request, response ) => {
		attempts++;
		if ( attempts === 1 ) {
			// Never ended, so curl times out after reading the old version, and retries.
			response.write( readme( 'Stable tag: 11.4.1' ) );
			return;
		}
		response.end( readme( 'Stable tag: 11.5.0' ) );
	} );
	await new Promise( ( resolve ) =>
		server.listen( 0, '127.0.0.1', resolve )
	);
	t.after( () => {
		server.closeAllConnections();
		server.close();
	} );
	// The real curl with the script's own options, except for the server and a shorter timeout.
	writeFileSync(
		path.join( workPath, 'bin/curl' ),
		`#!/usr/bin/env bash
PATH="\${PATH#*:}" exec curl "\${@:1:$#-1}" --max-time 2 --noproxy '*' "http://127.0.0.1:${
			server.address().port
		}"
`
	);

	// Not spawnSync, which would block the server.
	const { stdout } = await promisify( execFile )(
		'bash',
		[ STABLE_VERSION ],
		{
			env: {
				...process.env,
				PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
			},
		}
	);

	assert.equal( attempts, 2 );
	assert.equal( stdout, '11.5.0\n' );
} );

test( 'fails with no output when the readme has no usable stable tag', () => {
	for ( const content of [
		'=== WooCommerce ===\nLicense: GPLv3\n',
		readme( 'Stable tag: trunk' ),
		readme( 'Stable tag:' ),
		readme( 'Stable tag:   \r' ),
		readme( 'Stable tag: 11' ),
		readme( 'Stable tag: 11.4.1-beta.1' ),
		readme( 'Stable tag: 11.4.1 11.4.2' ),
		// The first Stable tag line wins even when a later one is valid.
		`Stable tag: trunk\nStable tag: 11.4.1\n`,
		'',
	] ) {
		serveReadme( content );

		assertFails( stableVersion(), /^::error::.*stable tag/im );
	}
} );

test( 'its output tells labels.mjs which line is stable', () => {
	const { version } = JSON.parse(
		readFileSync(
			path.resolve( import.meta.dirname, '../../../../../package.json' ),
			'utf-8'
		)
	);
	const [ major, minor ] = version.split( '.' );
	const sha = '0123abcdef4567890123abcdef4567890123abcd';
	const labelsFor = ( stableTagLine ) => {
		serveReadme( readme( stableTagLine ) );
		return execFileSync(
			process.execPath,
			[
				LABELS_CLI,
				`refs/tags/${ major }.${ minor }.0`,
				sha,
				stableVersion().stdout.trim(),
				'',
			],
			{ encoding: 'utf-8' }
		);
	};

	assert.equal(
		labelsFor( `Stable tag: ${ major }.${ minor }.0\r` ),
		`${ major }.${ minor }\nlatest\n`
	);
	assert.equal(
		labelsFor( `Stable tag: ${ Number( major ) - 1 }.${ minor }.4` ),
		`${ major }.${ minor }\n`
	);
} );
