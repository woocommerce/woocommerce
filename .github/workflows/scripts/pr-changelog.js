/* eslint-disable @typescript-eslint/no-require-imports -- Loaded as CommonJS by actions/github-script. */
const { globSync, readFileSync, writeFileSync } = require( 'node:fs' );
const { basename, dirname, join } = require( 'node:path' );

function selection( section, pattern, label ) {
	const choices = section.filter( ( line ) => /^-\s+\[x\] /i.test( line ) );
	const value = choices.length === 1 && choices[ 0 ].match( pattern );
	if ( ! value ) {
		throw new Error( `Select exactly one changelog ${ label }.` );
	}
	return value[ 1 ].toLowerCase();
}

function entryFromTemplate( body ) {
	const lines = body.split( /\r?\n/ ).map( ( line ) => line.trim() );
	const start = lines.indexOf( '### Changelog entry' );
	if ( start < 0 ) {
		return;
	}
	const end = lines.findIndex(
		( line, i ) => i > start && line.startsWith( '### ' )
	);
	const section = lines.slice( start + 1, end < 0 ? undefined : end );
	if (
		! section.some( ( line ) =>
			/^-\s+\[x\] Automatically create a changelog entry from the details below\.$/i.test(
				line
			)
		)
	) {
		return;
	}
	if (
		section.some( ( line ) =>
			/^-\s+\[x\] This Pull Request does not require a changelog/i.test(
				line
			)
		)
	) {
		throw new Error( 'Choose only one changelog option.' );
	}

	const significanceAt = section.indexOf( '#### Significance' );
	const typeAt = section.indexOf( '#### Type' );
	const messageAt = section.findIndex( ( line ) =>
		/^#### Message(?: <!--.*-->)?$/.test( line )
	);
	const commentAt = section.findIndex( ( line ) =>
		/^#### Comment(?: <!--.*-->)?$/.test( line )
	);
	if (
		significanceAt < 0 ||
		typeAt <= significanceAt ||
		messageAt <= typeAt
	) {
		throw new Error( 'Use the changelog fields from the PR template.' );
	}
	const significance = selection(
		section.slice( significanceAt + 1, typeAt ),
		/^-\s+\[x\] (patch|minor|major)$/i,
		'significance'
	);
	const type = selection(
		section.slice( typeAt + 1, messageAt ),
		/^-\s+\[x\] (fix|add|update|dev|tweak|performance|enhancement|security) - /i,
		'type'
	);

	function field( index ) {
		const close = section.indexOf( '</details>', index + 1 );
		if ( close < 0 ) {
			throw new Error(
				'Close the changelog details in the PR template.'
			);
		}
		const value = section
			.slice( index + 1, close )
			.filter( Boolean )
			.join( ' ' );
		if (
			value.length > 1000 ||
			/[\p{Cc}\p{Bidi_Control}\p{Zl}\p{Zp}]/u.test( value )
		) {
			throw new Error(
				'Use plain text up to 1,000 characters per changelog field.'
			);
		}
		return value;
	}

	const message = field( messageAt );
	const comment = commentAt < 0 ? '' : field( commentAt );
	if (
		Boolean( message ) === Boolean( comment ) ||
		( comment && significance !== 'patch' )
	) {
		throw new Error( 'Provide a message or, for a patch, a comment only.' );
	}
	const headers = `Significance: ${ significance }\nType: ${ type }\n`;
	return {
		type,
		text:
			headers +
			( comment ? `Comment: ${ comment }\n` : `\n${ message }\n` ),
	};
}

// The sparse checkout contains the package manifests from trunk. Admin and blocks share the plugin entry.
function missingEntries( files, number, type ) {
	const paths = [];
	const changes = files.flatMap( ( file ) =>
		[ file.filename, file.previous_filename ].filter( Boolean )
	);
	for ( const manifest of globSync( [
		'packages/{js,php}/*/composer.json',
		'{plugins,themes,tools}/*/composer.json',
	] ) ) {
		const project = dirname( manifest );
		const directory = project + '/changelog/';
		if (
			! changes.some(
				( path ) =>
					path.startsWith( project + '/' ) &&
					! path.startsWith( directory ) &&
					path !== project + '/changelog.txt'
			)
		) {
			continue;
		}
		if (
			files.some(
				( file ) =>
					file.status !== 'removed' &&
					file.filename.startsWith( directory )
			)
		) {
			continue;
		}
		const config = JSON.parse( readFileSync( manifest, 'utf8' ) );
		const dependency = 'automattic/jetpack-changelogger';
		if (
			! config.require?.[ dependency ] &&
			! config[ 'require-dev' ]?.[ dependency ]
		) {
			continue;
		}
		const settings = config.extra?.changelogger;
		if ( ! settings?.types?.[ type ] || settings[ 'changes-dir' ] ) {
			throw new Error( `Please add an entry manually for ${ project }.` );
		}
		paths.push( `${ directory }${ number }-auto` );
	}
	return paths;
}

// File additions can also replace files. Check the destination at the same commit used by the mutation.
async function checkDestination( github, repo, sha, path ) {
	const { repository } = await github.graphql(
		`query ($owner: String!, $repo: String!, $directory: String!) {
			repository(owner: $owner, name: $repo) {
				object(expression: $directory) { ... on Tree { entries { name } } }
			}
		}`,
		{ ...repo, directory: sha + ':' + dirname( path ) }
	);
	const entries = repository.object?.entries;
	if (
		! entries ||
		entries.some( ( file ) => file.name === basename( path ) )
	) {
		throw new Error(
			'Check the changelog directory and add this entry manually.'
		);
	}
}

function createPatch( paths, text ) {
	const lines = text.slice( 0, -1 ).split( '\n' );
	return paths
		.map( ( path ) =>
			[
				`diff --git a/${ path } b/${ path }`,
				'new file mode 100644',
				'--- /dev/null',
				`+++ b/${ path }`,
				`@@ -0,0 +1,${ lines.length } @@`,
				...lines.map( ( line ) => '+' + line ),
				'',
			].join( '\n' )
		)
		.join( '' );
}

module.exports = async ( {
	github,
	context,
	core,
	temp = process.env.RUNNER_TEMP,
} ) => {
	const { pull_request: event, repository } = context.payload;
	const { number, head, user } = event;
	if (
		! Number.isSafeInteger( number ) ||
		number < 1 ||
		! head.repo ||
		user.type !== 'User' ||
		user.login === 'woocommercebot'
	) {
		return;
	}
	const entry = entryFromTemplate( event.body || '' );
	if ( ! entry ) {
		return;
	}

	const request = { ...context.repo, pull_number: number };
	const files = await github.paginate( github.rest.pulls.listFiles, {
		...request,
		per_page: 100,
	} );
	const paths = missingEntries( files, number, entry.type );
	const local = head.repo.id === repository.id;
	if ( local && paths.length ) {
		if (
			head.ref === repository.default_branch ||
			/^(release|refs)\//i.test( head.ref ) ||
			! /^[\w.-]+(?:\/[\w.-]+)*$/.test( head.ref )
		) {
			throw new Error(
				'Please add the changelog manually on this branch.'
			);
		}
		const { data: author } =
			await github.rest.repos.getCollaboratorPermissionLevel( {
				...context.repo,
				username: user.login,
			} );
		const { data: branch } = await github.rest.repos.getBranch( {
			...context.repo,
			branch: head.ref,
		} );
		if (
			! [ 'write', 'admin' ].includes( author.permission ) ||
			branch.protected !== false ||
			branch.name !== head.ref ||
			branch.commit.sha !== head.sha
		) {
			throw new Error(
				'Cannot add entries to this branch. Check the current branch and permissions.'
			);
		}
		for ( const path of paths ) {
			await checkDestination( github, context.repo, head.sha, path );
		}
	}

	const { data: pr } = await github.rest.pulls.get( request );
	if (
		pr.state !== 'open' ||
		pr.base.ref !== 'trunk' ||
		pr.base.repo.id !== repository.id ||
		pr.head.repo?.id !== head.repo.id ||
		pr.head.ref !== head.ref ||
		pr.head.sha !== head.sha ||
		pr.base.sha !== event.base.sha ||
		pr.body !== event.body ||
		pr.user.id !== user.id
	) {
		core.info( 'The pull request changed. Skipping this run.' );
		return;
	}
	if ( files.length !== pr.changed_files ) {
		throw new Error(
			'Could not read all changed files. Please add changelog entries manually.'
		);
	}

	if ( ! paths.length ) {
		core.info( 'No missing changelog entries.' );
		return;
	}

	if ( ! local ) {
		writeFileSync(
			join( temp, 'changelog.patch' ),
			createPatch( paths, entry.text )
		);
		core.setOutput( 'patch', 'true' );
		await core.summary
			.addRaw(
				'Download and unzip the changelog artifact. Run `git apply changelog.patch` from your branch, then review, commit and push the entries.'
			)
			.write();
		return;
	}

	const contents = Buffer.from( entry.text ).toString( 'base64' );
	await github.graphql(
		`mutation ($input: CreateCommitOnBranchInput!) {
			createCommitOnBranch(input: $input) { commit { oid } }
		}`,
		{
			input: {
				branch: {
					repositoryNameWithOwner: repository.full_name,
					branchName: head.ref,
				},
				expectedHeadOid: head.sha,
				message: {
					headline: 'Add changelog entries from the pull request',
				},
				fileChanges: {
					additions: paths.map( ( path ) => ( { path, contents } ) ),
				},
			},
		}
	);
};
