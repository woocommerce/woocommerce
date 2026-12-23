import assert from 'node:assert/strict';
import { after, before, describe, test } from 'node:test';
import { execute, refused } from '../lib/abilities.mjs';
import { seed } from '../lib/fixtures.mjs';

const ABILITY = 'woocommerce/run-agent-readiness-check';

const SKUS = [ 'mcp-readiness', 'mcp-readiness-hidden' ];

const checkIds = ( { product } ) => product.checks.map( ( { id } ) => id );

// The tests run in order and change the same product.
describe( ABILITY, () => {
	let id;
	const removeAll = () => seed( 'remove-products', { skus: SKUS } );
	before( async () => {
		await removeAll();
		( { id } = await seed( 'product', { sku: SKUS[ 0 ] } ) );
	} );
	after( removeAll );

	test( 'checks one product now and says what keeps it off each channel', async () => {
		const result = await execute( ABILITY, { product_id: id } );

		assert.equal( result.product.product_id, id );
		assert.match( result.product.edit_url, new RegExp( `post=${ id }&` ) );
		assert.deepEqual( result.product.statuses, {
			chatgpt: 'not_listable',
			google: 'not_listable',
			copilot: 'not_listable',
		} );
		assert.ok( checkIds( result ).includes( 'missing_images' ) );
		assert.ok( checkIds( result ).includes( 'missing_product_text' ) );
		assert.deepEqual(
			result.product.checks.find(
				( check ) => check.id === 'missing_images'
			).channels.google,
			{ field: 'image_link', effect: 'not_listable' }
		);
	} );

	test( 'drops a check once the product passes it', async () => {
		await seed( 'product', {
			sku: SKUS[ 0 ],
			description: 'A fixture product for the agent readiness check.',
		} );

		assert.equal(
			checkIds( await execute( ABILITY, { product_id: id } ) ).includes(
				'missing_product_text'
			),
			false
		);
	} );

	test( 'queues a check of the whole store without a product', async () => {
		const result = await execute( ABILITY, {} );

		assert.equal( result.scan_pending, true );
		assert.equal( 'product' in result, false );
	} );

	test( 'refuses a product hidden from the catalog', async () => {
		const hidden = await seed( 'product', {
			sku: SKUS[ 1 ],
			catalog_visibility: 'hidden',
		} );

		await refused(
			ABILITY,
			{ product_id: hidden.id },
			/Only published simple and variable products not set to Hidden/
		);
	} );

	test( 'refuses an unknown product', () =>
		refused( ABILITY, { product_id: 999999999 }, /Product not found/ ) );
} );
