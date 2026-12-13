const assert = require( 'node:assert/strict' );
const { execFileSync } = require( 'node:child_process' );
const fs = require( 'node:fs' );
const { createRequire } = require( 'node:module' );
const os = require( 'node:os' );
const path = require( 'node:path' );
const { test } = require( 'node:test' );

test( 'the npm tarball includes the extension lint presets', ( context ) => {
	const directory = fs.mkdtempSync(
		path.join( os.tmpdir(), 'woo-presets-' )
	);
	context.after( () =>
		fs.rmSync( directory, { recursive: true, force: true } )
	);
	const archive = execFileSync(
		'npm',
		[
			'pack',
			'--silent',
			'--offline',
			'--ignore-scripts',
			'--pack-destination',
			directory,
		],
		{ cwd: path.join( __dirname, '..' ), encoding: 'utf8' }
	).trim();
	execFileSync( 'tar', [ '-xzf', archive ], { cwd: directory } );

	const root = path.join( directory, 'package' );
	assert.deepEqual(
		fs.readdirSync( path.join( root, 'configs' ) ).sort(),
		[ 'phpstan.neon', 'stylelint-legacy-scss.json' ],
		'Add a load check for each shipped preset'
	);
	const load = createRequire( path.join( root, 'package.json' ) );
	assert.deepEqual(
		load( '@woocommerce/extension-tooling/stylelint/legacy-scss' ),
		{
			rules: { 'selector-class-pattern': null },
		}
	);
	// The documented PHPStan preset promises level 8 with a two-process cap.
	assert.equal(
		fs
			.readFileSync( path.join( root, 'configs/phpstan.neon' ), 'utf8' )
			.trim()
			.replaceAll( '\r\n', '\n' ),
		'parameters:\n    level: 8\n    parallel:\n        maximumNumberOfProcesses: 2'
	);
} );
