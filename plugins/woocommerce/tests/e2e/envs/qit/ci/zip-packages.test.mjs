/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import {
	chmodSync,
	existsSync,
	mkdirSync,
	mkdtempSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

const ZIP_PACKAGES = path.join( import.meta.dirname, 'zip-packages.sh' );

// Each file the QIT CLI's own directory zip keeps (true) or leaves out (false).
const FILES = {
	'qit-test.json': true,
	'bin/run.sh': true,
	'tests/cart.spec.ts': true,
	'packages/e2e-utils-playwright.tgz': true,
	'.env': false,
	'tests/.auth/admin.json': false,
	'qit.json': false,
	'node_modules/a/index.js': false,
	'tests/node_modules/b/index.js': false,
	'vendor/autoload.php': false,
	'results/run.txt': false,
	'test-results/run.txt': false,
	'playwright-report/index.html': false,
	'build/out.js': false,
	'debug.log': false,
};

let workPath;

beforeEach( () => {
	workPath = mkdtempSync( path.join( tmpdir(), 'qit-zip-test-' ) );
	for ( const name of [ 'core-e2e-tests', 'core-api-tests' ] ) {
		for ( const file of Object.keys( FILES ) ) {
			const filePath = path.join( workPath, name, file );
			mkdirSync( path.dirname( filePath ), { recursive: true } );
			writeFileSync( filePath, `${ name }/${ file }\n` );
		}
		chmodSync( path.join( workPath, name, 'bin/run.sh' ), 0o755 );
	}
} );

afterEach( () => {
	rmSync( workPath, { recursive: true, force: true } );
} );

const entries = ( zipPath ) =>
	execFileSync( 'unzip', [ '-Z1', zipPath ], { encoding: 'utf-8' } )
		.split( '\n' )
		.filter( ( entry ) => entry && ! entry.endsWith( '/' ) )
		.sort();

test( 'zips each package with what the QIT CLI would keep, at the zip root', () => {
	execFileSync( 'bash', [ ZIP_PACKAGES, workPath ] );

	const kept = Object.keys( FILES )
		.filter( ( file ) => FILES[ file ] )
		.sort();
	for ( const name of [ 'core-e2e-tests', 'core-api-tests' ] ) {
		assert.deepEqual(
			entries( path.join( workPath, `${ name }.zip` ) ),
			kept
		);
	}
} );

test( 'keeps the executable bit', () => {
	execFileSync( 'bash', [ ZIP_PACKAGES, workPath ] );

	const info = execFileSync(
		'zipinfo',
		[ path.join( workPath, 'core-e2e-tests.zip' ), 'bin/run.sh' ],
		{ encoding: 'utf-8' }
	);
	assert.match( info, /^-rwxr-xr-x/ );
} );

test( 'refuses a directory without packages', () => {
	const emptyPath = path.join( workPath, 'empty' );
	mkdirSync( emptyPath );

	const result = spawnSync( 'bash', [ ZIP_PACKAGES, emptyPath ], {
		encoding: 'utf-8',
	} );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /no package/ );
} );

test( 'refuses a package without a manifest', () => {
	rmSync( path.join( workPath, 'core-api-tests', 'qit-test.json' ) );

	const result = spawnSync( 'bash', [ ZIP_PACKAGES, workPath ], {
		encoding: 'utf-8',
	} );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /core-api-tests.*qit-test\.json/ );
	assert.equal(
		existsSync( path.join( workPath, 'core-api-tests.zip' ) ),
		false
	);
} );
