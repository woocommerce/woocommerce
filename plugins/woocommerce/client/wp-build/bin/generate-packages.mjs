/**
 * Writes one wp-build package per target into ./packages. Each package has a
 * package.json and, when needed, a small entry file that imports the real
 * sources.
 */
import fs from 'fs';
import path from 'path';
import { getTargets, resolveFile, ROOT, SCAN } from './targets.mjs';

const PACKAGES = path.join( ROOT, 'packages' );

const hasDefaultExport = ( file ) =>
	/export\s+default\b|export\s*\{[^}]*\bas\s+default\b/.test(
		fs.readFileSync( file, 'utf8' )
	);

fs.rmSync( PACKAGES, { recursive: true, force: true } );
// wp-build does not clear old output, and old chunks would ship.
fs.rmSync( path.join( ROOT, 'build' ), { recursive: true, force: true } );
const scanning = process.argv.includes( '--scan' );
if ( scanning ) {
	fs.rmSync( SCAN, { recursive: true, force: true } );
}
const targets = getTargets().filter( ( target ) => ! scanning || target.shared );
for ( const target of targets ) {
	const dir = path.join( PACKAGES, target.id );
	fs.mkdirSync( dir, { recursive: true } );
	const rel = ( file ) => {
		const r = path.relative( dir, file );
		return r.startsWith( '.' ) ? r : `./${ r }`;
	};
	const imports = [ ...( target.imports || [] ), ...( target.allImports || [] ) ].map( resolveFile );
	const entry = target.entry && resolveFile( target.entry );
	const exportFrom = target.exportFrom && resolveFile( target.exportFrom );

	let entryPath;
	if ( target.sharedModules ) {
		// Each shared module the other scripts import, under its key, with only
		// the names they use. `__esModule` lets them import its default export.
		const lines = Object.entries( target.sharedModules ).flatMap(
			( [ file, { key, names } ] ) => {
				const from = JSON.stringify( file );
				if ( names.includes( '*' ) ) {
					return [
						`import * as ${ key } from ${ from };`,
						`export const ${ key }_ = { __esModule: true, ...${ key } };`,
					];
				}
				const named = names.filter( Boolean );
				if ( ! named.length ) {
					return names.length ? [ `import ${ from };` ] : [];
				}
				const local = ( n, i ) => `${ key }$${ i }`;
				return [
					`import { ${ named.map( ( n, i ) => `${ JSON.stringify( n ) } as ${ local( n, i ) }` ).join( ', ' ) } } from ${ from };`,
					`export const ${ key }_ = { __esModule: true, ${ named.map( ( n, i ) => `${ JSON.stringify( n ) }: ${ local( n, i ) }` ).join( ', ' ) } };`,
				];
			}
		);
		fs.writeFileSync( path.join( dir, 'entry.js' ), lines.join( '\n' ) + '\n' );
		entryPath = './entry.js';
	} else if ( target.entries ) {
		entryPath = null;
	} else if ( imports.length === 0 && ! exportFrom && entry ) {
		entryPath = rel( entry );
	} else {
		const from = exportFrom || entry;
		const lines = imports.map( ( f ) => `import ${ JSON.stringify( f ) };` );
		if ( from ) {
			lines.push( `export * from ${ JSON.stringify( from ) };` );
			if ( hasDefaultExport( from ) ) {
				lines.push(
					`export { default } from ${ JSON.stringify( from ) };`
				);
			}
		}
		fs.writeFileSync( path.join( dir, 'entry.js' ), lines.join( '\n' ) + '\n' );
		entryPath = './entry.js';
	}

	const pkg = {
		name: `@wc-build/${ target.id }`,
		private: true,
		wcBuild: {
			group: target.group,
			kind: target.kind,
			editorStyles: target.editorStyles,
			shared: target.shared,
			base: !! target.sharedModules,
		},
	};
	if ( target.entries ) {
		pkg.wcBuild.codeSplitting = true;
		pkg.wpScriptModuleExports = Object.fromEntries(
			Object.entries( target.entries ).map( ( [ name, file ] ) => [
				`./${ name }`,
				rel( resolveFile( file ) ),
			] )
		);
	} else if ( target.kind === 'module' ) {
		pkg.wpScriptModuleExports = entryPath;
	} else {
		pkg.exports = { '.': entryPath };
		pkg.wpScript = true;
		pkg.wpScriptGlobal = target.global || false;
		if ( target.handle ) {
			pkg.wpScriptHandle = target.handle;
		}
		// Blocks' webpack build injected wp-polyfill into every script.
		if ( target.group === 'blocks' && target.kind === 'script' ) {
			pkg.wpScriptExtraDependencies = [ 'wp-polyfill' ];
		}
		if ( target.shared && ! scanning ) {
			pkg.wpScriptExtraDependencies.push( 'wc-cart-checkout-base' );
		}
	}
	fs.writeFileSync(
		path.join( dir, 'package.json' ),
		JSON.stringify( pkg, null, '\t' ) + '\n'
	);
}
fs.writeFileSync(
	path.join( ROOT, 'targets.json' ),
	JSON.stringify( targets, null, '\t' ) + '\n'
);
console.log( `Generated ${ targets.length } wp-build packages.` );
