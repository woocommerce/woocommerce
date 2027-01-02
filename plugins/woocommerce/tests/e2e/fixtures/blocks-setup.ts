/* eslint-disable no-console */

/**
 * External dependencies
 */
import { test as setup, request } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import {
	adminFile,
	wpCLI,
	saveBlocksCliContainerId,
	customerFile,
	BLOCK_THEME_SLUG,
	DB_EXPORT_FILE,
	COOKIE_GATED_TEST_PLUGINS,
	// eslint-disable-next-line import/no-unresolved -- resolved via the @woocommerce/e2e-utils tsconfig alias.
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { customer, admin } from '../test-data/blocks/data/data';
import { BASE_URL } from '../utils/blocks/constants';

// Regenerate in the CLI process instead of through scheduled actions, which a
// background queue runner can claim at the same time. Re-enable table usage,
// since an install-time regeneration may have cleared that setting.
const prepareAttributes = async () => {
	await wpCLI( 'wc palt regenerate --force --from-scratch' );
	await wpCLI( 'wc palt enable --force' );
};

setup( 'blocks setup', async () => {
	console.log( 'Running global setup:' );
	console.time( '└ Total time' );

	await saveBlocksCliContainerId();

	let databaseImported = false;

	try {
		await wpCLI( `db import ${ DB_EXPORT_FILE }` );
		console.log( '├ Database snapshot imported, running basic setup…' );
		databaseImported = true;
	} catch ( error ) {
		if (
			error instanceof Error &&
			! error.message.includes( 'Import file missing' )
		) {
			// Throw if the error is not related to the import file missing.
			throw error;
		}

		console.log( '├ Database snapshot not found, running full setup…' );
	}

	const requestContext = await request.newContext( {
		baseURL: BASE_URL,
	} );

	console.log( '├ Pre-authenticating users…' );
	await new RequestUtils( requestContext, {
		user: customer,
		storageStatePath: customerFile,
	} ).setupRest();
	const requestUtils = new RequestUtils( requestContext, {
		user: admin,
		storageStatePath: adminFile,
	} );
	await requestUtils.setupRest();

	if ( ! databaseImported ) {
		console.log( '├ Activating default theme…' );
		await requestUtils.activateTheme( BLOCK_THEME_SLUG );

		console.log( '├ Preparing product attributes…' );
		await prepareAttributes();
	}

	console.log( '├ Activating test plugins…' );
	// `cart-line-identity` acts only on add-to-cart requests with its flags.
	const testPlugins = [ ...COOKIE_GATED_TEST_PLUGINS, 'cart-line-identity' ];
	await wpCLI(
		`plugin activate ${ testPlugins
			.map(
				( plugin ) => `woocommerce-blocks-test-plugins/${ plugin }.php`
			)
			.join( ' ' ) }`
	);

	console.log( '├ Exporting database snapshot…' );
	await wpCLI( `db export ${ DB_EXPORT_FILE }` );

	await requestContext.dispose();
	console.timeEnd( '└ Total time' );
} );
