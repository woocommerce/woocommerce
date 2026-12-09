const { execFileSync, spawnSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { parseArgs } = require( 'node:util' );
const yaml = require( 'js-yaml' );
const picomatch = require( 'picomatch' );

const stubs = 'tools/php-stubs';
const phpStanVersion = '8.4';
const actionlintVersion = '1.7.12';
const typosVersion = '1.51.1';

function readJSON( filename ) {
	return JSON.parse( fs.readFileSync( filename, 'utf8' ) );
}

function output( program, args ) {
	return execFileSync( program, args, { encoding: 'utf8' } ).trim();
}

function usesPublicStubs() {
	// The public manifest uses Packagist. A custom Composer repository may need credentials.
	return (
		! fs.existsSync( `${ stubs }/composer.json` ) ||
		! readJSON( `${ stubs }/composer.json` ).repositories
	);
}

function verifyBase( ref ) {
	if (
		ref !== undefined &&
		! /^(?:[a-f0-9]{40}|[a-f0-9]{64})$/.test( ref )
	) {
		throw new Error(
			'Expected a full Git object ID for the local CI base.'
		);
	}
}

function changedCategories( baseRef ) {
	const filters = yaml.load(
		fs.readFileSync( '.github/paths-filter.yml', 'utf8' )
	);
	const paths = baseRef
		? execFileSync(
				'git',
				[
					'diff',
					'--name-only',
					'--no-renames',
					'-z',
					baseRef,
					'HEAD',
					'--',
				],
				{ encoding: 'utf8' }
			)
				.split( '\0' )
				.filter( Boolean )
		: [];
	const matches = ( category ) => {
		const globs = filters[ category ];
		if (
			! Array.isArray( globs ) ||
			globs.some( ( glob ) => typeof glob !== 'string' )
		) {
			throw new Error(
				`Expected a list of path globs for ${ category }.`
			);
		}
		const matchPath = picomatch( globs, { dot: true } );
		return ! baseRef || paths.some( ( filename ) => matchPath( filename ) );
	};
	const workflows = matches( 'workflows' );
	return {
		php: matches( 'php' ) || workflows,
		frontend: matches( 'frontend' ) || workflows,
		docs: matches( 'docs' ) || workflows,
		workflows,
	};
}

function plan( args ) {
	const { values } = parseArgs( {
		args,
		options: {
			'base-ref': { type: 'string' },
			'base-sha': { type: 'string' },
		},
	} );
	const baseRef = values[ 'base-ref' ];
	const baseSHA = values[ 'base-sha' ] ?? baseRef;
	verifyBase( baseRef );
	verifyBase( baseSHA );

	const { slug, capabilities, phpLint } = JSON.parse(
		output( 'bash', [ path.join( __dirname, '../bin/woo-config.sh' ) ] )
	);
	const { php, frontend, docs, workflows } = changedCategories( baseRef );
	const jobs = [];
	const add = ( name, type, options = {} ) =>
		jobs.push( {
			name: `CI / ${ name }`,
			project: slug,
			type,
			command: JSON.stringify( { type, ...options } ),
			path: '.',
			phpVersion: options.phpVersion,
		} );

	add( 'Spelling / Check for typos', 'spelling' );
	if ( php ) {
		for ( const phpVersion of phpLint.php ) {
			add( `PHP / Coding standards (PHP ${ phpVersion })`, 'php-lint', {
				phpVersion,
				baseSHA,
			} );
		}
		if ( capabilities.isolated ) {
			for ( const phpVersion of phpLint.isolatedPhp ) {
				add(
					`PHP / Isolated tests (PHP ${ phpVersion })`,
					'php-isolated',
					{ phpVersion }
				);
			}
		}
		if ( usesPublicStubs() ) {
			add( 'PHPStan / phpstan', 'phpstan', {
				phpVersion: phpStanVersion,
			} );
		}
	}
	const jsTests = frontend && capabilities.jsTests;
	const tests = readJSON( 'package.json' ).scripts?.[ 'test:js' ];
	// A receipt cannot supply the coverage report uploaded by the GitHub job.
	const coverage =
		jsTests && /(?:^|\s)--coverage(?:\s|=|$)/.test( tests ?? '' );
	if ( capabilities.js && ( frontend || docs ) && ! coverage ) {
		add( 'JS Linting / JavaScript', 'js', { frontend, docs, jsTests } );
	}
	if ( workflows ) {
		add( 'Workflow lint', 'workflow-lint' );
	}
	return jobs;
}

function checkVersion( executable, actual, expected ) {
	if ( ! expected || actual !== expected ) {
		throw new Error(
			`Expected ${ executable } ${ expected }, got ${ actual }.`
		);
	}
}

function run( args ) {
	if ( args.length !== 1 ) {
		throw new Error(
			'Usage: woo-extension-tooling local-ci-run <planned command>'
		);
	}
	const { type, phpVersion, baseSHA, frontend, docs, jsTests } = JSON.parse(
		args[ 0 ]
	);
	const env = { ...process.env, CI: 'true' };
	const exec = ( program, ...argv ) => {
		const { error, status, signal } = spawnSync( program, argv, {
			stdio: 'inherit',
			env,
		} );
		if ( error ) {
			throw error;
		}
		if ( status !== 0 ) {
			throw new Error(
				`${ program } exited with ${ signal ?? `status ${ status }` }.`
			);
		}
	};
	const install = [
		'install',
		'--prefer-dist',
		'--no-progress',
		'--no-interaction',
	];
	if ( [ 'php-lint', 'php-isolated', 'phpstan' ].includes( type ) ) {
		checkVersion(
			'PHP',
			output( 'php', [
				'-r',
				'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;',
			] ),
			phpVersion
		);
	}

	switch ( type ) {
		case 'php-lint':
			if ( ! baseSHA ) {
				throw new Error(
					'PHP coding standards require a planned base SHA.'
				);
			}
			verifyBase( baseSHA );
			exec(
				'composer',
				'validate',
				'--no-check-all',
				'--no-check-publish'
			);
			exec(
				'composer',
				...install,
				'--no-ansi',
				'--optimize-autoloader'
			);
			env.PATH = `${ path.resolve( 'vendor/bin' ) }${ path.delimiter }${ env.PATH }`;
			env.BASE_REF = baseSHA;
			exec( 'composer', 'check:php' );
			if ( fs.existsSync( 'bin/hooks/php-lint.sh' ) ) {
				exec( 'bash', 'bin/hooks/php-lint.sh' );
			}
			break;
		case 'php-isolated':
			exec(
				'composer',
				...install,
				'--no-ansi',
				'--optimize-autoloader'
			);
			exec( 'composer', 'run', 'test:php:isolated' );
			break;
		case 'phpstan': {
			if ( ! usesPublicStubs() ) {
				throw new Error(
					'This PHPStan job needs CI dependency access.'
				);
			}
			if ( fs.existsSync( `${ stubs }/composer.json` ) ) {
				exec(
					'composer',
					...install,
					'--no-scripts',
					`--working-dir=${ stubs }`
				);
			}
			exec( 'composer', ...install );
			const pins = `${ stubs }/vendor/woocommerce/php-stubs/check-pins.php`;
			if ( fs.existsSync( pins ) ) {
				exec( 'php', pins );
			}
			exec( 'composer', 'phpstan' );
			break;
		}
		case 'js': {
			const node = fs
				.readFileSync( '.nvmrc', 'utf8' )
				.trim()
				.replace( /^v/, '' );
			const pnpm = readJSON( 'package.json' ).packageManager?.match(
				/^pnpm@([^+]+)(?:\+.*)?$/
			)?.[ 1 ];
			checkVersion( 'Node.js', process.versions.node, node );
			checkVersion( 'pnpm', output( 'pnpm', [ '--version' ] ), pnpm );
			exec( 'pnpm', 'install', '--frozen-lockfile', '--ignore-scripts' );
			if ( frontend ) {
				exec( 'pnpm', 'run', 'check:js' );
			}
			if ( docs ) {
				exec( 'pnpm', 'run', 'lint:md:docs' );
			}
			if ( jsTests ) {
				exec( 'pnpm', 'run', 'test:js' );
			}
			break;
		}
		case 'spelling':
			checkVersion(
				'typos',
				output( 'typos', [ '--version' ] ).split( /\s+/ )[ 1 ],
				typosVersion
			);
			exec( 'typos', '.', '--config', './.github/typos.toml' );
			break;
		case 'workflow-lint':
			checkVersion(
				'actionlint',
				output( 'actionlint', [ '-version' ] ).split( /\s+/ )[ 0 ],
				actionlintVersion
			);
			exec( 'actionlint', '-shellcheck=', '-pyflakes=' );
			break;
		default:
			throw new Error( `Unknown local CI job type: ${ type }` );
	}
}

module.exports = { plan, run };
