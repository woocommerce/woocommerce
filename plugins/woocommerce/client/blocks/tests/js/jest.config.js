const path = require( 'path' );

const rootDir = path.resolve( __dirname, '../../' );

/**
 * WordPress packages that must resolve to a single instance across the test
 * environment. pnpm 10 isolates transitive deps more strictly than pnpm 9,
 * creating multiple copies of packages that maintain global singleton state
 * (private-APIs lock/unlock, data registries, blocks registry). Forcing them
 * to the workspace copy via `require.resolve` keeps them in sync.
 *
 * Pattern follows @woocommerce/internal-js-tests' `mapWpModules` approach.
 */
const singletonWpModules = [
	'@wordpress/private-apis',
	'@wordpress/block-editor',
	'@wordpress/blocks',
	'@wordpress/components',
	'@wordpress/core-data',
	'@wordpress/data',
	'@wordpress/editor',
	'@wordpress/hooks',
	'@wordpress/html-entities',
	'@wordpress/keyboard-shortcuts',
	'@wordpress/patterns',
	'@wordpress/rich-text',
	'@wordpress/notices',
	'@wordpress/preferences',
];

const wpSingletonMapper = singletonWpModules.reduce( ( acc, mod ) => {
	try {
		acc[ `^${ mod }$` ] = require.resolve( mod );
	} catch ( e ) {
		// Not a direct dep — skip.
	}
	return acc;
}, {} );

module.exports = {
	watchman: false,
	rootDir,
	collectCoverageFrom: [
		'assets/js/**/*.js',
		'!**/node_modules/**',
		'!**/vendor/**',
		'!**/test/**',
	],
	moduleDirectories: [ 'node_modules' ],
	moduleNameMapper: {
		'\\.(jpg|jpeg|png|gif|eot|otf|webp|svg|ttf|woff|woff2)$':
			'<rootDir>/tests/js/config/file-mock.js',

		// WordPress singleton modules — bare specifiers only; sub-path
		// imports (e.g. @wordpress/data/build/foo) fall through to normal
		// resolution so they pick up the same physical copy.
		...wpSingletonMapper,
		// core-data sub-path redirects (pre-existing)
		'@wordpress/core-data/build/(.*)$':
			'<rootDir>/node_modules/@wordpress/core-data/build/$1',

		'@woocommerce/product-elements':
			'assets/js/blocks/product-elements-blocks',
		'@woocommerce/icons': 'assets/js/icons',
		'^@woocommerce/settings/(.*)$': 'packages/public-api/settings/$1',
		'^@woocommerce/settings$': 'packages/public-api/settings',
		'@woocommerce/blocks/(.*)$': 'assets/js/blocks/$1',
		'@woocommerce/block-settings': 'assets/js/settings/blocks',
		'@woocommerce/editor-components(.*)$': 'assets/js/editor-components/$1',
		'^@woocommerce/blocks-registry/(.*)$':
			'packages/public-api/blocks-registry/$1',
		'^@woocommerce/blocks-registry$': 'packages/public-api/blocks-registry',
		'^@woocommerce/blocks-checkout/(.*)$':
			'packages/public-api/blocks-checkout/$1',
		'^@woocommerce/blocks-checkout$': 'packages/public-api/blocks-checkout',
		'^@woocommerce/blocks-checkout-events/(.*)$':
			'packages/public-api/blocks-checkout-events/$1',
		'^@woocommerce/blocks-checkout-events$':
			'packages/public-api/blocks-checkout-events',
		'^@woocommerce/blocks-components/(.*)$':
			'packages/public-api/blocks-components/$1',
		'^@woocommerce/blocks-components$':
			'packages/public-api/blocks-components',
		'^@woocommerce/price-format/(.*)$':
			'packages/public-api/price-format/$1',
		'^@woocommerce/price-format$': 'packages/public-api/price-format',
		'@woocommerce/block-hocs(.*)$': 'assets/js/hocs/$1',
		'@woocommerce/base-components(.*)$': 'assets/js/base/components/$1',
		'@woocommerce/base-context(.*)$': 'assets/js/base/context/$1',
		'@woocommerce/base-hocs(.*)$': 'assets/js/base/hocs/$1',
		'@woocommerce/base-hooks(.*)$': 'assets/js/base/hooks/$1',
		'@woocommerce/base-utils(.*)$': 'assets/js/base/utils',
		'^@woocommerce/block-data/(.*)$': 'packages/public-api/block-data/$1',
		'^@woocommerce/block-data$': 'packages/public-api/block-data',
		'@woocommerce/resource-previews': 'assets/js/previews',
		'^@woocommerce/shared-context/(.*)$':
			'packages/public-api/shared-context/$1',
		'^@woocommerce/shared-context$': 'packages/public-api/shared-context',
		'^@woocommerce/shared-hocs/(.*)$': 'packages/public-api/shared-hocs/$1',
		'^@woocommerce/shared-hocs$': 'packages/public-api/shared-hocs',
		'@woocommerce/blocks-test-utils/(.*)$': 'tests/utils/$1',
		'@woocommerce/blocks-test-utils': 'tests/utils',
		'^@woocommerce/types/(.*)$': 'packages/public-api/types/$1',
		'^@woocommerce/types$': 'packages/public-api/types',
		'^@woocommerce/utils/(.*)$': 'assets/js/utils/$1',
		'@woocommerce/utils': 'assets/js/utils',
		'@woocommerce/test-utils/msw': 'tests/js/config/msw-setup.js',
		'^@woocommerce/entities/(.*)$': 'packages/internal/entities/$1',
		'^@woocommerce/entities$': 'packages/internal/entities',
		'^@woocommerce/stores/woocommerce$':
			'assets/js/base/stores/woocommerce/index',
		'^@woocommerce/stores/woocommerce/products$':
			'assets/js/base/stores/products',
		'^@woocommerce/stores/woocommerce/shopper-lists$':
			'assets/js/base/stores/shopper-lists',
		'@woocommerce/stores/(.*)$': 'assets/js/base/stores/$1',
		// Load the ES module build, so that this is a separate copy from the
		// CommonJS build that `@wordpress/components` resolves to. Webpack
		// bundles a separate copy too, and sharing one would let the Cart and
		// Checkout SlotFillProvider capture the block editor's own fills.
		'^wc-bundled-wordpress-components$': path.join(
			path.dirname(
				require.resolve( '@wordpress/components/package.json' )
			),
			'build-module/index.js'
		),
		'^wc-bundled-wordpress-ariakit-portal$': require.resolve(
			'@ariakit/react/portal',
			{
				paths: [
					path.dirname(
						require.resolve( '@wordpress/components/package.json' )
					),
				],
			}
		),
		'^react$': '<rootDir>/node_modules/react',
		'^react-dom$': '<rootDir>/node_modules/react-dom',
		// Catch-all for monorepo @woocommerce/* packages: route bare and
		// subpath imports through source so tests don't depend on built
		// artifacts. Must come after all blocks-internal aliases above and
		// before the generic build-module rewrite so @woocommerce/* subpaths
		// land on src/ instead of build/.
		'^@woocommerce/([^/]+)/(?:src|build|build-module|build-types)/(.+)$':
			'<rootDir>/../../../../packages/js/$1/src/$2',
		'^@woocommerce/([^/]+)/(.+)$':
			'<rootDir>/../../../../packages/js/$1/src/$2',
		'^@woocommerce/([^/]+)$': '<rootDir>/../../../../packages/js/$1/src',
		'^(.+)/build-module/(.*)$': '$1/build/$2',
	},
	preset: '@wordpress/jest-preset-default',
	setupFiles: [ '<rootDir>/tests/js/config/global-mocks.js' ],
	setupFilesAfterEnv: [
		'<rootDir>/tests/js/config/testing-library.js',
		'<rootDir>/tests/js/config/msw-setup.js',
	],
	testPathIgnorePatterns: [
		// The tests of the stylelint plugins run with the others.
		'<rootDir>/bin/(?!stylelint-plugins/test/)',
		'<rootDir>/build/',
		'<rootDir>/docs/',
		'<rootDir>/node_modules/',
		'<rootDir>/vendor/',
		'<rootDir>/tests/',
	],
	resolver: '<rootDir>/tests/js/scripts/resolver.js',
	transform: {
		'^.+\\.(js|ts|tsx)$': '<rootDir>/tests/js/scripts/babel-transformer.js',
	},
	transformIgnorePatterns: [
		// temporal-polyfill and its deps are ESM-only, so they need transforming too.
		// So does the ES module build of `@wordpress/components` mapped above.
		'/node_modules/(?!\\.pnpm/dinero\\.js|dinero\\.js|\\.pnpm/temporal-|temporal-|\\.pnpm/@wordpress\\+components@|@wordpress/components/build-module/)',
	],
	verbose: true,
	cacheDirectory: '<rootDir>/../../node_modules/.cache/jest',
	testEnvironment: 'jest-fixed-jsdom',
};
