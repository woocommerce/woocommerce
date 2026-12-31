/**
 * External dependencies
 */
const assert = require( 'node:assert/strict' );
const { spawnSync } = require( 'node:child_process' );
const path = require( 'node:path' );
const { test } = require( 'node:test' );

const shim = path.join( __dirname, '../bin/wp-cli-compatibility.php' );

const cases = [
	{ context: 'WP-CLI', value: 'true', memory: '-1', wizard: false },
	{ context: 'browser', value: null, memory: '128M', wizard: true },
	{
		context: 'disabled WP-CLI',
		value: 'false',
		memory: '128M',
		wizard: true,
	},
];

for ( const { context, value, memory, wizard } of cases ) {
	test( `preserves the expected setup behavior for ${ context }`, () => {
		const result = spawnSync(
			'php',
			[
				'-d',
				'memory_limit=128M',
				'-r',
				`
				define( 'ABSPATH', __DIR__ );
				${ value === null ? '' : `define( 'WP_CLI', ${ value } );` }
				function __return_false() { return false; }
				function add_filter( $hook, $callback ) {
					$GLOBALS['filters'][ $hook ] = $callback;
				}
				require $argv[1];
				$wizard = $GLOBALS['filters']['woocommerce_enable_setup_wizard'] ?? null;
				echo json_encode( [ ini_get( 'memory_limit' ), $wizard ? $wizard() : true ] );
				`,
				shim,
			],
			{ encoding: 'utf8' }
		);

		assert.equal(
			result.status,
			0,
			result.error?.message ?? result.stderr
		);
		assert.deepEqual( JSON.parse( result.stdout ), [ memory, wizard ] );
	} );
}
