const assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const { test } = require( 'node:test' );
const yaml = require( 'js-yaml' );
const picomatch = require( 'picomatch' );
const jsReceiptCases = require( './fixtures/local-ci-js-receipts.json' );
const routingCases = require( './fixtures/local-ci-routing.json' );

const cli = path.join( __dirname, '../bin/woo-extension-tooling.js' );
const spelling = 'CI / Spelling / Check for typos';
const js = 'CI / JS Linting / JavaScript';
const phpstan = 'CI / PHPStan / phpstan';
const lint = ( version ) => `CI / PHP / Coding standards (PHP ${ version })`;
const isolated = ( version ) => `CI / PHP / Isolated tests (PHP ${ version })`;

function command( directory, executable, args, env = {} ) {
	const result = spawnSync( executable, args, {
		cwd: directory,
		env: { ...process.env, ...env },
		encoding: 'utf8',
	} );
	assert.ifError( result.error );
	return result;
}

function git( directory, ...args ) {
	const result = command( directory, 'git', args );
	assert.equal( result.status, 0, result.stderr );
	return result.stdout.trim();
}

function write( directory, filename, content ) {
	const target = path.join( directory, filename );
	fs.mkdirSync( path.dirname( target ), { recursive: true } );
	fs.writeFileSync( target, content );
}

function commit( directory ) {
	git( directory, 'add', '--all' );
	git(
		directory,
		'-c',
		'core.hooksPath=/dev/null',
		'-c',
		'commit.gpgsign=false',
		'commit',
		'-qm',
		'Fixture'
	);
	return git( directory, 'rev-parse', 'HEAD' );
}

function plugin( context, { capabilities, phpLint, jsCoverage } = {} ) {
	const directory = fs.mkdtempSync(
		path.join( os.tmpdir(), 'woo-local-ci-' )
	);
	context.after( () =>
		fs.rmSync( directory, { recursive: true, force: true } )
	);
	git( directory, 'init', '-q' );
	git( directory, 'config', 'user.name', 'Test' );
	git( directory, 'config', 'user.email', 'test@example.com' );
	write(
		directory,
		'package.json',
		JSON.stringify( {
			name: 'example-plugin',
			version: '1.0.0',
			packageManager: 'pnpm@10.33.0',
			scripts: {
				'check:js': 'lint',
				'lint:md:docs': 'lint-md',
				'test:js': 'vitest',
			},
			config: {
				woo: { capabilities, phpLint },
				wooLocalCi: { jsCoverage },
			},
		} )
	);
	write( directory, '.nvmrc', `${ process.versions.node }\n` );
	write(
		directory,
		'.github/paths-filter.yml',
		[
			'php:',
			"  - '**/*.php'",
			'frontend:',
			"  - '**/*.{js,ts,css}'",
			'docs:',
			"  - '**/*.md'",
			'workflows:',
			"  - '.github/**'",
		].join( '\n' )
	);
	write( directory, '.github/typos.toml', '' );
	return { directory, base: commit( directory ) };
}

function plan( directory, base ) {
	const args = base ? [ '--base-ref', base ] : [];
	const result = command( directory, process.execPath, [
		cli,
		'local-ci-plan',
		...args,
	] );
	assert.equal( result.status, 0, result.stderr );
	return JSON.parse( result.stdout );
}

test( 'selects the same job contexts as the shared PR workflow', ( context ) => {
	const { directory, base } = plugin( context, {
		capabilities: { jsTests: true, isolated: true },
		phpLint: { php: [ '7.4', '8.3' ], isolatedPhp: [ '7.4', '8.4' ] },
		jsCoverage: false,
	} );
	write( directory, 'docs/README.md', 'text' );
	const docs = commit( directory );
	assert.deepEqual(
		plan( directory, base ).map( ( job ) => job.name ),
		[ spelling, js ]
	);

	write( directory, 'font.css', 'text' );
	commit( directory );
	assert.deepEqual(
		plan( directory, docs ).map( ( job ) => job.name ),
		[ spelling, js ]
	);
	assert.notEqual(
		plan( directory, docs )[ 1 ].command,
		plan( directory, base )[ 1 ].command
	);

	write( directory, 'plugin.php', '<?php\n' );
	const code = commit( directory );
	const jobs = plan( directory, base );
	assert.deepEqual(
		jobs.map( ( job ) => job.name ),
		[
			spelling,
			lint( '7.4' ),
			lint( '8.3' ),
			isolated( '7.4' ),
			isolated( '8.4' ),
			phpstan,
			js,
		]
	);
	assert.equal( jobs[ 1 ].type, 'php-lint' );
	assert.equal( jobs[ 1 ].phpVersion, '7.4' );
	assert.equal( jobs[ 3 ].type, 'php-isolated' );
	assert.equal( jobs[ 3 ].phpVersion, '7.4' );
	assert.equal( jobs[ 5 ].phpVersion, '8.4' );

	write( directory, '.github/workflows/test.yml', 'name: Test\n' );
	commit( directory );
	assert.deepEqual( plan( directory, code ), [] );
	assert.deepEqual(
		plan( directory ).map( ( job ) => job.name ),
		jobs.map( ( job ) => job.name )
	);
} );

const swwRepos = process.env.SWW_CI_REPOS_DIR;

for ( const { plugin: slug, file, php, frontend } of routingCases ) {
	test( `plans the owning checks for ${ slug } changes to ${ file }`, ( context ) => {
		const { directory } = plugin( context, {
			capabilities: { jsTests: true, isolated: true },
			jsCoverage: false,
		} );
		let filters = {
			php: [ php || '**/*.php' ],
			...( frontend && { frontend: [ frontend ] } ),
			docs: [ '**/*.md' ],
			workflows: [ '.github/**' ],
		};
		if ( swwRepos ) {
			const readFilter = ( name ) =>
				yaml.load(
					fs.readFileSync(
						path.join(
							swwRepos,
							`woocommerce-${ slug }`,
							'.github',
							name
						),
						'utf8'
					)
				);
			filters = readFilter( 'paths-filter.yml' );
			const { product } = readFilter( 'product-filter.yml' );
			assert.equal(
				product.every( ( glob ) =>
					picomatch( glob, { dot: true } )( 'README.md' )
				),
				false,
				'A docs-only change skips the product build'
			);
		}
		write(
			directory,
			'.github/paths-filter.yml',
			JSON.stringify( filters )
		);
		let base = commit( directory );
		const expected = [ spelling ];
		if ( php ) {
			expected.push( lint( '8.4' ), isolated( '8.4' ), phpstan );
		}
		if ( frontend ) {
			expected.push( js );
		}
		const assertPlan = ( change, paths = [ file ] ) => {
			// GitHub's paths-filter matches any flat category glob and receives
			// a rename as one removed path and one added path.
			for ( const [ category, glob ] of Object.entries( {
				php,
				frontend,
			} ) ) {
				assert.equal(
					( filters[ category ] ?? [] ).some( ( pattern ) => {
						const matchPath = picomatch( pattern, { dot: true } );
						return paths.some( ( filename ) =>
							matchPath( filename )
						);
					} ),
					Boolean( glob ),
					`${ change } selects ${ category } in GitHub Actions`
				);
			}
			const head = commit( directory );
			const jobs = plan( directory, base );
			assert.deepEqual(
				jobs.map( ( job ) => job.name ),
				expected,
				change
			);
			if ( frontend ) {
				assert.equal(
					JSON.parse( jobs.at( -1 ).command ).jsTests,
					true
				);
			}
			base = head;
		};

		write( directory, file, 'original content' );
		assertPlan( 'add' );
		write( directory, file, 'edited content' );
		assertPlan( 'edit' );
		git( directory, 'mv', file, 'renamed.txt' );
		assertPlan( 'rename away', [ file, 'renamed.txt' ] );
		git( directory, 'mv', 'renamed.txt', file );
		assertPlan( 'rename into place', [ 'renamed.txt', file ] );
		fs.unlinkSync( path.join( directory, file ) );
		assertPlan( 'delete' );
	} );
}

test( 'gates private stubs and disabled suites while keeping ordinary PHP matches', ( context ) => {
	const { directory, base } = plugin( context, {
		capabilities: { js: false },
	} );
	write(
		directory,
		'tools/php-stubs/composer.json',
		JSON.stringify( {
			repositories: [
				{
					type: 'vcs',
					url: 'https://github.com/woocommerce/all-plugins',
				},
			],
		} )
	);
	write( directory, 'plugin.php', '<?php\n' );
	commit( directory );
	assert.deepEqual(
		plan( directory, base ).map( ( job ) => job.name ),
		[ spelling, lint( '8.4' ) ]
	);
} );

test( 'plans PHP jobs without frontend or docs filters', ( context ) => {
	const { directory } = plugin( context, { capabilities: { js: false } } );
	write(
		directory,
		'.github/paths-filter.yml',
		'php: ["**/*.php"]\nworkflows: [".github/**"]\n'
	);
	const base = commit( directory );
	write( directory, 'plugin.php', '<?php\n' );
	const code = commit( directory );
	assert.deepEqual(
		plan( directory, base ).map( ( job ) => job.name ),
		[ spelling, lint( '8.4' ), phpstan ]
	);

	write( directory, '.github/workflows/test.yml', 'name: Test\n' );
	commit( directory );
	assert.deepEqual( plan( directory, code ), [] );
} );

test( 'skips JavaScript jobs without a base when frontend and docs filters are missing', ( context ) => {
	const { directory } = plugin( context, { jsCoverage: false } );
	write(
		directory,
		'.github/paths-filter.yml',
		'php: ["**/*.php"]\nworkflows: [".github/**"]\n'
	);
	commit( directory );

	assert.deepEqual(
		plan( directory ).map( ( job ) => job.name ),
		[ spelling, lint( '8.4' ), phpstan ]
	);
} );

test( 'plans jobs when changed paths exceed the Git output buffer', ( context ) => {
	const { directory, base } = plugin( context );
	for ( let index = 0; index < 5_000; index++ ) {
		write( directory, index + 'x'.repeat( 210 ) + '.txt', '' );
	}
	write( directory, 'z-plugin.php', '<?php\n' );
	commit( directory );

	assert.deepEqual(
		plan( directory, base ).map( ( job ) => job.name ),
		[ spelling, lint( '8.4' ), phpstan ]
	);
} );

test( 'plans PHPStan with an explicit public Packagist repository', ( context ) => {
	const { directory } = plugin( context );
	write(
		directory,
		'tools/php-stubs/composer.json',
		JSON.stringify( {
			repositories: [
				{ type: 'composer', url: 'https://repo.packagist.org' },
			],
		} )
	);

	assert.ok( plan( directory ).some( ( job ) => job.name === phpstan ) );
} );

for ( const [ form, phpFilter ] of [
	[ 'a status-qualified glob', '  - added|modified: "**/*.php"' ],
	[ 'a nested list from an alias', '  - *common' ],
] ) {
	test( `rejects ${ form } without printing a partial plan`, ( context ) => {
		const { directory } = plugin( context );
		write(
			directory,
			'.github/paths-filter.yml',
			[
				'common: &common ["**/*.php"]',
				'php:',
				phpFilter,
				'frontend: ["**/*.js"]',
				'docs: ["**/*.md"]',
				'workflows: [".github/**"]',
			].join( '\n' )
		);
		const result = command( directory, process.execPath, [
			cli,
			'local-ci-plan',
		] );
		assert.equal( result.status, 1 );
		assert.equal( result.stdout, '' );
		assert.match(
			result.stderr,
			/Expected a flat list of path globs for php/
		);
	} );
}

for ( const {
	label,
	change,
	jsTests,
	jsCoverage,
	expectedJobs,
} of jsReceiptCases ) {
	test( `plans local JS work for ${ label }`, ( context ) => {
		const { directory, base } = plugin( context, {
			capabilities: { jsTests },
			jsCoverage,
		} );
		write( directory, change === 'docs' ? 'README.md' : 'font.css', '' );
		commit( directory );
		const jsJobs = plan( directory, base ).filter(
			( job ) => job.type === 'js'
		);
		assert.deepEqual(
			jsJobs.map( ( job ) => job.name ),
			expectedJobs
		);
		if ( change === 'docs' ) {
			assert.equal( JSON.parse( jsJobs[ 0 ].command ).jsTests, false );
		}
	} );
}

test( 'prepares JavaScript dependencies separately from the planned checks', ( context ) => {
	const { directory, base } = plugin( context, {
		capabilities: { jsTests: true },
		jsCoverage: false,
	} );
	write( directory, 'README.md', 'text' );
	write( directory, 'view.js', '' );
	commit( directory );
	const bin = path.join( directory, 'test-bin' );
	write(
		directory,
		'test-bin/pnpm',
		'#!/bin/sh\nif [ "$1" = --version ]; then echo "${PNPM_TEST_VERSION:-10.33.0}"; exit; fi\nprintf "%s %s\\n" "$CI" "$*" >> calls.log\n'
	);
	fs.chmodSync( path.join( bin, 'pnpm' ), 0o755 );
	const job = plan( directory, base ).find( ( item ) => item.name === js );
	const env = { PATH: `${ bin }${ path.delimiter }${ process.env.PATH }` };
	const checked = command(
		directory,
		process.execPath,
		[ cli, 'local-ci-prepare', job.type, '--check-only' ],
		env
	);
	assert.equal( checked.status, 0, checked.stderr );
	const mismatch = command(
		directory,
		process.execPath,
		[ cli, 'local-ci-prepare', job.type, '--check-only' ],
		{ ...env, PNPM_TEST_VERSION: '10.0.0' }
	);
	assert.equal( mismatch.status, 1 );
	assert.match( mismatch.stderr, /Expected pnpm 10\.33\.0, got 10\.0\.0/ );
	assert.ok( ! fs.existsSync( path.join( directory, 'calls.log' ) ) );

	const prepared = command(
		directory,
		process.execPath,
		[ cli, 'local-ci-prepare', job.type ],
		env
	);
	assert.equal( prepared.status, 0, prepared.stderr );
	assert.equal(
		fs.readFileSync( path.join( directory, 'calls.log' ), 'utf8' ),
		'true install --frozen-lockfile --ignore-scripts\n'
	);

	const result = command(
		directory,
		process.execPath,
		[ cli, 'local-ci-run', job.command ],
		env
	);
	assert.equal( result.status, 0, result.stderr );
	assert.equal(
		fs.readFileSync( path.join( directory, 'calls.log' ), 'utf8' ),
		[
			'true install --frozen-lockfile --ignore-scripts',
			'true run check:js',
			'true run lint:md:docs',
			'true run test:js',
			'',
		].join( '\n' )
	);
} );

test( 'requires a full Node version pin before preparing JavaScript', ( context ) => {
	const { directory } = plugin( context );
	for ( const nodeVersion of [
		process.versions.node.split( '.' )[ 0 ],
		'lts/*',
	] ) {
		write( directory, '.nvmrc', `${ nodeVersion }\n` );
		const result = command( directory, process.execPath, [
			cli,
			'local-ci-prepare',
			'js',
		] );
		assert.equal( result.status, 1 );
		assert.match( result.stderr, /Pin a full Node\.js version in \.nvmrc/ );
	}
} );

test( 'requires a pnpm pin before checking installed tools', ( context ) => {
	const { directory } = plugin( context );
	for ( const packageManager of [ undefined, 'npm@11.0.0', 'pnpm@latest' ] ) {
		write(
			directory,
			'package.json',
			JSON.stringify( { packageManager } )
		);
		const result = command(
			directory,
			process.execPath,
			[ cli, 'local-ci-prepare', 'js', '--check-only' ],
			{ PATH: directory }
		);
		assert.equal( result.status, 1 );
		assert.match( result.stderr, /Pin a pnpm version in package\.json/ );
	}
} );

test( 'rejects --check-only as a PHP version', ( context ) => {
	const { directory } = plugin( context );
	const result = command( directory, process.execPath, [
		cli,
		'local-ci-prepare',
		'php-lint',
		'--check-only',
	] );
	assert.equal( result.status, 1 );
	assert.match(
		result.stderr,
		/^Usage: woo-extension-tooling local-ci-prepare/
	);
} );

test( 'checks Git history, the PHP toolchain and installs before running the PHP gate', ( context ) => {
	const { directory, base } = plugin( context );
	write( directory, 'plugin.php', '<?php\n' );
	write( directory, 'bin/hooks/php-lint.sh', 'echo hook >> calls.log\n' );
	commit( directory );
	const job = plan( directory, base ).find(
		( item ) => item.type === 'php-lint'
	);
	const bin = path.join( directory, 'test-bin' );
	write( directory, 'test-bin/php', '#!/bin/sh\necho "$FAKE_PHP"\n' );
	write(
		directory,
		'test-bin/composer',
		'#!/bin/sh\nprintf "%s %s\\n" "$BASE_REF" "$*" >> calls.log\nif [ "$1" = install ] && [ -n "$FAIL_INSTALL" ]; then exit 2; fi\n'
	);
	for ( const name of [ 'php', 'composer' ] ) {
		fs.chmodSync( path.join( bin, name ), 0o755 );
	}
	const prepare = [ cli, 'local-ci-prepare', job.type, job.phpVersion ];
	const check = [ cli, 'local-ci-run', job.command ];
	const env = {
		PATH: `${ bin }${ path.delimiter }${ process.env.PATH }`,
		BASE_REF: '',
	};
	let result = command( directory, process.execPath, prepare, {
		...env,
		FAKE_PHP: '8.3',
	} );
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /Expected PHP 8\.4, got 8\.3/ );
	assert.ok( ! fs.existsSync( path.join( directory, 'calls.log' ) ) );

	result = command( directory, process.execPath, prepare, {
		...env,
		FAKE_PHP: '8.4',
		FAIL_INSTALL: 'yes',
	} );
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /composer exited with status 2/ );
	const log = path.join( directory, 'calls.log' );
	assert.equal(
		fs.readFileSync( log, 'utf8' ),
		' install --prefer-dist --no-progress --no-interaction --no-ansi --optimize-autoloader\n'
	);
	fs.unlinkSync( log );

	const noBase = plan( directory ).find(
		( item ) => item.type === 'php-lint'
	);
	result = command(
		directory,
		process.execPath,
		[ cli, 'local-ci-run', noBase.command ],
		{ ...env, FAKE_PHP: '8.4', BASE_REF: base }
	);
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /require a planned base SHA/ );
	assert.ok( ! fs.existsSync( path.join( directory, 'calls.log' ) ) );

	const shallow = path.join( directory, 'shallow' );
	git( directory, 'clone', '-q', '--depth=1', '--no-local', '.', shallow );
	result = command( shallow, process.execPath, prepare, {
		...env,
		FAKE_PHP: '8.4',
	} );
	assert.equal( result.status, 1 );
	assert.match(
		result.stderr,
		/PHP coding standards require a full Git checkout/
	);
	assert.ok( ! fs.existsSync( path.join( shallow, 'calls.log' ) ) );

	result = command( directory, process.execPath, prepare, {
		...env,
		FAKE_PHP: '8.4',
	} );
	assert.equal( result.status, 0, result.stderr );
	result = command( directory, process.execPath, check, {
		...env,
		FAKE_PHP: '8.3',
	} );
	assert.equal( result.status, 0, result.stderr );
	assert.deepEqual(
		fs
			.readFileSync( path.join( directory, 'calls.log' ), 'utf8' )
			.trimEnd()
			.split( '\n' ),
		[
			' install --prefer-dist --no-progress --no-interaction --no-ansi --optimize-autoloader',
			' validate --no-check-all --no-check-publish',
			`${ base } check:php`,
			'hook',
		]
	);
} );

test( 'plans only reproducible PHP legs and keeps the matrix identity', ( context ) => {
	const { directory, base } = plugin( context );
	const pkg = JSON.parse(
		fs.readFileSync( path.join( directory, 'package.json' ) )
	);
	pkg.config.woo.phpunit = {
		legs: [
			{ php: '8.4', env: { STORAGE: 'legacy' } },
			{ php: '8.4', env: { STORAGE: 'hpos' }, coverage: true },
			{ php: '7.4', wp: 'minimum', wc: 'minimum' },
			{ php: '8.0', provision: 'hook' },
			{ php: '8.5', scheduledOnly: true },
		],
	};
	write( directory, 'package.json', JSON.stringify( pkg ) );
	write(
		directory,
		'example-plugin.php',
		'* Requires at least: 7.1\n* WC requires at least: 11.3\n'
	);
	write( directory, 'bin/install.sh', 'exit 1' );
	commit( directory );
	const jobs = plan( directory, base ).filter(
		( j ) => j.type === 'phpunit'
	);
	assert.deepEqual(
		jobs.map( ( j ) => j.name ),
		[
			'CI / PHP / PHP 8.4 / WP latest / WC latest / STORAGE=legacy',
			'CI / PHP / PHP 7.4 / WP 7.1 / WC 11.3.0',
		]
	);
	assert.equal( jobs[ 0 ].phpVersion, '8.4' );
	assert.equal( JSON.parse( jobs[ 0 ].command ).leg.env.STORAGE, 'legacy' );
	assert.equal( JSON.parse( jobs[ 1 ].command ).leg.floor, true );
} );

test( 'only plans QIT package validation when its inputs change', ( context ) => {
	const { directory, base } = plugin( context );
	write( directory, 'tests/qit/build.cjs', '' );
	const qitBase = commit( directory );
	const hasQit = ( ref ) =>
		plan( directory, ref ).some(
			( j ) =>
				j.type === 'qit-package' &&
				j.name === 'CI / QIT package / check'
		);
	assert.ok( hasQit( base ) );
	write( directory, 'plugin.php', '' );
	const php = commit( directory );
	assert.ok( ! hasQit( qitBase ) );
	write( directory, 'tests/e2e/example.js', 'test' );
	commit( directory );
	assert.ok( hasQit( php ) );
} );

test( 'refuses a PHPUnit run outside the isolated local CI container', ( context ) => {
	const { directory } = plugin( context );
	const result = command(
		directory,
		process.execPath,
		[
			cli,
			'local-ci-run',
			JSON.stringify( { type: 'phpunit', leg: { php: '8.4' } } ),
		],
		{ LOCAL_CI: '0' }
	);
	assert.notEqual( result.status, 0 );
	assert.match( result.stderr, /dedicated Docker image/ );
} );

test( 'runs the QIT package checker from the pinned shared PR workflow', ( context ) => {
	const { directory } = plugin( context );
	const bin = fs.mkdtempSync( path.join( os.tmpdir(), 'woo-local-ci-bin-' ) );
	context.after( () => fs.rmSync( bin, { recursive: true, force: true } ) );
	write(
		bin,
		'curl',
		[
			'#!/usr/bin/env bash',
			'while [[ $# -gt 0 ]]; do',
			'	case $1 in -o) out=$2; shift 2 ;; https://*) url=$1; shift ;; *) shift ;; esac',
			'done',
			'printf "%s\\n" "$url" >> "$CURL_LOG"',
			'printf \'echo "checker $1 $PLUGIN_SLUG"\\n\' > "$out"',
			'',
		].join( '\n' )
	);
	fs.chmodSync( path.join( bin, 'curl' ), 0o755 );
	const curlLog = path.join( bin, 'curl.log' );
	const run = () =>
		command(
			directory,
			process.execPath,
			[
				cli,
				'local-ci-run',
				JSON.stringify( {
					type: 'qit-package',
					slug: 'example-plugin',
				} ),
			],
			{
				PATH: `${ bin }${ path.delimiter }${ process.env.PATH }`,
				CURL_LOG: curlLog,
				// Docker checkouts can belong to another user.
				GIT_TEST_ASSUME_DIFFERENT_OWNER: '1',
			}
		);
	const caller = ( workflow, sha ) =>
		`jobs:\n  ci:\n    uses: woocommerce/.github/.github/workflows/${ workflow }@${ sha }\n`;
	const pinned = 'a'.repeat( 40 );

	let result = run();
	assert.notEqual( result.status, 0 );
	assert.match( result.stderr, /Expected one pinned woocommerce\/\.github/ );
	assert.ok( ! fs.existsSync( curlLog ) );

	write(
		directory,
		'.github/workflows/ci.yml',
		`# was: woocommerce/.github/.github/workflows/plugin-pr-ci.yml@${ 'd'.repeat(
			40
		) }\n` + caller( 'plugin-pr-ci-private-deps.yml', pinned )
	);
	write(
		directory,
		'.github/workflows/cron.yml',
		caller( 'plugin-cron-ci.yml', 'b'.repeat( 40 ) )
	);
	commit( directory );
	result = run();
	assert.equal( result.status, 0, result.stderr );
	assert.match( result.stdout, /checker check example-plugin/ );
	assert.equal(
		fs.readFileSync( curlLog, 'utf8' ),
		`https://raw.githubusercontent.com/woocommerce/.github/${ pinned }/actions/plugin-release-tools/qit-prepare.sh\n`
	);

	write(
		directory,
		'.github/workflows/manual.yml',
		caller( 'plugin-pr-ci.yml', 'c'.repeat( 40 ) )
	);
	commit( directory );
	fs.unlinkSync( curlLog );
	result = run();
	assert.notEqual( result.status, 0 );
	assert.match( result.stderr, /Expected one pinned woocommerce\/\.github/ );
	assert.ok( ! fs.existsSync( curlLog ) );

	fs.unlinkSync( path.join( directory, '.github/workflows/manual.yml' ) );
	write(
		directory,
		'.github/workflows/ci.yml',
		`# was: ${ pinned }\n` + caller( 'plugin-pr-ci.yml', 'trunk' )
	);
	result = run();
	assert.notEqual( result.status, 0 );
	assert.match( result.stderr, /Expected one pinned woocommerce\/\.github/ );
} );

test( 'reports a missing QIT package tool before the job starts', ( context ) => {
	const { directory } = plugin( context );
	const bin = path.join( directory, 'tools' );
	for ( const tool of [ 'git', 'jq', 'zip', 'unzip', 'npm' ] ) {
		write( directory, `tools/${ tool }`, '' );
		fs.chmodSync( path.join( bin, tool ), 0o755 );
	}
	const check = () =>
		command(
			directory,
			'/bin/bash',
			[
				path.join( __dirname, '../bin/local-ci-job.sh' ),
				'qit-package',
				'--check',
			],
			{ PATH: bin }
		);
	const result = check();
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /Missing curl/ );
	write( directory, 'tools/curl', '' );
	fs.chmodSync( path.join( bin, 'curl' ), 0o755 );
	assert.equal( check().status, 0 );
} );

test( 'resolves previous WordPress like Actions and drops only that leg when offline', ( context ) => {
	const { directory } = plugin( context );
	write(
		directory,
		'package.json',
		JSON.stringify( {
			name: 'example-plugin',
			config: {
				woo: {
					phpunit: {
						legs: [
							{ php: '8.4', wp: 'previous' },
							{ php: '8.4' },
						],
					},
				},
			},
		} )
	);
	write( directory, 'example-plugin.php', '' );
	write( directory, 'bin/install.sh', '' );
	write(
		directory,
		'versions.cjs',
		`
		global.fetch = async () => {
			if ( ! process.env.RELEASES ) throw new Error( 'offline' );
			return { ok: true, json: async () => JSON.parse( process.env.RELEASES ) };
		};
	`
	);
	const versions = ( releases ) => {
		const result = command(
			directory,
			process.execPath,
			[ '--require', './versions.cjs', cli, 'local-ci-plan' ],
			{ RELEASES: releases ? JSON.stringify( releases ) : '' }
		);
		assert.equal( result.status, 0, result.stderr );
		return JSON.parse( result.stdout )
			.filter( ( job ) => job.type === 'phpunit' )
			.map( ( job ) => JSON.parse( job.command ).leg.wp );
	};
	assert.deepEqual(
		versions( {
			'7.0': 'latest',
			'6.9.9': 'outdated',
			'6.9.11': 'outdated',
		} ),
		[ '6.9.11', 'latest' ]
	);
	assert.deepEqual(
		versions( { '7.2.1': 'latest', 7.1: 'outdated', '7.10': 'outdated' } ),
		[ '7.1', 'latest' ]
	);
	assert.deepEqual( versions(), [ 'latest' ] );
} );
