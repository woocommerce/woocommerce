/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	chmodSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const NIGHTLY_COMMIT = path.join( import.meta.dirname, 'nightly-commit.sh' );
const MONDAY = 'a'.repeat( 40 );
const TUESDAY = 'b'.repeat( 40 );

let workPath;

// Answers the run list through the script's own jq filter, and downloads from artifacts/<run>/<name>.
const GH_STUB = `#!/usr/bin/env bash
echo "$*" >> "$STUB_DIR/calls"
if [[ $1 == api ]]; then
	[[ -f "$STUB_DIR/runs.json" ]] || { echo "HTTP 502" >&2; exit 1; }
	exec jq -r "\${@: -1}" "$STUB_DIR/runs.json"
fi
artifact="$STUB_DIR/artifacts/$3/$7"
[[ -d "$artifact" ]] || { echo "no artifact matches" >&2; exit 1; }
mkdir -p "$9" && cp "$artifact"/* "$9"
`;

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'nightly-commit-' ) );
	mkdirSync( path.join( workPath, 'bin' ) );
	writeFileSync( path.join( workPath, 'bin/gh' ), GH_STUB );
	chmodSync( path.join( workPath, 'bin/gh' ), 0o755 );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const listRuns = ( ...runs ) =>
	writeFileSync(
		path.join( workPath, 'runs.json' ),
		JSON.stringify( {
			workflow_runs: runs.map( ( [ id, attempt, startedAt ] ) => ( {
				id,
				run_attempt: attempt,
				run_started_at: startedAt,
			} ) ),
		} )
	);

const recordCommit = ( id, attempt, commit ) => {
	const artifactPath = path.join(
		workPath,
		`artifacts/${ id }/nightly-commit-${ attempt }`
	);
	mkdirSync( artifactPath, { recursive: true } );
	writeFileSync(
		path.join( artifactPath, 'nightly-commit.txt' ),
		`${ commit }\n`
	);
};

const nightlyCommit = ( ...args ) =>
	spawnSync( 'bash', [ NIGHTLY_COMMIT, ...args ], {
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

test( 'prints the commit the given run recorded, even after a newer nightly', () => {
	listRuns(
		[ 2, 1, '2026-12-22T00:03:00Z' ],
		[ 1, 1, '2026-12-21T00:03:00Z' ]
	);
	recordCommit( 1, 1, MONDAY );
	recordCommit( 2, 1, TUESDAY );

	assert.equal( nightlyCommit( '1', '1' ).stdout, `${ MONDAY }\n` );
} );

test( 'reads the record of the attempt it is given', () => {
	recordCommit( 1, 1, MONDAY );
	recordCommit( 1, 2, TUESDAY );

	assert.equal( nightlyCommit( '1', '2' ).stdout, `${ TUESDAY }\n` );
} );

test( 'without a run, prints the commit of the latest successful trunk run', () => {
	listRuns(
		[ 2, 1, '2026-12-22T00:03:00Z' ],
		[ 1, 1, '2026-12-21T00:03:00Z' ]
	);
	recordCommit( 1, 1, MONDAY );
	recordCommit( 2, 1, TUESDAY );

	assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
	const calls = readFileSync( path.join( workPath, 'calls' ), 'utf-8' );
	assert.match( calls, /nightly-builds\.yml\/runs .*branch=trunk/ );
	assert.match( calls, /status=success/ );
} );

test( 'counts a re-run of an older nightly as the latest, since it tags trunk again', () => {
	listRuns(
		[ 2, 1, '2026-12-22T00:03:00Z' ],
		[ 1, 2, '2026-12-22T09:00:00Z' ]
	);
	recordCommit( 1, 2, MONDAY );
	recordCommit( 2, 1, TUESDAY );

	assert.equal( nightlyCommit().stdout, `${ MONDAY }\n` );
} );

test( 'fails when the latest nightly cannot be identified', () => {
	assertFails( nightlyCommit(), /HTTP 502/ );
	listRuns();
	assertFails( nightlyCommit(), /no successful Nightly builds run/ );
} );

test( 'fails when the run recorded no commit, or not a commit', () => {
	assertFails( nightlyCommit( '1', '1' ), /Could not read the commit/ );
	for ( const invalid of [ '', 'nightly', `${ MONDAY }\n${ TUESDAY }` ] ) {
		recordCommit( 1, 1, invalid );
		assertFails( nightlyCommit( '1', '1' ), /recorded no valid commit/ );
	}
} );
