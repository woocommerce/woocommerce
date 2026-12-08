/**
 * Internal dependencies
 */
import { expect, request, tags, locks } from '../../fixtures/fixtures';
import { ADMIN_STATE_PATH } from '../../playwright.config';
import {
	BIS_FEATURE_OPTION,
	bisFormLocator,
	test,
} from '../../utils/back-in-stock-notifications';
import { setOption } from '../../utils/options';

test.describe(
	'Back in Stock Notifications — feature disabled',
	{ tag: [ tags.SKIP_ON_EXTERNAL_ENV ], lock: locks.STOCK_NOTIFICATIONS },
	() => {
		test.beforeAll( async ( { baseURL } ) => {
			await setOption( request, baseURL!, BIS_FEATURE_OPTION, 'no' );
		} );

		test( 'no signup form on an out-of-stock product page', async ( {
			page,
			product,
		} ) => {
			await page.goto( product.permalink );

			// Prove the product page rendered before asserting the form is absent.
			await expect(
				page.getByRole( 'heading', {
					name: product.name,
					exact: true,
				} )
			).toBeVisible();
			await expect( bisFormLocator( page ) ).toHaveCount( 0 );
		} );

		test.describe( 'admin settings', () => {
			test.use( { storageState: ADMIN_STATE_PATH } );

			test( 'sub-options show only once the Inventory setting is checked', async ( {
				page,
			} ) => {
				await page.goto(
					'wp-admin/admin.php?page=wc-settings&tab=products&section=inventory'
				);

				const enable = page.getByRole( 'checkbox', {
					name: 'Enable Back in Stock Notifications',
				} );
				const allowSignups = page.getByRole( 'checkbox', {
					name: 'Let customers sign up to be notified when products in your store are restocked.',
				} );

				await expect( enable ).not.toBeChecked();
				await expect( allowSignups ).toBeHidden();

				await enable.check();
				await expect( allowSignups ).toBeVisible();

				// The sub-options depend on stock management too.
				await page
					.getByRole( 'checkbox', {
						name: 'Enable stock management',
					} )
					.uncheck();
				await expect( enable ).toBeHidden();
				await expect( allowSignups ).toBeHidden();
			} );
		} );
	}
);
