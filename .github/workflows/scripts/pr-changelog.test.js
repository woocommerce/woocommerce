/* eslint-disable @typescript-eslint/no-require-imports -- Exercise the CommonJS workflow script with Node's test runner. */
const assert = require( 'node:assert/strict' );
const { execFileSync } = require( 'node:child_process' );
const { globSync, mkdtempSync, readFileSync } = require( 'node:fs' );
const { tmpdir } = require( 'node:os' );
const { join } = require( 'node:path' );
const test = require( 'node:test' );
const generate = require( './pr-changelog' );

const template = readFileSync( '.github/PULL_REQUEST_TEMPLATE.md', 'utf8' );
const selected = template
	.replace( '[ ] Automatically create', '[x] Automatically create' )
	.replace( '[ ] Patch', '[X] Patch' )
	.replace( '[ ] Fix -', '[x] Fix -' );
const body = selected.replace(
	'</details>',
	'Show the correct total.\n</details>'
);
const plugin = 'plugins/woocommerce';
const repository = {
	id: 1,
	full_name: 'example/shop',
	default_branch: 'trunk',
};
const head = { repo: repository, ref: 'update/totals', sha: 'a'.repeat( 40 ) };

function fixture( {
	description = body,
	files = [ { filename: plugin + '/src/Cart.php' } ],
	source = head,
	branchHead = source,
	current = {},
	directory = [],
	permission = 'write',
	protectedBranch = false,
} = {} ) {
	const pr = {
		state: 'open',
		number: 42,
		body: description,
		changed_files: files.length,
		base: { repo: repository, ref: 'trunk', sha: 'b'.repeat( 40 ) },
		head: source,
		user: { type: 'User', login: 'author', id: 3 },
	};
	const commits = [];
	const github = {
		rest: {
			pulls: { get: async () => ( { data: { ...pr, ...current } } ) },
			repos: {
				getCollaboratorPermissionLevel: async () => ( {
					data: { permission },
				} ),
				getBranch: async () => ( {
					data: {
						name: source.ref,
						commit: branchHead,
						protected: protectedBranch,
					},
				} ),
			},
		},
		paginate: async () => files,
		graphql: async ( query, { input } ) => {
			if ( input ) {
				commits.push( input );
				return;
			}
			return { repository: { object: { entries: directory } } };
		},
	};
	const context = {
		payload: { repository, pull_request: pr },
		repo: { owner: 'example', repo: 'shop' },
	};
	const core = {
		info() {},
		setOutput() {},
		summary: { addRaw: () => ( { write() {} } ) },
	};
	return {
		commits,
		run: ( temp ) => generate( { github, context, core, temp } ),
	};
}

test( 'adds one entry per affected package in a single commit at the PR head', async () => {
	const { run, commits } = fixture( {
		description:
			'- [x] Add - extra step\n' +
			body
				.replace( 'correct total', 'correct\ntotal' )
				.replaceAll( '\n', '\r\n' ),
		files: [
			{ filename: plugin + '/client/admin/index.ts' },
			{ filename: plugin + '/client/blocks/index.ts' },
			{
				filename: 'packages/js/components/index.ts',
				previous_filename: 'packages/php/blueprint/index.php',
			},
			{ filename: 'docs/themes/purple/style.css' },
			{ filename: 'themes/purple/changelog.txt' },
		],
	} );
	await run();
	const [ commit ] = commits;
	assert.equal( commits.length, 1 );
	assert.deepEqual( commit.branch, {
		repositoryNameWithOwner: repository.full_name,
		branchName: head.ref,
	} );
	assert.equal( commit.expectedHeadOid, head.sha );
	const additions = commit.fileChanges.additions;
	assert.deepEqual(
		additions
			.map( ( file ) => file.path.split( '/changelog/' )[ 0 ] )
			.sort(),
		[ 'packages/js/components', 'packages/php/blueprint', plugin ]
	);
	for ( const file of additions ) {
		assert.equal(
			Buffer.from( file.contents, 'base64' ).toString(),
			'Significance: patch\nType: fix\n\nShow the correct total.\n'
		);
	}
} );

test( 'fork contributors can apply the generated patch to their branch', async () => {
	const temp = mkdtempSync( join( tmpdir(), 'changelog-' ) );
	const { run, commits } = fixture( {
		source: { ...head, ref: 'trunk', repo: { id: 2 } },
		description: selected
			.replace( '[x] Fix', '[ ] Fix' )
			.replace( '[ ] Dev', '[x] Dev' )
			.replace(
				/#### Comment.*\n/,
				'#### Comment\nTest coverage only.\n'
			),
	} );
	await run( temp );
	assert.deepEqual( commits, [] );
	execFileSync( 'git', [ 'apply', '--whitespace=error', 'changelog.patch' ], {
		cwd: temp,
	} );
	const [ path ] = globSync( plugin + '/changelog/*', { cwd: temp } );
	assert.equal(
		readFileSync( join( temp, path ), 'utf8' ),
		'Significance: patch\nType: dev\nComment: Test coverage only.\n'
	);
} );

test( 'skips unchecked forms, existing entries and changelog-only changes', async () => {
	for ( const options of [
		{ description: template },
		{ description: template.replace( '[ ] This Pull', '[x] This Pull' ) },
		{
			files: [
				{ filename: plugin + '/changelog/manual' },
				{ filename: plugin + '/index.php' },
			],
		},
		{
			files: [
				{ filename: plugin + '/changelog/old', status: 'removed' },
			],
		},
	] ) {
		const { run, commits } = fixture( options );
		await run();
		assert.deepEqual( commits, [] );
	}
} );

test( 'asks for corrections to incomplete or conflicting details', async () => {
	for ( const description of [
		selected,
		body.replace( '[ ] This Pull', '[x] This Pull' ),
		body.replace( '[ ] Add -', '[x] Add -' ),
		body.replace( '[ ] Major', '[x] Major' ),
		body.replace( '[x] Fix', '[ ] Fix' ),
		body.replace(
			/#### Comment.*\n/,
			'#### Comment\nTest coverage only.\n'
		),
		body.replace( 'total.', 'total.' + 'a'.repeat( 1000 ) ),
		body.replace( 'total.', 'total\u202e.' ),
		body.replace( 'total.', 'total\u2028today.' ),
	] ) {
		await assert.rejects(
			fixture( { description } ).run(),
			/changelog|message/i
		);
	}
} );

test( 'skips superseded or closed requests', async () => {
	for ( const current of [
		{ body: template },
		{ state: 'closed' },
		{ head: { ...head, sha: 'c'.repeat( 40 ) } },
		{ base: { repo: repository, ref: 'other', sha: 'b'.repeat( 40 ) } },
	] ) {
		const { run, commits } = fixture( { current } );
		await run();
		assert.deepEqual( commits, [] );
	}
} );

test( 'requires a complete file list, supported package type and available destination', async () => {
	for ( const options of [
		{ current: { changed_files: 3001 } },
		{
			description: body
				.replace( '[x] Fix', '[ ] Fix' )
				.replace( '[ ] Performance', '[x] Performance' ),
			files: [ { filename: 'themes/purple/style.css' } ],
		},
		{ directory: [ { name: '42-auto' } ] },
		{ directory: null },
		{ protectedBranch: true },
		{ source: { ...head, ref: 'Release/1.0' } },
		{ branchHead: { sha: 'c'.repeat( 40 ) } },
		{ permission: 'read' },
	] ) {
		const { run, commits } = fixture( options );
		await assert.rejects( run(), /changelog|manually|branch/i );
		assert.deepEqual( commits, [] );
	}
} );
