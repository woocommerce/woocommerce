/**
 * Knip config. Run `pnpm lint:unused-dependencies` to check for dependencies
 * that are declared in a package.json but never used.
 *
 * Knip reads imports, scripts and the config of tools it knows about. It
 * misses some things, such as loaders named as strings, SCSS imports and
 * `.browserslistrc`. A dependency it reports wrongly is added to the
 * `hidden` list below with the workspace that uses it.
 *
 * The lists below are the findings that already exist. Remove an entry when
 * you fix it. Knip prints a hint for entries that no longer match anything.
 * New findings fail the check.
 */
import type { KnipConfig } from 'knip';

// Every source file is an entry. This check only looks at dependencies, and
// webpack, Jest and the build scripts reach many files that no single entry
// point imports.
const entry = [ '**/*.{js,jsx,mjs,cjs,ts,tsx}' ];

type Ignores = Record< string, string[] >;

// Declared but unused. Confirmed by the dependency audit, to be removed.
const unused: Ignores = {
	'.': [ 'lint-staged', 'node-stream-zip' ],
	'packages/js/admin-layout': [ 'jest', 'ts-jest' ],
	'packages/js/components': [ '@wordpress/browserslist-config' ],
	'packages/js/customer-effort-score': [ '@wordpress/browserslist-config' ],
	'packages/js/dependency-extraction-webpack-plugin': [
		'@babel/core',
		'jest',
		'ts-jest',
		'webpack-cli',
	],
	'packages/js/email-editor': [
		'@types/js-cookie',
		'@types/wordpress__edit-post',
		'@wordpress/browserslist-config',
		'ts-loader',
	],
	'packages/js/experimental': [ '@wordpress/browserslist-config' ],
	'packages/js/notices': [ '@babel/core', 'jest', 'ts-jest' ],
	'packages/js/onboarding': [ '@wordpress/browserslist-config' ],
	'plugins/woocommerce': [ '@babel/cli', '@babel/preset-env', 'prettier' ],
	'plugins/woocommerce/client/admin': [
		'@babel/cli',
		'@babel/preset-typescript',
		'@wordpress/block-editor',
		'@wordpress/jest-preset-default',
		'@wordpress/postcss-themes',
		'autoprefixer',
		'jest-environment-node',
		'md5',
		'node-watch',
		'prettier',
		'promptly',
		'readline-sync',
		'replace',
		'webpack-fix-style-only-entries',
	],
	'plugins/woocommerce/client/blocks': [
		'@babel/cli',
		'@babel/preset-react',
		'@wordpress/postcss-themes',
		'dotenv',
		'handlebars',
		'jest-circus',
	],
	'tools/code-analyzer': [ 'tslib' ],
	'tools/storybook': [ '@woocommerce/eslint-plugin' ],
};

// Used in a way Knip can't see: Jest and webpack settings that name a module
// as a string, SCSS imports, `.browserslistrc`, or a peer dependency that a
// tool loads from the package.
const hidden: Ignores = {
	'packages/js/components': [ '@babel/core', '@wordpress/base-styles' ],
	'packages/js/csv-export': [ '@babel/core' ],
	'packages/js/currency': [ '@babel/core' ],
	'packages/js/customer-effort-score': [ '@babel/core' ],
	'packages/js/data': [ '@babel/core' ],
	'packages/js/date': [ '@babel/core' ],
	'packages/js/email-editor': [ '@wordpress/base-styles' ],
	'packages/js/experimental': [ '@babel/core' ],
	'packages/js/explat': [ '@babel/core' ],
	'packages/js/expression-evaluation': [ '@babel/core' ],
	'packages/js/internal-build': [
		'@automattic/color-studio',
		'@wordpress/base-styles',
		'css-loader',
		'postcss-loader',
		'sass-loader',
	],
	'packages/js/internal-js-tests': [
		'@babel/core',
		'@wordpress/components',
		'@wordpress/core-data',
		'@wordpress/html-entities',
		'@wordpress/notices',
		'@wordpress/private-apis',
		'babel-jest',
		'jest-environment-jsdom',
		'ts-jest',
	],
	'packages/js/navigation': [ '@babel/core' ],
	'packages/js/number': [ '@babel/core' ],
	'packages/js/onboarding': [ '@babel/core' ],
	'packages/js/remote-logging': [ '@babel/core' ],
	'packages/js/sanitize': [ '@babel/core' ],
	'packages/js/settings-ui': [ '@babel/core' ],
	'packages/js/tracks': [ '@babel/core' ],
	'packages/php/remote-specs-validation': [
		'commander',
		'js-yaml',
		'json-refs',
	],
	'packages/php/woocommerce-analytics': [ '@wordpress/browserslist-config' ],
	'plugins/woocommerce': [ '@babel/core' ],
	'plugins/woocommerce/client/admin': [
		'@automattic/color-studio',
		'@wordpress/base-styles',
		'@wordpress/browserslist-config',
		'babel-jest',
		'jest-fixed-jsdom',
	],
	'plugins/woocommerce/client/blocks': [
		'@wordpress/base-styles',
		'@wordpress/browserslist-config',
		'jest-environment-jsdom',
		'jest-fixed-jsdom',
	],
	'plugins/woocommerce/client/legacy': [
		'grunt-contrib-concat',
		'grunt-contrib-copy',
		'grunt-contrib-cssmin',
		'grunt-contrib-uglify-es',
		'grunt-move',
		'grunt-newer',
		'grunt-rtlcss',
		'grunt-sass',
		'grunt-stylelint',
	],
	'tools/package-release': [ 'ts-node' ],
	'tools/storybook': [
		'@storybook/addon-a11y',
		'@storybook/addon-docs',
		'@storybook/addon-links',
		'@storybook/react-webpack5',
		'@wordpress/base-styles',
	],
};

// Reported by Knip and not yet checked.
const untriaged: Ignores = {
	'.': [
		'@babel/preset-env',
		'@babel/runtime',
		'@woocommerce/monorepo-utils',
		'core-js',
		'glob',
		'jest',
		'moment',
	],
	'packages/js/components': [ '@wordpress/babel-preset-default' ],
	'packages/js/data': [ '@babel/runtime' ],
	'packages/js/email-editor': [
		'@types/history',
		'@wordpress/interface',
		'@wordpress/keyboard-shortcuts',
	],
	'packages/js/experimental': [ '@babel/runtime' ],
	'packages/js/expression-evaluation': [ '@wordpress/i18n', 'jest' ],
	'packages/js/navigation': [ '@babel/runtime' ],
	'packages/js/number': [ '@babel/runtime' ],
	'packages/js/sanitize': [ '@woocommerce/eslint-plugin' ],
	'packages/js/settings-ui': [ '@woocommerce/eslint-plugin' ],
	'plugins/woocommerce': [
		'@typescript-eslint/eslint-plugin',
		'@woocommerce/admin-library',
		'@woocommerce/admin-screens',
		'@woocommerce/block-library',
		'@woocommerce/classic-assets',
		'@woocommerce/email-editor-config',
		'@woocommerce/eslint-plugin',
		'axios',
		'config',
		'eslint-plugin-jest',
		'jest',
		'playwright-ctrf-json-reporter',
	],
	'plugins/woocommerce-beta-tester': [ 'prettier' ],
	'plugins/woocommerce/admin-screens': [ '@wordpress/browserslist-config' ],
	'plugins/woocommerce/client/admin': [
		'@babel/runtime',
		'@types/cookie',
		'@types/wordpress__block-editor',
		'@types/wordpress__blocks',
		'@typescript-eslint/eslint-plugin',
		'@typescript-eslint/parser',
		'@wordpress/postcss-plugins-preset',
		'@xstate/react',
		'@xstate/test',
		'config',
		'history',
		'moment-timezone',
		'rtlcss',
	],
	'plugins/woocommerce/client/blocks': [
		'@bartekbp/typescript-checkstyle',
		'@storybook/addon-a11y',
		'@storybook/addon-docs',
		'@storybook/addon-links',
		'@types/gtag.js',
		'@types/prop-types',
		'@wordpress/jest-preset-default',
		'@wordpress/patterns',
		'@wordpress/rich-text',
	],
	'plugins/woocommerce/client/legacy': [
		'@wordpress/browserslist-config',
		'jquery4',
		'sourcebuster',
	],
	'themes/purple': [ '@woocommerce/theme-cli' ],
	'tools/monorepo-utils': [ 'graphql' ],
	'tools/storybook': [
		'@babel/runtime',
		'@woocommerce/admin-library',
		'@woocommerce/block-library',
		'react',
		'react-dom',
		'webpack',
	],
	'tools/theme-cli': [ '@woocommerce/eslint-config' ],
};

// Workspaces with no entry below get the same settings through these globs.
const workspaceGlobs = [
	'.',
	'packages/js/*',
	'packages/php/*',
	'plugins/*',
	'plugins/woocommerce/client/*',
	'plugins/woocommerce/admin-screens',
	'tools/*',
	'themes/*',
];

const workspaces: NonNullable< KnipConfig[ 'workspaces' ] > = {};

for ( const glob of workspaceGlobs ) {
	workspaces[ glob ] = { entry };
}

const baselined = new Set( [
	...Object.keys( unused ),
	...Object.keys( hidden ),
	...Object.keys( untriaged ),
] );

for ( const workspace of baselined ) {
	workspaces[ workspace ] = {
		entry,
		ignoreDependencies: [
			...new Set( [
				...( unused[ workspace ] ?? [] ),
				...( hidden[ workspace ] ?? [] ),
				...( untriaged[ workspace ] ?? [] ),
			] ),
		],
	};
}

// These have no JavaScript files that match the entry pattern.
for ( const workspace of [
	'packages/php/extension-tooling',
	'packages/php/remote-specs-validation',
] ) {
	workspaces[ workspace ] = { ...workspaces[ workspace ] };
	delete workspaces[ workspace ].entry;
}

// Storybook's webpack config only works when Storybook calls it.
workspaces[ 'tools/storybook' ] = {
	...workspaces[ 'tools/storybook' ],
	webpack: false,
};

const config: KnipConfig = {
	// Only report unused dependencies, not unused files or exports.
	include: [ 'dependencies' ],
	workspaces,
};

export default config;
