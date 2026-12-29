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
const OTHER_COMMIT = 'd'.repeat( 40 );
const UNRECORDED_NIGHTLY = '60-1';
const RUN_ID = 90;
const RUN_URL = `https://github.com/woocommerce/woocommerce/actions/runs/${ RUN_ID }`;
const CHECKED_AT = '2026-12-23T07:49:00Z';

// Answers from $STUB_DIR/github.json through the script's own jq filters. As on GitHub, a listing is limited to the
// branch, event and creation date asked for, newest first, and the runs past the first page are listed only with
// --paginate.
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
	const file = artifact.name.startsWith( 'nightly-commit-' ) ? 'nightly-commit.txt' : 'closed-alerts.txt';
	writeFileSync( value( '--dir' ) + '/' + file, artifact.content );
	process.exit( 0 );
}
const param = ( name ) => command.match( new RegExp( '\\\\b' + name + '=(\\\\w+)' ) )?.[ 1 ];
let response;
const [ , workflow ] = command.match( /workflows\\/([\\w.-]+)\\/runs/ ) ?? [];
const [ , artifactsRun ] = command.match( /runs\\/(\\d+)\\/artifacts/ ) ?? [];
const [ , attemptsRun, attempt ] = command.match( /runs\\/(\\d+)\\/attempts\\/(\\d+)/ ) ?? [];
if ( workflow ) {
	const [ , since ] = command.match( /created=%3E%3D([\\d-]+)/ );
	const runs = workflows[ workflow ]
		.filter( ( run ) =>
			run.head_branch === param( 'branch' ) && run.event === param( 'event' ) && run.created_at >= since
		)
		.sort( ( a, b ) => b.created_at.localeCompare( a.created_at ) );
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
const { status, stdout, stderr } = spawnSync( 'jq', [ '-rc', args[ args.indexOf( '--jq' ) + 1 ] ], {
	input: JSON.stringify( response ),
	encoding: 'utf-8',
} );
if ( status !== 0 ) {
	fail( 'jq: ' + stderr );
}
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

const addPublishRun = (
	id,
	{
		event = 'workflow_run',
		branch = 'trunk',
		createdAt = '2026-12-20T00:10:00Z',
	} = {}
) => {
	github.workflows[ 'qit-test-packages.yml' ].push( {
		id,
		event,
		head_branch: branch,
		created_at: createdAt,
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
	github.artifacts[ UNRECORDED_NIGHTLY.split( '-' )[ 0 ] ] = [];
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const slackTs = ( time ) => `${ Date.parse( time ) / 1000 }.000100`;

// Each attempt is [ result, when it started, when it ended, commit ], and only a `recorded` one left the record of its
// commit, by default the published one.
const addNightly = ( id, attempts, event = 'schedule' ) => {
	github.workflows[ 'nightly-builds.yml' ].push( {
		id,
		event,
		head_branch: 'trunk',
		created_at: attempts[ 0 ][ 1 ],
	} );
	github.attempts[ id ] = attempts.map( ( [ , startedAt ] ) => ( {
		run_started_at: startedAt,
	} ) );
	github.artifacts[ id ] = attempts.flatMap(
		( [ result, , endedAt, commit = COMMIT ], index ) =>
			result === 'recorded'
				? [
						{
							name: `nightly-commit-${ index + 1 }`,
							created_at: endedAt,
							content: `${ commit }\n`,
						},
					]
				: []
	);
};

// The nightly attempt that led to the alert, or `manual`.
const addAlert = ( runId, nightly, time ) => {
	const ts = slackTs( time );
	github.artifacts[ runId ].push( {
		name: `qit-nightly-alert-${ nightly }-${ ts }`,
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

const NO_OPEN_ALERT_LOG =
	/^None of the trunk alerts recorded in the last 31 days is open, so nothing was posted to Slack\.$/m;

const assertLeftOpen = ( { output }, alert ) =>
	assert.match( output, new RegExp( `Left the \\w+ alert ${ alert } open` ) );

test( 'replies in the thread of every alert of several failed nights, and records them', () => {
	addPublishRun( 80 );
	addPublishRun( 81, { event: 'workflow_dispatch' } );
	addNightly( 71, [
		[ 'recorded', '2026-12-23T07:43:00Z', '2026-12-23T07:47:00Z' ],
	] );
	const nightly = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-22T00:09:00Z' );
	const nextNightly = addAlert(
		80,
		UNRECORDED_NIGHTLY,
		'2026-12-23T00:09:00Z'
	);
	const publish = addAlert( 81, 'manual', '2026-12-22T18:00:00Z' );

	const result = closeAlerts();

	assert.equal( result.status, 0, result.output );
	assert.deepEqual( result.threads, [ nightly, nextNightly, publish ] );
	assert.equal(
		result.closed,
		`${ nightly }\n${ nextNightly }\n${ publish }\n`
	);
	for ( const { text } of result.replies ) {
		assert.match( text, /^:done-2: .*`nightly` is published to QIT again/ );
		assert.ok( text.includes( `/commit/${ COMMIT }|` ), text );
		assert.ok( text.includes( `<${ RUN_URL }|` ), text );
	}
} );

test( 'closes the alert of an earlier attempt of the same run, which is still in progress', () => {
	const alert = addAlert( RUN_ID, 'manual', '2026-12-23T07:30:00Z' );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'posts and records nothing when no alert is open, and logs that', () => {
	github.artifacts[ RUN_ID ].push( { name: 'qit-test-packages' } );

	const result = closeAlerts();

	assertClosesNothing( result );
	assert.match( result.output, NO_OPEN_ALERT_LOG );
} );

test( 'never answers an alert again', () => {
	addPublishRun( 80 );
	addPublishRun( 81 );
	const first = addAlert( 80, 'manual', '2026-12-21T00:09:00Z' );
	const second = addAlert( 80, 'manual', '2026-12-21T09:00:00Z' );
	addClosingRecord( 81, `${ first }\n${ second }\n` );
	const open = addAlert( 81, 'manual', '2026-12-22T00:09:00Z' );

	const result = closeAlerts();

	assert.deepEqual( result.threads, [ open ] );
	assert.equal( result.closed, `${ open }\n` );
} );

test( 'never answers an alert again a month later, when the run that recorded the answer is older than the alert', () => {
	addPublishRun( 80, { createdAt: '2026-11-21T12:00:00Z' } );
	addPublishRun( 81, { createdAt: '2026-11-23T12:00:00Z' } );
	const answered = addAlert( 81, 'manual', '2026-11-23T12:10:00Z' );
	addClosingRecord( 80, `${ answered }\n` );

	const result = closeAlerts();

	assertClosesNothing( result );
	assert.match( result.output, NO_OPEN_ALERT_LOG );
} );

test( 'answers alerts of the last 31 days only, also from a re-run of an older run', () => {
	addPublishRun( 80, { createdAt: '2026-10-25T00:00:00Z' } );
	addAlert( 80, 'manual', '2026-11-22T07:48:00Z' );
	const recent = addAlert( 80, 'manual', '2026-11-22T07:50:00Z' );

	assert.deepEqual( closeAlerts().threads, [ recent ] );
} );

test( 'leaves open an alert sent after the run checked which nightly to publish', () => {
	addPublishRun( 80 );
	addNightly( 71, [
		[ 'recorded', '2026-12-23T08:00:00Z', '2026-12-23T08:04:00Z' ],
	] );
	const publish = addAlert( 80, 'manual', '2026-12-23T07:49:01Z' );
	const nightly = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-23T07:49:02Z' );

	const result = closeAlerts();

	assertClosesNothing( result );
	assertLeftOpen( result, publish );
	assertLeftOpen( result, nightly );
	assert.doesNotMatch( result.output, NO_OPEN_ALERT_LOG );
} );

const nightlyNotFixed = [
	[
		'only the nightly before the alert succeeded',
		[ [ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ] ],
	],
	[
		'the nightly that succeeded was already running',
		[ [ 'recorded', '2026-12-23T00:08:30Z', '2026-12-23T00:12:00Z' ] ],
	],
	[
		'the nightly after the alert left no record, so the one before was published',
		[
			[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
			[ 'unrecorded', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
		],
	],
	[
		'the nightly after the alert was recorded too late for this publish',
		[
			[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
			[
				'recorded',
				'2026-12-23T07:45:00Z',
				'2026-12-23T07:49:30Z',
				OTHER_COMMIT,
			],
		],
	],
	[
		'no nightly left a record',
		[ [ 'unrecorded', '2026-12-23T07:22:00Z' ] ],
	],
];

for ( const [ situation, attempts ] of nightlyNotFixed ) {
	test( `leaves open a nightly alert when ${ situation }`, () => {
		addPublishRun( 80 );
		const alert = addAlert(
			80,
			UNRECORDED_NIGHTLY,
			'2026-12-23T00:09:00Z'
		);
		addNightly( 71, attempts );

		const result = closeAlerts();

		assertClosesNothing( result );
		assertLeftOpen( result, alert );
	} );
}

const nightlyFixed = [
	[
		'a re-run of the failed nightly succeeded',
		[
			[ 'unrecorded', '2026-12-23T00:03:00Z' ],
			[ 'recorded', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
		],
	],
	[
		'a re-run succeeded and another one failed',
		[
			[ 'unrecorded', '2026-12-23T00:03:00Z' ],
			[ 'recorded', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
			[ 'unrecorded', '2026-12-23T07:30:00Z' ],
		],
	],
	[
		'a nightly recorded the published commit again while this publish was checking which one is the newest',
		[
			[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
			[ 'recorded', '2026-12-23T07:45:00Z', '2026-12-23T07:49:01Z' ],
		],
	],
	[
		'a manual nightly succeeded',
		[ [ 'recorded', '2026-12-23T07:43:00Z', '2026-12-23T07:47:00Z' ] ],
		'workflow_dispatch',
	],
];

for ( const [ situation, attempts, event ] of nightlyFixed ) {
	test( `closes a nightly alert when ${ situation }`, () => {
		addPublishRun( 80 );
		const alert = addAlert(
			80,
			UNRECORDED_NIGHTLY,
			'2026-12-23T00:09:00Z'
		);
		addNightly( 71, attempts, event );

		assert.deepEqual( closeAlerts().threads, [ alert ] );
	} );
}

test( 'closes the alert of a nightly that left its record once that nightly is published', () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, '71-1', '2026-12-23T00:09:00Z' );
	addNightly( 71, [
		[ 'recorded', '2026-12-23T00:04:00Z', '2026-12-23T00:08:00Z' ],
	] );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'closes the alert of a re-run whose nightly left its record over 31 days ago', () => {
	addPublishRun( 80, { createdAt: '2026-11-20T00:10:00Z' } );
	const alert = addAlert( 80, '61-1', '2026-12-20T00:09:00Z' );
	addNightly( 61, [
		[ 'recorded', '2026-11-20T00:04:00Z', '2026-11-20T00:08:00Z' ],
	] );
	addNightly( 71, [
		[ 'recorded', '2026-12-18T00:04:00Z', '2026-12-18T00:08:00Z' ],
	] );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'leaves open the alert of a nightly when only another attempt of it left a record', () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, '71-1', '2026-12-23T00:09:00Z' );
	addNightly( 70, [
		[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
	] );
	addNightly( 71, [
		[ 'unrecorded', '2026-12-23T00:04:00Z' ],
		[
			'recorded',
			'2026-12-23T07:45:00Z',
			'2026-12-23T07:49:30Z',
			OTHER_COMMIT,
		],
	] );

	const result = closeAlerts();

	assertClosesNothing( result );
	assertLeftOpen( result, alert );
} );

test( 'posts nothing when it cannot be read whether the nightly left its record, and answers on the next publish', () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, '71-1', '2026-12-23T00:09:00Z' );
	addNightly( 71, [
		[ 'recorded', '2026-12-23T00:04:00Z', '2026-12-23T00:08:00Z' ],
	] );
	const nightlyArtifacts = github.artifacts[ 71 ];
	github.artifacts[ 71 ] = undefined;

	const result = closeAlerts();

	assertClosesNothing( result, 1 );
	assert.match( result.output, /HTTP 502/ );

	github.artifacts[ 71 ] = nightlyArtifacts;
	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'closes only the nightly alerts sent before the published nightly started', () => {
	addPublishRun( 80 );
	const fixed = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-21T00:09:00Z' );
	const open = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-23T00:09:00Z' );
	addNightly( 70, [
		[ 'recorded', '2026-12-20T00:04:00Z', '2026-12-20T00:08:00Z' ],
	] );
	addNightly( 71, [
		[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
	] );
	addNightly( 72, [ [ 'unrecorded', '2026-12-23T00:04:00Z' ] ] );

	const result = closeAlerts();

	assert.deepEqual( result.threads, [ fixed ] );
	assertLeftOpen( result, open );
} );

test( 'takes the nightly recorded last, not the one of the last run', () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-22T12:00:00Z' );
	addNightly( 70, [
		[ 'unrecorded', '2026-12-21T00:04:00Z' ],
		[ 'recorded', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ],
	] );
	addNightly( 71, [
		[ 'recorded', '2026-12-22T00:04:00Z', '2026-12-22T00:08:00Z' ],
	] );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'when Slack fails on one alert, records the others and retries that one on the next publish', () => {
	addPublishRun( 80 );
	const first = addAlert( 80, 'manual', '2026-12-21T00:09:00Z' );
	const failing = addAlert( 80, 'manual', '2026-12-22T00:09:00Z' );
	const last = addAlert( 80, 'manual', '2026-12-23T00:09:00Z' );

	const result = closeAlerts( { failThreads: [ failing ] } );

	assert.equal( result.status, 1 );
	assert.match( result.output, new RegExp( `::error::.*${ failing }` ) );
	assert.equal( result.closed, `${ first }\n${ last }\n` );

	addClosingRecord( RUN_ID, result.closed );
	assert.deepEqual( closeAlerts().threads, [ failing ] );
} );

test( 'posts nothing when a closing record cannot be read', () => {
	addPublishRun( 80 );
	addAlert( 80, 'manual', '2026-12-22T00:09:00Z' );
	addClosingRecord( 80, undefined );

	const result = closeAlerts();

	assertClosesNothing( result, 1 );
	assert.match( result.output, /no artifact matches/ );
} );

test( "posts nothing when a run's artifacts cannot be read", () => {
	addPublishRun( 80 );
	addPublishRun( 81 );
	addAlert( 80, 'manual', '2026-12-22T00:09:00Z' );
	github.artifacts[ 81 ] = undefined;

	const result = closeAlerts();

	assertClosesNothing( result, 1 );
	assert.match( result.output, /HTTP 502/ );
} );

test( "ignores the alerts and closing records of a fork's pull request from its own trunk", () => {
	addPublishRun( 80 );
	addPublishRun( 81, { event: 'pull_request' } );
	addPublishRun( 82, { event: 'pull_request_review' } );
	const alert = addAlert( 80, 'manual', '2026-12-22T00:09:00Z' );
	addAlert( 81, 'manual', '2026-12-22T00:10:00Z' );
	addAlert( 82, 'manual', '2026-12-22T00:11:00Z' );
	addClosingRecord( 81, `${ alert }\n` );
	addClosingRecord( 82, `${ alert }\n` );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
} );

test( 'ignores the alerts of other branches', () => {
	addPublishRun( 80, { event: 'workflow_dispatch', branch: 'release/11.5' } );
	addAlert( 80, 'manual', '2026-12-22T00:09:00Z' );

	assertClosesNothing( closeAlerts() );
} );

test( "ignores a success of a fork's own Nightly builds", () => {
	addPublishRun( 80 );
	const alert = addAlert( 80, UNRECORDED_NIGHTLY, '2026-12-23T00:09:00Z' );
	addNightly(
		71,
		[ [ 'recorded', '2026-12-23T07:22:00Z', '2026-12-23T07:27:00Z' ] ],
		'pull_request'
	);

	const result = closeAlerts();

	assertClosesNothing( result );
	assertLeftOpen( result, alert );
} );

test( 'skips an alert whose nightly or Slack timestamp is not valid, and says so', () => {
	const invalidNames = [
		'qit-nightly-alert-release-1766448540.000100',
		'qit-nightly-alert-71-1766448540.000100',
		'qit-nightly-alert-manual-',
		'qit-nightly-alert-manual-1766448540',
		'qit-nightly-alert-manual-1766448540.000100-2',
	];
	for ( const name of invalidNames ) {
		github.artifacts[ RUN_ID ].push( { name } );
	}
	const valid = addAlert( RUN_ID, 'manual', '2026-12-23T00:09:00Z' );

	const result = closeAlerts();

	assert.equal( result.status, 0, result.output );
	assert.deepEqual( result.threads, [ valid ] );
	for ( const name of invalidNames ) {
		assert.ok( result.output.includes( `${ name }:` ), result.output );
	}
} );

test( 'reads the runs past the first page', () => {
	for ( let id = 200; id < 301; id++ ) {
		addPublishRun( id );
	}
	const alert = addAlert( 300, 'manual', '2026-12-22T00:09:00Z' );

	assert.deepEqual( closeAlerts().threads, [ alert ] );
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
