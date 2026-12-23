/**
 * External packages
 */
const path = require( 'path' );
const { resolveFromNodeModules } = require( './lib/resolve-from-node-modules' );

// Some projects using this preset do not have a Babel config of their own.
const babelConfigFile = path.resolve( __dirname, 'babel.config.js' );

// These modules need to be transformed because they are not transpiled to CommonJS.
// The top-level keys are the names of the packages and the values are the file
// regexes that need to be transformed. Note that these are relative to the
// package root and should be treated as such.
const transformModules = {
	'is-plain-obj': {
		'index\\.js$': 'babel-jest',
	},
	lib0: {
		'.*\\.js$': 'babel-jest',
	},
	marked: {
		'.*\\.js$': [ 'babel-jest', { configFile: babelConfigFile } ],
	},
	'y-protocols': {
		'.*\\.js$': 'babel-jest',
	},
	'parsel-js': {
		'.*\\.js$': 'babel-jest',
	},
	'@wordpress/theme': {
		'.*\\.mjs$': [ 'babel-jest', { configFile: babelConfigFile } ],
	},
	'd3-color': {
		'.*\\.mjs$': 'babel-jest',
	},
	uuid: {
		'.*\\.js$': [ 'babel-jest', { configFile: babelConfigFile } ],
	},
};

/**
 * To ensure consistency in the test environment, all test files should use the same instance of the WP packages from the project's node_modules. This prevents potential conflicts with different versions of the packages. For example, a specific version of @wordpress/private-apis is defined in the package.json, but different instances can be used due to sub-dependencies having specific versions, which can cause issues.
 *
 * This approach aligns the test environment more closely with production, where the same version of the WP packages is used.
 *
 * Add additional mappings for other WP packages that are used in the project if needed.
 */
const mapWpModules = [
	'@wordpress/private-apis',
	'@wordpress/core-data',
	'@wordpress/components',
	'@wordpress/html-entities',
	'@wordpress/notices',
];
// The project's own copy wins; this package's copy (declared in its
// package.json) is the fallback, so the version never depends on what pnpm
// hoisted. See lib/resolve-from-node-modules.js.
const wpModulesMapper = mapWpModules.reduce( ( acc, module ) => {
	// Excluding mappings for imports with suffixes like /build/index.js so that we can import the build/index.js file directly.
	const resolved = resolveFromNodeModules( module, [
		process.cwd(),
		__dirname,
	] );
	if ( resolved ) {
		acc[ `^${ module }$` ] = resolved;
	}
	return acc;
}, {} );

module.exports = {
	moduleNameMapper: {
		tinymce: path.resolve( __dirname, 'src/mocks/tinymce' ),
		'@woocommerce/settings': path.resolve(
			__dirname,
			'src/mocks/woocommerce-settings'
		),
		'@woocommerce/tracks': path.resolve(
			__dirname,
			'src/mocks/woocommerce-tracks'
		),
		// Route all monorepo @woocommerce/* imports through source so tests
		// don't depend on sibling packages having been built. internal-js-tests
		// is a special case — its main is build/util/index.js so the source
		// entry is src/util, not src/index. Subpaths that explicitly point
		// at a build directory (src/, build/, build-module/, build-types/)
		// are stripped of that segment so they resolve under src/. Bare
		// subpaths get prefixed with src/. Order matters: targeted overrides
		// first, then most specific to least.
		'^@woocommerce/internal-js-tests$': path.resolve(
			__dirname,
			'src/util'
		),
		'^@woocommerce/([^/]+)/(?:src|build|build-module|build-types)/(.+)$':
			path.resolve( __dirname, '../$1/src/$2' ),
		'^@woocommerce/([^/]+)/(.+)$': path.resolve(
			__dirname,
			'../$1/src/$2'
		),
		'^@woocommerce/([^/]+)$': path.resolve( __dirname, '../$1/src' ),
		'~/(.*)': path.resolve(
			__dirname,
			'../../../plugins/woocommerce/client/admin/client/$1'
		),
		'\\.(jpg|jpeg|png|gif|eot|otf|webp|svg|ttf|woff|woff2|mp4|webm|wav|mp3|m4a|aac|oga)$':
			path.resolve( __dirname, 'src/mocks/static' ),
		'\\.(scss|css)$': path.resolve( __dirname, 'src/mocks/style-mock.js' ),
		// Force these modules to use the Node entry point in jsdom.
		'lib0/webcrypto': require.resolve( 'lib0/webcrypto' ), // use the CJS entry point so that it uses the node:crypto API as jsdom doesn't have a crypto API
		memize: require.resolve( 'memize' ),
		// Use the catalog version alongside WordPress stores, even when a project has an older peer installed.
		'^@wordpress/data$': require.resolve( '@wordpress/data' ),
		...wpModulesMapper,
	},
	restoreMocks: true,
	setupFiles: [
		path.resolve( __dirname, 'src/setup-window-globals.js' ),
		path.resolve( __dirname, 'src/setup-globals.js' ),
	],
	setupFilesAfterEnv: [
		path.resolve( __dirname, 'src/setup-react-testing-library.js' ),
	],
	testMatch: [
		'**/__tests__/**/*.[jt]s?(x)',
		'**/test/*.[jt]s?(x)',
		'**/?(*.)test.[jt]s?(x)',
	],
	testPathIgnorePatterns: [
		'\\.d\\.ts$', // This regex pattern matches any file that ends with .d.ts
	],
	// The keys for the transformed modules contains the name of the packages that should be transformed.
	transformIgnorePatterns: [
		'node_modules/(?!(?:\\.pnpm|' +
			Object.keys( transformModules ).join( '|' ) +
			')/)',
	],
	// The values for the transformed modules contain an object with the transforms to apply.
	transform: Object.entries( transformModules ).reduce(
		( acc, [ moduleName, transform ] ) => {
			for ( const key in transform ) {
				acc[ `node_modules/${ moduleName }/${ key }` ] =
					transform[ key ];
			}

			return acc;
		},
		{
			'(?:src|client|assets/js)/.*\\.[jt]sx?$': [
				'ts-jest',
				{
					// Dedicated jest tsconfig flips jsx to the automatic
					// runtime and emits CJS for jest's runtime. Sidesteps
					// per-package include/exclude/rootDir restrictions that
					// block ts-jest from compiling cross-package source
					// files (resolved via the @woocommerce/* moduleNameMapper).
					tsconfig: path.resolve( __dirname, 'tsconfig-jest.json' ),
					diagnostics: false,
				},
			],
		}
	),
	testEnvironment: 'jest-environment-jsdom',
	timers: 'modern',
	verbose: true,
	cacheDirectory: path.resolve(
		__dirname,
		'../../../node_modules/.cache/jest'
	),
};
