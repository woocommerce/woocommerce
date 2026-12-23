const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const {
	parseRules,
	groupsFor,
	formatOwners,
	ownerSection,
	selectPulls,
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
		/Unsupported/
	);
} );

test( 'either co-owner covers a shared path but not other independently owned files', () => {
	const groups = groupsFor( rules, [ route, route ] );
	assert.match(
		formatOwners( groups, new Set() ),
		/`@woocommerce\/big-ocean` or `@woocommerce\/rubik`/
	);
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
	assert.match( await section( github ), /Pending code owner reviews/ );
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

test( 'skip closed PRs, clear drafts and reject incomplete file data', async () => {
	const github = client();
	github.pr.changed_files = 2;
	await assert.rejects( section( github ), /Incomplete/ );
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

test( 'pick up recent review submissions and dismissals, excluding drafts and older activity', async () => {
	const now = Date.parse( '2026-12-23T12:00:00Z' );
	const nodes = [
		{ submittedAt: '2026-12-23T11:59:00Z' },
		{ createdAt: '2026-12-23T11:58:00Z' },
		{ submittedAt: '2026-12-23T10:00:00Z' },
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
	assert.deepEqual( await selectPulls( { github, context, now } ), [ 1, 2 ] );
} );

test( 'a change to CODEOWNERS selects affected existing PRs, including incomplete file lists', async () => {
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
					nodes: [ 'CODEOWNERS', 'unowned.txt', 'another.txt' ].map(
						( path, i ) => ( {
							number: i + 1,
							files: {
								nodes: [ { path } ],
								pageInfo: { hasNextPage: i === 2 },
							},
						} )
					),
				},
			},
		} ),
	};
	assert.deepEqual( await selectPulls( { github, context } ), [ 1, 3 ] );
} );
