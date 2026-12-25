const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const {
	parseRules,
	groupsFor,
	formatOwners,
	ownerSection,
	selectPulls,
	getSection,
	batchPulls,
} = require( './code-owner-reviews' );
const {
	writeSection,
	renderComment,
	parseSections,
} = require( './pr-comment-sections' );

const rules = parseRules(
	[
		'# Prefix, exception, and alternatives',
		'/store/ @woocommerce/rubik',
		'/store/cart/ @woocommerce/big-ocean',
		'/store/cart/Route*.php @woocommerce/big-ocean @woocommerce/rubik',
		'/tax @woocommerce/escargot',
	].join( '\n' )
);
const route = 'store/cart/RouteV1.php';
const pending =
	'**Pending code owner reviews**\n- `@woocommerce/big-ocean` or `@woocommerce/rubik`';

test( 'last matching rule wins, including paths with dots and directory boundaries', () => {
	assert.deepEqual(
		groupsFor( rules, [ 'store/cart/a.js', 'store/cart/RouteXphp' ] ),
		[ [ 'big-ocean' ] ]
	);
	assert.deepEqual( groupsFor( rules, [ 'store/cart/Route/foo.php' ] ), [
		[ 'big-ocean' ],
	] );
	assert.deepEqual(
		groupsFor( rules, [
			'tax/calculator.php',
			'taxonomy/file',
			'Store/a.js',
		] ),
		[ [ 'escargot' ] ]
	);
	assert.deepEqual( groupsFor( rules, [ 'docs/file', 'stores/cart' ] ), [] );
	assert.throws(
		() => parseRules( '/src/** @woocommerce/rubik' ),
		( error ) => error.message.startsWith( 'Unsupported CODEOWNERS entry' )
	);
} );

test( 'either co-owner covers a shared path but not other independently owned files', () => {
	const groups = groupsFor( rules, [ route, route ] );
	assert.equal( formatOwners( groups, new Set() ), pending );
	for ( const team of groups[ 0 ] ) {
		assert.equal( formatOwners( groups, new Set( [ team ] ) ), '' );
	}
	assert.deepEqual( groupsFor( rules, [ route, 'store/other', 'tax/a' ] ), [
		[ 'rubik' ],
		[ 'escargot' ],
	] );
} );

function client( reviews = [] ) {
	const pr = {
		state: 'open',
		draft: false,
		base: { ref: 'trunk' },
		changed_files: 1,
		head: { sha: 'abc' },
	};
	return {
		pr,
		rest: {
			pulls: { get: async () => ( { data: pr } ), listFiles: 'files' },
			teams: { listMembersInOrg: 'members' },
		},
		paginate: async ( method, args ) => {
			assert.equal( args.per_page, 100 );
			if ( method === 'files' ) {
				return [ { filename: 'docs/a', previous_filename: route } ];
			}
			return [ { login: args.team_slug === 'rubik' ? 'Sam' : 'Lee' } ];
		},
		graphql: async () => ( {
			repository: {
				pullRequest: {
					headRefOid: 'abc',
					latestOpinionatedReviews: {
						nodes: reviews,
						pageInfo: { hasNextPage: false },
					},
				},
			},
		} ),
	};
}
const section = ( github ) =>
	ownerSection(
		github,
		{ owner: 'woocommerce', repo: 'woocommerce' },
		1,
		rules
	);

test( 'renamed files, non-owner approvals and dismissed reviews keep the pending section', async () => {
	const github = client( [
		{ state: 'APPROVED', author: { login: 'other' } },
		{ state: 'DISMISSED', author: { login: 'sam' } },
	] );
	assert.equal( await section( github ), pending );
} );

test( 'a second owner approval leaves an outstanding request for changes visible', async () => {
	const reviews = [ { state: 'APPROVED', author: { login: 'sam' } } ];
	assert.equal( await section( client( reviews ) ), '' );
	reviews.push( { state: 'CHANGES_REQUESTED', author: { login: 'Lee' } } );
	assert.equal(
		await section( client( reviews ) ),
		'**Changes requested by** `@Lee`'
	);
} );

test( 'replace stale owners with a notice above the file limit and refresh at the limit', async () => {
	const github = client();
	const files = Array( 3000 ).fill( { filename: 'docs/a' } );
	files[ 2999 ] = { filename: route };
	let reads = 0;
	github.paginate = async () => {
		reads++;
		return files;
	};
	github.pr.changed_files = 3001;
	const notice = await section( github );
	assert.ok( notice.includes( '3,000 files' ) );
	assert.ok( ! notice.includes( 'Pending' ) );
	assert.ok( ! notice.includes( '@woocommerce' ) );
	assert.equal( reads, 0 );

	github.pr.changed_files = 3000;
	assert.equal( await section( github ), pending );
	assert.equal( reads, 1 );
} );

test( 'count approvals beyond the first page and reject a head change between pages', async () => {
	const github = client();
	let secondHead = 'abc';
	github.graphql = async ( query, { cursor } ) => {
		assert.ok( query.includes( 'after: $cursor' ) );
		const second = cursor === 'next';
		const approval = { state: 'APPROVED', author: { login: 'Sam' } };
		return {
			repository: {
				pullRequest: {
					headRefOid: second ? secondHead : 'abc',
					latestOpinionatedReviews: {
						nodes: second ? [ approval ] : [],
						pageInfo: { hasNextPage: ! second, endCursor: 'next' },
					},
				},
			},
		};
	};
	assert.equal( await section( github ), '' );

	secondHead = 'different';
	await assert.rejects( section( github ), {
		message: 'Incomplete or outdated review data',
	} );
} );

test( 'reject conflicting reviews across pages and count identical reviews once', async () => {
	const github = client();
	let firstState = 'APPROVED';
	github.graphql = async ( query, { cursor } ) => {
		const review = cursor
			? { state: 'CHANGES_REQUESTED', author: { login: 'sam' } }
			: { state: firstState, author: { login: 'Sam' } };
		const page = await client( [ review ] ).graphql();
		page.repository.pullRequest.latestOpinionatedReviews.pageInfo = {
			hasNextPage: ! cursor,
			endCursor: 'next',
		};
		return page;
	};
	await assert.rejects( section( github ), {
		message: 'Conflicting reviews across pages',
	} );
	firstState = 'CHANGES_REQUESTED';
	const summary = ( await section( github ) ).toLowerCase();
	assert.equal( summary.split( '`@sam`' ).length - 1, 1 );
} );

test( 'skip closed PRs, clear drafts and reject incomplete file data', async () => {
	const github = client();
	github.pr.changed_files = 2;
	await assert.rejects( section( github ), {
		message: 'Incomplete changed file list',
	} );
	github.pr.draft = true;
	assert.equal( await section( github ), '' );
	github.pr.state = 'closed';
	assert.equal( await section( github ), null );
} );

test( 'update the existing bot comment once, preserving other sections when approvals arrive', async () => {
	const sections = new Map( [
		[ 'build', 'Build' ],
		[ 'size', 'Size' ],
	] );
	const comment = {
		id: 42,
		user: { login: 'github-actions[bot]' },
		body: renderComment( sections ),
	};
	let edits = 0;
	const github = {
		paginate: async () => [ comment ],
		rest: {
			issues: {
				updateComment: async ( { body, comment_id: id } ) => {
					assert.equal( id, 42 );
					comment.body = body;
					edits++;
				},
			},
		},
	};
	for ( const body of [ 'Pending', 'Pending', '' ] ) {
		await writeSection( {
			github,
			context: { repo: {}, issue: { number: 1 } },
			id: 'owners',
			body,
		} );
		assert.equal(
			parseSections( comment.body ).get( 'owners' ) || '',
			body
		);
	}
	assert.deepEqual( parseSections( comment.body ), sections );
	assert.equal( edits, 2 );
} );

test( 'recover reviews and dismissals since the last successful poll, including after a long gap', async () => {
	const lastSuccess = '2026-12-23T09:00:00Z';
	const nodes = [
		{ submittedAt: '2026-12-23T11:59:00Z' },
		{ createdAt: '2026-12-23T09:15:00Z' },
		{ submittedAt: '2026-12-23T08:00:00Z' },
		{ submittedAt: '2026-12-23T11:58:00Z' },
	].map( ( event, i ) => ( {
		number: i + 1,
		isDraft: i === 3,
		timelineItems: { nodes: [ event ] },
	} ) );
	const github = {
		graphql: async () => ( {
			repository: { pullRequests: { nodes, pageInfo: {} } },
		} ),
	};
	const context = { eventName: 'schedule', payload: {}, repo: {} };
	github.rest = {
		actions: {
			listWorkflowRuns: async ( params ) => {
				assert.equal( params.event, 'schedule' );
				assert.equal( params.status, 'success' );
				assert.equal( params.branch, 'trunk' );
				assert.equal( params.workflow_id, 'code-owner-reviews.yml' );
				return {
					data: { workflow_runs: [ { created_at: lastSuccess } ] },
				};
			},
		},
	};
	assert.deepEqual( await selectPulls( { github, context } ), [ 1, 2 ] );
	github.rest.actions.listWorkflowRuns = async () => ( {
		data: { workflow_runs: [] },
	} );
	assert.deepEqual( await selectPulls( { github, context } ), [ 1, 2, 3 ] );
} );

test( 'a change to CODEOWNERS selects affected existing PRs, including renames and incomplete file lists', async () => {
	const context = { eventName: 'push', payload: { before: 'old' }, repo: {} };
	const github = {
		rest: {
			repos: {
				getContent: async () => ( {
					data: {
						content: Buffer.from(
							'/CODEOWNERS @woocommerce/other'
						).toString( 'base64' ),
					},
				} ),
			},
		},
		graphql: async () => ( {
			repository: {
				pullRequests: {
					pageInfo: {},
					nodes: [
						'CODEOWNERS',
						'unowned.txt',
						'another.txt',
						'renamed.txt',
					].map( ( path, i ) => ( {
						number: i + 1,
						files: {
							nodes: [
								{
									path,
									changeType:
										i === 3 ? 'RENAMED' : 'MODIFIED',
								},
							],
							pageInfo: { hasNextPage: i === 2 },
						},
					} ) ),
				},
			},
		} ),
	};
	assert.deepEqual( await selectPulls( { github, context } ), [ 1, 3, 4 ] );
} );

test( 'reopening refreshes the PR and moving off trunk clears the owner section', async () => {
	const github = client();
	const context = {
		eventName: 'pull_request_target',
		payload: { action: 'reopened', pull_request: { number: 123 } },
	};
	assert.deepEqual( await selectPulls( { github, context } ), [ 123 ] );
	github.pr.base.ref = 'release/11.0';
	context.payload.action = 'edited';
	assert.deepEqual( await selectPulls( { github, context } ), [ 123 ] );
	assert.equal( await section( github ), '' );
} );

test( 'a failed refresh fails the read step before the comment can be replaced', async () => {
	const github = client();
	github.rest.pulls.get = async () => {
		throw new Error( 'Service unavailable' );
	};
	await assert.rejects(
		getSection( {
			github,
			context: { repo: {} },
			number: 123,
		} ),
		{ message: 'Service unavailable' }
	);
} );

test( 'batch large selections without dropping or duplicating PRs', () => {
	for ( const count of [ 0, 1, 255, 256, 257, 513, 1024 ] ) {
		const numbers = Array.from( { length: count }, ( _, i ) => i + 1 );
		const batches = batchPulls( numbers ).map( ( batch ) =>
			JSON.parse( batch )
		);
		assert.ok( batches.length <= 256 );
		assert.ok(
			batches.every(
				( batch ) => batch.length > 0 && batch.length <= 256
			)
		);
		assert.deepEqual( batches.flat(), numbers );
	}
} );
