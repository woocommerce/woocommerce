/**
 * External dependencies
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import {
	copyFileSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, test } from 'node:test';

// The QIT CLI's own `src/` directory, after `composer install --no-dev`; CI sets it.
const QIT_CLI_SRC = process.env.QIT_CLI_SRC;
if ( ! QIT_CLI_SRC && process.env.CI ) {
	throw new Error(
		'QIT_CLI_SRC must be set in CI, or the manifest check goes untested.'
	);
}
const skip =
	! QIT_CLI_SRC &&
	'set QIT_CLI_SRC to the QIT CLI src/ directory to run these tests';

const QIT_ENV_PATH = path.resolve( import.meta.dirname, '..' );
const VALIDATE_SCRIPT = path.join(
	import.meta.dirname,
	'validate-manifests.php'
);

let packagesPath;

// Lays the manifests out the way build-packages.mjs does.
beforeEach( () => {
	packagesPath = mkdtempSync( path.join( tmpdir(), 'qit-manifests-test-' ) );
	for ( const [ name, manifest ] of [
		[ 'core-e2e-tests', 'qit-test.e2e.json' ],
		[ 'core-api-tests', 'qit-test.api.json' ],
	] ) {
		mkdirSync( path.join( packagesPath, name ) );
		copyFileSync(
			path.join( QIT_ENV_PATH, manifest ),
			path.join( packagesPath, name, 'qit-test.json' )
		);
	}
} );

afterEach( () => {
	rmSync( packagesPath, { recursive: true, force: true } );
} );

const editManifest = ( name, edit ) => {
	const manifestPath = path.join( packagesPath, name, 'qit-test.json' );
	const manifest = JSON.parse( readFileSync( manifestPath, 'utf-8' ) );
	edit( manifest );
	writeFileSync( manifestPath, JSON.stringify( manifest ) );
};

const validate = () =>
	spawnSync( 'php', [ VALIDATE_SCRIPT, QIT_CLI_SRC, packagesPath ], {
		encoding: 'utf-8',
	} );

test( 'both manifests as the build lays them out pass', { skip }, () => {
	const result = validate();

	assert.equal( result.status, 0, result.stderr );
	assert.match(
		result.stdout,
		/core-e2e-tests: woocommerce\/core-e2e-tests, e2e/
	);
	assert.match(
		result.stdout,
		/core-api-tests: woocommerce\/core-api-tests, api/
	);
} );

test(
	'only the E2E manifest failing the QIT schema fails the check',
	{ skip },
	() => {
		editManifest( 'core-e2e-tests', ( manifest ) => {
			manifest.unknown_field = true;
		} );

		const result = validate();

		assert.equal( result.status, 1 );
		assert.match(
			result.stderr,
			/core-e2e-tests: .*Schema validation failed/
		);
		assert.doesNotMatch( result.stderr, /core-api-tests/ );
	}
);

test(
	'only the API manifest naming another package fails the check',
	{ skip },
	() => {
		editManifest( 'core-api-tests', ( manifest ) => {
			manifest.package = 'woocommerce/core-e2e-tests';
		} );

		const result = validate();

		assert.equal( result.status, 1 );
		assert.match(
			result.stderr,
			/core-api-tests: package name is "core-e2e-tests", expected "core-api-tests"/
		);
		assert.doesNotMatch( result.stderr, /core-e2e-tests:/ );
	}
);

test( 'a manifest in another namespace fails the check', { skip }, () => {
	editManifest( 'core-e2e-tests', ( manifest ) => {
		manifest.package = 'someone-else/core-e2e-tests';
	} );

	const result = validate();

	assert.equal( result.status, 1 );
	assert.match(
		result.stderr,
		/core-e2e-tests: namespace is "someone-else", expected "woocommerce"/
	);
} );

test( 'a missing manifest fails the check', { skip }, () => {
	rmSync( path.join( packagesPath, 'core-api-tests', 'qit-test.json' ) );

	const result = validate();

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /core-api-tests: .*File not found/ );
	assert.doesNotMatch( result.stderr, /core-e2e-tests/ );
} );

test( 'only a wrong test type fails the check', { skip }, () => {
	editManifest( 'core-e2e-tests', ( manifest ) => {
		manifest.test_type = 'api';
	} );

	const result = validate();

	assert.equal( result.status, 1 );
	assert.match(
		result.stderr,
		/core-e2e-tests: test type is "api", expected "e2e"/
	);
	assert.doesNotMatch( result.stderr, /core-api-tests/ );
} );

test(
	'a missing manifest does not stop the other from being checked',
	{ skip },
	() => {
		rmSync( path.join( packagesPath, 'core-api-tests', 'qit-test.json' ) );
		editManifest( 'core-e2e-tests', ( manifest ) => {
			manifest.test_type = 'api';
		} );

		const result = validate();

		assert.equal( result.status, 1 );
		assert.match( result.stderr, /core-api-tests: .*File not found/ );
		assert.match(
			result.stderr,
			/core-e2e-tests: test type is "api", expected "e2e"/
		);
	}
);

test( 'a QIT CLI directory without the parser fails the check', () => {
	const result = spawnSync(
		'php',
		[ VALIDATE_SCRIPT, packagesPath, packagesPath ],
		{ encoding: 'utf-8' }
	);

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /vendor\/autoload\.php/ );
} );
