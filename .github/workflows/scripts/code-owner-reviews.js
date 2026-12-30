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

// A comment after an approval does not revoke it. Read GitHub's latest
// opinionated review for each reviewer, checking the head on every page.
async function latestReviews( github, repo, number, head ) {
	const reviews = new Map();
	let cursor = null;
	do {
		const { repository } = await github.graphql(
			`query( $owner: String!, $repo: String!, $number: Int!, $cursor: String ) {
				repository(owner: $owner, name: $repo) {
					pullRequest(number: $number) {
						headRefOid
						latestOpinionatedReviews(first: 100, after: $cursor) {
							nodes { state author { login } }
							pageInfo { hasNextPage endCursor }
						}
					}
				}
			}`,
			{ ...repo, number, cursor }
		);
		const { headRefOid, latestOpinionatedReviews: page } =
			repository.pullRequest;
		if (
			headRefOid !== head ||
			( page.pageInfo.hasNextPage && ! page.pageInfo.endCursor )
		) {
			throw new Error( 'Incomplete or outdated review data' );
		}
		// A reviewer may have changed their decision between page reads.
		// Don't publish an approval and a change request for the same person.
		for ( const review of page.nodes ) {
			const login = review.author?.login.toLowerCase();
			if ( ! login ) {
				continue;
			}
			const previous = reviews.get( login );
			if ( previous && previous.state !== review.state ) {
				throw new Error( 'Conflicting reviews across pages' );
			}
			reviews.set( login, review );
		}
		cursor = page.pageInfo.hasNextPage ? page.pageInfo.endCursor : null;
	} while ( cursor );
	return [ ...reviews.values() ];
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
	// REST caps listFiles at 3,000 files. A retry cannot recover the rest.
	if ( pr.changed_files > 3000 ) {
		return 'This PR changes more than 3,000 files. Check GitHub’s merge requirements for pending reviews.';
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

	const reviews = await latestReviews( github, repo, number, pr.head.sha );
	const approved = new Set(
		reviews
			.filter( ( r ) => r.state === 'APPROVED' )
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
	const changes = reviews
		.filter( ( r ) => r.state === 'CHANGES_REQUESTED' )
		.map( ( r ) => r.author.login );
	return formatOwners( groups, approvedTeams, changes );
}

function getSection( { github, context, number } ) {
	// Fail before the write step on incomplete data. Keep the last good comment.
	const rules = parseRules( readFileSync( 'CODEOWNERS', 'utf8' ) );
	return ownerSection( github, context.repo, number, rules );
}

// Each caller matrix entry is a string input to one reusable workflow.
// Only that workflow expands its slice into jobs with per-PR comment locks.
function batchPulls( numbers ) {
	const limit = 256;
	const batches = [];
	for ( let i = 0; i < numbers.length; i += limit ) {
		batches.push( JSON.stringify( numbers.slice( i, i + limit ) ) );
	}
	if ( batches.length > limit ) {
		throw new Error( 'Too many pull requests for the workflow matrices' );
	}
	return batches;
}

async function lastPoll( github, repo ) {
	const { data } = await github.rest.actions.listWorkflowRuns( {
		...repo,
		workflow_id: 'code-owner-reviews.yml',
		branch: 'trunk',
		event: 'schedule',
		status: 'success',
		per_page: 1,
	} );
	const previous = data.workflow_runs[ 0 ];
	// Use the start of the last complete pass, including its processing time.
	// Allow for indexing delay. Without history, check all open review activity.
	return previous ? Date.parse( previous.created_at ) - 5 * 60 * 1000 : 0;
}

async function selectPulls( { github, context } ) {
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

	const cutoff = changedRules ? null : await lastPoll( github, context.repo );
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
							files(first: 100) @include(if: $rules) { nodes { path changeType } pageInfo { hasNextPage } }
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
					// GraphQL omits previous_filename. Let the REST reader check both paths.
					pr.files.nodes.some(
						( file ) => file.changeType === 'RENAMED'
					) ||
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
	batchPulls,
	selectPulls,
};
