import assert from 'node:assert/strict';
import { before, describe, test } from 'node:test';
import { execute } from '../lib/abilities.mjs';
import { seed } from '../lib/fixtures.mjs';

const ABILITY = 'woocommerce/get-agent-readiness';

const CHANNELS = [ 'chatgpt', 'copilot', 'google' ];

describe( ABILITY, () => {
	let made;
	before( async () => {
		made = await seed( 'agent-readiness-report' );
	} );

	// The background scan that run-agent-readiness-check queues can replace the report at any time.
	test( 'returns the last check, or a newer one', async () => {
		const { report, scan_pending: pending } = await execute( ABILITY, {} );

		assert.ok( report.generated_at >= made.generated_at );
		assert.equal( typeof pending, 'boolean' );
	} );

	test( 'counts every checked product once per channel', async () => {
		const { report } = await execute( ABILITY, {} );

		assert.deepEqual( Object.keys( report.channels ).sort(), CHANNELS );
		for ( const channel of Object.values( report.channels ) ) {
			assert.equal(
				channel.not_listable + channel.with_gaps + channel.complete,
				report.products
			);
		}
	} );

	test( 'explains each store check and how to fix it', async () => {
		const { report } = await execute( ABILITY, {} );
		const launched = report.store_checks.find(
			( { id } ) => id === 'launched'
		);

		assert.equal( launched.ok, true );
		assert.equal( launched.group, 'access' );
		assert.match( launched.fix, /Launch the store/ );
		assert.match( launched.fix_url, /tab=site-visibility/ );
	} );
} );
