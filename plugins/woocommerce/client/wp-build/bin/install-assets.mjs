/**
 * Copies wp-build's output to the paths WooCommerce's PHP loads, under
 * plugins/woocommerce/assets/client/{admin,blocks}, and writes the files the
 * webpack plugins used to write: block.json copies, the blocks manifest, and
 * the combined asset file of the Interactivity API script modules.
 */
import fs from 'fs';
import path from 'path';
import { execFileSync } from 'child_process';
import { createHash } from 'crypto';
import { createRequire } from 'module';
import { ROOT, ASSETS, BLOCKS } from './targets.mjs';

const BUILD = path.join( ROOT, 'build' );
const targets = JSON.parse(
	fs.readFileSync( path.join( ROOT, 'targets.json' ), 'utf8' )
);

for ( const dir of [ 'admin', 'blocks' ] ) {
	fs.rmSync( path.join( ASSETS, dir ), { recursive: true, force: true } );
}

const copy = ( from, to ) => {
	if ( ! fs.existsSync( from ) ) {
		return false;
	}
	fs.mkdirSync( path.dirname( to ), { recursive: true } );
	fs.copyFileSync( from, to );
	return true;
};

// WCAdminAssets reads a version from `style.asset.php`, as written by
// internal-build's StyleAssetPlugin.
function writeStyleAsset( css ) {
	if ( ! fs.existsSync( `${ css }.css` ) ) {
		return;
	}
	const version = createHash( 'md5' )
		.update( fs.readFileSync( `${ css }.css` ) )
		.digest( 'hex' )
		.slice( 0, 20 );
	fs.writeFileSync(
		`${ css }.asset.php`,
		`<?php return array('version' => '${ version }');`
	);
}

// Script modules built with code splitting. The tree is copied as it is, so
// the relative imports between entries and chunks still resolve.
function installSplitModules( target, out ) {
	const admin = path.join( ASSETS, target.group );
	fs.cpSync( out, admin, { recursive: true } );
	for ( const [ name, style ] of Object.entries( target.styles ) ) {
		const asset = path.join( admin, `${ name }.min.asset.php` );
		// PHP registers entries marked as modules as script modules.
		const php = fs
			.readFileSync( asset, 'utf8' )
			.replace( /\);$/, ", 'type' => 'module');" );
		fs.writeFileSync( asset, php );
		fs.writeFileSync( path.join( admin, `${ name }.asset.php` ), php );
		const css = path.join( admin, style );
		copy( path.join( admin, `${ name }.css` ), `${ css }.css` );
		copy( path.join( admin, `${ name }-rtl.css` ), `${ css }-rtl.css` );
		writeStyleAsset( css );
	}
}

const modules = [];
for ( const target of targets ) {
	const out =
		target.kind === 'module'
			? path.join( BUILD, 'modules', target.id )
			: path.join( BUILD, 'scripts', target.id );
	if ( target.entries ) {
		installSplitModules( target, out );
		continue;
	}
	if ( target.js ) {
		const js = path.join( ASSETS, target.js );
		copy( path.join( out, 'index.min.js' ), js );
		const asset = path.join( out, 'index.min.asset.php' );
		if ( target.kind === 'module' ) {
			modules.push( [ target.js.replace( /^blocks\//, '' ), asset ] );
		} else {
			copy( asset, js.replace( /\.js$/, '.asset.php' ) );
		}
	}
	if ( target.css ) {
		const css = path.join( ASSETS, target.css );
		copy( path.join( out, 'style.css' ), `${ css }.css` );
		copy( path.join( out, 'style-rtl.css' ), `${ css }-rtl.css` );
		if ( target.group === 'admin' ) {
			writeStyleAsset( css );
		}
	}
}

// One PHP file lists the script modules, in the format of
// @wordpress/dependency-extraction-webpack-plugin's `combineAssets`.
const php = `<?php
$out = array();
foreach ( json_decode( $argv[1], true ) as $m ) {
	$a = require $m[1];
	$deps = array();
	foreach ( $a['module_dependencies'] ?? array() as $d ) {
		$deps[] = 'static' === $d['import'] ? $d['id'] : $d;
	}
	$out[ $m[0] ] = array( 'dependencies' => $deps, 'version' => $a['version'], 'type' => 'module' );
}
echo '<?php return ' . var_export( $out, true ) . ';';
`;
fs.writeFileSync(
	path.join( ASSETS, 'blocks/interactivity-blocks-frontend-assets.php' ),
	execFileSync( 'php', [ '-r', php.replace( /^<\?php\n/, '' ), JSON.stringify( modules ) ] )
);

// block.json copies. Same rule as CopyWebpackPlugin in
// client/blocks/bin/webpack-configs.js.
const require = createRequire( path.join( BLOCKS, 'package.json' ) );
const { genericBlocks } = require( './bin/webpack-entries.js' );
const findBlockJson = ( dir ) =>
	fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( e ) =>
		e.isDirectory()
			? findBlockJson( path.join( dir, e.name ) )
			: e.name === 'block.json'
			? [ path.join( dir, e.name ) ]
			: []
	);
for ( const file of findBlockJson( path.join( BLOCKS, 'assets/js' ) ) ) {
	const metadata = JSON.parse( fs.readFileSync( file, 'utf8' ) );
	const name = metadata.name.split( '/' ).at( 1 );
	const to =
		metadata.parent && ! genericBlocks[ name ]
			? `inner-blocks/${ name }/block.json`
			: `${ name }/block.json`;
	copy( file, path.join( ASSETS, 'blocks', to ) );
}
execFileSync(
	path.join( BLOCKS, 'node_modules/.bin/wp-scripts' ),
	[
		'build-blocks-manifest',
		`--input=${ path.join( ASSETS, 'blocks' ) }`,
		`--output=${ path.join( ASSETS, 'blocks/blocks-json.php' ) }`,
	],
	{ stdio: 'inherit' }
);
console.log( `Installed ${ targets.length } targets into ${ ASSETS }.` );
