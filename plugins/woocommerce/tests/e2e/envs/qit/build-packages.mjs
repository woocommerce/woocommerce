/**
 * Builds the QIT test packages `core-e2e-tests` and `core-api-tests` from this branch.
 *
 * Usage, from plugins/woocommerce: node tests/e2e/envs/qit/build-packages.mjs <output-dir>
 */

/**
 * External dependencies
 */
import { execFileSync } from 'node:child_process';
import {
	cpSync,
	mkdirSync,
	mkdtempSync,
	readdirSync,
	readFileSync,
	rmSync,
	statSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';

const QIT_ENV_PATH = import.meta.dirname;
const E2E_ROOT_PATH = path.resolve( QIT_ENV_PATH, '../..' );
const PLUGIN_ROOT_PATH = path.resolve( E2E_ROOT_PATH, '../..' );
const E2E_UTILS_PATH = path.resolve(
	PLUGIN_ROOT_PATH,
	'../../packages/js/e2e-utils-playwright'
);
const E2E_UTILS_TARBALL = 'packages/e2e-utils-playwright.tgz';

const SUPPORT_PATHS = [
	'data',
	'fixtures',
	'reporters',
	'test-data',
	'utils',
	'playwright.config.ts',
	'tsconfig.json',
];
const QIT_ENV_PATHS = [
	'playwright.config.ts',
	'e2e-specs.txt',
	'api-specs.txt',
	'bin',
	'mu-plugins',
];

const PACKAGES = [
	{
		name: 'core-e2e-tests',
		specList: 'e2e-specs.txt',
		manifest: 'qit-test.e2e.json',
	},
	{
		name: 'core-api-tests',
		specList: 'api-specs.txt',
		manifest: 'qit-test.api.json',
	},
];

// Pinned to what plugins/woocommerce installs, so the package runs the versions the branch was tested with.
const INSTALLED_DEPENDENCIES = [
	'@faker-js/faker',
	'@playwright/test',
	'axios',
	'dotenv',
	'playwright-ctrf-json-reporter',
];
// Not a plugins/woocommerce dependency: only the QIT config loads it, because QIT reads the run's `allure-dir`.
// Pinned so every published package installs the same reporter; bump it with `@playwright/test`.
const ALLURE_PLAYWRIGHT_VERSION = '3.7.1';

const fail = ( message ) => {
	console.error( `build-packages: ${ message }` );
	process.exit( 1 );
};

// Fails on any entry that would make the package differ from what the list says, before anything is copied.
const readSpecList = ( file ) => {
	const content = readFileSync( path.join( QIT_ENV_PATH, file ), 'utf-8' );
	const specs = content.replace( /\n$/, '' ).split( '\n' );
	const problems = specs.flatMap( ( spec, index ) => {
		const where = `${ file }:${ index + 1 }`;
		if ( spec.trim() !== spec || spec.includes( '\r' ) ) {
			return [ `${ where } has surrounding whitespace or a CR` ];
		}
		if ( spec === '' ) {
			return [ `${ where } is blank` ];
		}
		if (
			! spec.startsWith( 'tests/' ) ||
			path.posix.normalize( spec ) !== spec
		) {
			return [
				`${ where } is not a normalized path under tests/: ${ spec }`,
			];
		}
		if ( specs.indexOf( spec ) !== index ) {
			return [ `${ where } repeats ${ spec }` ];
		}
		if (
			! statSync( path.join( E2E_ROOT_PATH, spec ), {
				throwIfNoEntry: false,
			} )?.isFile()
		) {
			return [ `${ where } is not a file in this branch: ${ spec }` ];
		}
		return [];
	} );
	if ( problems.length ) {
		fail( `\n  ${ problems.join( '\n  ' ) }` );
	}
	return specs;
};

const installedVersion = ( dependency ) =>
	JSON.parse(
		readFileSync(
			path.join(
				PLUGIN_ROOT_PATH,
				'node_modules',
				dependency,
				'package.json'
			),
			'utf-8'
		)
	).version;

const packE2EUtils = () => {
	const destination = mkdtempSync( path.join( tmpdir(), 'qit-e2e-utils-' ) );
	// pnpm pack runs the package's prepack build and resolves its catalog: and workspace: versions.
	execFileSync( 'pnpm', [ 'pack', '--pack-destination', destination ], {
		cwd: E2E_UTILS_PATH,
		stdio: [ 'ignore', 'ignore', 'inherit' ],
	} );
	const tarballs = readdirSync( destination ).filter( ( file ) =>
		file.endsWith( '.tgz' )
	);
	if ( tarballs.length !== 1 ) {
		fail(
			`expected one @woocommerce/e2e-utils-playwright tarball in ${ destination }, found ${ tarballs.length }.`
		);
	}
	return path.join( destination, tarballs[ 0 ] );
};

const buildPackage = ( outputPath, tarball, { name, manifest }, specs ) => {
	const packagePath = path.join( outputPath, name );

	rmSync( packagePath, { recursive: true, force: true } );
	mkdirSync( packagePath, { recursive: true } );

	for ( const supportPath of SUPPORT_PATHS ) {
		cpSync(
			path.join( E2E_ROOT_PATH, supportPath ),
			path.join( packagePath, supportPath ),
			{ recursive: true }
		);
	}
	for ( const envPath of QIT_ENV_PATHS ) {
		cpSync(
			path.join( QIT_ENV_PATH, envPath ),
			path.join( packagePath, 'envs/qit', envPath ),
			{ recursive: true }
		);
	}
	for ( const spec of specs ) {
		cpSync(
			path.join( E2E_ROOT_PATH, spec ),
			path.join( packagePath, spec )
		);
	}
	cpSync(
		path.join( QIT_ENV_PATH, manifest ),
		path.join( packagePath, 'qit-test.json' )
	);
	cpSync( tarball, path.join( packagePath, E2E_UTILS_TARBALL ) );

	const dependencies = Object.fromEntries(
		INSTALLED_DEPENDENCIES.map( ( dependency ) => [
			dependency,
			installedVersion( dependency ),
		] )
	);
	writeFileSync(
		path.join( packagePath, 'package.json' ),
		JSON.stringify(
			{
				name: `woocommerce-${ name }`,
				private: true,
				dependencies: {
					...dependencies,
					'@woocommerce/e2e-utils-playwright': `file:./${ E2E_UTILS_TARBALL }`,
					'allure-playwright': ALLURE_PLAYWRIGHT_VERSION,
				},
			},
			null,
			'\t'
		) + '\n'
	);

	console.log( `${ name }: ${ specs.length } specs in ${ packagePath }` );
};

const [ outputArgument ] = process.argv.slice( 2 );
if ( ! outputArgument ) {
	fail(
		'pass the output directory: node tests/e2e/envs/qit/build-packages.mjs <output-dir>'
	);
}
const outputPath = path.resolve( outputArgument );
const specLists = PACKAGES.map( ( { specList } ) => readSpecList( specList ) );
const tarball = packE2EUtils();
PACKAGES.forEach( ( qitPackage, index ) =>
	buildPackage( outputPath, tarball, qitPackage, specLists[ index ] )
);
rmSync( path.dirname( tarball ), { recursive: true, force: true } );
