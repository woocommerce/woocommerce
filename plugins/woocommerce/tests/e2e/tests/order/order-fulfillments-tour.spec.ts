/**
 * External dependencies
 */
import { WC_API_PATH, WP_API_PATH } from '@woocommerce/e2e-utils-playwright';

/**
 * Internal dependencies
 */
import { expect, request, tags, test } from '../../fixtures/fixtures';
import { getFakeUser } from '../../utils/data';
import { logIn } from '../../utils/login';
import { deleteOption, setOption } from '../../utils/options';

const FEATURE_OPTION = 'woocommerce_feature_fulfillments_enabled';
const TOUR_OPTION = 'woocommerce_fulfillments_tour_enabled';

const ORDERS_LIST_URL =
	process.env.DISABLE_HPOS === '1'
		? /edit\.php\?post_type=shop_order/
		: /admin\.php\?page=wc-orders/;

// The tour shows once per user, so this test runs as its own admin.
const testAsNewAdmin = test.extend< {
	newAdmin: { username: string; password: string };
	orderId: number;
} >( {
	storageState: { cookies: [], origins: [] },
	newAdmin: async ( { restApi }, use ) => {
		const userData = getFakeUser( 'administrator' );
		const { data: user } = await restApi.post( `${ WP_API_PATH }/users`, {
			...userData,
			roles: [ 'administrator' ],
		} );

		await use( userData );

		await restApi.delete( `${ WP_API_PATH }/users/${ user.id }`, {
			force: true,
			reassign: 1,
		} );
	},
	orderId: async ( { baseURL, restApi }, use ) => {
		try {
			await setOption( request, baseURL || '', FEATURE_OPTION, 'yes' );
			await setOption( request, baseURL || '', TOUR_OPTION, 'yes' );
			const { data: order } = await restApi.post(
				`${ WC_API_PATH }/orders`,
				{ status: 'processing' }
			);

			await use( order.id );

			await restApi.delete( `${ WC_API_PATH }/orders/${ order.id }`, {
				force: true,
			} );
		} finally {
			await deleteOption( request, baseURL || '', TOUR_OPTION );
			await deleteOption( request, baseURL || '', FEATURE_OPTION );
		}
	},
} );

testAsNewAdmin.skip(
	!! process.env.IS_MULTISITE,
	'The REST API cannot delete users on multisite, so the new admin cannot be cleaned up'
);

testAsNewAdmin(
	'introduces the fulfillment tools once, using only the keyboard',
	{ tag: [ tags.SERVICES, tags.HPOS ] },
	async ( { page, newAdmin, orderId } ) => {
		const heading = ( name: string ) =>
			page.getByRole( 'heading', { name, exact: true } );
		const button = ( name: string ) =>
			page
				.locator( '.woocommerce-tour-kit-step' )
				.getByRole( 'button', { name, exact: true } );
		const drawer = page.locator( '.woocommerce-fulfillment-drawer__panel' );

		await page.goto( 'wp-login.php' );
		await logIn( page, newAdmin.username, newAdmin.password );
		await page.goto( 'wp-admin/admin.php?page=wc-admin' );

		await testAsNewAdmin.step( 'offers the tour on Home', async () => {
			await expect( heading( 'Fulfillment made simple' ) ).toBeVisible();
			await expect( button( 'Get started' ) ).toBeFocused();
			await page.keyboard.press( 'Enter' );
			await expect( page ).toHaveURL( ORDERS_LIST_URL );
		} );

		await testAsNewAdmin.step( 'points at the status column', async () => {
			await expect(
				heading( 'Stay on top of fulfillment status' )
			).toBeVisible();
			await expect( button( 'Next' ) ).toBeFocused();
			await page.keyboard.press( 'Enter' );
		} );

		await testAsNewAdmin.step( 'points at the order', async () => {
			await expect(
				heading( 'View more details on the fulfillment' )
			).toBeVisible();
			await expect( button( 'Next' ) ).toBeFocused();
			await page.keyboard.press( 'Enter' );
		} );

		await testAsNewAdmin.step(
			'opens the order without giving it the focus',
			async () => {
				await expect(
					heading( 'Fulfill the order from here' )
				).toBeVisible();
				await expect( drawer ).toContainText( `#${ orderId }` );
				await expect( drawer ).toHaveAttribute( 'inert' );
				await expect( button( 'Finish' ) ).toBeFocused();
			}
		);

		await testAsNewAdmin.step(
			'hands the order over when finished, and does not come back',
			async () => {
				const saved = page.waitForResponse(
					( response ) =>
						response.request().method() !== 'GET' &&
						/users(\/|%2F)\d+/.test( response.url() )
				);
				await page.keyboard.press( 'Enter' );
				// Unregistered preferences are ignored without an error, so check the value.
				const user = await ( await saved ).json();
				expect(
					user.woocommerce_meta.order_fulfillments_tour_shown
				).toBe( 'yes' );
				await expect( drawer ).not.toHaveAttribute( 'inert' );
				await expect( drawer ).toBeFocused();

				await page.keyboard.press( 'Escape' );
				await expect(
					page.locator(
						`a.fulfillments-trigger[data-order-id="${ orderId }"]`
					)
				).toBeFocused();

				await page.reload();
				await expect( drawer ).toBeAttached();
				await expect(
					page.locator( '.woocommerce-tour-kit-step' )
				).toHaveCount( 0 );
			}
		);
	}
);
