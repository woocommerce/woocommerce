const { readFileSync } = require( 'node:fs' );

// Core uses root-relative paths, directory prefixes, and single-segment
// wildcards. Reject new syntax instead of silently giving incorrect advice.
function parseRules( source ) {
	return source
		.split( /\r?\n/ )
		.flatMap( ( line ) => {
			const entry = line.split( '#' )[ 0 ].trim();
			if ( ! entry ) {
				return [];
			}
			const [ path, ...owners ] = entry.split( /\s+/ );
			if (
				! /^\/[a-zA-Z0-9_.*\/-]+$/.test( path ) ||
				path.includes( '**' ) ||
				! owners.length ||
				! owners.every( ( owner ) =>
					/^@woocommerce\/[a-z0-9-]+$/.test( owner )
				)
			) {
				throw new Error( 'Unsupported CODEOWNERS entry: ' + entry );
			}

			const pattern = path
				.slice( 1 )
				.replaceAll( '.', '\\.' )
				.replaceAll( '*', '[^/]*' );
			return [
				{
					match: new RegExp(
						'^' +
							pattern +
							( path.endsWith( '/' ) ? '' : '(?:/|$)' )
					),
					teams: owners
						.map( ( owner ) => owner.split( '/' )[ 1 ] )
						.sort(),
				},
			];
		} )
		.reverse();
}

function groupsFor( rules, paths ) {
	const groups = new Map();
	for ( const path of paths ) {
		const rule = rules.find( ( { match } ) => match.test( path ) );
		if ( rule ) {
			groups.set( rule.teams.join( ',' ), rule.teams );
		}
	}
	// If another file requires A, approval from A also covers "A or B".
	return [ ...groups.values() ].filter(
		( teams ) =>
			! [ ...groups.values() ].some(
				( other ) =>
					other.length < teams.length &&
					other.every( ( t ) => teams.includes( t ) )
			)
	);
}

function formatOwners( groups, approvedTeams, changes = [] ) {
	const pending = groups.filter(
		( teams ) => ! teams.some( ( team ) => approvedTeams.has( team ) )
	);
	// No mentions. Rendering the status must not send a review request.
	const lines = pending
		.map( ( teams ) =>
			teams
				.map( ( team ) => '`@woocommerce/' + team + '`' )
				.join( ' or ' )
		)
		.sort();
	const summary = lines.length
		? [
				'**Pending code owner reviews**',
				...lines.map( ( line ) => '- ' + line ),
			].join( '\n' )
		: '';
	// A second approval does not clear a review requesting changes.
	const requests = changes.length
		? '**Changes requested by** ' +
			changes
				.sort()
				.map( ( login ) => '`@' + login + '`' )
				.join( ', ' )
		: '';
	return [ summary, requests ].filter( Boolean ).join( '\n\n' );
}

async function ownerSection( github, repo, number, rules ) {
	const params = { ...repo, pull_number: number, per_page: 100 };
	const { data: pr } = await github.rest.pulls.get( {
		...repo,
		pull_number: number,
	} );
	if ( pr.state !== 'open' ) {
		return null;
	}
	if ( pr.draft || pr.base.ref !== 'trunk' ) {
		return '';
	}
	const files = await github.paginate( github.rest.pulls.listFiles, params );
	if ( files.length !== pr.changed_files ) {
		throw new Error( 'Incomplete changed file list' );
	}
	const groups = groupsFor(
		rules,
		files.flatMap( ( file ) =>
			file.previous_filename
				? [ file.previous_filename, file.filename ]
				: [ file.filename ]
		)
	);
	if ( ! groups.length ) {
		return '';
	}

	// Comments after an approval do not revoke it. Dismissals and requests
	// for changes do. Read GitHub's current opinionated reviews for each user.
	const { repository } = await github.graphql(
		`query( $owner: String!, $repo: String!, $number: Int! ) {
			repository(owner: $owner, name: $repo) {
				pullRequest(number: $number) {
					headRefOid
					latestOpinionatedReviews(first: 100) {
						nodes { state author { login } }
						pageInfo { hasNextPage }
					}
				}
			}
		}`,
		{ ...repo, number }
	);
	const reviews = repository.pullRequest.latestOpinionatedReviews;
	if (
		reviews.pageInfo.hasNextPage ||
		repository.pullRequest.headRefOid !== pr.head.sha
	) {
		throw new Error( 'Incomplete or outdated review data' );
	}
	const approved = new Set(
		reviews.nodes
			.filter( ( r ) => r.state === 'APPROVED' && r.author )
			.map( ( r ) => r.author.login.toLowerCase() )
	);
	const approvedTeams = new Set();
	if ( approved.size ) {
		for ( const team of new Set( groups.flat() ) ) {
			const members = await github.paginate(
				github.rest.teams.listMembersInOrg,
				{
					org: repo.owner,
					team_slug: team,
					per_page: 100,
				}
			);
			if (
				members.some( ( member ) =>
					approved.has( member.login.toLowerCase() )
				)
			) {
				approvedTeams.add( team );
			}
		}
	}
	const changes = reviews.nodes
		.filter( ( r ) => r.state === 'CHANGES_REQUESTED' && r.author )
		.map( ( r ) => r.author.login );
	return formatOwners( groups, approvedTeams, changes );
}

async function getSection( { github, context, number, core } ) {
	try {
		const rules = parseRules( readFileSync( 'CODEOWNERS', 'utf8' ) );
		return await ownerSection( github, context.repo, number, rules );
	} catch ( error ) {
		core.warning( error.message );
		return '**Code owner reviews:** Unable to refresh. Check the merge requirements below.';
	}
}

async function selectPulls( { github, context, now = Date.now() } ) {
	if ( context.payload.pull_request ) {
		return [ context.payload.pull_request.number ];
	}
	if ( context.eventName === 'workflow_dispatch' ) {
		const number = Number( context.payload.inputs.number );
		if ( ! Number.isSafeInteger( number ) || number < 1 ) {
			throw new Error( 'Invalid pull request number' );
		}
		return [ number ];
	}
	const changedRules = context.eventName === 'push';
	let before, after;
	if ( changedRules ) {
		const { data } = await github.rest.repos.getContent( {
			...context.repo,
			path: 'CODEOWNERS',
			ref: context.payload.before,
		} );
		before = parseRules( Buffer.from( data.content, 'base64' ).toString() );
		after = parseRules( readFileSync( 'CODEOWNERS', 'utf8' ) );
	}

	// Overlap polling windows to tolerate delayed schedules. writeSection
	// only edits when the content changed. Never fan out to every open PR
	// just because an unrelated rule changed.
	const cutoff = now - 45 * 60 * 1000;
	const numbers = [];
	let cursor = null;
	do {
		const { repository } = await github.graphql(
			`query( $owner: String!, $repo: String!, $cursor: String, $rules: Boolean! ) {
				repository(owner: $owner, name: $repo) {
					pullRequests(first: 50, after: $cursor, states: OPEN, baseRefName: "trunk",
						orderBy: {field: UPDATED_AT, direction: DESC}) {
						pageInfo { hasNextPage endCursor }
						nodes {
							number isDraft updatedAt
							files(first: 100) @include(if: $rules) { nodes { path } pageInfo { hasNextPage } }
							timelineItems(last: 1, itemTypes: [PULL_REQUEST_REVIEW, REVIEW_DISMISSED_EVENT]) @skip(if: $rules) {
								nodes {
									... on PullRequestReview { submittedAt }
									... on ReviewDismissedEvent { createdAt }
								}
							}
						}
					}
				}
			}`,
			{ ...context.repo, cursor, rules: changedRules }
		);
		const { nodes, pageInfo } = repository.pullRequests;
		for ( const pr of nodes ) {
			if ( pr.isDraft ) {
				continue;
			}
			if ( changedRules ) {
				const paths = pr.files.nodes.map( ( file ) => file.path );
				const key = ( rules ) =>
					JSON.stringify( groupsFor( rules, paths ) );
				if (
					pr.files.pageInfo.hasNextPage ||
					key( before ) !== key( after )
				) {
					numbers.push( pr.number );
				}
			} else {
				const review = pr.timelineItems.nodes[ 0 ];
				if (
					Date.parse( review?.submittedAt || review?.createdAt ) >=
					cutoff
				) {
					numbers.push( pr.number );
				}
			}
		}
		if (
			! changedRules &&
			Date.parse( nodes.at( -1 )?.updatedAt ) < cutoff
		) {
			break;
		}
		cursor = pageInfo.hasNextPage ? pageInfo.endCursor : null;
	} while ( cursor );
	return [ ...new Set( numbers ) ];
}

module.exports = {
	parseRules,
	groupsFor,
	formatOwners,
	ownerSection,
	getSection,
	selectPulls,
};
