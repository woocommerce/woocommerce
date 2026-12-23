/**
 * External dependencies
 */
import { data, Evaluator, Lexer, Parser } from '@actions/expressions';
import { truthy } from '@actions/expressions/result';
import { load } from 'js-yaml';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { test } from 'node:test';

const REPO_PATH = path.join( import.meta.dirname, '../../../../../../..' );
const { jobs } = load(
	readFileSync(
		path.join( REPO_PATH, '.github/workflows/qit-test-packages.yml' ),
		'utf-8'
	)
);

const TRUNK = 'refs/heads/trunk';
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

test( "doesn't build after a review of a fork's pull request, which reports trunk and this repository", () => {
	assert.equal(
		buildsAfterNightly( { event: 'pull_request_review' } ),
		false
	);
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

const WORKFLOW_COMMIT = '${{ github.sha }}';
const BUILT_COMMIT = '${{ needs.build.outputs.commit }}';

// The publish job's workspace when a step runs: the inputs of each checkout before it, by folder. One at the root
// empties the workspace first.
const checkoutsBefore = ( step, ref ) => {
	const { steps } = jobs.publish;
	let checkouts = {};
	for ( const { uses, if: condition, with: inputs } of steps.slice(
		0,
		steps.indexOf( step )
	) ) {
		if (
			uses?.startsWith( 'actions/checkout@' ) &&
			( ! condition || isMet( condition, { ref } ) )
		) {
			const { path: folder = '.' } = inputs;
			checkouts = {
				...( folder === '.' ? {} : checkouts ),
				[ folder ]: inputs,
			};
		}
	}
	return checkouts;
};

// The commit each of the publish job's calls to a script takes it from.
const commitsRunning = ( script, ref ) =>
	jobs.publish.steps.flatMap( ( step ) => {
		const calls = step.run?.match( new RegExp( `\\S+/${ script }`, 'g' ) );
		return ( calls ?? [] ).map( ( call ) => {
			const checkouts = checkoutsBefore( step, ref );
			const [ folder ] = call.split( '/' );
			const inputs = checkouts[ folder ] ?? checkouts[ '.' ];
			const scriptPath = path.relative( inputs.path ?? '.', call );
			assert.equal(
				path.dirname( scriptPath ),
				inputs[ 'sparse-checkout' ]
			);
			assert.ok( existsSync( path.join( REPO_PATH, scriptPath ) ) );
			return inputs.ref ?? WORKFLOW_COMMIT;
		} );
	} );

test( "checks that a nightly is still the newest with the workflow's commit, not the built one", () => {
	assert.deepEqual( commitsRunning( 'nightly-commit.sh', TRUNK ), [
		WORKFLOW_COMMIT,
	] );
} );

test( 'labels and publishes with the scripts of the built commit', () => {
	for ( const ref of [ TRUNK, 'refs/heads/release/11.5' ] ) {
		for ( const script of [ 'labels.mjs', 'publish.mjs' ] ) {
			assert.deepEqual( commitsRunning( script, ref ), [ BUILT_COMMIT ] );
		}
	}
} );
