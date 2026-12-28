/**
 * External dependencies
 */
import { data, Evaluator, Lexer, Parser } from '@actions/expressions';
import { truthy } from '@actions/expressions/result';
import { load } from 'js-yaml';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { test } from 'node:test';

const REPO_PATH = path.join( import.meta.dirname, '../../../../../../..' );
const { jobs } = load(
	readFileSync(
		path.join( REPO_PATH, '.github/workflows/qit-test-packages.yml' ),
		'utf-8'
	)
);

const REPOSITORY = 'woocommerce/woocommerce';
const FORK = 'someone/woocommerce';

// Fails to parse a condition with text around its `${{ }}`, which GitHub would always take as true.
const isMet = ( condition, github ) => {
	const expression = condition.replace( /^\$\{\{(.*)\}\}$/s, '$1' );
	const { tokens } = new Lexer( expression ).lex();
	const context = JSON.parse( JSON.stringify( { github } ), data.reviver );
	return truthy(
		new Evaluator(
			new Parser( tokens, [ 'github' ], [] ).parse(),
			context
		).evaluate()
	);
};

const buildsAfter = ( eventName, event = {} ) =>
	isMet( jobs.build.if, {
		event_name: eventName,
		repository: REPOSITORY,
		event,
	} );

const buildsAfterNightly = ( {
	event = 'schedule',
	conclusion = 'success',
	branch = 'trunk',
	repository = REPOSITORY,
} ) =>
	buildsAfter( 'workflow_run', {
		workflow_run: {
			event,
			conclusion,
			head_branch: branch,
			head_repository: { full_name: repository },
		},
	} );

test( 'builds on every event that is not a finished nightly', () => {
	for ( const eventName of [
		'pull_request',
		'push',
		'release',
		'workflow_dispatch',
	] ) {
		assert.equal( buildsAfter( eventName ), true, eventName );
	}
} );

test( 'builds after a successful scheduled or manual nightly on trunk', () => {
	for ( const event of [ 'schedule', 'workflow_dispatch' ] ) {
		assert.equal( buildsAfterNightly( { event } ), true, event );
	}
} );

test( "doesn't build after a run for a fork's pull request, even one that reports trunk and this repository", () => {
	for ( const event of [
		'pull_request',
		'pull_request_review',
		'pull_request_review_comment',
	] ) {
		assert.equal( buildsAfterNightly( { event } ), false, event );
	}
} );

test( "doesn't build after a nightly of a fork, of another branch or that didn't succeed", () => {
	for ( const nightly of [
		{ repository: FORK },
		{ branch: 'release/11.5' },
		{ conclusion: 'failure' },
		{ conclusion: 'cancelled' },
	] ) {
		assert.equal(
			buildsAfterNightly( nightly ),
			false,
			JSON.stringify( nightly )
		);
	}
} );

const SCRIPTS_FOLDER = 'plugins/woocommerce/tests/e2e/envs/qit/ci';

// Pins each checkout whole: any other path, condition, repository or order can put the built commit's scripts in
// `nightly-commit/`, and the build being checked could then change the check.
test( "checks that a nightly is still the newest with the workflow's commit, and publishes with the built one", () => {
	const { steps } = jobs.publish;
	const isCheckout = ( { uses } ) => uses?.startsWith( 'actions/checkout@' );
	const scriptsOf = ( { run } ) => run?.match( /\S+\/ci\/[\w.-]+/g ) ?? [];

	assert.deepEqual(
		steps
			.filter( isCheckout )
			.map( ( { if: condition, with: inputs } ) => ( {
				condition,
				...inputs,
			} ) ),
		[
			{
				condition: undefined,
				ref: '${{ needs.build.outputs.commit }}',
				'persist-credentials': false,
				'sparse-checkout': SCRIPTS_FOLDER,
			},
			{
				condition: "${{ github.ref == 'refs/heads/trunk' }}",
				path: 'nightly-commit',
				'persist-credentials': false,
				'sparse-checkout': SCRIPTS_FOLDER,
			},
			{
				condition: undefined,
				repository: 'woocommerce/qit-cli',
				ref: '${{ env.QIT_CLI_REF }}',
				path: 'qit-cli',
				'persist-credentials': false,
				'sparse-checkout': '/qit',
				'sparse-checkout-cone-mode': false,
			},
		]
	);
	assert.deepEqual( steps.flatMap( scriptsOf ), [
		`nightly-commit/${ SCRIPTS_FOLDER }/nightly-commit.sh`,
		`${ SCRIPTS_FOLDER }/stable-version.sh`,
		`${ SCRIPTS_FOLDER }/labels.mjs`,
		`${ SCRIPTS_FOLDER }/publish.mjs`,
	] );
	assert.ok(
		steps.findLastIndex( isCheckout ) <
			steps.findIndex( ( step ) => scriptsOf( step ).length )
	);
} );

const BUILT = 'a'.repeat( 40 );
const NEWER = 'b'.repeat( 40 );

const makeWorkPath = ( t ) => {
	const workPath = mkdtempSync( path.join( tmpdir(), 'still-newest-' ) );
	t.after( () => rmSync( workPath, { recursive: true } ) );
	return workPath;
};

// Runs the step with the options GitHub gives `shell: bash`. The step's own `env` decides which variable gets which value.
const runNewestStep = ( workPath, values, runnerEnv = {} ) => {
	const outputPath = path.join( workPath, 'output' );
	writeFileSync( outputPath, '' );
	const { run, env } = jobs.publish.steps.find(
		( { id } ) => id === 'newest'
	);
	const { status } = spawnSync( 'bash', [ '-eo', 'pipefail', '-c', run ], {
		cwd: workPath,
		env: {
			...runnerEnv,
			...Object.fromEntries(
				Object.entries( env ).map( ( [ name, expression ] ) => [
					name,
					values[ expression ] ?? '',
				] )
			),
			PATH: process.env.PATH,
			GIT_CONFIG_NOSYSTEM: '1',
			GITHUB_OUTPUT: outputPath,
		},
	} );
	const output = readFileSync( outputPath, 'utf-8' );
	return {
		status,
		publishes: /^publish=true$/m.test( output ),
		newestTag: output.match( /^newest=(.*)$/m )?.[ 1 ],
	};
};

// The built commit's own copy of the script always approves it.
const checkStillNewest = ( t, workflowScript ) => {
	const workPath = makeWorkPath( t );
	for ( const [ checkout, script ] of [
		[ '', `echo ${ BUILT }` ],
		[ 'nightly-commit', workflowScript ],
	] ) {
		const folder = path.join( workPath, checkout, SCRIPTS_FOLDER );
		mkdirSync( folder, { recursive: true } );
		writeFileSync( path.join( folder, 'nightly-commit.sh' ), script );
	}

	const { status, publishes } = runNewestStep( workPath, {
		'${{ needs.build.outputs.commit }}': BUILT,
		'${{ github.ref }}': 'refs/heads/trunk',
	} );
	return { status, publishes };
};

test( 'publishes a nightly that is still the newest', ( t ) => {
	assert.deepEqual( checkStillNewest( t, `echo ${ BUILT }` ), {
		status: 0,
		publishes: true,
	} );
} );

test( 'publishes nothing, without failing, once there is a newer nightly', ( t ) => {
	assert.deepEqual( checkStillNewest( t, `echo ${ NEWER }` ), {
		status: 0,
		publishes: false,
	} );
} );

test( "fails and publishes nothing when the newest nightly can't be read", ( t ) => {
	assert.deepEqual( checkStillNewest( t, 'exit 3' ), {
		status: 3,
		publishes: false,
	} );
} );

// A real repository stands in for GitHub, so git's own matching picks the branch and the tags. Both release branches
// have moved on from their first commit, and only the 11.4 one has final releases.
const makeRemote = ( workPath ) => {
	const git = ( ...args ) => {
		const { status, stdout, stderr } = spawnSync(
			'git',
			[
				'-c',
				'user.name=test',
				'-c',
				'user.email=test@example.com',
				...args,
			],
			{
				cwd: path.join( workPath, REPOSITORY ),
				env: {
					PATH: process.env.PATH,
					GIT_CONFIG_NOSYSTEM: '1',
				},
				encoding: 'utf-8',
				input: '',
			}
		);
		assert.equal( status, 0, stderr );
		return stdout.trim();
	};
	mkdirSync( path.join( workPath, REPOSITORY ), { recursive: true } );
	git( 'init', '--quiet', '--bare' );
	const tree = git( 'mktree' );
	const older = git( 'commit-tree', tree, '-m', 'older' );
	const head = git( 'commit-tree', tree, '-p', older, '-m', 'head' );
	for ( const ref of [
		'heads/release/11.4',
		'heads/release/11.5',
		'tags/11.4.9',
		'tags/11.4.10',
		'tags/11.4.11-rc.1',
		'tags/11.5.0-rc.1',
		'tags/11.40.0',
		'tags/wc-beta-tester-1.2.3',
	] ) {
		git( 'update-ref', `refs/${ ref }`, head );
	}
	return { older, head };
};

const checkRelease = ( t, ref, { commit = 'head', server = '' } = {} ) => {
	const workPath = makeWorkPath( t );
	const commits = makeRemote( workPath );
	return runNewestStep(
		workPath,
		{
			'${{ github.ref }}': `refs/${ ref }`,
			'${{ github.sha }}': commits[ commit ],
		},
		{
			GITHUB_SERVER_URL: `file://${ path.join( workPath, server ) }`,
			GITHUB_REPOSITORY: REPOSITORY,
		}
	);
};

test( "publishes a release branch's head, with the newest final tag of its line if there is one", ( t ) => {
	assert.deepEqual( checkRelease( t, 'heads/release/11.4' ), {
		status: 0,
		publishes: true,
		newestTag: '11.4.10',
	} );
	assert.deepEqual( checkRelease( t, 'heads/release/11.5' ), {
		status: 0,
		publishes: true,
		newestTag: '',
	} );
} );

test( 'publishes nothing, without failing, once the release branch has moved on', ( t ) => {
	assert.deepEqual(
		checkRelease( t, 'heads/release/11.4', { commit: 'older' } ),
		{ status: 0, publishes: false, newestTag: undefined }
	);
} );

test( 'publishes only the newest final tag of a line', ( t ) => {
	assert.deepEqual( checkRelease( t, 'tags/11.4.10' ), {
		status: 0,
		publishes: true,
		newestTag: '11.4.10',
	} );
	assert.deepEqual( checkRelease( t, 'tags/11.4.9' ), {
		status: 0,
		publishes: false,
		newestTag: '11.4.10',
	} );
} );

test( 'fails and publishes nothing for a tag that is not a final release', ( t ) => {
	for ( const tag of [ '11.4.11-rc.1', 'wc-beta-tester-1.2.3' ] ) {
		const { status, publishes } = checkRelease( t, `tags/${ tag }` );
		assert.ok( status > 0, tag );
		assert.equal( publishes, false, tag );
	}
} );

test( "fails and publishes nothing when the release branch or its tags can't be read", ( t ) => {
	for ( const [ ref, options ] of [
		[ 'heads/release/11.6' ],
		[ 'tags/11.6.0' ],
		[ 'heads/release/11.4', { server: 'unreachable' } ],
		[ 'tags/11.4.10', { server: 'unreachable' } ],
	] ) {
		const { status, publishes } = checkRelease( t, ref, options );
		assert.ok( status > 0, ref );
		assert.equal( publishes, false, ref );
	}
} );
