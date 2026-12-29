/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	chmodSync,
	existsSync,
	mkdirSync,
	mkdtempSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const RELEASE_COMMIT = path.join( import.meta.dirname, 'release-commit.sh' );
const TAGGED = 'a'.repeat( 40 );
const RUN = 'b'.repeat( 40 );
const BRANCH = 'refs/heads/release/11.4';

let workPath;

// Answers a tag's commit from tags/<tag>.json, and a comparison of two commits from comparisons/<base>...<head>.json,
// through the script's own jq filter. As gh does, a failed call prints its body to stdout.
const GH_STUB = `#!/usr/bin/env bash
echo "$*" >> "$STUB_DIR/calls"
response="$STUB_DIR/none"
[[ $2 =~ ^repos/woocommerce/woocommerce/commits/refs/tags/([^/?]+)$ ]] && response="$STUB_DIR/tags/\${BASH_REMATCH[1]}.json"
[[ $2 =~ ^repos/woocommerce/woocommerce/compare/([0-9a-f]{40}\\.\\.\\.[0-9a-f]{40})(\\?per_page=[0-9]+)?$ ]] && response="$STUB_DIR/comparisons/\${BASH_REMATCH[1]}.json"
[[ -f "$response" ]] || { echo '{"message":"Not Found","status":"404"}'; echo "gh: Not Found (HTTP 404)" >&2; exit 1; }
exec jq -r "\${@: -1}" "$response"
`;

const tagCommit = ( tag, sha ) =>
	writeFileSync(
		path.join( workPath, `tags/${ tag }.json` ),
		JSON.stringify( { sha } )
	);

// The status is where the run's commit stands from the tag's: ahead when the tag is in its history, identical at it.
const compareToRun = ( commit, status ) =>
	writeFileSync(
		path.join( workPath, `comparisons/${ commit }...${ RUN }.json` ),
		JSON.stringify( { status } )
	);

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'release-commit-' ) );
	for ( const folder of [ 'bin', 'tags', 'comparisons' ] ) {
		mkdirSync( path.join( workPath, folder ) );
	}
	writeFileSync( path.join( workPath, 'bin/gh' ), GH_STUB );
	chmodSync( path.join( workPath, 'bin/gh' ), 0o755 );
	tagCommit( '11.4.1', TAGGED );
	compareToRun( TAGGED, 'ahead' );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const releaseCommit = ( ...args ) =>
	spawnSync( 'bash', [ RELEASE_COMMIT, ...args ], {
		encoding: 'utf-8',
		env: {
			...process.env,
			PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
			STUB_DIR: workPath,
			GITHUB_REPOSITORY: 'woocommerce/woocommerce',
		},
	} );

const assertFails = ( result, message ) => {
	assert.equal( result.status, 1 );
	assert.equal( result.stdout, '' );
	assert.match( result.stderr, message );
};

const calledGitHub = () => existsSync( path.join( workPath, 'calls' ) );

test( "prints the tag's commit when it is in the history of the run's commit", () => {
	for ( const comparison of [ 'ahead', 'identical' ] ) {
		compareToRun( TAGGED, comparison );
		const { status, stdout } = releaseCommit( BRANCH, RUN, '11.4.1' );
		assert.equal( status, 0, comparison );
		assert.equal( stdout, `${ TAGGED }\n`, comparison );
	}
} );

test( "refuses a run on any ref but the tag's own release branch, before asking GitHub", () => {
	for ( const ref of [
		'refs/heads/trunk',
		'refs/heads/release/11.4-foo',
		'refs/heads/release/11.5',
		'refs/heads/release/11.40',
		'refs/heads/feature/release/11.4',
		'refs/tags/11.4.1',
		'release/11.4',
	] ) {
		assertFails(
			releaseCommit( ref, RUN, '11.4.1' ),
			/runs only on refs\/heads\/release\/11\.4/
		);
	}
	assert.equal( calledGitHub(), false );
} );

test( 'refuses a tag that is not a final release, before asking GitHub', () => {
	for ( const tag of [
		'11.4.1-rc.1',
		'purple-1.1.0',
		'11.4',
		'11.4.1.1',
		'',
		' 11.4.1',
		'11.4.1\n',
		"11.4.1'",
		'11.4.1\n11.4.2',
		'１1.4.1',
	] ) {
		assertFails(
			releaseCommit( BRANCH, RUN, tag ),
			/is not a final release tag/
		);
	}
	assert.equal( calledGitHub(), false );
} );

test( "refuses a tag outside the history of the run's commit", () => {
	for ( const status of [ 'diverged', 'behind' ] ) {
		compareToRun( TAGGED, status );
		assertFails(
			releaseCommit( BRANCH, RUN, '11.4.1' ),
			new RegExp(
				`11\\.4\\.1 \\(${ TAGGED }\\) is not in the history of ${ RUN }`
			)
		);
	}
} );

test( "fails when the tag's commit can't be read", () => {
	assertFails(
		releaseCommit( BRANCH, RUN, '11.4.9' ),
		/Could not read the commit of tag 11\.4\.9/
	);
	for ( const sha of [ '', null, 'main' ] ) {
		tagCommit( '11.4.1', sha );
		assertFails(
			releaseCommit( BRANCH, RUN, '11.4.1' ),
			/Could not read the commit of tag 11\.4\.1/
		);
	}
} );

test( "says it couldn't check the commit when GitHub doesn't compare it", () => {
	const assertNotChecked = () => {
		const result = releaseCommit( BRANCH, RUN, '11.4.1' );
		assertFails(
			result,
			new RegExp(
				`Could not check whether 11\\.4\\.1 \\(${ TAGGED }\\) is in the history of ${ RUN }`
			)
		);
		assert.doesNotMatch( result.stderr, /is not in the history/ );
	};

	rmSync( path.join( workPath, `comparisons/${ TAGGED }...${ RUN }.json` ) );
	assertNotChecked();
	for ( const status of [ '', null, 'unknown' ] ) {
		compareToRun( TAGGED, status );
		assertNotChecked();
	}
} );

test( 'needs the ref, the run commit and the tag', () => {
	for ( const args of [
		[],
		[ BRANCH, RUN ],
		[ BRANCH, RUN, '11.4.1', 'x' ],
	] ) {
		assert.equal( releaseCommit( ...args ).status, 2 );
	}
} );
