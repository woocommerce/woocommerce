/**
 * Replies in the Slack thread of each open trunk alert that a publish of `nightly` fixes, and records the answered ones.
 *
 * Usage: node close-alerts.mjs <monorepo-utils-bin> <checked-at> <commit> <closed-alerts-file>
 * <checked-at> is the Unix time just before the publish read which nightly was the newest, and <commit> is the one it
 * published. Writes the Slack timestamp of each answered alert to <closed-alerts-file>, and no file when there is none.
 */

/**
 * External dependencies
 */
import { spawnSync } from 'node:child_process';
import { appendFileSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

// The workflow names its artifacts with these prefixes.
const ALERT_PREFIX = 'qit-nightly-alert-';
const CLOSED_PREFIX = 'qit-nightly-closed-alerts-';
// `Nightly builds` names the record of each attempt's commit with this one.
const RECORD_PREFIX = 'nightly-commit-';
const ALERT_NAME = new RegExp(
	`^${ ALERT_PREFIX }(manual|\\d+-\\d+)-(\\d{10}\\.\\d{6})$`
);
// Bounds each GitHub and Slack call; the workflow step's own timeout bounds the run.
const CALL_TIMEOUT_MS = 60 * 1000;
const DAY = 86400;
const ALERT_MAX_AGE = 31 * DAY;
// GitHub allows re-runs for 30 days, and a re-run's artifacts belong to a run listed by its first attempt's date. The
// extra day covers a re-run started at the end of them.
const RERUN_MAX_AGE = 31 * DAY;

const { GITHUB_REPOSITORY, GITHUB_RUN_ID, GITHUB_SERVER_URL } = process.env;

const fail = ( message ) => {
	console.error( `::error::${ message }` );
	process.exit( 1 );
};

const [ slackPath, checkedAtArgument, commit, closedAlertsPath ] =
	process.argv.slice( 2 );
const checkedAt = Number( checkedAtArgument );
if ( ! slackPath || ! checkedAt || ! commit || ! closedAlertsPath ) {
	fail(
		'Usage: node close-alerts.mjs <monorepo-utils-bin> <checked-at> <commit> <closed-alerts-file>'
	);
}

const runGh = ( args ) => {
	const result = spawnSync( 'gh', args, {
		encoding: 'utf-8',
		stdio: [ 'ignore', 'pipe', 'inherit' ],
		timeout: CALL_TIMEOUT_MS,
	} );
	if ( result.error || result.status !== 0 ) {
		fail(
			`gh ${ args.join( ' ' ) } failed: ${
				result.error?.message ?? `exit ${ result.status }`
			}. No alert was answered.`
		);
	}
	return result.stdout;
};

const toUnixTime = ( date ) => Date.parse( date ) / 1000;

const readFromGitHub = ( endpoint, filter ) =>
	runGh( [
		'api',
		'--method',
		'GET',
		'--paginate',
		`repos/${ GITHUB_REPOSITORY }/actions/${ endpoint }`,
		'--jq',
		filter,
	] )
		.split( '\n' )
		.filter( Boolean )
		.map( ( line ) => JSON.parse( line ) );

const listArtifacts = ( runId ) =>
	readFromGitHub(
		`runs/${ runId }/artifacts`,
		'.artifacts[] | { name, created_at }'
	).map( ( { name, created_at: createdAt } ) => ( {
		runId,
		name,
		createdAt: toUnixTime( createdAt ),
	} ) );

// By event: a fork's pull request from a branch called trunk is listed here too, and GitHub can give this repository
// as its head.
const listTrunkArtifacts = ( workflow, events, createdSince ) => {
	const since = new Date( createdSince * 1000 ).toISOString().slice( 0, 10 );
	return events
		.flatMap( ( event ) =>
			readFromGitHub(
				`workflows/${ workflow }/runs?branch=trunk&event=${ event }&created=%3E%3D${ since }&per_page=100`,
				'.workflow_runs[].id'
			)
		)
		.flatMap( ( runId ) => listArtifacts( runId ) );
};

const parseAlert = ( name ) => {
	const [ , nightly, ts ] = name.match( ALERT_NAME ) ?? [];
	if ( ! ts ) {
		console.log( `Skipped ${ name }: not a valid nightly and timestamp.` );
		return [];
	}
	return [ { nightly, ts } ];
};

const readArtifact = ( { runId, name }, fileName ) => {
	const downloadPath = mkdtempSync( path.join( tmpdir(), 'close-alerts-' ) );
	runGh( [
		'run',
		'download',
		String( runId ),
		'--repo',
		GITHUB_REPOSITORY,
		'--name',
		name,
		'--dir',
		downloadPath,
	] );
	const content = readFileSync(
		path.join( downloadPath, fileName ),
		'utf-8'
	);
	rmSync( downloadPath, { recursive: true } );
	return content;
};

const readClosedAlerts = ( artifact ) =>
	readArtifact( artifact, path.basename( closedAlertsPath ) )
		.split( '\n' )
		.filter( Boolean );

const listOpenAlerts = () => {
	const oldestAlert = checkedAt - ALERT_MAX_AGE;
	const artifacts = listTrunkArtifacts(
		'qit-test-packages.yml',
		[ 'workflow_run', 'workflow_dispatch' ],
		oldestAlert - RERUN_MAX_AGE
	);
	const closed = new Set(
		artifacts
			.filter( ( { name } ) => name.startsWith( CLOSED_PREFIX ) )
			.flatMap( readClosedAlerts )
	);
	return artifacts
		.filter( ( { name } ) => name.startsWith( ALERT_PREFIX ) )
		.flatMap( ( { name } ) => parseAlert( name ) )
		.filter(
			( { ts } ) => Number( ts ) >= oldestAlert && ! closed.has( ts )
		);
};

// The start of the last nightly that recorded the published commit. By record, not by result, because a nightly that
// succeeds without one leaves the one before as the newest. By commit, not by time, because another nightly can leave
// its record while the publish reads which one is the newest.
const publishedNightlyStart = () => {
	const published = listTrunkArtifacts(
		'nightly-builds.yml',
		[ 'schedule', 'workflow_dispatch' ],
		checkedAt - RERUN_MAX_AGE
	)
		.filter( ( { name } ) => name.startsWith( RECORD_PREFIX ) )
		.sort( ( a, b ) => b.createdAt - a.createdAt )
		.find(
			( record ) =>
				readArtifact( record, 'nightly-commit.txt' ).trim() === commit
		);
	if ( ! published ) {
		return 0;
	}
	const attempt = published.name.slice( RECORD_PREFIX.length );
	const [ { run_started_at: startedAt } ] = readFromGitHub(
		`runs/${ published.runId }/attempts/${ attempt }`,
		'{ run_started_at }'
	);
	return toUnixTime( startedAt );
};

const reply = ( ts, message ) => {
	const { status } = spawnSync(
		process.execPath,
		[ slackPath, 'slack', message, '--reply-ts', ts ],
		{ stdio: 'inherit', timeout: CALL_TIMEOUT_MS }
	);
	return status === 0;
};

// Reads the nightly's own run instead of searching the latest ones, because a re-run can send the alert of a nightly
// that is over a month old.
const leftRecord = ( nightly ) => {
	const [ runId, attempt ] = nightly.split( '-' );
	return listArtifacts( runId ).some(
		( { name } ) => name === RECORD_PREFIX + attempt
	);
};

// Any later publish fixes the alert of a manual run, or of a nightly that recorded its commit. Without that record the
// nightly can't be published, so only one that started after the alert fixes it.
const openAlerts = listOpenAlerts().map( ( { nightly, ts } ) => ( {
	ts,
	kind: nightly === 'manual' || leftRecord( nightly ) ? 'publish' : 'nightly',
} ) );
if ( openAlerts.length === 0 ) {
	console.log(
		`None of the trunk alerts recorded in the last ${
			ALERT_MAX_AGE / DAY
		} days is open, so nothing was posted to Slack.`
	);
}
const nightlyStart = openAlerts.some( ( { kind } ) => kind === 'nightly' )
	? publishedNightlyStart()
	: 0;

const repositoryUrl = `${ GITHUB_SERVER_URL }/${ GITHUB_REPOSITORY }`;
const shortCommit = commit.slice( 0, 7 );
const message = [
	`:done-2: *Fixed: \`nightly\` is published to QIT again*, from \`trunk\` at <${ repositoryUrl }/commit/${ commit }|${ shortCommit }>.`,
	`<${ repositoryUrl }/actions/runs/${ GITHUB_RUN_ID }|View the run>`,
].join( '\n' );

for ( const { kind, ts } of openAlerts ) {
	const isFixed =
		Number( ts ) < checkedAt &&
		( kind === 'publish' || Number( ts ) < nightlyStart );
	if ( ! isFixed ) {
		console.log( `Left the ${ kind } alert ${ ts } open.` );
	} else if ( reply( ts, message ) ) {
		appendFileSync( closedAlertsPath, `${ ts }\n` );
		console.log( `Answered the ${ kind } alert ${ ts }.` );
	} else {
		console.error(
			`::error::Could not answer the ${ kind } alert ${ ts }.`
		);
		process.exitCode = 1;
	}
}
