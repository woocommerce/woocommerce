/**
 * External dependencies
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const { spawnSync } = require( 'node:child_process' );
const { test } = require( 'node:test' );

const tooling = path.join( __dirname, '../bin/woo-extension-tooling.js' );
const wooCommerce = 'woocommerce.latest-stable/woocommerce.php';
const extension = 'another-worktree/extension-main.php';
const dummyGateway = 'woocommerce-gateway-dummy/woocommerce-gateway-dummy.php';

function runCheck( context, output ) {
	const root = fs.mkdtempSync(
		path.join( os.tmpdir(), 'woo-plugin-check-' )
	);
	context.after( () => fs.rmSync( root, { recursive: true, force: true } ) );
	fs.writeFileSync(
		path.join( root, 'package.json' ),
		JSON.stringify( {
			name: 'extension',
			config: { woo: { mainFile: 'extension-main.php' } },
		} )
	);
	fs.writeFileSync(
		path.join( root, 'wp-env' ),
		'#!/bin/sh\ntest "$*" = "--config .wp-env.test.json run cli wp option get active_plugins -- --format=json --skip-plugins --skip-themes" || exit 99\nprintf "%s\\n" "$ACTIVE_PLUGINS"\n',
		{ mode: 0o755 }
	);

	return spawnSync(
		process.execPath,
		[ tooling, 'check-wp-env-plugins', '.wp-env.test.json' ],
		{
			cwd: root,
			env: {
				...process.env,
				PATH: root + path.delimiter + process.env.PATH,
				ACTIVE_PLUGINS:
					typeof output === 'string'
						? output
						: JSON.stringify( output ),
			},
			encoding: 'utf8',
		}
	);
}

test( 'accepts active plugins mounted under different directory names', ( context ) => {
	const result = runCheck( context, [
		wooCommerce,
		extension,
		dummyGateway,
	] );
	assert.equal( result.status, 0, result.stderr );
} );

test( 'fails when wp-env silently skips the gateway activation', ( context ) => {
	const result = runCheck( context, [ wooCommerce, extension ] );
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /not active: woocommerce-gateway-dummy\.php/ );
} );

test( 'distinguishes malformed output from missing plugins', ( context ) => {
	const result = runCheck( context, 'Notice: unexpected output' );
	assert.equal( result.status, 1 );
	assert.match( result.stderr, /Could not read the active plugins/ );
	assert.doesNotMatch( result.stderr, /Plugin not active/ );
} );
