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

// Runs the step on trunk with the options GitHub gives `shell: bash`. The built commit's own copy of the script always
// approves it. The step's own `env` decides which variable gets which value.
const checkStillNewest = ( t, workflowScript ) => {
	const workPath = mkdtempSync( path.join( tmpdir(), 'still-newest-' ) );
	t.after( () => rmSync( workPath, { recursive: true } ) );
	const outputPath = path.join( workPath, 'output' );
	writeFileSync( outputPath, '' );
	for ( const [ checkout, script ] of [
		[ '', `echo ${ BUILT }` ],
		[ 'nightly-commit', workflowScript ],
	] ) {
		const folder = path.join( workPath, checkout, SCRIPTS_FOLDER );
		mkdirSync( folder, { recursive: true } );
		writeFileSync( path.join( folder, 'nightly-commit.sh' ), script );
	}

	const { run, env } = jobs.publish.steps.find(
		( { id } ) => id === 'newest'
	);
	const values = {
		'${{ needs.build.outputs.commit }}': BUILT,
		'${{ github.ref }}': 'refs/heads/trunk',
	};
	const { status } = spawnSync( 'bash', [ '-eo', 'pipefail', '-c', run ], {
		cwd: workPath,
		env: {
			...Object.fromEntries(
				Object.entries( env ).map( ( [ name, expression ] ) => [
					name,
					values[ expression ] ?? '',
				] )
			),
			PATH: process.env.PATH,
			GITHUB_OUTPUT: outputPath,
		},
	} );
	return {
		status,
		publishes: /^publish=true$/m.test(
			readFileSync( outputPath, 'utf-8' )
		),
	};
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
