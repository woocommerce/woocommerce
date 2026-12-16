const { execFileSync, spawnSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { parseArgs } = require( 'node:util' );
const yaml = require( 'js-yaml' );
const picomatch = require( 'picomatch' );

const stubs = 'tools/php-stubs';
const phpStanVersion = '8.4';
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
	const matches = ( category, optional = false ) => {
		const globs = filters[ category ];
		if ( optional && globs === undefined ) {
			return false;
		}
		if (
			! Array.isArray( globs ) ||
			globs.some( ( glob ) => typeof glob !== 'string' )
		) {
			throw new Error(
				`Expected a flat list of path globs for ${ category }.`
			);
		}
		const matchPath = picomatch( globs, { dot: true } );
		return ! baseRef || paths.some( ( filename ) => matchPath( filename ) );
	};
	return {
		php: matches( 'php' ),
		frontend: matches( 'frontend', true ),
		docs: matches( 'docs', true ),
		workflows: matches( 'workflows' ) && Boolean( baseRef ),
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

	const { php, frontend, docs, workflows } = changedCategories( baseRef );
	if ( workflows ) {
		return [];
	}

	const { slug, capabilities, phpLint } = JSON.parse(
		output( 'bash', [ path.join( __dirname, '../bin/woo-config.sh' ) ] )
	);
	const jobs = [];
	const add = ( name, type, { phpVersion, ...options } = {} ) =>
		jobs.push( {
			name: `CI / ${ name }`,
			project: slug,
			type,
			command: JSON.stringify( { type, ...options } ),
			path: '.',
			phpVersion,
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
	const coverageFree =
		! jsTests ||
		readJSON( 'package.json' ).config?.wooLocalCi?.jsCoverage === false;
	if ( capabilities.js && ( frontend || docs ) && coverageFree ) {
		add( 'JS Linting / JavaScript', 'js', { frontend, docs, jsTests } );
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

function execute( program, args, overrides = {} ) {
	const { error, status, signal } = spawnSync( program, args, {
		stdio: 'inherit',
		env: { ...process.env, CI: 'true', ...overrides },
	} );
	if ( error ) {
		throw error;
	}
	if ( status !== 0 ) {
		throw new Error(
			`${ program } exited with ${ signal ?? `status ${ status }` }.`
		);
	}
}

function prepare( args ) {
	const [ type, phpVersion ] = args;
	const needsPHP = [ 'php-lint', 'php-isolated', 'phpstan' ].includes( type );
	const checkOnly = type === 'js' && args[ 1 ] === '--check-only';
	if ( args.length !== ( needsPHP || checkOnly ? 2 : 1 ) ) {
		throw new Error(
			'Usage: woo-extension-tooling local-ci-prepare <job type> [PHP version | --check-only]'
		);
	}
	if (
		type === 'php-lint' &&
		output( 'git', [ 'rev-parse', '--is-shallow-repository' ] ) === 'true'
	) {
		throw new Error(
			'PHP coding standards require a full Git checkout with the PR base and any lint baseline commits.'
		);
	}
	const install = [
		'install',
		'--prefer-dist',
		'--no-progress',
		'--no-interaction',
	];
	if ( needsPHP ) {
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
		case 'php-isolated':
			execute( 'composer', [
				...install,
				'--no-ansi',
				'--optimize-autoloader',
			] );
			break;
		case 'phpstan': {
			if ( ! usesPublicStubs() ) {
				throw new Error(
					'This PHPStan job needs CI dependency access.'
				);
			}
			if ( fs.existsSync( `${ stubs }/composer.json` ) ) {
				execute( 'composer', [
					...install,
					'--no-scripts',
					`--working-dir=${ stubs }`,
				] );
			}
			execute( 'composer', install );
			break;
		}
		case 'js': {
			const node = fs
				.readFileSync( '.nvmrc', 'utf8' )
				.trim()
				.replace( /^v/, '' );
			if ( ! /^\d+\.\d+\.\d+(?:[-+]|$)/.test( node ) ) {
				throw new Error(
					'Pin a full Node.js version in .nvmrc for local CI.'
				);
			}
			const pnpm = readJSON( 'package.json' ).packageManager?.match(
				/^pnpm@([^+]+)(?:\+.*)?$/
			)?.[ 1 ];
			checkVersion( 'Node.js', process.versions.node, node );
			checkVersion( 'pnpm', output( 'pnpm', [ '--version' ] ), pnpm );
			if ( ! checkOnly ) {
				execute( 'pnpm', [
					'install',
					'--frozen-lockfile',
					'--ignore-scripts',
				] );
			}
			break;
		}
		case 'spelling':
			checkVersion(
				'typos',
				output( 'typos', [ '--version' ] ).split( /\s+/ )[ 1 ],
				typosVersion
			);
			break;
		default:
			throw new Error( `Unknown local CI job type: ${ type }` );
	}
}

function run( args ) {
	if ( args.length !== 1 ) {
		throw new Error(
			'Usage: woo-extension-tooling local-ci-run <planned command>'
		);
	}
	const { type, baseSHA, frontend, docs, jsTests } = JSON.parse( args[ 0 ] );
	switch ( type ) {
		case 'php-lint': {
			if ( ! baseSHA ) {
				throw new Error(
					'PHP coding standards require a planned base SHA.'
				);
			}
			verifyBase( baseSHA );
			execute( 'composer', [
				'validate',
				'--no-check-all',
				'--no-check-publish',
			] );
			const env = {
				PATH: `${ path.resolve( 'vendor/bin' ) }${ path.delimiter }${ process.env.PATH }`,
				BASE_REF: baseSHA,
			};
			execute( 'composer', [ 'check:php' ], env );
			if ( fs.existsSync( 'bin/hooks/php-lint.sh' ) ) {
				execute( 'bash', [ 'bin/hooks/php-lint.sh' ], env );
			}
			break;
		}
		case 'php-isolated':
			execute( 'composer', [ 'run', 'test:php:isolated' ] );
			break;
		case 'phpstan': {
			const pins = `${ stubs }/vendor/woocommerce/php-stubs/check-pins.php`;
			if ( fs.existsSync( pins ) ) {
				execute( 'php', [ pins ] );
			}
			execute( 'composer', [ 'phpstan' ] );
			break;
		}
		case 'js':
			if ( frontend ) {
				execute( 'pnpm', [ 'run', 'check:js' ] );
			}
			if ( docs ) {
				execute( 'pnpm', [ 'run', 'lint:md:docs' ] );
			}
			if ( jsTests ) {
				execute( 'pnpm', [ 'run', 'test:js' ] );
			}
			break;
		case 'spelling':
			execute( 'typos', [ '.', '--config', './.github/typos.toml' ] );
			break;
		default:
			throw new Error( `Unknown local CI job type: ${ type }` );
	}
}

module.exports = { plan, prepare, run };
