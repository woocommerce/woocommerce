/**
 * Lists every script, script module and stylesheet the admin and blocks
 * builds make. Each target becomes one wp-build package.
 *
 * Blocks entries come from the same entry lists webpack used, so the two
 * builds cover the same files.
 */
import fs from 'fs';
import path from 'path';
import { createRequire } from 'module';
import { fileURLToPath } from 'url';
import { createHash } from 'crypto';

const HERE = path.dirname( fileURLToPath( import.meta.url ) );
export const ROOT = path.resolve( HERE, '..' );
export const CLIENT = path.resolve( ROOT, '..' );
export const ADMIN = path.join( CLIENT, 'admin' );
export const BLOCKS = path.join( CLIENT, 'blocks' );
export const PACKAGES_JS = path.resolve( CLIENT, '../../../packages/js' );
export const ASSETS = path.resolve( CLIENT, '../assets/client' );

const camel = ( s ) => s.replace( /-([a-z])/g, ( _, l ) => l.toUpperCase() );
const kebab = ( s ) =>
	s
		.replace( /([a-z0-9])([A-Z])/g, '$1-$2' )
		.replace( /([A-Z])([A-Z][a-z])/g, '$1-$2' )
		.toLowerCase();

/*
 * Admin. Mirrors `getEntryPoints()` in client/admin/webpack.config.js.
 */
const ADMIN_PACKAGES = [
	'admin-layout',
	'components',
	'csv-export',
	'currency',
	'customer-effort-score',
	'date',
	'experimental',
	'explat',
	'navigation',
	'notices',
	'number',
	'data',
	'tracks',
	'onboarding',
	'sanitize',
	'settings-ui',
	'remote-logging',
	'email-editor',
];
const ADMIN_HANDLES = { 'csv-export': 'wc-csv', data: 'wc-store-data' };

export const resolveFile = ( file ) => {
	if ( fs.existsSync( file ) && fs.statSync( file ).isFile() ) {
		return file;
	}
	for ( const ext of [ '.ts', '.tsx', '.js', '.jsx' ] ) {
		if ( fs.existsSync( file + ext ) ) return file + ext;
		const index = path.join( file, `index${ ext }` );
		if ( fs.existsSync( index ) ) return index;
	}
	throw new Error( `Cannot find entry ${ file }` );
};

function adminTargets() {
	const targets = [];
	for ( const name of ADMIN_PACKAGES ) {
		const dir = path.join( PACKAGES_JS, name );
		const pkg = JSON.parse(
			fs.readFileSync( path.join( dir, 'package.json' ), 'utf8' )
		);
		const source = path.resolve( dir, pkg.exports[ '.' ][ 'wc-source' ] );
		const style = path.join( dir, 'src/style.scss' );
		targets.push( {
			id: `admin-${ name }`,
			group: 'admin',
			kind: 'script',
			imports: [
				fs.existsSync( style ) && style,
				name === 'settings-ui' &&
					path.join( dir, 'src/dataform-runtime.ts' ),
			].filter( Boolean ),
			exportFrom: source,
			handle: ADMIN_HANDLES[ name ] || `wc-${ name }`,
			global: `wc.${ camel( name ) }`,
			js: `admin/${ name }/index.js`,
			css: `admin/${ name }/style`,
		} );
	}
	/*
	 * The admin apps load pages with `import()`. They build together as
	 * script modules with code splitting, so each page is a chunk the browser
	 * loads when it shows, and code the apps share exists once. Entry names
	 * are the paths PHP loads, so relative chunk imports stay valid.
	 */
	targets.push( {
		id: 'admin-apps',
		group: 'admin',
		kind: 'module',
		codeSplitting: true,
		entries: {
			'app/index': path.join( ADMIN, 'client/index.tsx' ),
			'embed/index': path.join( ADMIN, 'client/embed.tsx' ),
			'wp-admin-scripts/settings-embed': path.join(
				ADMIN,
				'client/wp-admin-scripts/settings-embed'
			),
		},
		// Where PHP loads each entry's stylesheet from.
		styles: {
			'app/index': 'app/style',
			'embed/index': 'embed/style',
			'wp-admin-scripts/settings-embed': 'settings-embed/style',
		},
	} );
	const MODULE_SCRIPTS = [ 'settings-embed' ];
	const scriptsDir = path.join( ADMIN, 'client/wp-admin-scripts' );
	for ( const name of fs.readdirSync( scriptsDir ) ) {
		if (
			! fs.statSync( path.join( scriptsDir, name ) ).isDirectory() ||
			MODULE_SCRIPTS.includes( name )
		) {
			continue;
		}
		targets.push( {
			id: `admin-script-${ name }`,
			group: 'admin',
			kind: 'script',
			entry: path.join( scriptsDir, name ),
			handle: `wc-admin-${ name }`,
			global: `wc.${ camel( name ) }`,
			js: `admin/wp-admin-scripts/${ name }.js`,
			css: `admin/${ name }/style`,
		} );
	}
	return targets;
}

/*
 * Blocks. Reads client/blocks/bin/webpack-entries.js and
 * webpack-interactivity-entries.js.
 */
function blocksTargets() {
	const cwd = process.cwd();
	process.chdir( BLOCKS );
	const require = createRequire( path.join( BLOCKS, 'package.json' ) );
	const { getEntryConfig } = require( './bin/webpack-entries.js' );
	const {
		scriptModuleEntries,
		styleEntries,
		editorStyleEntries,
	} = require( './bin/webpack-interactivity-entries.js' );
	const abs = ( files ) =>
		[].concat( files ).map( ( f ) => path.resolve( BLOCKS, f ) );
	const entries = ( type ) => Object.entries( getEntryConfig( type ) );
	const targets = [];
	const script = ( type, name, files, js, global ) =>
		targets.push( {
			id: `blocks-${ type }-${ name }`,
			group: 'blocks',
			kind: 'script',
			imports: abs( files ).slice( 0, -1 ),
			entry: abs( files ).at( -1 ),
			// Webpack bundles the files of an array entry together and exports
			// the last one; the earlier ones only run for their side effects.
			handle: null,
			global,
			js: `blocks/${ js }`,
		} );

	for ( const [ name, file ] of entries( 'core' ) ) {
		script( 'core', name, file, `${ kebab( name ) }.js`, `wc.${ name }` );
	}
	for ( const [ name, files ] of entries( 'main' ) ) {
		script( 'main', name, files, `${ name }.js`, `wc.blocks.${ name }` );
	}
	for ( const [ name, files ] of entries( 'frontend' ) ) {
		script( 'frontend', name, files, `${ name }-frontend.js`, `wc.${ name }` );
	}
	for ( const [ name, files ] of entries( 'cartAndCheckoutFrontend' ) ) {
		const js = [ 'blocksCheckout', 'blocksComponents' ].includes( name )
			? `${ kebab( name ) }.js`
			: `${ name }-frontend.js`;
		script( 'cart-checkout', name, files, js, `wc.${ name }` );
		targets.at( -1 ).shared = 'cart-checkout';
	}
	const shared = getSharedModules();
	if ( shared ) {
		targets.push( {
			id: 'blocks-cart-checkout-base',
			group: 'blocks',
			kind: 'script',
			sharedModules: shared,
			handle: 'wc-cart-checkout-base',
			global: 'wc.cartCheckoutBase',
			js: 'blocks/wc-cart-checkout-base-frontend.js',
		} );
	}
	for ( const type of [ 'payments', 'extensions', 'editor' ] ) {
		for ( const [ name, files ] of entries( type ) ) {
			script( type, name, files, `${ name }.js`, false );
		}
	}
	script(
		'iife',
		'dependency-detection',
		'./assets/js/dependency-detection/index.ts',
		'dependency-detection.js',
		false
	);

	// The unified editor assets feature (off by default) loads every block's
	// editor script as one `wc-block-library` script and one stylesheet.
	targets.push( {
		id: 'blocks-main-wc-block-library',
		group: 'blocks',
		kind: 'script',
		imports: [],
		exportFrom: null,
		entry: null,
		js: 'blocks/wc-block-library.js',
		global: false,
		allImports: entries( 'main' ).flatMap( ( [ , files ] ) => abs( files ) ),
	} );

	// Stylesheets: one CSS file per styling entry, plus one editor stylesheet
	// that collects the editor styles of every entry.
	const styling = entries( 'styling' );
	for ( const [ name, files ] of styling ) {
		targets.push( {
			id: `blocks-style-${ name }`,
			group: 'blocks',
			kind: 'style',
			imports: abs( files ),
			css: `blocks/${ name }`,
			editorStyles: false,
		} );
	}
	targets.push( {
		id: 'blocks-style-wc-block-library-style',
		group: 'blocks',
		kind: 'style',
		imports: [
			...styling.flatMap( ( [ , files ] ) => abs( files ) ),
			...Object.values( editorStyleEntries ).map( ( f ) => path.resolve( BLOCKS, f ) ),
		],
		css: `blocks/wc-block-library-style`,
	} );
	targets.push( {
		id: 'blocks-style-wc-blocks-editor-style',
		group: 'blocks',
		kind: 'style',
		imports: styling.flatMap( ( [ , files ] ) => abs( files ) ),
		css: `blocks/wc-blocks-editor-style`,
		editorStyles: 'only',
	} );

	// Webpack named lazy chunks of product element blocks, and PHP loads
	// their stylesheets by those names (`product-price.css`). Lazy chunks are
	// gone, so build each stylesheet from the module the chunk loaded.
	const elementsDir = path.join(
		BLOCKS,
		'assets/js/blocks/product-elements-blocks'
	);
	const componentInit = fs.readFileSync(
		path.join( elementsDir, 'component-init.js' ),
		'utf8'
	);
	for ( const [ , name, file ] of componentInit.matchAll(
		/webpackChunkName: "([a-z-]+)" \*\/\s*'([^']+)'/g
	) ) {
		targets.push( {
			id: `blocks-style-chunk-${ name }`,
			group: 'blocks',
			kind: 'style',
			imports: [ path.resolve( elementsDir, file ) ],
			css: `blocks/${ name }`,
			editorStyles: false,
		} );
	}

	// Interactivity API blocks are script modules already.
	const modules = {
		...scriptModuleEntries,
		'woocommerce/product-elements':
			'./assets/js/blocks/product-elements-blocks/frontend.ts',
		'woocommerce/product-sale-badge':
			'./assets/js/blocks/product-elements-blocks/sale-badge/frontend.ts',
		'woocommerce/add-to-cart-with-options-quantity-selector':
			'./assets/js/blocks/add-to-cart-with-options/quantity-selector/frontend.ts',
		'woocommerce/product-collection-cart-reference':
			'./assets/js/blocks/product-collection/cart-reference-frontend.ts',
		'woocommerce/back-in-stock-form':
			'./assets/js/blocks/add-to-cart-with-options/back-in-stock-form/frontend.ts',
		'@woocommerce/stores/woocommerce':
			'./assets/js/base/stores/woocommerce/index.ts',
		'@woocommerce/stores/store-notices':
			'./assets/js/base/stores/store-notices.ts',
		'@woocommerce/stores/woocommerce/products':
			'./assets/js/base/stores/products.ts',
		'@woocommerce/stores/woocommerce/shopper-lists':
			'./assets/js/base/stores/shopper-lists.ts',
	};
	for ( const [ name, file ] of Object.entries( modules ) ) {
		targets.push( {
			id: `blocks-module-${ name.replace( /[@/]/g, '-' ) }`,
			group: 'blocks',
			kind: 'module',
			entry: path.resolve( BLOCKS, file ),
			moduleId: name,
			js: `blocks/${ name }.js`,
			css: `blocks/${ name }`,
		} );
	}
	for ( const [ name, file ] of Object.entries( {
		...styleEntries,
		...editorStyleEntries,
	} ) ) {
		targets.push( {
			id: `blocks-module-style-${ name.replace( /[@/]/g, '-' ) }`,
			group: 'blocks',
			kind: 'style',
			imports: abs( file ),
			css: `blocks/${ name }`,
			editorStyles: true,
		} );
	}
	process.chdir( cwd );
	return targets;
}

/*
 * Code that the cart and checkout scripts share lives in one classic script,
 * `wc-cart-checkout-base`, as webpack's split chunks did. The others read it
 * from the `wc.cartCheckoutBase` global instead of bundling their own copy,
 * so the code exists once and keeps one state (React contexts, stores).
 *
 * The build scans the four scripts first (see bin/build.sh). Shared modules
 * are the ones webpack's `wc-cart-checkout-base` and `-vendors` groups held,
 * plus everything they import, so no module ends up on both sides.
 */
export const SCAN = path.join( ROOT, 'scan' );
const SHARED_RULE =
	/[\\/]node_modules[\\/]|assets[\\/]js[\\/](settings|previews|base|utils|blocks[\\/]cart-checkout-shared|icons)[\\/]|packages[\\/]public-api[\\/](block-data|blocks-checkout|blocks-components|settings)[\\/]/;
const isCode = ( id ) => path.isAbsolute( id ) && ! /\.(s?css|sass)$/.test( id );

// The names a module exports, following `export * from` chains. Null when
// the scan does not know them, as for CommonJS.
function fullExports( id, exportsOf, uses, seen = new Set() ) {
	const own = exportsOf[ id ];
	if ( ! own || seen.has( id ) ) {
		return own && [];
	}
	seen.add( id );
	const names = own.filter( ( n ) => n !== '*' );
	if ( own.includes( '*' ) ) {
		for ( const [ from, list ] of Object.entries( uses[ id ] || {} ) ) {
			if ( list.includes( '*export' ) ) {
				const more = fullExports( from, exportsOf, uses, seen );
				if ( ! more ) {
					return null;
				}
				names.push( ...more.filter( ( n ) => n !== 'default' ) );
			}
		}
	}
	return [ ...new Set( names ) ];
}

// A module that something imports whole: its full list of names, when known.
const expand = ( set = new Set(), exports ) => {
	const list = [ ...set ];
	if ( list.includes( '*' ) && exports ) {
		return [ ...new Set( [ ...list.filter( ( n ) => n !== '*' ), ...exports ] ) ].sort();
	}
	return list.sort();
};

export function getSharedModules() {
	if ( ! fs.existsSync( SCAN ) ) {
		return null;
	}
	const graph = {};
	const uses = {};
	const exportsOf = {};
	const entries = new Set();
	for ( const file of fs.readdirSync( SCAN ) ) {
		const scan = JSON.parse( fs.readFileSync( path.join( SCAN, file ), 'utf8' ) );
		for ( const [ id, info ] of Object.entries( scan ) ) {
			graph[ id ] = [ ...new Set( [ ...( graph[ id ] || [] ), ...info.imports ] ) ];
			uses[ id ] = { ...uses[ id ], ...info.uses };
			exportsOf[ id ] = info.exports;
			if ( info.isEntry || id.endsWith( `${ path.sep }entry.js` ) ) {
				entries.add( id );
			}
		}
	}
	const shared = new Set();
	const add = ( id ) => {
		if ( shared.has( id ) || entries.has( id ) || ! isCode( id ) ) {
			return;
		}
		shared.add( id );
		( graph[ id ] || [] ).forEach( add );
	};
	Object.keys( graph )
		.filter( ( id ) => SHARED_RULE.test( id ) )
		.forEach( add );
	// The names the other scripts import from each shared module. Only those
	// get exported, so the base keeps tree shaking.
	const names = {};
	for ( const [ importer, used ] of Object.entries( uses ) ) {
		if ( shared.has( importer ) ) {
			continue;
		}
		for ( const [ id, list ] of Object.entries( used ) ) {
			if ( shared.has( id ) ) {
				list
					.filter( ( n ) => n !== '*export' )
					.forEach( ( n ) => ( names[ id ] ||= new Set() ).add( n ) );
			}
		}
		// An import the parser did not see, such as one a plugin added.
		for ( const id of graph[ importer ] || [] ) {
			if ( shared.has( id ) && ! used[ id ] ) {
				( names[ id ] ||= new Set() ).add( '*' );
			}
		}
	}
	// Keys are short hashes of the repository path, stable between builds.
	return Object.fromEntries(
		[ ...shared ].sort().map( ( id ) => [
			id,
			{
				key: 'm' + createHash( 'sha256' ).update( path.relative( CLIENT, id ) ).digest( 'hex' ).slice( 0, 10 ),
				names: expand( names[ id ], fullExports( id, exportsOf, uses ) ),
			},
		] )
	);
}

export function getTargets() {
	return [ ...adminTargets(), ...blocksTargets() ];
}
