/* eslint-disable no-console */
/**
 * External dependencies
 */
const path = require( 'path' );
const chalk = require( 'chalk' );
const NODE_ENV = process.env.NODE_ENV || 'development';
const CHECK_CIRCULAR_DEPS = process.env.CHECK_CIRCULAR_DEPS || false;
const ASSET_CHECK = process.env.ASSET_CHECK === 'true';

// See also @woocommerce/dependency-extraction-webpack-plugin/assets/packages and
// docs/internal-developers/enqueueable-packages/README.md. They should stay in sync with this map.
// The dependency extraction plugin will backfill any missing mapping here. Duplicates exist because
// this file has switched between Woo and WordPress versions of the plugin.
// As of 2026, it uses the Woo version to address pnpm peer dependency issues and support
// filesystem cache.
const wcDepMap = {
	'@woocommerce/tracks': false, // Bundle; do not externalize
	'@woocommerce/blocks-registry': [ 'wc', 'wcBlocksRegistry' ],
	'@woocommerce/blocks-checkout-events': [ 'wc', 'blocksCheckoutEvents' ],
	'@woocommerce/settings': [ 'wc', 'wcSettings' ],
	'@woocommerce/block-data': [ 'wc', 'wcBlocksData' ],
	'@woocommerce/data': [ 'wc', 'data' ],
	'@woocommerce/shared-context': [ 'wc', 'wcBlocksSharedContext' ],
	'@woocommerce/shared-hocs': [ 'wc', 'wcBlocksSharedHocs' ],
	'@woocommerce/price-format': [ 'wc', 'priceFormat' ],
	'@woocommerce/blocks-checkout': [ 'wc', 'blocksCheckout' ],
	'@woocommerce/blocks-components': [ 'wc', 'blocksComponents' ],
	'@woocommerce/types': [ 'wc', 'wcTypes' ],
	'@woocommerce/sanitize': [ 'wc', 'sanitize' ],
	'@woocommerce/entities': [ 'wc', 'wcEntities' ],
};
const wcHandleMap = {
	'@woocommerce/tracks': false, // Bundle; no PHP handle needed
	'@woocommerce/blocks-registry': 'wc-blocks-registry',
	'@woocommerce/settings': 'wc-settings',
	'@woocommerce/block-data': 'wc-blocks-data-store',
	'@woocommerce/data': 'wc-store-data',
	'@woocommerce/shared-context': 'wc-blocks-shared-context',
	'@woocommerce/shared-hocs': 'wc-blocks-shared-hocs',
	'@woocommerce/price-format': 'wc-price-format',
	'@woocommerce/blocks-checkout': 'wc-blocks-checkout',
	'@woocommerce/blocks-checkout-events': 'wc-blocks-checkout-events',
	'@woocommerce/blocks-components': 'wc-blocks-components',
	'@woocommerce/types': 'wc-types',
	'@woocommerce/sanitize': 'wc-sanitize',
	'@woocommerce/entities': 'wc-entities',
};

// The bundled token field and its portal provider must share the same Ariakit context.
const bundledWordPressAliases = {
	'wc-bundled-wordpress-components$': '@wordpress/components',
	'wc-bundled-wordpress-ariakit-portal$': path.join(
		path.dirname(
			require.resolve( '@ariakit/react/package.json', {
				paths: [
					path.dirname(
						require.resolve( '@wordpress/components/package.json' )
					),
				],
			} )
		),
		'portal'
	),
};

const getAlias = ( options = {} ) => {
	let { pathPart } = options;
	pathPart = pathPart ? `${ pathPart }/` : '';
	return {
		...bundledWordPressAliases,
		'@woocommerce/product-elements': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }blocks/product-elements-blocks`
		),
		'@woocommerce/base-components': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }base/components/`
		),
		'@woocommerce/base-context': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }base/context/`
		),
		'@woocommerce/base-hocs': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }base/hocs/`
		),
		'@woocommerce/base-hooks': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }base/hooks/`
		),
		'@woocommerce/base-utils': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }base/utils/`
		),
		'@woocommerce/block-data': path.resolve(
			__dirname,
			`../packages/public-api/block-data`
		),
		'@woocommerce/blocks-checkout': path.resolve(
			__dirname,
			`../packages/public-api/blocks-checkout`
		),
		'@woocommerce/blocks-checkout-events': path.resolve(
			__dirname,
			`../packages/public-api/blocks-checkout-events`
		),
		'@woocommerce/blocks-components': path.resolve(
			__dirname,
			`../packages/public-api/blocks-components`
		),
		'@woocommerce/blocks-registry': path.resolve(
			__dirname,
			`../packages/public-api/blocks-registry`
		),
		'@woocommerce/blocks': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }/blocks`
		),
		'@woocommerce/editor-components': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }editor-components/`
		),
		'@woocommerce/block-hocs': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }hocs`
		),
		'@woocommerce/block-settings': path.resolve(
			__dirname,
			'../assets/js/settings/blocks'
		),
		'@woocommerce/icons': path.resolve( __dirname, `../assets/js/icons` ),
		'@woocommerce/resource-previews': path.resolve(
			__dirname,
			`../assets/js/${ pathPart }previews/`
		),
		'@woocommerce/price-format': path.resolve(
			__dirname,
			`../packages/public-api/price-format`
		),
		'@woocommerce/settings': path.resolve(
			__dirname,
			`../packages/public-api/settings`
		),
		'@woocommerce/shared-context': path.resolve(
			__dirname,
			`../packages/public-api/shared-context`
		),
		'@woocommerce/shared-hocs': path.resolve(
			__dirname,
			`../packages/public-api/shared-hocs`
		),
		'@woocommerce/types': path.resolve(
			__dirname,
			`../packages/public-api/types/`
		),
		'@woocommerce/utils': path.resolve( __dirname, `../assets/js/utils/` ),
		'@woocommerce/entities': path.resolve(
			__dirname,
			`../packages/internal/entities/`
		),
		'react/jsx-dev-runtime': require.resolve( 'react/jsx-dev-runtime' ),
		'react/jsx-runtime': require.resolve( 'react/jsx-runtime' ),
	};
};

// Activates the `"wc-source"` conditional export declared in each
// `packages/js/*` package.json. Webpack walks the package's exports map and
// picks `./src/index.ts` directly — eliminating the need to pre-build the few
// `@woocommerce/*` packages that blocks bundles (i.e. not externalized via
// `wcDepMap`). The condition is namespaced (`wc-` prefix) so it never collides
// with third-party packages that publish their own `"source"` conditional
// export. `'...'` extends the default webpack condition list.
const getResolve = ( { alias, resolvePlugins = [] } = {} ) => ( {
	conditionNames: [ 'wc-source', '...' ],
	plugins: resolvePlugins,
	...( alias ? { alias } : {} ),
} );

const requestToExternal = ( request ) => {
	if ( request in wcDepMap ) {
		return wcDepMap[ request ];
	}
	if ( request === 'react-dom/client' ) {
		// React 18 split createRoot/hydrateRoot into react-dom/client.
		// WordPress's wp-react-dom UMD aggregates both entrypoints onto the
		// same window.ReactDOM global. DEWP's default mapper doesn't know
		// about the subpath yet
		// (https://github.com/WordPress/gutenberg/pull/77326),
		// so map it here.
		return 'ReactDOM';
	}
};

const requestToHandle = ( request ) => {
	if ( request in wcHandleMap ) {
		return wcHandleMap[ request ];
	}
	if ( request === 'react-dom/client' ) {
		return 'react-dom';
	}
};

const getProgressBarPluginConfig = ( name ) => {
	return {
		format:
			chalk.blue( `Building ${ name }` ) +
			' [:bar] ' +
			chalk.green( ':percent' ) +
			' :msg (:elapsed seconds)',
		summary: false,
		customSummary: ( time ) => {
			console.log(
				chalk.green.bold(
					`${ name } assets build completed (${ time })`
				)
			);
		},
	};
};

const omit = ( object, keys ) =>
	Object.fromEntries(
		Object.entries( object ?? {} ).filter(
			( [ key ] ) => ! keys.includes( key )
		)
	);

const getCacheGroups = () => ( {
	'base-components': {
		test: /\/assets\/js\/base\/components\//,
		name( module, chunks, cacheGroupKey ) {
			const moduleFileName = module
				.identifier()
				.split( '/' )
				.reduceRight( ( item ) => item );
			const allChunksNames = chunks
				.map( ( item ) => item.name )
				.join( '~' );
			return `${ cacheGroupKey }-${ allChunksNames }-${ moduleFileName }`;
		},
	},
	'base-context': {
		test: /\/assets\/js\/base\/context\//,
		name( module, chunks, cacheGroupKey ) {
			const moduleFileName = module
				.identifier()
				.split( '/' )
				.reduceRight( ( item ) => item );
			const allChunksNames = chunks
				.map( ( item ) => item.name )
				.join( '~' );
			return `${ cacheGroupKey }-${ allChunksNames }-${ moduleFileName }`;
		},
	},
	'base-hooks': {
		test: /\/assets\/js\/base\/hooks\//,
		name( module, chunks, cacheGroupKey ) {
			const moduleFileName = module
				.identifier()
				.split( '/' )
				.reduceRight( ( item ) => item );
			const allChunksNames = chunks
				.map( ( item ) => item.name )
				.join( '~' );
			return `${ cacheGroupKey }-${ allChunksNames }-${ moduleFileName }`;
		},
	},
	'base-utils': {
		test: /\/assets\/js\/base\/utils\//,
		name( module, chunks, cacheGroupKey ) {
			const moduleFileName = module
				.identifier()
				.split( '/' )
				.reduceRight( ( item ) => item );
			const allChunksNames = chunks
				.map( ( item ) => item.name )
				.join( '~' );
			return `${ cacheGroupKey }-${ allChunksNames }-${ moduleFileName }`;
		},
	},
} );

module.exports = {
	NODE_ENV,
	CHECK_CIRCULAR_DEPS,
	ASSET_CHECK,
	bundledWordPressAliases,
	getAlias,
	getResolve,
	requestToHandle,
	requestToExternal,
	getProgressBarPluginConfig,
	getCacheGroups,
	omit,
};
