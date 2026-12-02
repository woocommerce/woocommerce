/**
 * Project options for the patched @wordpress/build. wp-build calls
 * `getBundleOptions()` for each generated package (see bin/targets.mjs).
 *
 * This file holds what webpack.config.js held: aliases, Sass options, and the
 * map from imports to the `wc.*` and `wp.*` globals and their script handles.
 */
import fs from 'fs';
import path from 'path';
import { createHash } from 'crypto';
import { createRequire } from 'module';
import {
	ADMIN,
	BLOCKS,
	PACKAGES_JS,
	SCAN,
	getSharedModules,
} from './bin/targets.mjs';

const require = createRequire( import.meta.url );
const blocksRequire = createRequire( path.join( BLOCKS, 'package.json' ) );
const adminRequire = createRequire( path.join( ADMIN, 'package.json' ) );
const { getAlias } = blocksRequire( './bin/webpack-helpers.js' );
const WOO_PACKAGES = require( path.join(
	PACKAGES_JS,
	'dependency-extraction-webpack-plugin/assets/packages.js'
) );

const internalBuildRequire = createRequire(
	path.join( PACKAGES_JS, 'internal-build/package.json' )
);
// The same PostCSS plugins webpack ran, from the same @wordpress/theme version.
const POSTCSS = {
	admin: [
		...internalBuildRequire( '@wordpress/postcss-plugins-preset' ),
		internalBuildRequire(
			'@wordpress/theme/postcss-plugins/postcss-ds-token-fallbacks'
		).default,
	],
	blocks: blocksRequire( './postcss.config.js' )( { env: 'development' } )
		.plugins,
};

const camel = ( s ) => s.replace( /-([a-z])/g, ( _, l ) => l.toUpperCase() );

// Same lists as @wordpress/dependency-extraction-webpack-plugin.
const WP_BUNDLED = [
	'@wordpress/admin-ui',
	'@wordpress/dataviews',
	'@wordpress/fields',
	'@wordpress/global-styles-engine',
	'@wordpress/global-styles-ui',
	'@wordpress/grid',
	'@wordpress/icons',
	'@wordpress/interface',
	'@wordpress/kebab-case',
	'@wordpress/style-runtime',
	'@wordpress/ui',
	'@wordpress/undo-manager',
	'@wordpress/views',
	'@wordpress/theme',
];
const WP_MODULES = [
	'@wordpress/interactivity',
	'@wordpress/interactivity-router',
	'@wordpress/a11y',
];

// Same as @woocommerce/dependency-extraction-webpack-plugin.
const WOO_GLOBALS = {
	'block-data': 'wcBlocksData',
	'blocks-registry': 'wcBlocksRegistry',
	settings: 'wcSettings',
};
const WOO_HANDLES = {
	data: 'wc-store-data',
	'block-data': 'wc-blocks-data-store',
	'csv-export': 'wc-csv',
};
// Extra blocks mappings from client/blocks/bin/webpack-helpers.js.
const BLOCKS_EXTRA = {
	'@woocommerce/tracks': false,
	'@woocommerce/blocks-checkout-events': [ 'blocksCheckoutEvents', 'wc-blocks-checkout-events' ],
	'@woocommerce/shared-context': [ 'wcBlocksSharedContext', 'wc-blocks-shared-context' ],
	'@woocommerce/shared-hocs': [ 'wcBlocksSharedHocs', 'wc-blocks-shared-hocs' ],
	'@woocommerce/types': [ 'wcTypes', 'wc-types' ],
	'@woocommerce/sanitize': [ 'sanitize', 'wc-sanitize' ],
	'@woocommerce/entities': [ 'wcEntities', 'wc-entities' ],
};

// `wc-cart-checkout-base` holds the code of these two scripts, so it bundles
// them instead of loading them, which would be a dependency cycle.
const IN_BASE = [ '@woocommerce/blocks-checkout', '@woocommerce/blocks-components' ];

function externals( group, format, base ) {
	return ( request ) => {
		if ( base && IN_BASE.includes( request ) ) {
			return false;
		}
		if ( request === 'moment-timezone' ) {
			return { global: 'moment', handle: 'moment' };
		}
		if (
			group === 'admin' &&
			( request === 'react/jsx-runtime' ||
				request === 'react/jsx-dev-runtime' )
		) {
			return false;
		}
		if ( request.startsWith( '@woocommerce/stores/' ) ) {
			return { module: true };
		}
		if ( group === 'blocks' && request in BLOCKS_EXTRA ) {
			const value = BLOCKS_EXTRA[ request ];
			return value && { global: `wc.${ value[ 0 ] }`, handle: value[ 1 ] };
		}
		if ( WOO_PACKAGES.includes( request ) ) {
			const name = request.slice( '@woocommerce/'.length );
			return {
				global: `wc.${ WOO_GLOBALS[ name ] || camel( name ) }`,
				handle: WOO_HANDLES[ name ] || `wc-${ name }`,
			};
		}
		if ( ! request.startsWith( '@wordpress/' ) ) {
			return undefined;
		}
		if ( WP_MODULES.includes( request ) && format === 'esm' ) {
			return { module: true };
		}
		const name = request.slice( '@wordpress/'.length );
		if ( WP_BUNDLED.some( ( p ) => request === p || request.startsWith( p + '/' ) ) || name.includes( '/' ) ) {
			return false;
		}
		return { global: `wp.${ camel( name ) }`, handle: `wp-${ name }` };
	};
}

const SASS_SILENCE = {
	quietDeps: true,
	silenceDeprecations: [
		'import',
		'global-builtin',
		'color-functions',
		'mixed-decls',
		'slash-div',
	],
};

const SASS = {
	admin: {
		...SASS_SILENCE,
		loadPaths: [
			path.join( PACKAGES_JS, 'internal-build/styles' ),
			path.join( ADMIN, 'node_modules' ),
		],
		additionalData:
			'@use "sass:math";@import "_colors"; @import "_variables"; @import "_breakpoints"; @import "_mixins"; ',
		additionalDataExclude: /@automattic\+/,
	},
	blocks: {
		...SASS_SILENCE,
		loadPaths: [
			path.join( BLOCKS, 'assets/css/abstracts' ),
			path.join( BLOCKS, 'node_modules' ),
		],
		additionalData:
			'@use "sass:math";@use "sass:string";@use "sass:color";@use "sass:map";@import "_colors"; @import "_variables"; @import "_breakpoints"; @import "_mixins"; ',
		additionalDataExclude: /assets[\\/]css[\\/]abstracts[\\/]/,
	},
};

const ALIASES = {
	admin: {
		'~': path.join( ADMIN, 'client' ),
		'react/jsx-runtime': adminRequire.resolve( 'react/jsx-runtime' ),
		'react/jsx-dev-runtime': adminRequire.resolve( 'react/jsx-dev-runtime' ),
	},
	blocks: Object.fromEntries(
		Object.entries( getAlias() ).filter(
			( [ key ] ) => ! key.startsWith( 'react/' )
		)
	),
};

/*
 * Generated entry files import the files of a webpack array entry. Webpack
 * kept every file of such an entry; keep them here too, even when the
 * `sideEffects` field of their package says they have none.
 */
const keepEntryImports = {
	name: 'keep-entry-imports',
	resolveId: {
		filter: { id: /^\// },
		async handler( source, importer, options ) {
			if ( ! importer?.endsWith( `${ path.sep }entry.js` ) ) {
				return null;
			}
			const resolved = await this.resolve( source, importer, {
				...options,
				skipSelf: true,
			} );
			return resolved && { ...resolved, moduleSideEffects: true };
		},
	},
};

/*
 * Webpack's `asset` rule: images up to 8 KB stay inline, larger ones become
 * files that load only when shown. Only script modules can do this, through
 * `import.meta.url`. Entries and chunks are all one folder deep, so
 * `../images/` reaches the files from any of them.
 */
const INLINE_LIMIT = 8 * 1024;
const imageFiles = {
	name: 'image-files',
	load: {
		filter: { id: /\.(png|jpe?g|gif|svg|woff2?)$/ },
		handler( id ) {
			const source = fs.readFileSync( id );
			if ( source.length <= INLINE_LIMIT ) {
				return null;
			}
			const hash = createHash( 'sha256' ).update( source ).digest( 'hex' ).slice( 0, 20 );
			const fileName = `images/${ hash }${ path.extname( id ) }`;
			this.emitFile( { type: 'asset', fileName, source } );
			return {
				code: `export default new URL( ${ JSON.stringify( `../${ fileName }` ) }, import.meta.url ).href;`,
				moduleType: 'js',
			};
		},
	},
};

/*
 * The scan pass records each cart and checkout script's module graph, so
 * targets.mjs can tell which modules they share. See getSharedModules().
 */
const LANG = { '.ts': 'ts', '.tsx': 'tsx', '.js': 'jsx', '.jsx': 'jsx', '.mjs': 'js', '.cjs': 'js' };

// Names a module imports from each source: `*` when it needs the whole
// module (namespace imports, `export *`, `import()`, `require()`).
function importedNames( ast ) {
	const uses = {};
	const add = ( source, name ) => ( uses[ source ] ||= new Set() ).add( name );
	const walk = ( node ) => {
		if ( ! node || typeof node !== 'object' ) {
			return;
		}
		if ( Array.isArray( node ) ) {
			return node.forEach( walk );
		}
		if ( node.type === 'ImportDeclaration' ) {
			if ( node.importKind === 'type' ) {
				return;
			}
			const specifiers = node.specifiers.filter( ( s ) => s.importKind !== 'type' );
			if ( node.specifiers.length === 0 ) {
				add( node.source.value, '' );
			}
			for ( const s of specifiers ) {
				if ( s.type === 'ImportDefaultSpecifier' ) {
					add( node.source.value, 'default' );
				} else if ( s.type === 'ImportNamespaceSpecifier' ) {
					add( node.source.value, '*' );
				} else {
					add( node.source.value, s.imported.name ?? s.imported.value );
				}
			}
			return;
		}
		if ( node.type === 'ExportNamedDeclaration' && node.source ) {
			if ( node.exportKind !== 'type' ) {
				for ( const s of node.specifiers ) {
					if ( s.exportKind !== 'type' ) {
						add( node.source.value, s.local.name ?? s.local.value );
					}
				}
			}
			return;
		}
		if ( node.type === 'ExportAllDeclaration' ) {
			if ( node.exportKind !== 'type' ) {
				add( node.source.value, '*' );
				// Marks `export * from`, whose names this module re-exports.
				if ( ! node.exported ) {
					add( node.source.value, '*export' );
				}
			}
			return;
		}
		if ( node.type === 'ImportExpression' && node.source.type === 'Literal' ) {
			add( node.source.value, '*' );
		}
		if (
			node.type === 'CallExpression' &&
			node.callee.type === 'Identifier' &&
			node.callee.name === 'require' &&
			node.arguments[ 0 ]?.type === 'Literal'
		) {
			add( node.arguments[ 0 ].value, '*' );
		}
		for ( const key in node ) {
			if ( key !== 'parent' ) {
				walk( node[ key ] );
			}
		}
	};
	walk( ast );
	return uses;
}

const scanGraph = ( name ) => {
	const uses = {};
	return {
		name: 'scan-graph',
		transform: {
			order: 'pre',
			async handler( code, id ) {
				const lang = LANG[ path.extname( id ) ];
				if ( ! lang || ! path.isAbsolute( id ) ) {
					return null;
				}
				const names = importedNames( this.parse( code, { lang } ) );
				const resolved = {};
				for ( const [ source, set ] of Object.entries( names ) ) {
					const r = await this.resolve( source, id );
					if ( r && ! r.external ) {
						resolved[ r.id ] = [ ...set ];
					}
				}
				uses[ id ] = resolved;
				return null;
			},
		},
		buildEnd() {
			const graph = {};
			for ( const id of this.getModuleIds() ) {
				const info = this.getModuleInfo( id );
				graph[ id ] = {
					isEntry: info.isEntry,
					imports: [ ...info.importedIds, ...info.dynamicallyImportedIds ],
					uses: uses[ id ] || {},
					exports: info.inputFormat === 'cjs' ? null : info.exports,
				};
			}
			fs.mkdirSync( SCAN, { recursive: true } );
			fs.writeFileSync( path.join( SCAN, `${ name }.json` ), JSON.stringify( graph ) );
		},
	};
};

// Reads the modules `wc-cart-checkout-base` holds from its global.
const SHARED = process.env.WC_BUILD_SCAN ? null : getSharedModules();
const SHARED_NAMES = Object.fromEntries(
	Object.values( SHARED || {} ).map( ( { key, names } ) => [ key, names ] )
);
const useShared = {
	name: 'use-shared',
	resolveId: {
		order: 'pre',
		async handler( source, importer, options ) {
			if ( options.isEntry || ! importer || source.startsWith( '\0' ) ) {
				return null;
			}
			const resolved = await this.resolve( source, importer, {
				...options,
				skipSelf: true,
			} );
			const key = resolved && ! resolved.external && SHARED[ resolved.id ]?.key;
			return key ? `\0wc-shared:${ key }` : null;
		},
	},
	load: {
		filter: { id: /^\0wc-shared:/ },
		handler( id ) {
			const key = id.slice( '\0wc-shared:'.length );
			const value = `window.wc.cartCheckoutBase.${ key }_`;
			const names = SHARED_NAMES[ key ];
			// An ES module, so `export *` from it keeps its names.
			if ( names && ! names.includes( '*' ) ) {
				return {
					code: [
						`const m = ${ value };`,
						...names.filter( Boolean ).map( ( n, i ) =>
							`const n${ i } = m[${ JSON.stringify( n ) }];\nexport { n${ i } as ${ JSON.stringify( n ) } };`
						),
					].join( '\n' ),
					moduleType: 'js',
				};
			}
			return { code: `module.exports = ${ value };`, moduleType: 'js' };
		},
	},
};

const isEditorStyle = ( id ) =>
	id.endsWith( 'editor.scss' ) ||
	id.includes( `${ path.sep }assets${ path.sep }js${ path.sep }editor-components${ path.sep }` );

export default {
	getBundleOptions( packageJson ) {
		const { group, kind, editorStyles, codeSplitting, shared, base } = packageJson.wcBuild || {};
		if ( ! group ) {
			return {};
		}
		let splitStyles;
		if ( editorStyles === false ) {
			splitStyles = ( id ) => ( isEditorStyle( id ) ? false : 'style' );
		} else if ( editorStyles === 'only' ) {
			splitStyles = ( id ) => ( isEditorStyle( id ) ? 'style' : false );
		}
		return {
			plugins: [
				keepEntryImports,
				codeSplitting && imageFiles,
				shared && process.env.WC_BUILD_SCAN && scanGraph( packageJson.name.split( '/' )[ 1 ] ),
				shared && SHARED && useShared,
			].filter( Boolean ),
			codeSplitting,
			minifiedOnly: true,
			// WC_BUILD_SOURCEMAP=1 writes sourcemaps, to see what a bundle holds.
			sourcemap: !! process.env.WC_BUILD_SOURCEMAP,
			// Webpack ignored tsconfig `paths`; some map packages to `.d.ts` files.
			tsconfig: false,
			// Babel dropped imports of type-only exports; Rolldown needs a shim.
			shimMissingExports: true,
			postcssPlugins: POSTCSS[ group ],
			conditionNames: [ 'wc-source' ],
			resolve: {
				alias: ALIASES[ group ],
				extensions: [ '.tsx', '.ts', '.jsx', '.js', '.json' ],
			},
			define: {
				__i18n_text_domain__: JSON.stringify( 'woocommerce' ),
				'process.env.NODE_ENV': JSON.stringify( 'production' ),
				// Webpack 5 replaced Node's `global` with the browser global.
				global: 'globalThis',
			},
			moduleTypes: {
				'.js': 'jsx',
				'.md': 'text',
				'.png': 'dataurl',
				'.jpg': 'dataurl',
				'.jpeg': 'dataurl',
				'.gif': 'dataurl',
				'.woff': 'dataurl',
				'.woff2': 'dataurl',
			},
			styles:
				kind === 'style' || kind === 'module' || group === 'admin'
					? 'extract'
					: 'ignore',
			splitStyles,
			sass: SASS[ group ],
			externals: externals(
				group,
				kind === 'module' ? 'esm' : 'iife',
				base
			),
		};
	},
};
