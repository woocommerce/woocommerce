/**
 * Watch mode: runs `wp-build --watch` and copies its output to the plugin's
 * asset folders after each rebuild. The shared cart and checkout modules
 * stay as the first scan found them; run `pnpm build` after changing which
 * modules those scripts import.
 */
import { spawn, execFileSync } from 'child_process';
import { ROOT } from './targets.mjs';

const run = ( args, env = {} ) =>
	execFileSync( args[ 0 ], args.slice( 1 ), {
		cwd: ROOT,
		stdio: 'inherit',
		env: { ...process.env, ...env },
	} );

run( [ 'node', 'bin/generate-packages.mjs', '--scan' ] );
run( [ 'pnpm', 'exec', 'wp-build' ], { WC_BUILD_SCAN: '1' } );
run( [ 'node', 'bin/generate-packages.mjs' ] );

const install = () => run( [ 'node', 'bin/install-assets.mjs' ] );
let timer;
const child = spawn( 'pnpm', [ 'exec', 'wp-build', '--watch' ], {
	cwd: ROOT,
	stdio: [ 'inherit', 'pipe', 'inherit' ],
} );
child.stdout.on( 'data', ( data ) => {
	process.stdout.write( data );
	// wp-build prints a line starting with ✅ after each build and rebuild.
	if ( /✅|Watching for changes/.test( data.toString() ) ) {
		clearTimeout( timer );
		timer = setTimeout( install, 500 );
	}
} );
child.on( 'exit', ( code ) => process.exit( code ?? 1 ) );
