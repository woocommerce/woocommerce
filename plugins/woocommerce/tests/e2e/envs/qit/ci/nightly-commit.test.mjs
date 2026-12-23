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
const FORK = 'f'.repeat( 40 );

let workPath;

// Lists the runs and each run's artifacts through the script's own jq filters, and downloads from artifacts/<run>/<name>.
// As on GitHub, the listing can be limited to an event, and the runs past the first page are listed only with --paginate.
// Only a comparison from the commit to the trunk branch gets an answer, and a failed call prints its body to stdout.
const GH_STUB = `#!/usr/bin/env bash
echo "$*" >> "$STUB_DIR/calls"
if [[ $1 == api && $2 == */compare/* ]]; then
	comparison="$STUB_DIR/comparisons/none"
	[[ $2 =~ ^repos/woocommerce/woocommerce/compare/([0-9a-f]{40})\\.\\.\\.refs/heads/trunk(\\?per_page=[0-9]+)?$ ]] && comparison="$STUB_DIR/comparisons/\${BASH_REMATCH[1]}.json"
	[[ -f "$comparison" ]] || { echo '{"message":"Not Found","status":"404"}'; echo "gh: Not Found (HTTP 404)" >&2; exit 1; }
	exec jq -r "\${@: -1}" "$comparison"
fi
if [[ $1 == api ]]; then
	response="$STUB_DIR/runs.json"
	[[ "$*" =~ runs/([0-9]+)/artifacts ]] && response="$STUB_DIR/artifacts/\${BASH_REMATCH[1]}/list.json"
	[[ -f "$response" ]] || { echo "HTTP 502" >&2; exit 1; }
	if [[ $response == */runs.json ]]; then
		[[ "$*" =~ event=([a-z_]+) ]] && event=\${BASH_REMATCH[1]}
		[[ "$*" =~ per_page=([0-9]+) ]] && per_page=\${BASH_REMATCH[1]}
		[[ "$*" == *--paginate* ]] && per_page=1000
		[[ -n "\${event:-}" && "$event" == "\${FAIL_EVENT:-}" ]] && { echo "HTTP 502" >&2; exit 1; }
		jq --arg event "\${event:-}" --argjson per_page "\${per_page:-30}" \\
			'.workflow_runs |= ( map( select( $event == "" or .event == $event ) ) | .[:$per_page] )' "$response" > "$STUB_DIR/page.json"
		response="$STUB_DIR/page.json"
	fi
	exec jq -r "\${@: -1}" "$response"
fi
artifact="$STUB_DIR/artifacts/$3/$7"
[[ -d "$artifact" ]] || { echo "no artifact matches" >&2; exit 1; }
mkdir -p "$9" && cp "$artifact"/* "$9"
`;

// The status is where trunk stands from the commit: ahead when the commit is in its history, identical at its head.
const compareToTrunk = ( commit, status ) =>
	writeFileSync(
		path.join( workPath, `comparisons/${ commit }.json` ),
		JSON.stringify( { status } )
	);

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'nightly-commit-' ) );
	mkdirSync( path.join( workPath, 'bin' ) );
	writeFileSync( path.join( workPath, 'bin/gh' ), GH_STUB );
	chmodSync( path.join( workPath, 'bin/gh' ), 0o755 );
	mkdirSync( path.join( workPath, 'comparisons' ) );
	compareToTrunk( MONDAY, 'ahead' );
	compareToTrunk( TUESDAY, 'identical' );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const artifactsPath = ( id ) => path.join( workPath, `artifacts/${ id }` );

// Each run is [ id, conclusion of its latest attempt, number of its latest attempt, when that attempt started, event ].
const listRuns = ( ...runs ) => {
	const workflowRuns = runs.map(
		( [ id, conclusion, attempt, startedAt, event = 'schedule' ] ) => ( {
			id,
			conclusion,
			run_attempt: attempt,
			run_started_at: startedAt,
			event,
			// GitHub gives this repository even for a review of a fork's pull request, so it can't tell the fork's runs apart.
			head_repository: { full_name: 'woocommerce/woocommerce' },
		} )
	);
	writeFileSync(
		path.join( workPath, 'runs.json' ),
		JSON.stringify( { workflow_runs: workflowRuns } )
	);
	for ( const { id } of workflowRuns ) {
		mkdirSync( artifactsPath( id ), { recursive: true } );
		writeFileSync(
			path.join( artifactsPath( id ), 'list.json' ),
			JSON.stringify( { artifacts: [] } )
		);
	}
};

const addArtifact = ( id, name, createdAt, expired = false ) => {
	const listPath = path.join( artifactsPath( id ), 'list.json' );
	const { artifacts } = JSON.parse( readFileSync( listPath, 'utf-8' ) );
	artifacts.push( {
		name,
		created_at: createdAt,
		expired,
		workflow_run: { id },
	} );
	writeFileSync( listPath, JSON.stringify( { artifacts } ) );
};

const recordCommit = ( id, attempt, commit, createdAt ) => {
	const name = `nightly-commit-${ attempt }`;
	const artifactPath = path.join( artifactsPath( id ), name );
	mkdirSync( artifactPath, { recursive: true } );
	writeFileSync(
		path.join( artifactPath, 'nightly-commit.txt' ),
		`${ commit }\n`
	);
	if ( createdAt ) {
		addArtifact( id, name, createdAt );
	}
};

const runNightlyCommit = ( args, env = {} ) =>
	spawnSync( 'bash', [ NIGHTLY_COMMIT, ...args ], {
		encoding: 'utf-8',
		env: {
			...process.env,
			PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
			STUB_DIR: workPath,
			GITHUB_REPOSITORY: 'woocommerce/woocommerce',
			...env,
		},
	} );

const nightlyCommit = ( ...args ) => runNightlyCommit( args );

const assertFails = ( result, message ) => {
	assert.equal( result.status, 1 );
	assert.equal( result.stdout, '' );
	assert.match( result.stderr, message );
};

const MONDAY_RUN = [ 1, 'success', 1, '2026-12-21T00:03:00Z' ];
const TUESDAY_RUN = [ 2, 'success', 1, '2026-12-22T00:03:00Z' ];

test( 'prints the commit the given run recorded, even after a newer nightly', () => {
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

	assert.equal( nightlyCommit( '1', '1' ).stdout, `${ MONDAY }\n` );
} );

test( 'reads the record of the attempt it is given', () => {
	recordCommit( 1, 1, MONDAY );
	recordCommit( 1, 2, TUESDAY );

	assert.equal( nightlyCommit( '1', '2' ).stdout, `${ TUESDAY }\n` );
} );

test( 'without a run, prints the newest commit recorded on trunk', () => {
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

	assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
	const calls = readFileSync( path.join( workPath, 'calls' ), 'utf-8' );
	assert.match( calls, /nightly-builds\.yml\/runs .*branch=trunk/ );
	// GitHub gives a run its latest attempt's status, so this filter would hide a nightly whose re-run failed.
	assert.doesNotMatch( calls, /status=/ );
} );

test( 'keeps the record of a nightly whose re-run failed or is still running', () => {
	for ( const conclusion of [ 'failure', 'cancelled', null ] ) {
		listRuns( [ 2, conclusion, 2, '2026-12-22T09:00:00Z' ], MONDAY_RUN );
		recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
		recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

		assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
	}
} );

test( 'skips nightlies without a record, even when they started last', () => {
	listRuns( [ 3, 'failure', 1, '2026-12-23T00:03:00Z' ], TUESDAY_RUN, [
		1,
		'failure',
		2,
		'2026-12-22T09:00:00Z',
	] );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

	assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
} );

test( 'counts a re-run of an older nightly as the latest, since it builds trunk again', () => {
	listRuns( TUESDAY_RUN, [ 1, 'success', 2, '2026-12-22T09:00:00Z' ] );
	recordCommit( 1, 1, TUESDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 1, 2, MONDAY, '2026-12-22T09:04:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

	assert.equal( nightlyCommit().stdout, `${ MONDAY }\n` );
} );

test( "ignores the records of a fork's pull request from its own trunk", () => {
	for ( const event of [
		'pull_request',
		'pull_request_review',
		'pull_request_review_comment',
	] ) {
		listRuns(
			[ 3, 'success', 1, '2026-12-22T09:00:00Z', event ],
			TUESDAY_RUN
		);
		recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );
		recordCommit( 3, 1, FORK, '2026-12-22T09:04:00Z' );

		assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
	}
} );

test( 'counts a nightly started by hand', () => {
	listRuns(
		[ 2, 'success', 1, '2026-12-22T09:00:00Z', 'workflow_dispatch' ],
		MONDAY_RUN
	);
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T09:04:00Z' );

	assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
} );

test( 'finds the newest record when its run is past the first page', () => {
	const newerRuns = Array.from( { length: 100 }, ( _, index ) => [
		200 - index,
		'success',
		1,
		'2026-12-21T00:03:00Z',
	] );
	listRuns( ...newerRuns, [ 1, 'success', 2, '2026-12-22T09:00:00Z' ] );
	recordCommit( 200, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 1, 2, TUESDAY, '2026-12-22T09:04:00Z' );

	assert.equal( nightlyCommit().stdout, `${ TUESDAY }\n` );
} );

test( 'looks at every run GitHub still allows to re-run', () => {
	listRuns( MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );

	nightlyCommit();

	const calls = readFileSync( path.join( workPath, 'calls' ), 'utf-8' );
	const [ , since ] = calls.match( /created=>=(\d{4}-\d{2}-\d{2}) / );
	const days = ( Date.now() - Date.parse( since ) ) / 86400000;
	assert.ok( days >= 31 && days < 33, `${ since } is ${ days } days ago` );
} );

test( 'ignores expired records and other artifacts', () => {
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	addArtifact( 2, 'nightly-commit-1', '2026-12-22T00:07:00Z', true );
	addArtifact( 2, 'woocommerce-zip', '2026-12-22T00:08:00Z' );

	assert.equal( nightlyCommit().stdout, `${ MONDAY }\n` );
} );

test( 'fails when the latest nightly cannot be identified', () => {
	assertFails( nightlyCommit(), /HTTP 502/ );
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	assertFails( nightlyCommit(), /no Nightly builds run on trunk/ );
} );

test( 'fails when the scheduled or the manual runs cannot be listed, instead of using only the others', () => {
	listRuns( MONDAY_RUN, [
		2,
		'success',
		1,
		'2026-12-22T09:00:00Z',
		'workflow_dispatch',
	] );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T09:04:00Z' );

	for ( const event of [ 'schedule', 'workflow_dispatch' ] ) {
		assertFails(
			runNightlyCommit( [], { FAIL_EVENT: event } ),
			/HTTP 502/
		);
	}
} );

test( "fails when one run's artifacts cannot be read, instead of using an older record", () => {
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	rmSync( path.join( artifactsPath( 2 ), 'list.json' ) );

	assertFails( nightlyCommit(), /HTTP 502/ );
} );

test( 'fails when the run recorded no commit, or not a commit', () => {
	assertFails( nightlyCommit( '1', '1' ), /Could not read the commit/ );
	for ( const invalid of [ '', 'nightly', `${ MONDAY }\n${ TUESDAY }` ] ) {
		recordCommit( 1, 1, invalid );
		assertFails( nightlyCommit( '1', '1' ), /recorded no valid commit/ );
	}
} );

test( "refuses a commit outside trunk's history, from the given run or the newest record", () => {
	listRuns( TUESDAY_RUN, MONDAY_RUN );
	recordCommit( 1, 1, MONDAY, '2026-12-21T00:07:00Z' );
	recordCommit( 2, 1, TUESDAY, '2026-12-22T00:07:00Z' );

	for ( const status of [ 'diverged', 'behind' ] ) {
		compareToTrunk( TUESDAY, status );
		for ( const args of [ [ '2', '1' ], [] ] ) {
			assertFails(
				nightlyCommit( ...args ),
				new RegExp( `${ TUESDAY }.* is not in the history of trunk` )
			);
		}
	}
} );

test( "says it couldn't check the commit when GitHub doesn't compare it to trunk", () => {
	recordCommit( 1, 1, FORK );
	const assertNotChecked = () => {
		const result = nightlyCommit( '1', '1' );
		assertFails(
			result,
			new RegExp(
				`Could not check whether ${ FORK } is in the history of trunk`
			)
		);
		assert.doesNotMatch( result.stderr, /is not in the history/ );
	};

	assertNotChecked();
	for ( const status of [ '', null, 'unknown' ] ) {
		compareToTrunk( FORK, status );
		assertNotChecked();
	}
} );
