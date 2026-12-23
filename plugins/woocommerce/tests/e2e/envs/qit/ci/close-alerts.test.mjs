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
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const CLOSE_ALERTS = path.join( import.meta.dirname, 'close-alerts.mjs' );
const COMMIT = 'c'.repeat( 40 );
const RUN_ID = 90;
const RUN_URL = `https://github.com/woocommerce/woocommerce/actions/runs/${ RUN_ID }`;
const CHECKED_AT = '2026-12-23T07:49:00Z';

// Answers from $STUB_DIR/github.json through the script's own jq filters. As on GitHub, a listing is limited to the
// branch, event and status asked for, and the runs past the first page are listed only with --paginate.
const GH_STUB = `#!/usr/bin/env node
const { spawnSync } = require( 'node:child_process' );
const { appendFileSync, readFileSync, writeFileSync } = require( 'node:fs' );
const args = process.argv.slice( 2 );
const command = args.join( ' ' );
const dir = process.env.STUB_DIR;
appendFileSync( dir + '/calls', command + '\\n' );
const { workflows, artifacts, attempts } = JSON.parse( readFileSync( dir + '/github.json', 'utf-8' ) );
const fail = ( message ) => {
	console.error( message );
	process.exit( 1 );
};
if ( args[ 0 ] === 'run' ) {
	const value = ( flag ) => args[ args.indexOf( flag ) + 1 ];
	const artifact = artifacts[ args[ 2 ] ]?.find( ( { name } ) => name === value( '--name' ) );
	if ( artifact?.content === undefined ) {
		fail( 'no artifact matches' );
	}
	writeFileSync( value( '--dir' ) + '/closed-alerts.txt', artifact.content );
	process.exit( 0 );
}
const param = ( name ) => command.match( new RegExp( '\\\\b' + name + '=(\\\\w+)' ) )?.[ 1 ];
let response;
const [ , workflow ] = command.match( /workflows\\/([\\w.-]+)\\/runs/ ) ?? [];
const [ , artifactsRun ] = command.match( /runs\\/(\\d+)\\/artifacts/ ) ?? [];
const [ , attemptsRun, attempt ] = command.match( /runs\\/(\\d+)\\/attempts\\/(\\d+)/ ) ?? [];
if ( workflow ) {
	const runs = workflows[ workflow ].filter( ( run ) =>
		[ [ 'branch', run.head_branch ], [ 'event', run.event ], [ 'status', run.status ] ].every(
			( [ name, value ] ) => ! param( name ) || param( name ) === value
		)
	);
	response = {
		workflow_runs: args.includes( '--paginate' ) ? runs : runs.slice( 0, Number( param( 'per_page' ) ?? 30 ) ),
	};
} else if ( artifactsRun ) {
	response = artifacts[ artifactsRun ] && { artifacts: artifacts[ artifactsRun ] };
} else if ( attemptsRun ) {
	response = attempts[ attemptsRun ][ attempt - 1 ];
}
if ( ! response ) {
	fail( 'HTTP 502' );
}
const { stdout } = spawnSync( 'jq', [ '-rc', args[ args.indexOf( '--jq' ) + 1 ] ], {
	input: JSON.stringify( response ),
	encoding: 'utf-8',
} );
process.stdout.write( stdout );
`;

// Records each message with its thread, and fails for the threads in $FAIL_THREADS.
const SLACK_STUB = `
const { appendFileSync } = require( 'node:fs' );
const [ command, text, flag, thread ] = process.argv.slice( 2 );
if ( command !== 'slack' || flag !== '--reply-ts' || process.env.FAIL_THREADS?.split( ',' ).includes( thread ) ) {
	console.error( 'Slack client returned an error' );
	process.exit( 1 );
}
appendFileSync( process.env.STUB_DIR + '/replies', JSON.stringify( { thread, text } ) + '\\n' );
`;

let workPath;
let github;

const addPublishRun = ( id, event = 'workflow_run' ) => {
	github.workflows[ 'qit-test-packages.yml' ].push( {
		id,
		event,
		head_branch: 'trunk',
		status: id === RUN_ID ? 'in_progress' : 'completed',
		run_attempt: 1,
		run_started_at: '2026-12-22T00:10:00Z',
	} );
	github.artifacts[ id ] = [];
};

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'close-alerts-' ) );
	mkdirSync( path.join( workPath, 'bin' ) );
	writeFileSync( path.join( workPath, 'bin/gh' ), GH_STUB );
	chmodSync( path.join( workPath, 'bin/gh' ), 0o755 );
	writeFileSync( path.join( workPath, 'slack.cjs' ), SLACK_STUB );
	github = {
		workflows: { 'qit-test-packages.yml': [], 'nightly-builds.yml': [] },
		artifacts: {},
		attempts: {},
	};
	addPublishRun( RUN_ID );
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const slackTs = ( time ) => `${ Date.parse( time ) / 1000 }.000100`;

// Each attempt is [ conclusion, when it started, when it finished ]. GitHub lists a run with its latest attempt's data.
const addNightly = ( id, ...attempts ) => {
	github.attempts[ id ] = attempts.map(
		( [ conclusion, startedAt, finishedAt ] ) => ( {
			conclusion,
			run_started_at: startedAt,
			updated_at: finishedAt,
		} )
	);
	github.workflows[ 'nightly-builds.yml' ].push( {
		...github.attempts[ id ].at( -1 ),
		id,
		event: 'schedule',
		head_branch: 'trunk',
		run_attempt: attempts.length,
	} );
};

const addAlert = ( runId, kind, time ) => {
	const ts = slackTs( time );
	github.artifacts[ runId ].push( {
		name: `qit-nightly-alert-${ kind }-${ ts }`,
	} );
	return ts;
};

const addClosingRecord = ( runId, content ) =>
	github.artifacts[ runId ].push( {
		name: 'qit-nightly-closed-alerts-1',
		content,
	} );

const closedAlertsPath = () => path.join( workPath, 'closed-alerts.txt' );

const closeAlerts = ( { checkedAt = CHECKED_AT, failThreads = [] } = {} ) => {
	writeFileSync(
		path.join( workPath, 'github.json' ),
		JSON.stringify( github )
	);
	rmSync( path.join( workPath, 'replies' ), { force: true } );
	rmSync( closedAlertsPath(), { force: true } );
	const { status, stdout, stderr } = spawnSync(
		process.execPath,
		[
			CLOSE_ALERTS,
			path.join( workPath, 'slack.cjs' ),
			String( Date.parse( checkedAt ) / 1000 ),
			COMMIT,
			closedAlertsPath(),
		],
		{
			encoding: 'utf-8',
			env: {
				...process.env,
				PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
				STUB_DIR: workPath,
				FAIL_THREADS: failThreads.join( ',' ),
				GITHUB_SERVER_URL: 'https://github.com',
				GITHUB_REPOSITORY: 'woocommerce/woocommerce',
				GITHUB_RUN_ID: String( RUN_ID ),
			},
		}
	);
	const repliesPath = path.join( workPath, 'replies' );
	const replies = existsSync( repliesPath )
		? readFileSync( repliesPath, 'utf-8' )
				.trim()
				.split( '\n' )
				.map( ( line ) => JSON.parse( line ) )
		: [];
	return {
		status,
		output: stdout + stderr,
		replies,
		threads: replies.map( ( { thread } ) => thread ),
		closed: existsSync( closedAlertsPath() )
			? readFileSync( closedAlertsPath(), 'utf-8' )
			: null,
	};
};

const assertClosesNothing = ( result, status = 0 ) => {
	assert.equal( result.status, status, result.output );
	assert.deepEqual( result.threads, [] );
	assert.equal( result.closed, null );
};

const assertLeftOpen = ( { output }, alert ) =>
	assert.match( output, new RegExp( `Left the \\w+ alert ${ alert } open` ) );

test( 'replies in the thread of every alert of several failed nights, and records them', () => {
	addPublishRun( 80 );
	addPublishRun( 81, 'workflow_dispatch' );
	addNightly( 70, [
		'failure',
		'2026-12-22T00:04:00Z',
		'2026-12-22T00:08:00Z',
	] );
	addNightly( 71, [
		'success',
		'2026-12-23T07:43:00Z',
		'2026-12-23T07:47:00Z',
	] );
	const nightly = addAlert( 80, 'nightly', '2026-12-22T00:09:00Z' );
	const publish = addAlert( 81, 'publish', '2026-12-22T18:00:00Z' );

	const result = closeAlerts();

	assert.equal( result.status, 0, result.output );
	assert.deepEqual( result.threads, [ nightly, publish ] );
	assert.equal( result.closed, `${ nightly }\n${ publish }\n` );
	for ( const { text } of result.replies ) {
		assert.match( text, /^:done-2: .*`nightly` is published to QIT again/ );
		assert.ok( text.includes( `/commit/${ COMMIT }|` ), text );
		assert.ok( text.includes( `<${ RUN_URL }|` ), text );
	}
} );

test( 'closes the alert of an earlier attempt of the same run, which is still in progress', () => {
	const alert = addAlert( RUN_ID, 'publish', '2026-12-23T07:30:00Z' );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'posts and records nothing when no alert is open', () => {
	github.artifacts[ RUN_ID ].push( { name: 'qit-test-packages' } );

	assertClosesNothing( closeAlerts() );
} );

test( 'never answers an alert again', () => {
	addPublishRun( 80 );
	addPublishRun( 81 );
	const first = addAlert( 80, 'publish', '2026-12-21T00:09:00Z' );
	const second = addAlert( 80, 'publish', '2026-12-21T09:00:00Z' );
	addClosingRecord( 81, `${ first }\n${ second }\n` );
	const open = addAlert( 81, 'publish', '2026-12-22T00:09:00Z' );

	const result = closeAlerts();

	assert.deepEqual( result.threads, [ open ] );
	assert.equal( result.closed, `${ open }\n` );
} );

test( 'leaves open an alert sent after the run checked which nightly to publish', () => {
	addPublishRun( 80 );
	addNightly( 71, [
		'success',
		'2026-12-23T08:00:00Z',
		'2026-12-23T08:04:00Z',
	] );
	const publish = addAlert( 80, 'publish', '2026-12-23T07:49:01Z' );
	const nightly = addAlert( 80, 'nightly', '2026-12-23T07:49:02Z' );

	const result = closeAlerts();

	assertClosesNothing( result );
	assertLeftOpen( result, publish );
	assertLeftOpen( result, nightly );
} );

const nightlyNotFixed = [
	[
		'only the nightly before the alert succeeded',
		[ [ 'success', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ] ],
	],
	[
		'the nightly that succeeded was already running',
		[ [ 'success', '2026-12-23T00:08:30Z', '2026-12-23T00:12:00Z' ] ],
	],
	[
		'the nightly after the alert failed',
		[ [ 'failure', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ] ],
	],
	[
		'the nightly after the alert is still running',
		[ [ null, '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ] ],
	],
	[
		'the nightly after the alert succeeded too late for this publish',
		[ [ 'success', '2026-12-23T07:45:00Z', '2026-12-23T07:49:30Z' ] ],
	],
	[
		'a re-run failed after the nightly had succeeded before the alert',
		[
			[ 'success', '2026-12-23T00:01:00Z', '2026-12-23T00:05:00Z' ],
			[ 'failure', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
		],
	],
];

for ( const [ situation, attempts ] of nightlyNotFixed ) {
	test( `leaves open a nightly alert when ${ situation }`, () => {
		addPublishRun( 80 );
		const alert = addAlert( 80, 'nightly', '2026-12-23T00:09:00Z' );
		addNightly( 71, ...attempts );

		const result = closeAlerts();

		assertClosesNothing( result );
		assertLeftOpen( result, alert );
	} );
}

const nightlyFixed = [
	[
		'a re-run of the failed nightly succeeded',
		[
			[ 'failure', '2026-12-23T00:03:00Z', '2026-12-23T00:08:00Z' ],
			[ 'success', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
		],
	],
	[
		'a re-run succeeded and another one failed',
		[
			[ 'failure', '2026-12-23T00:03:00Z', '2026-12-23T00:08:00Z' ],
			[ 'success', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
			[ 'failure', '2026-12-23T07:30:00Z', '2026-12-23T07:35:00Z' ],
		],
	],
];

for ( const [ situation, attempts ] of nightlyFixed ) {
	test( `closes a nightly alert when ${ situation }`, () => {
		addPublishRun( 80 );
		const alert = addAlert( 80, 'nightly', '2026-12-23T00:09:00Z' );
		addNightly( 71, ...attempts );

		assert.deepEqual( closeAlerts().threads, [ alert ] );
	} );
}

test( 'when Slack fails on one alert, records the others and retries that one on the next publish', () => {
	addPublishRun( 80 );
	const first = addAlert( 80, 'publish', '2026-12-21T00:09:00Z' );
	const failing = addAlert( 80, 'publish', '2026-12-22T00:09:00Z' );
	const last = addAlert( 80, 'publish', '2026-12-23T00:09:00Z' );

	const result = closeAlerts( { failThreads: [ failing ] } );

	assert.equal( result.status, 1 );
	assert.match( result.output, new RegExp( `::error::.*${ failing }` ) );
	assert.equal( result.closed, `${ first }\n${ last }\n` );

	addClosingRecord( RUN_ID, result.closed );
	assert.deepEqual( closeAlerts().threads, [ failing ] );
} );

test( 'posts nothing when a closing record cannot be read', () => {
	addPublishRun( 80 );
	addAlert( 80, 'publish', '2026-12-22T00:09:00Z' );
	addClosingRecord( 80, undefined );

	const result = closeAlerts();

	assertClosesNothing( result, 1 );
	assert.match( result.output, /no artifact matches/ );
} );

test( "posts nothing when a run's artifacts cannot be read", () => {
	addPublishRun( 80 );
	addPublishRun( 81 );
	addAlert( 80, 'publish', '2026-12-22T00:09:00Z' );
	github.artifacts[ 81 ] = undefined;

	assertClosesNothing( closeAlerts(), 1 );
} );

test( "ignores the alerts and closing records of a fork's pull request from its own trunk", () => {
	addPublishRun( 80 );
	addPublishRun( 81, 'pull_request' );
	addPublishRun( 82, 'pull_request_review' );
	const alert = addAlert( 80, 'publish', '2026-12-22T00:09:00Z' );
	addAlert( 81, 'publish', '2026-12-22T00:10:00Z' );
	addAlert( 82, 'publish', '2026-12-22T00:11:00Z' );
	addClosingRecord( 81, `${ alert }\n` );
	addClosingRecord( 82, `${ alert }\n` );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( "ignores a success of a fork's own Nightly builds", () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, 'nightly', '2026-12-23T00:09:00Z' );
	addNightly( 71, [
		'success',
		'2026-12-23T07:22:00Z',
		'2026-12-23T07:27:00Z',
	] );
	github.workflows[ 'nightly-builds.yml' ][ 0 ].event = 'pull_request';

	assertLeftOpen( closeAlerts(), alert );
} );

test( 'skips an alert whose kind or Slack timestamp is not valid, and says so', () => {
	const invalidNames = [
		'qit-nightly-alert-release-1766448540.000100',
		'qit-nightly-alert-publish-',
		'qit-nightly-alert-publish-1766448540',
		'qit-nightly-alert-publish-1766448540.000100-2',
	];
	for ( const name of invalidNames ) {
		github.artifacts[ RUN_ID ].push( { name } );
	}
	const valid = addAlert( RUN_ID, 'publish', '2026-12-23T00:09:00Z' );

	const result = closeAlerts();

	assert.equal( result.status, 0, result.output );
	assert.deepEqual( result.threads, [ valid ] );
	for ( const name of invalidNames ) {
		assert.ok( result.output.includes( `${ name }:` ), result.output );
	}
} );

test( 'looks at every trunk run of the last 31 days', () => {
	for ( let id = 200; id < 301; id++ ) {
		addPublishRun( id );
	}
	const alert = addAlert( 300, 'publish', '2026-12-22T00:09:00Z' );

	assert.deepEqual( closeAlerts().threads, [ alert ] );

	const calls = readFileSync( path.join( workPath, 'calls' ), 'utf-8' );
	assert.match( calls, /qit-test-packages\.yml\/runs\?branch=trunk/ );
	const [ , since ] = calls.match( /created=%3E%3D(\d{4}-\d{2}-\d{2})&/ );
	const days = ( Date.now() - Date.parse( since ) ) / 86400000;
	assert.ok( days >= 31 && days < 33, `${ since } is ${ days } days ago` );
} );

test( 'fails when an argument is missing, empty or not a time', () => {
	for ( const args of [
		[],
		[ 'slack.cjs', '1766476140', COMMIT ],
		[ 'slack.cjs', '1766476140', '', 'closed-alerts.txt' ],
		[ 'slack.cjs', '', COMMIT, 'closed-alerts.txt' ],
		[ 'slack.cjs', 'yesterday', COMMIT, 'closed-alerts.txt' ],
	] ) {
		const result = spawnSync( process.execPath, [ CLOSE_ALERTS, ...args ], {
			encoding: 'utf-8',
		} );

		assert.equal( result.status, 1 );
		assert.match( result.stderr, /Usage: node close-alerts\.mjs/ );
	}
} );
