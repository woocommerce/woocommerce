/**
 * External dependencies
 */
import { data, Evaluator, Lexer, Parser } from '@actions/expressions';
import { truthy } from '@actions/expressions/result';
import { load } from 'js-yaml';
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
import { test } from 'node:test';

const REPO_PATH = path.join( import.meta.dirname, '../../../../../../..' );
const loadWorkflow = ( name ) =>
	load(
		readFileSync(
			path.join( REPO_PATH, '.github/workflows', name ),
			'utf-8'
		)
	);
const { jobs } = loadWorkflow( 'qit-test-packages.yml' );

const REPOSITORY = 'woocommerce/woocommerce';
const FORK = 'someone/woocommerce';
const START = 'start-release-run';

const ALWAYS = {
	name: 'always',
	minArgs: 0,
	maxArgs: 0,
	call: () => new data.BooleanData( true ),
};

// GitHub gives every expression these contexts, empty when the event has nothing for them.
const evaluate = ( expression, contexts ) => {
	const { tokens } = new Lexer( expression ).lex();
	const allContexts = { github: {}, inputs: {}, needs: {}, steps: {} };
	return new Evaluator(
		new Parser( tokens, Object.keys( allContexts ), [ ALWAYS ] ).parse(),
		JSON.parse(
			JSON.stringify( { ...allContexts, ...contexts } ),
			data.reviver
		),
		new Map( [ [ ALWAYS.name, ALWAYS ] ] )
	).evaluate();
};

// Fails to parse a condition with text around its `${{ }}`, which GitHub would always take as true.
const isMet = ( condition, contexts ) =>
	truthy(
		evaluate( condition.replace( /^\$\{\{(.*)\}\}$/s, '$1' ), contexts )
	);

// Replaces each `${{ }}` in a value, as GitHub does in `env`, `with` and concurrency groups.
const interpolate = ( value, contexts ) =>
	String( value ).replace( /\$\{\{(.*?)\}\}/gs, ( _, expression ) =>
		evaluate( expression, contexts ).coerceString()
	);

const buildsAfter = ( eventName, event = {}, ref = 'refs/heads/trunk' ) =>
	isMet( jobs.build.if, {
		github: { event_name: eventName, repository: REPOSITORY, event, ref },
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

test( 'builds on every event on a branch that is not a finished nightly', () => {
	for ( const [ eventName, ref ] of [
		[ 'pull_request', 'refs/pull/1/merge' ],
		[ 'push', 'refs/heads/release/11.5' ],
		[ 'workflow_dispatch', 'refs/heads/trunk' ],
		[ 'workflow_dispatch', 'refs/heads/release/11.5' ],
	] ) {
		assert.equal( buildsAfter( eventName, {}, ref ), true, eventName );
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

// Runs a step with the options GitHub gives `shell: bash`, or `bash -e` for a workflow that sets no shell. The `env` of
// the step and its job, evaluated against the contexts given, decides which variable gets which value.
const runStep = ( {
	step,
	jobEnv = {},
	contexts = {},
	cwd,
	runnerEnv = {},
	shellOptions = [ '-eo', 'pipefail' ],
} ) => {
	const outputPath = path.join( cwd, 'output' );
	writeFileSync( outputPath, '' );
	const { status, stdout } = spawnSync(
		'bash',
		[ ...shellOptions, '-c', step.run ],
		{
			cwd,
			encoding: 'utf-8',
			env: {
				PATH: process.env.PATH,
				GIT_CONFIG_NOSYSTEM: '1',
				...runnerEnv,
				...Object.fromEntries(
					Object.entries( { ...jobEnv, ...step.env } ).map(
						( [ name, value ] ) => [
							name,
							interpolate( value, contexts ),
						]
					)
				),
				GITHUB_OUTPUT: outputPath,
				GITHUB_STEP_SUMMARY: path.join( cwd, 'summary' ),
			},
		}
	);
	return { status, stdout, output: readFileSync( outputPath, 'utf-8' ) };
};

const runNewestStep = ( workPath, contexts, runnerEnv = {} ) => {
	const { status, output } = runStep( {
		step: jobs.publish.steps.find( ( { id } ) => id === 'newest' ),
		jobEnv: jobs.publish.env,
		contexts,
		cwd: workPath,
		runnerEnv,
	} );
	return {
		status,
		publishes: /^publish=true$/m.test( output ),
		newestTag: output.match( /^newest=(.*)$/m )?.[ 1 ],
	};
};

// Logs each call's arguments, one per line, to <work path>/gh-args, and exits with GH_STATUS; fails without GH_TOKEN.
const stubGh = ( workPath ) => {
	mkdirSync( path.join( workPath, 'bin' ) );
	writeFileSync(
		path.join( workPath, 'bin/gh' ),
		'#!/usr/bin/env bash\n[ -n "$GH_TOKEN" ] || { echo \'gh: GH_TOKEN is not set\' >&2; exit 4; }\nprintf \'%s\\n\' "$@" >> "$STUB_DIR/gh-args"\nexit "${GH_STATUS:-0}"\n'
	);
	chmodSync( path.join( workPath, 'bin/gh' ), 0o755 );
	return {
		PATH: `${ path.join( workPath, 'bin' ) }:${ process.env.PATH }`,
		STUB_DIR: workPath,
		GITHUB_REPOSITORY: REPOSITORY,
	};
};

const ghArgsOf = ( workPath ) => {
	const argsPath = path.join( workPath, 'gh-args' );
	return existsSync( argsPath )
		? readFileSync( argsPath, 'utf-8' ).trimEnd().split( '\n' )
		: undefined;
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
		github: { ref: 'refs/heads/trunk' },
		needs: { build: { outputs: { commit: BUILT } } },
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

// A run with `release-tag` builds the tag's commit, which can be older than the head of the branch the run is on.
const checkRelease = (
	t,
	ref,
	{ commit = 'head', built = commit, releaseTag, server = '' } = {}
) => {
	const workPath = makeWorkPath( t );
	const commits = makeRemote( workPath );
	return runNewestStep(
		workPath,
		{
			github: { ref: `refs/${ ref }`, sha: commits[ commit ] },
			inputs: releaseTag ? { 'release-tag': releaseTag } : {},
			needs: { build: { outputs: { commit: commits[ built ] } } },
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

test( 'publishes only the newest final tag of a line, from its release branch', ( t ) => {
	const fromBranch = ( releaseTag ) =>
		checkRelease( t, 'heads/release/11.4', { releaseTag, built: 'older' } );
	assert.deepEqual( fromBranch( '11.4.10' ), {
		status: 0,
		publishes: true,
		newestTag: '11.4.10',
	} );
	assert.deepEqual( fromBranch( '11.4.9' ), {
		status: 0,
		publishes: false,
		newestTag: '11.4.10',
	} );
} );

test( 'fails and publishes nothing for a tag that is not a final release', ( t ) => {
	for ( const releaseTag of [ '11.4.11-rc.1', 'wc-beta-tester-1.2.3' ] ) {
		const { status, publishes } = checkRelease( t, 'heads/release/11.4', {
			releaseTag,
		} );
		assert.ok( status > 0, releaseTag );
		assert.equal( publishes, false, releaseTag );
	}
} );

test( "fails and publishes nothing when the release branch or its tags can't be read", ( t ) => {
	for ( const [ ref, options ] of [
		[ 'heads/release/11.6' ],
		[ 'heads/release/11.6', { releaseTag: '11.6.0' } ],
		[ 'heads/release/11.4', { server: 'unreachable' } ],
		[
			'heads/release/11.4',
			{ releaseTag: '11.4.10', server: 'unreachable' },
		],
	] ) {
		const { status, publishes } = checkRelease( t, ref, options );
		assert.ok( status > 0, ref );
		assert.equal( publishes, false, ref );
	}
} );

const TAG_RUNS = [
	[ 'release', 'refs/tags/11.5.2' ],
	[ 'workflow_dispatch', 'refs/tags/11.5.2' ],
	[ 'workflow_dispatch', 'refs/tags/purple-1.1.0' ],
];
const BRANCH_RUNS = [
	[ 'push', 'refs/heads/release/11.5' ],
	[ 'workflow_dispatch', 'refs/heads/release/11.5' ],
	[ 'workflow_dispatch', 'refs/heads/release/11.5', '11.5.2' ],
	[ 'workflow_dispatch', 'refs/heads/trunk' ],
];

const runsJob = ( job, eventName, ref, releaseTag ) =>
	isMet( jobs[ job ].if, {
		github: { event_name: eventName, ref, repository: REPOSITORY },
		inputs: releaseTag ? { 'release-tag': releaseTag } : {},
	} );

test( 'a run on a tag only starts the run on its release branch', () => {
	for ( const [ eventName, ref ] of TAG_RUNS ) {
		const run = `${ eventName } ${ ref }`;
		assert.equal( runsJob( START, eventName, ref ), true, run );
		assert.equal( runsJob( 'build', eventName, ref ), false, run );
		assert.equal( runsJob( 'publish', eventName, ref ), false, run );
	}
} );

test( 'a run on a branch builds and publishes without the start job', () => {
	for ( const [ eventName, ref, releaseTag ] of BRANCH_RUNS ) {
		const run = `${ eventName } ${ ref } ${ releaseTag ?? '' }`;
		assert.equal(
			runsJob( START, eventName, ref, releaseTag ),
			false,
			run
		);
		assert.equal(
			runsJob( 'build', eventName, ref, releaseTag ),
			true,
			run
		);
		assert.equal(
			runsJob( 'publish', eventName, ref, releaseTag ),
			true,
			run
		);
	}
	assert.equal(
		runsJob( START, 'pull_request', 'refs/pull/1/merge' ),
		false
	);
} );

test( 'no job that runs on a tag can use an environment, and the start job can only start workflows', () => {
	for ( const [ job, { environment, if: condition } ] of Object.entries(
		jobs
	) ) {
		if ( environment ) {
			for ( const [ eventName, ref ] of TAG_RUNS ) {
				assert.equal( runsJob( job, eventName, ref ), false, job );
			}
			assert.ok( condition, job );
		}
	}
	assert.equal( jobs[ START ].environment, undefined );
	assert.deepEqual( jobs[ START ].permissions, { actions: 'write' } );
} );

const startFromTag = ( t, tag, { inputs = {}, ghStatus = 0 } = {} ) => {
	const workPath = makeWorkPath( t );
	const { status } = runStep( {
		step: jobs[ START ].steps.find( ( { id } ) => id === 'start' ),
		jobEnv: jobs[ START ].env,
		contexts: {
			github: { ref: `refs/tags/${ tag }`, ref_name: tag, token: 'x' },
			inputs,
		},
		cwd: workPath,
		runnerEnv: { ...stubGh( workPath ), GH_STATUS: String( ghStatus ) },
	} );
	return { status, ghArgs: ghArgsOf( workPath ) };
};

test( 'starts the run for a final tag on its release branch, with the tag as release-tag', ( t ) => {
	for ( const [ tag, branch, inputs ] of [
		[ '11.5.2', 'release/11.5' ],
		[ '11.10.0', 'release/11.10' ],
		// A `release-tag` given to a run on a tag is ignored.
		[ '11.5.2', 'release/11.5', { 'release-tag': '11.4.1' } ],
	] ) {
		assert.deepEqual( startFromTag( t, tag, { inputs } ), {
			status: 0,
			ghArgs: [
				'workflow',
				'run',
				'qit-test-packages.yml',
				'--repo',
				REPOSITORY,
				'--ref',
				branch,
				'-f',
				`release-tag=${ tag }`,
			],
		} );
	}
} );

test( 'starts nothing, without failing, for a tag that is not a final release', ( t ) => {
	for ( const tag of [ 'purple-1.1.0', '11.5.0-rc.1' ] ) {
		assert.deepEqual( startFromTag( t, tag ), {
			status: 0,
			ghArgs: undefined,
		} );
	}
} );

test( "fails when GitHub doesn't start the run", ( t ) => {
	assert.ok( startFromTag( t, '11.5.2', { ghStatus: 1 } ).status > 0 );
} );

const TAGGED = 'c'.repeat( 40 );

// Pins each checkout whole, as for the publish job: the script that approves a release tag's commit must come from the
// workflow's commit, and the build checks out only the commit it prints.
test( "builds a release tag's commit only once the workflow's own release-commit.sh prints it", ( t ) => {
	const { steps } = jobs.build;
	const isCheckout = ( { uses } ) => uses?.startsWith( 'actions/checkout@' );
	assert.deepEqual(
		steps
			.filter( isCheckout )
			.map( ( { if: condition, with: inputs } ) => ( {
				condition,
				...inputs,
			} ) ),
		[
			{
				condition:
					"${{ github.ref == 'refs/heads/trunk' && inputs.release-tag == '' }}",
				path: 'nightly-commit',
				'persist-credentials': false,
				'sparse-checkout': SCRIPTS_FOLDER,
			},
			{
				condition: "${{ inputs.release-tag != '' }}",
				path: 'release-commit',
				'persist-credentials': false,
				'sparse-checkout': SCRIPTS_FOLDER,
			},
			{
				condition: undefined,
				ref: '${{ steps.nightly.outputs.commit || steps.release.outputs.commit }}',
				'persist-credentials': false,
			},
			{
				condition: undefined,
				repository: 'woocommerce/qit-cli',
				ref: '${{ env.QIT_CLI_REF }}',
				path: 'qit-cli',
				'persist-credentials': false,
			},
		]
	);

	const indexOf = ( predicate ) => steps.findIndex( predicate );
	const release = steps.find( ( { id } ) => id === 'release' );
	assert.ok(
		indexOf( ( { with: inputs } ) => inputs?.path === 'release-commit' ) <
			indexOf( ( { id } ) => id === 'release' )
	);
	assert.ok(
		indexOf( ( { id } ) => id === 'release' ) <
			indexOf( ( { name } ) => name === 'Checkout' )
	);
	assert.ok(
		indexOf( ( { name } ) => name === 'Checkout' ) <
			indexOf( ( { id } ) => id === 'commit' )
	);
	assert.equal(
		jobs.build.outputs.commit,
		'${{ steps.commit.outputs.sha }}'
	);

	for ( const releaseTag of [ undefined, '11.4.1' ] ) {
		assert.equal(
			isMet( release.if, {
				inputs: releaseTag ? { 'release-tag': releaseTag } : {},
			} ),
			Boolean( releaseTag ),
			releaseTag
		);
	}

	const runRelease = ( script ) => {
		const workPath = makeWorkPath( t );
		const folder = path.join( workPath, 'release-commit', SCRIPTS_FOLDER );
		mkdirSync( folder, { recursive: true } );
		writeFileSync( path.join( folder, 'release-commit.sh' ), script );
		const { status, output } = runStep( {
			step: release,
			contexts: {
				github: { ref: 'refs/heads/release/11.4', sha: NEWER },
				inputs: { 'release-tag': '11.4.1' },
			},
			cwd: workPath,
		} );
		const argsPath = path.join( workPath, 'args' );
		return {
			status,
			commit: output.match( /^commit=(.*)$/m )?.[ 1 ],
			args: existsSync( argsPath )
				? readFileSync( argsPath, 'utf-8' ).trimEnd().split( '\n' )
				: undefined,
		};
	};
	assert.deepEqual(
		runRelease( `printf '%s\\n' "$@" > args\necho ${ TAGGED }\n` ),
		{
			status: 0,
			commit: TAGGED,
			args: [ 'refs/heads/release/11.4', NEWER, '11.4.1' ],
		}
	);
	assert.deepEqual( runRelease( 'exit 1' ), {
		status: 1,
		commit: undefined,
		args: undefined,
	} );

	const checkout = steps.find( ( { name } ) => name === 'Checkout' );
	assert.equal(
		interpolate( checkout.with.ref, {
			steps: { release: { outputs: { commit: TAGGED } } },
		} ),
		TAGGED
	);
} );

// A release tag run started on trunk by mistake fails on its ref; its alert isn't a nightly's for the next nightly to close.
test( 'a release tag run on trunk reads no nightly and records no nightly alert', () => {
	const nightlySteps = jobs.build.steps.filter(
		( { id, with: inputs } ) =>
			id === 'nightly' || inputs?.path === 'nightly-commit'
	);
	const record = jobs.notify.steps.find( ( { id } ) => id === 'record' );
	assert.equal( nightlySteps.length, 2 );
	for ( const releaseTag of [ undefined, '11.5.2' ] ) {
		const contexts = {
			github: { ref: 'refs/heads/trunk' },
			inputs: releaseTag ? { 'release-tag': releaseTag } : {},
			steps: { slack: { outputs: { ts: '1700000000.000100' } } },
		};
		for ( const step of [ ...nightlySteps, record ] ) {
			assert.equal(
				isMet( step.if, contexts ),
				! releaseTag,
				`${ step.name } ${ releaseTag }`
			);
		}
	}
} );

test( "every publish step reads the ref and commit of the release tag a run builds, or the run's own", () => {
	const contextsOf = ( ref, releaseTag ) => ( {
		github: { ref, sha: NEWER },
		inputs: releaseTag ? { 'release-tag': releaseTag } : {},
		needs: { build: { outputs: { commit: BUILT } } },
	} );
	const mapped = ( contexts ) => ( {
		ref: interpolate( jobs.publish.env.REF, contexts ),
		sha: interpolate( jobs.publish.env.SHA, contexts ),
	} );
	assert.deepEqual(
		mapped( contextsOf( 'refs/heads/release/11.5', '11.5.2' ) ),
		{ ref: 'refs/tags/11.5.2', sha: BUILT }
	);
	for ( const ref of [ 'refs/heads/release/11.5', 'refs/heads/trunk' ] ) {
		assert.deepEqual( mapped( contextsOf( ref ) ), { ref, sha: NEWER } );
	}

	for ( const id of [ 'newest', 'labels', 'publish' ] ) {
		const { env, run } = jobs.publish.steps.find(
			( step ) => step.id === id
		);
		assert.equal( env.REF, undefined, id );
		assert.equal( env.SHA, undefined, id );
		assert.match( run, /\$REF\b/, id );
	}
} );

// Both move `x.y` until the line's first final tag, so the freshness check must see them one at a time.
test( 'a release tag run waits in the same publish queue as a push to its branch', () => {
	const groupOf = ( ref, releaseTag ) =>
		interpolate( jobs.publish.concurrency.group, {
			github: { ref },
			inputs: releaseTag ? { 'release-tag': releaseTag } : {},
		} );
	assert.equal( groupOf( 'refs/heads/trunk' ), 'qit-publish-nightly' );
	assert.equal( groupOf( 'refs/heads/release/11.5' ), 'qit-publish-release' );
	assert.equal(
		groupOf( 'refs/heads/release/11.5', '11.5.2' ),
		'qit-publish-release'
	);
	assert.equal( jobs.publish.concurrency[ 'cancel-in-progress' ], false );
	assert.equal( jobs.publish.concurrency.queue, 'max' );
} );

const notifyContexts = ( eventName, ref, results, releaseTag ) => ( {
	github: {
		event_name: eventName,
		ref,
		ref_name: ref.replace( /^refs\/(heads|tags)\//, '' ),
		ref_type: ref.startsWith( 'refs/tags/' ) ? 'tag' : 'branch',
		repository: REPOSITORY,
	},
	inputs: releaseTag ? { 'release-tag': releaseTag } : {},
	needs: Object.fromEntries(
		jobs.notify.needs.map( ( job ) => [
			job,
			{ result: results[ job ] ?? 'skipped' },
		] )
	),
} );

const alerts = ( ...args ) =>
	isMet( jobs.notify.if, notifyContexts( ...args ) );

test( "alerts when the start from a tag fails, and not when it starts a run or there's nothing to start", () => {
	for ( const [ eventName, ref ] of TAG_RUNS ) {
		assert.equal(
			alerts( eventName, ref, { [ START ]: 'failure' } ),
			true,
			ref
		);
		assert.equal(
			alerts( eventName, ref, { [ START ]: 'cancelled' } ),
			true,
			ref
		);
		assert.equal(
			alerts( eventName, ref, { [ START ]: 'success' } ),
			false,
			ref
		);
	}
} );

test( 'alerts when a build or publish from a branch fails, with or without a release tag', () => {
	for ( const [ eventName, ref, releaseTag ] of BRANCH_RUNS ) {
		const run = `${ eventName } ${ ref } ${ releaseTag ?? '' }`;
		for ( const results of [
			{ build: 'failure' },
			{ build: 'success', publish: 'failure' },
		] ) {
			assert.equal(
				alerts( eventName, ref, results, releaseTag ),
				true,
				run
			);
		}
		assert.equal(
			alerts(
				eventName,
				ref,
				{ build: 'success', publish: 'success' },
				releaseTag
			),
			false,
			run
		);
	}
} );

test( 'names the release tag of a run in its alert', () => {
	const messageOf = ( ...args ) =>
		interpolate(
			jobs.notify.steps.find( ( { id } ) => id === 'slack' ).env.MESSAGE,
			notifyContexts( ...args )
		).split( '\n' )[ 0 ];
	assert.match(
		messageOf(
			'workflow_dispatch',
			'refs/heads/release/11.5',
			{ build: 'failure' },
			'11.5.2'
		),
		/`release\/11\.5` for release `11\.5\.2`/
	);
	assert.match(
		messageOf( 'workflow_dispatch', 'refs/heads/release/11.5', {
			build: 'failure',
		} ),
		/`release\/11\.5`\*/
	);
	assert.match(
		messageOf(
			'workflow_dispatch',
			'refs/tags/11.5.2',
			{ [ START ]: 'failure' },
			'11.4.1'
		),
		/`11\.5\.2`\*/
	);
} );

const stableTag = loadWorkflow( 'release-update-stable-tag.yml' ).jobs;

const startJob = stableTag[ 'start-qit-test-packages' ];

// Runs the start step for 11.5.2, the newest tag of stable line 11.5.0, with a `gh` that exits with ghStatus.
const runStableTagStart = ( t, ghStatus = 0 ) => {
	const workPath = makeWorkPath( t );
	const runnerEnv = { ...stubGh( workPath ), GH_STATUS: String( ghStatus ) };
	writeFileSync(
		path.join( workPath, 'bin/git' ),
		`#!/usr/bin/env bash\necho ${ TAGGED }\n`
	);
	chmodSync( path.join( workPath, 'bin/git' ), 0o755 );
	mkdirSync( path.join( workPath, SCRIPTS_FOLDER ), { recursive: true } );
	writeFileSync(
		path.join( workPath, SCRIPTS_FOLDER, 'labels.mjs' ),
		"console.log( '11.5\\nlatest' );\n"
	);

	return {
		workPath,
		...runStep( {
			step: startJob.steps.find( ( { id } ) => id === 'start' ),
			contexts: {
				github: { token: 'x' },
				needs: {
					'validate-release': { outputs: { version: '11.5.0' } },
				},
				steps: { newest: { outputs: { tag: '11.5.2' } } },
			},
			cwd: workPath,
			runnerEnv,
			shellOptions: [ '-e' ],
		} ),
	};
};

test( 'Release: Update stable tag starts the run on the release branch of the newest tag, for that tag', ( t ) => {
	const { workPath, status, output } = runStableTagStart( t );
	assert.equal( status, 0 );
	assert.match( output, /^started-or-not-needed=true$/m );
	assert.deepEqual( ghArgsOf( workPath ), [
		'workflow',
		'run',
		'qit-test-packages.yml',
		'--repo',
		REPOSITORY,
		'--ref',
		'release/11.5',
		'-f',
		'release-tag=11.5.2',
	] );
} );

test( 'Release: Update stable tag gives the command for the release branch when the run needs starting by hand', ( t ) => {
	const command = `gh workflow run qit-test-packages.yml --repo ${ REPOSITORY } --ref release/11.5 -f release-tag=11.5.2`;
	const notStarted = runStableTagStart( t, 1 );
	assert.equal( notStarted.status, 0 );
	assert.ok( notStarted.stdout.includes( command ), notStarted.stdout );
	assert.doesNotMatch( notStarted.output, /started-or-not-needed/ );

	// The Slack message below names the line from this output.
	assert.equal( startJob.outputs.line, '${{ steps.newest.outputs.line }}' );
	// A new stable line, the only case that starts a run, with its newest tag ahead of the stable version.
	const newestPath = makeWorkPath( t );
	mkdirSync( path.join( newestPath, 'bin' ) );
	writeFileSync(
		path.join( newestPath, 'bin/git' ),
		`#!/usr/bin/env bash\nprintf '%s\\trefs/tags/%s\\n' ${ TAGGED } 11.5.0 ${ TAGGED } 11.5.2\n`
	);
	chmodSync( path.join( newestPath, 'bin/git' ), 0o755 );
	const newest = runStep( {
		step: startJob.steps.find( ( { id } ) => id === 'newest' ),
		contexts: {
			needs: {
				'validate-release': {
					outputs: { version: '11.5.0', 'current-stable': '11.4.3' },
				},
			},
		},
		cwd: newestPath,
		runnerEnv: {
			PATH: `${ path.join( newestPath, 'bin' ) }:${ process.env.PATH }`,
			GITHUB_SERVER_URL: 'https://github.com',
			GITHUB_REPOSITORY: REPOSITORY,
		},
		shellOptions: [ '-e' ],
	} );
	assert.equal( newest.status, 0 );
	assert.match( newest.output, /^line=11\.5$/m );
	assert.match( newest.output, /^tag=11\.5\.2$/m );

	const hint = runStep( {
		step: startJob.steps.find(
			( { if: condition } ) => condition === '${{ ! success() }}'
		),
		contexts: {
			needs: { 'validate-release': { outputs: { version: '11.5.0' } } },
			steps: { newest: { outputs: { tag: '11.5.2' } } },
		},
		cwd: makeWorkPath( t ),
		runnerEnv: { GITHUB_REPOSITORY: REPOSITORY },
		shellOptions: [ '-e' ],
	} );
	assert.equal( hint.status, 0 );
	assert.ok( hint.stdout.includes( command ), hint.stdout );

	const message = interpolate(
		stableTag[ 'notify-qit' ].steps.find(
			( { name } ) => name === 'Notify Slack'
		).env.MESSAGE,
		{
			github: { repository: REPOSITORY },
			needs: {
				'validate-release': { outputs: { version: '11.5.2' } },
				'start-qit-test-packages': {
					outputs: { line: '11.5', 'newest-tag': '11.5.2' },
				},
			},
		}
	);
	assert.ok( message.includes( command ), message );
} );
