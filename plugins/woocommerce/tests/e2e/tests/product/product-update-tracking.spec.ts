/**
 * External dependencies
 */
import { request } from '@playwright/test';
import { WC_API_PATH } from '@woocommerce/e2e-utils-playwright';

/**
 * Internal dependencies
 */
import { test as baseTest, expect } from '../../fixtures/fixtures';
import { ADMIN_STATE_PATH } from '../../playwright.config';
import { setOption } from '../../utils/options';

const test = baseTest.extend( {
	storageState: ADMIN_STATE_PATH,
	product: async ( { restApi }, use ) => {
		const { data: product } = await restApi.post(
			`${ WC_API_PATH }/products`,
			{
				name: 'Product update tracking',
				type: 'simple',
				regular_price: '10',
			}
		);

		await use( product );

		await restApi.delete( `${ WC_API_PATH }/products/${ product.id }`, {
			force: true,
		} );
	},
} );

test.beforeAll( async ( { baseURL } ) => {
	await setOption(
		request,
		baseURL ?? '',
		'woocommerce_allow_tracking',
		'yes'
	);
} );

test.afterAll( async ( { baseURL } ) => {
	await setOption(
		request,
		baseURL ?? '',
		'woocommerce_allow_tracking',
		'no'
	);
} );

test( 'records the product update event when optional fields are missing', async ( {
	page,
	product,
} ) => {
	const pageErrors: string[] = [];
	page.on( 'pageerror', ( error ) => pageErrors.push( error.message ) );

	// Without the remote Tracks script, events stay in window._tkq where the test can read them.
	await page.route( /stats\.wp\.com/, ( route ) => route.abort() );

	await page.goto( `wp-admin/post.php?post=${ product.id }&action=edit` );

	await test.step( 'remove fields that sites can take off the page', async () => {
		await page.evaluate( () => {
			document
				.querySelector( '[name="tax_input[product_tag]"]' )
				?.remove();
			document.querySelector( '#_purchase_note' )?.remove();
			document.querySelector( '#menu_order' )?.remove();
			// Keep the page loaded so the recorded event can be read.
			document
				.querySelector( '#post' )
				?.addEventListener( 'submit', ( event ) =>
					event.preventDefault()
				);
		} );
	} );

	await test.step( 'click Update and check the recorded event', async () => {
		await page
			.locator( '#publishing-action' )
			.getByRole( 'button', { name: 'Update' } )
			.click();

		const properties = await page.evaluate( () => {
			const queue: unknown[][] =
				( window as unknown as { _tkq?: unknown[][] } )._tkq ?? [];
			const event = queue.find(
				( item ) =>
					item[ 0 ] === 'recordEvent' &&
					item[ 1 ] === 'wcadmin_product_update'
			);
			return event?.[ 2 ];
		} );

		expect( pageErrors ).toEqual( [] );
		expect( properties ).toMatchObject( {
			tags: 0,
			purchase_note: 'no',
			menu_order: 'No',
		} );
	} );
} );
