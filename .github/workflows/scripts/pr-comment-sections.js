/**
 * One bot comment per pull request, split into sections.
 *
 * Each workflow writes only its own section and keeps the others as they are.
 * Writers must share the `pr-comment-<number>` concurrency group with
 * `queue: max`, or two writers can read the same comment and the second write
 * drops the first one's section.
 */

const COMMENT_MARKER = '<!-- woocommerce-pr-comment -->';
const BOT_LOGIN = 'github-actions[bot]';

// Section IDs in render order.
const SECTIONS = [ 'build' ];

const SECTION_PATTERN =
	/<!-- pr-comment:section:([a-z-]+) -->\n([\s\S]*?)\n<!-- \/pr-comment:section:\1 -->/g;

/**
 * Reads the sections of a comment this module wrote.
 *
 * @param {string} body Comment body.
 * @return {Map<string, string>} Section bodies by section ID.
 */
const parseSections = ( body ) =>
	new Map(
		[ ...body.matchAll( SECTION_PATTERN ) ].map( ( [ , id, content ] ) => [
			id,
			content,
		] )
	);

/**
 * Renders the whole comment.
 *
 * Sections this revision does not know come last, so a workflow running from
 * an older branch never drops a section a newer one wrote.
 *
 * @param {Map<string, string>} sections Section bodies by section ID.
 * @return {string} Comment body, or an empty string when no section is left.
 */
const renderComment = ( sections ) => {
	const ids = [
		...SECTIONS.filter( ( id ) => sections.has( id ) ),
		...[ ...sections.keys() ].filter( ( id ) => ! SECTIONS.includes( id ) ),
	];

	if ( ids.length === 0 ) {
		return '';
	}

	const rendered = ids.map(
		( id ) =>
			`<!-- pr-comment:section:${ id } -->\n${ sections.get(
				id
			) }\n<!-- /pr-comment:section:${ id } -->`
	);

	return `${ COMMENT_MARKER }\n${ rendered.join( '\n\n' ) }\n`;
};

/**
 * Writes one section of the pull request comment.
 *
 * An empty body removes the section, and the comment goes once no section is
 * left.
 *
 * @param {Object} options
 * @param {Object} options.github  Octokit client from actions/github-script.
 * @param {Object} options.context Workflow context from actions/github-script.
 * @param {string} options.id      Section ID, one of SECTIONS.
 * @param {string} options.body    Section body in Markdown.
 */
async function writeSection( { github, context, id, body } ) {
	if ( ! SECTIONS.includes( id ) ) {
		throw new Error( `Unknown section "${ id }".` );
	}

	const issue = {
		owner: context.repo.owner,
		repo: context.repo.repo,
		issue_number: context.issue.number,
	};
	const comments = await github.paginate( github.rest.issues.listComments, {
		...issue,
		per_page: 100,
	} );
	const existing = comments.find(
		( comment ) =>
			comment.user?.login === BOT_LOGIN &&
			comment.body.startsWith( COMMENT_MARKER )
	);

	const sections = existing ? parseSections( existing.body ) : new Map();
	const content = body.trim();
	if ( content ) {
		sections.set( id, content );
	} else {
		sections.delete( id );
	}
	const next = renderComment( sections );

	if ( existing && ! next ) {
		await github.rest.issues.deleteComment( {
			...issue,
			comment_id: existing.id,
		} );
	} else if ( existing && next !== existing.body ) {
		await github.rest.issues.updateComment( {
			...issue,
			comment_id: existing.id,
			body: next,
		} );
	} else if ( ! existing && next ) {
		await github.rest.issues.createComment( { ...issue, body: next } );
	}
}

module.exports = {
	COMMENT_MARKER,
	SECTIONS,
	parseSections,
	renderComment,
	writeSection,
};
