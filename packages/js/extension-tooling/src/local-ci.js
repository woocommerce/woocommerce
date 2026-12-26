const { execFileSync, spawn, spawnSync } = require( 'node:child_process' );
const { once } = require( 'node:events' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { parseArgs } = require( 'node:util' );
const yaml = require( 'js-yaml' );
const picomatch = require( 'picomatch' );

const reader = path.join( __dirname, '../bin/woo-config.sh' );
const jobRunner = path.join( __dirname, '../bin/local-ci-job.sh' );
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
	const manifest = `${ stubs }/composer.json`;
	if ( ! fs.existsSync( manifest ) ) {
		return true;
	}

	const { repositories = [] } = readJSON( manifest );
	return (
		repositories !== null &&
		typeof repositories === 'object' &&
		Object.values( repositories ).every(
			( repository ) =>
				repository?.type === 'composer' &&
				[
					'https://repo.packagist.org',
					'https://repo.packagist.org/',
				].includes( repository.url )
		)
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

async function changedCategories( baseRef ) {
	const filters = yaml.load(
		fs.readFileSync( '.github/paths-filter.yml', 'utf8' )
	);
	const matcher = ( category, optional = false ) => {
		const globs = filters[ category ];
		if ( optional && globs === undefined ) {
			return null;
		}
		if (
			! Array.isArray( globs ) ||
			globs.some( ( glob ) => typeof glob !== 'string' )
		) {
			throw new Error(
				`Expected a flat list of path globs for ${ category }.`
			);
		}
		return picomatch( globs, { dot: true } );
	};
	const matchers = Object.entries( {
		php: matcher( 'php' ),
		frontend: matcher( 'frontend', true ),
		docs: matcher( 'docs', true ),
		workflows: matcher( 'workflows' ),
		// Match qit-prepare.sh changed in the shared PR workflows.
		qit: picomatch(
			[
				'tests/{qit,e2e,fixtures,_support,_data,upgrade}/**',
				'tests/integration/fixtures.php',
				'bin/hooks/e2e-prepare.sh',
				'bin/configure_wp_env.sh',
				'.wp-env.test.json',
				'package.json',
				'pnpm-lock.yaml',
			],
			{ dot: true }
		),
	} );
	const changed = Object.fromEntries(
		matchers.map( ( [ category, matchPath ] ) => [
			category,
			! baseRef && category !== 'workflows' && matchPath !== null,
		] )
	);
	if ( ! baseRef ) {
		return changed;
	}

	const diff = spawn(
		'git',
		[ 'diff', '--name-only', '--no-renames', '-z', baseRef, 'HEAD', '--' ],
		{ stdio: [ 'ignore', 'pipe', 'inherit' ] }
	);
	const readPaths = async () => {
		let remainder = '';
		for await ( const chunk of diff.stdout.setEncoding( 'utf8' ) ) {
			const paths = ( remainder + chunk ).split( '\0' );
			remainder = paths.pop();
			for ( const [ category, matchPath ] of matchers ) {
				if ( matchPath && ! changed[ category ] ) {
					changed[ category ] = paths.some( ( filename ) =>
						matchPath( filename )
					);
				}
			}
		}
	};
	const [ [ status, signal ] ] = await Promise.all( [
		once( diff, 'close' ),
		readPaths(),
	] );
	if ( status !== 0 ) {
		throw new Error(
			`git diff exited with ${ signal ?? `status ${ status }` }.`
		);
	}
	return changed;
}

async function previousWordPress() {
	// Match plugin-phpunit.yml. Actions still requires the exact resolved label.
	try {
		const response = await fetch(
			'https://api.wordpress.org/core/stable-check/1.0/',
			{
				signal: AbortSignal.timeout( 5000 ),
			}
		);
		if ( ! response.ok ) {
			return '';
		}
		const releases = await response.json();
		const versions = Object.keys( releases ).filter( ( v ) =>
			/^\d+\.\d+(?:\.\d+)?$/.test( v )
		);
		const latest = versions.filter( ( v ) => releases[ v ] === 'latest' );
		if ( latest.length !== 1 ) {
			return '';
		}
		const [ major, minor ] = latest[ 0 ].split( '.' ).map( Number );
		const series = minor ? `${ major }.${ minor - 1 }` : `${ major - 1 }.9`;
		return (
			versions
				.filter( ( v ) => v === series || v.startsWith( series + '.' ) )
				.sort( ( a, b ) =>
					a.localeCompare( b, 'en', { numeric: true } )
				)
				.at( -1 ) ?? ''
		);
	} catch {
		// If the API is unreachable, leave just these legs to Actions.
		return '';
	}
}

async function unitLegs( legs ) {
	const previous = legs.some( ( leg ) => leg.wp === 'previous' )
		? await previousWordPress()
		: '';
	// Use the PR defaults regardless of the developer's shell.
	const matrix = execFileSync( 'bash', [ reader, '--phpunit-matrix' ], {
		encoding: 'utf8',
		env: {
			...process.env,
			SUITE: 'unit',
			SCHEDULED: 'false',
			REQUESTED_WP: '',
			REQUESTED_WC: '',
			REQUESTED_PHP: '',
			PREVIOUS_WP: previous,
		},
	} );
	return JSON.parse( matrix ).filter(
		( leg ) =>
			leg.wp &&
			leg.wc &&
			! leg.coverage &&
			leg.provision === 'install' &&
			Object.keys( leg.pluginVersions ).length === 0
	);
}

async function plan( args ) {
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

	const { php, frontend, docs, workflows, qit } =
		await changedCategories( baseRef );
	if ( workflows ) {
		return [];
	}

	const { slug, capabilities, phpLint, mainFile, phpunit } = JSON.parse(
		output( 'bash', [ reader ] )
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
		if (
			capabilities.phpunit &&
			fs.existsSync( mainFile ) &&
			fs.existsSync( 'bin/install.sh' )
		) {
			for ( const leg of await unitLegs( phpunit.legs ) ) {
				add( `PHP / ${ leg.label }`, 'phpunit', {
					phpVersion: leg.php,
					leg,
				} );
			}
		}
	}
	if ( qit && capabilities.qit && fs.existsSync( 'tests/qit/build.cjs' ) ) {
		add( 'QIT package / check', 'qit-package', { slug } );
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
	const needsPHP = [
		'php-lint',
		'php-isolated',
		'phpstan',
		'phpunit',
	].includes( type );
	const checkOnly = type === 'js' && args[ 1 ] === '--check-only';
	if (
		args.length !== ( needsPHP || checkOnly ? 2 : 1 ) ||
		( needsPHP && ! /^\d+\.\d+$/.test( phpVersion ) )
	) {
		throw new Error(
			'Usage: woo-extension-tooling local-ci-prepare <job type> [PHP major.minor | --check-only (js only)]'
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
		case 'phpunit':
			execute( 'bash', [ jobRunner, type, '--check' ] );
			break;
		case 'qit-package':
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
			const { packageManager } = readJSON( 'package.json' );
			const pnpm =
				typeof packageManager === 'string' &&
				packageManager.match(
					/^pnpm@(\d+\.\d+\.\d+(?:-[\w.-]+)?)(?:\+[\w.-]+)?$/
				)?.[ 1 ];
			if ( ! pnpm ) {
				throw new Error(
					'Pin a pnpm version in package.json for local CI.'
				);
			}
			checkVersion( 'Node.js', process.versions.node, node );
			checkVersion( 'pnpm', output( 'pnpm', [ '--version' ] ), pnpm );
			if ( type === 'qit-package' ) {
				execute( 'bash', [ jobRunner, type, '--check' ] );
			} else if ( ! checkOnly ) {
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

function qitCheckerCommit() {
	const refs = new Set();
	for ( const file of fs.globSync( '.github/workflows/*.{yml,yaml}' ) ) {
		const jobs = yaml.load( fs.readFileSync( file, 'utf8' ) )?.jobs ?? {};
		for ( const job of Object.values( jobs ) ) {
			const ref =
				/^woocommerce\/\.github\/\.github\/workflows\/plugin-pr-ci(?:-private-deps)?\.yml@(.+)$/.exec(
					job?.uses
				)?.[ 1 ];
			if ( ref ) {
				refs.add( ref );
			}
		}
	}
	const [ sha ] = refs;
	if ( refs.size !== 1 || ! /^[0-9a-f]{40}$/.test( sha ) ) {
		throw new Error(
			'Expected one pinned woocommerce/.github PR workflow commit in .github/workflows.'
		);
	}
	return sha;
}

function run( args ) {
	if ( args.length !== 1 ) {
		throw new Error(
			'Usage: woo-extension-tooling local-ci-run <planned command>'
		);
	}
	const { type, baseSHA, frontend, docs, jsTests, leg, slug } = JSON.parse(
		args[ 0 ]
	);
	switch ( type ) {
		case 'qit-package':
			execute( 'bash', [ jobRunner, type, slug, qitCheckerCommit() ] );
			break;
		case 'phpunit':
			execute( 'bash', [ jobRunner, type, JSON.stringify( leg ) ] );
			break;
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
