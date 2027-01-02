/**
 * External dependencies
 */
import type { Request } from '@playwright/test';
import { ApiClient, WC_API_PATH } from '@woocommerce/e2e-utils-playwright';

/**
 * Internal dependencies
 */
import { tags, expect, test } from '../../fixtures/fixtures';
import { ADMIN_STATE_PATH } from '../../playwright.config';
import { random } from '../../utils/helpers';
import { getMediaBySlug } from '../../utils/media';
import { wpCLI } from '../../utils/cli';

test.use( { storageState: ADMIN_STATE_PATH } );

const isOrderFormPost = ( request: Request ) =>
	request.method() === 'POST' && request.resourceType() === 'document';

// The order form saves to admin.php with HPOS and post.php with posts storage.
const isOrderSaveUrl = ( url: URL ) =>
	url.pathname.endsWith( '/wp-admin/admin.php' ) ||
	url.pathname.endsWith( '/wp-admin/post.php' );

test.describe( 'Edit order', { tag: [ tags.SERVICES, tags.HPOS ] }, () => {
	let orderId: number,
		secondOrderId: number,
		orderToCancel: number,
		doubleClickOrderId: number,
		incompleteSaveOrderId: number,
		customerId: number;
	const username = `big.archie.${ Date.now() }`;

	test.beforeAll( async ( { restApi } ) => {
		await restApi
			.post( `${ WC_API_PATH }/orders`, {
				status: 'processing',
			} )
			.then( ( response: { data: { id: number } } ) => {
				orderId = response.data.id;
			} );
		await restApi
			.post( `${ WC_API_PATH }/orders`, {
				status: 'pending',
			} )
			.then( ( response: { data: { id: number } } ) => {
				secondOrderId = response.data.id;
			} );
		await restApi
			.post( `${ WC_API_PATH }/orders`, {
				status: 'processing',
			} )
			.then( ( response: { data: { id: number } } ) => {
				orderToCancel = response.data.id;
			} );
		await restApi
			.post( `${ WC_API_PATH }/orders`, {
				status: 'processing',
				billing: { email: `${ username }@email.addr` },
			} )
			.then( ( response: { data: { id: number } } ) => {
				doubleClickOrderId = response.data.id;
			} );
		await restApi
			.post( `${ WC_API_PATH }/orders`, {
				status: 'on-hold',
				fee_lines: [ { name: 'Gift wrapping', total: '10.00' } ],
			} )
			.then( ( response: { data: { id: number } } ) => {
				incompleteSaveOrderId = response.data.id;
			} );
		await restApi
			.post( `${ WC_API_PATH }/customers`, {
				email: `${ username }@email.addr`,
				first_name: 'Archie',
				last_name: 'Greenback',
				username,
				billing: {
					first_name: 'Archibald',
					last_name: 'Greenback',
					company: 'Automattic',
					country: 'US',
					address_1: 'Billing Address 1',
					address_2: 'Billing Address 2',
					city: 'San Francisco',
					state: 'CA',
					postcode: '94107',
					phone: '123456789',
					email: `${ username }@email.addr`,
				},
				shipping: {
					first_name: 'Shipping First',
					last_name: 'Shipping Last',
					company: 'Automattic',
					country: 'US',
					address_1: 'Shipping Address 1',
					address_2: 'Shipping Address 2',
					city: 'San Francisco',
					state: 'CA',
					postcode: '94107',
				},
			} )
			.then( ( response: { data: { id: number } } ) => {
				customerId = response.data.id;
			} );
	} );

	test.afterAll( async ( { restApi } ) => {
		await restApi.delete( `${ WC_API_PATH }/orders/${ orderId }`, {
			force: true,
		} );
		await restApi.delete( `${ WC_API_PATH }/orders/${ secondOrderId }`, {
			force: true,
		} );
		await restApi.delete( `${ WC_API_PATH }/orders/${ orderToCancel }`, {
			force: true,
		} );
		await restApi.delete(
			`${ WC_API_PATH }/orders/${ doubleClickOrderId }`,
			{ force: true }
		);
		await restApi.delete(
			`${ WC_API_PATH }/orders/${ incompleteSaveOrderId }`,
			{ force: true }
		);
		await restApi.delete( `${ WC_API_PATH }/customers/${ customerId }`, {
			force: true,
		} );
	} );

	test( 'can view single order', async ( { page } ) => {
		if ( process.env.DISABLE_HPOS === '1' ) {
			await page.goto( 'wp-admin/edit.php?post_type=shop_order' );
		} else {
			await page.goto( 'wp-admin/admin.php?page=wc-orders' );
		}

		// confirm we're on the orders page
		await expect(
			page.locator( 'h1.components-text, h1.wp-heading-inline' )
		).toContainText( 'Orders' );
		// open order we created
		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
		);

		// make sure we're on the order details page
		await expect( page.locator( 'h1.wp-heading-inline' ) ).toContainText(
			/Edit [oO]rder/
		);
	} );

	test( 'can update order status', async ( { page } ) => {
		// open order we created
		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
		);

		// update order status to Completed
		await page.locator( '#order_status' ).selectOption( 'wc-completed' );
		await page.locator( 'button.save_order' ).click();

		// verify order status changed and note added
		await expect( page.locator( '#order_status' ) ).toHaveValue(
			'wc-completed'
		);
		await expect(
			page.locator( '#woocommerce-order-notes .note_content >> nth=0' )
		).toContainText( 'Order status changed from Processing to Completed.' );

		// load the orders listing and confirm order is completed
		await page.goto( 'wp-admin/admin.php?page=wc-orders' );

		await expect(
			page
				.locator( `:is(#order-${ orderId }, #post-${ orderId })` )
				.getByRole( 'cell', { name: 'Completed' } )
		).toBeVisible();
	} );

	test( 'can update order status to cancelled', async ( { page } ) => {
		// open order we created
		await page.goto(
			`wp-admin/post.php?post=${ orderToCancel }&action=edit`
		);

		// update order status to Completed
		await page.locator( '#order_status' ).selectOption( 'Cancelled' );
		await page.locator( 'button.save_order' ).click();

		// verify order status changed and note added
		await expect( page.locator( '#order_status' ) ).toHaveValue(
			'wc-cancelled'
		);
		await expect(
			page.getByText(
				'Order status changed from Processing to Cancelled.'
			)
		).toBeVisible();

		// load the orders listing and confirm order is cancelled
		await page.goto( 'wp-admin/admin.php?page=wc-orders' );

		await expect(
			page
				.locator(
					`:is(#order-${ orderToCancel }, #post-${ orderToCancel })`
				)
				.getByRole( 'cell', { name: 'Cancelled' } )
		).toBeVisible();
	} );

	test( 'can update order details', async ( { page } ) => {
		// open order we created
		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
		);

		// update order date
		await page.locator( 'input[name=order_date]' ).fill( '2018-12-14' );
		await page.locator( 'button.save_order' ).click();

		// verify changes
		await expect(
			page
				.locator( 'div.notice-success > p' )
				.filter( { hasText: 'Order updated.' } )
		).toBeVisible();
		await expect( page.locator( '#woocommerce_errors' ) ).toHaveCount( 0 );
		await expect( page.locator( 'input[name=order_date]' ) ).toHaveValue(
			'2018-12-14'
		);
	} );

	test( 'shows a notice when an order is only partly saved', async ( {
		page,
	} ) => {
		const incompleteSaveNotice = page
			.locator( '#woocommerce_errors' )
			.filter( {
				hasText: `Some changes to order #${ incompleteSaveOrderId } weren't saved.`,
			} );
		const orderUpdatedNotice = page
			.locator( 'div.notice-success > p' )
			.filter( { hasText: 'Order updated.' } );
		const orderStatus = page.locator( '#order_status' );
		const feeTotal = page.locator(
			'#order_fee_line_items input.line_total'
		);

		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ incompleteSaveOrderId }`
		);

		await page.locator( '#order_fee_line_items tr.fee' ).hover();
		await page.locator( '#order_fee_line_items a.edit-order-item' ).click();
		await feeTotal.fill( '25.00' );
		await orderStatus.selectOption( 'wc-processing' );
		await page
			.locator( 'input[name=order_date_hour]' )
			.evaluate( ( input ) => input.remove() );
		await page.locator( 'button.save_order' ).click();

		await expect( incompleteSaveNotice ).toBeVisible();
		await expect( orderUpdatedNotice ).toHaveCount( 0 );
		await expect( feeTotal ).toHaveValue( '25.00' );
		await expect( orderStatus ).toHaveValue( 'wc-on-hold' );

		await page.reload();
		await expect( orderStatus ).toBeVisible();
		await expect( incompleteSaveNotice ).toHaveCount( 0 );

		await orderStatus.selectOption( 'wc-processing' );
		await page.locator( 'button.save_order' ).click();

		await expect( orderUpdatedNotice ).toBeVisible();
		await expect( incompleteSaveNotice ).toHaveCount( 0 );
		await expect( orderStatus ).toHaveValue( 'wc-processing' );
	} );

	test( 'double-clicking Update only submits the order once', async ( {
		page,
	} ) => {
		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ doubleClickOrderId }`
		);

		const requests: Request[] = [];
		page.on( 'request', ( request ) => requests.push( request ) );

		await page
			.locator( 'select[name="wc_order_action"]' )
			.selectOption( 'send_order_details' );

		// Hold the save request so the second click lands on the same page, like a double-click on a slow site.
		let releaseSave = () => {};
		const saveReleased = new Promise< void >( ( resolve ) => {
			releaseSave = resolve;
		} );
		await page.route( isOrderSaveUrl, async ( route ) => {
			await saveReleased;
			await route.continue().catch( () => undefined );
		} );

		// Mouse clicks don't wait for the pending navigation, unlike locator clicks.
		const updateButton = ( await page
			.locator( 'button.save_order' )
			.boundingBox() )!;
		const x = updateButton.x + updateButton.width / 2;
		const y = updateButton.y + updateButton.height / 2;
		const firstPost = page.waitForRequest( isOrderFormPost );
		await page.mouse.click( x, y );
		await firstPost;
		await page.mouse.click( x, y );
		releaseSave();

		await expect(
			page
				.locator( 'div.notice-success > p' )
				.filter( { hasText: /^Order updated/ } )
		).toBeVisible();
		const orderDetailsSentNotes = page
			.locator( '#woocommerce-order-notes .note_content' )
			.filter( { hasText: 'Order details manually sent to customer.' } );
		await expect( orderDetailsSentNotes ).toHaveCount( 1 );
		expect( requests.filter( isOrderFormPost ) ).toHaveLength( 1 );
	} );

	test( 'saving an order does not trigger a false unsaved-changes warning', async ( {
		page,
	} ) => {
		if ( process.env.DISABLE_HPOS === '1' ) {
			await page.goto(
				`wp-admin/post.php?post=${ orderId }&action=edit`
			);
		} else {
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);
		}

		const dialogMessages: string[] = [];
		page.on( 'dialog', async ( dialog ) => {
			dialogMessages.push( dialog.message() );
			await dialog.accept();
		} );

		await page.locator( 'button.save_order' ).click();
		await expect(
			page
				.locator( 'div.notice-success > p' )
				.filter( { hasText: 'Order updated.' } )
		).toBeVisible();

		expect( dialogMessages ).toEqual( [] );
	} );

	test( 'can add and delete order notes', async ( { page } ) => {
		// open order we created
		await page.goto(
			`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
		);
		page.on( 'dialog', ( dialog ) => dialog.accept() );

		// add an order note
		await page
			.getByLabel( 'Add note' )
			.fill(
				'This order is a test order. It is only a test. This note is a private note.'
			);
		await page.getByRole( 'button', { name: 'Add private note' } ).click();

		// verify the note saved
		await expect(
			page.getByText(
				'This order is a test order. It is only a test. This note is a private note.'
			)
		).toBeVisible();

		// delete the note
		await page
			.getByRole( 'button', { name: 'Delete note' } )
			.first()
			.click();

		// verify the note is gone
		await expect(
			page.getByText(
				'This order is a test order. It is only a test. This note is a private note.'
			)
		).toBeHidden();

		// add note to customer
		// add an order note
		await page
			.getByLabel( 'Add note' )
			.fill(
				'This order is a test order. It is only a test. This note is a note to the customer.'
			);
		await page
			.getByLabel( 'Visibility' )
			.selectOption( 'Public note to customer' );
		await page
			.getByRole( 'button', { name: 'Send note to customer' } )
			.click();

		// verify the note saved
		await expect(
			page.getByText(
				'This order is a test order. It is only a test. This note is a note to the customer.'
			)
		).toBeVisible();

		// delete the note
		await page
			.getByRole( 'button', { name: 'Delete note' } )
			.first()
			.click();

		// verify the note is gone
		await expect(
			page.getByText(
				'This order is a test order. It is only a test. This note is a note to the customer.'
			)
		).toBeHidden();
	} );

	test( 'can load billing and shipping details', async ( { page } ) => {
		// Open our test order and select the customer we just created.
		await test.step( 'Open our test order and select the customer we just created.', async () => {
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);

			// Assign customer
			await page.locator( '#select2-customer_user-container' ).click();
			await page
				.locator(
					'input[role="combobox"][aria-owns="select2-customer_user-results"]'
				)
				.pressSequentially( username );
			await page.waitForSelector( 'li.select2-results__option' );
			await page.locator( 'li.select2-results__option' ).click();
		} );

		await test.step( 'Load the billing and shipping addresses', async () => {
			// Click the load billing address button
			await page
				.getByRole( 'link', { name: 'Load billing address' } )
				.click();
			await expect(
				page.locator( '[id="_billing_first_name"]' )
			).toHaveValue( 'Archibald' );

			// Click the load shipping address button
			await page
				.getByRole( 'link', { name: 'Load shipping address' } )
				.click();
			await expect(
				page.locator( '[id="_shipping_first_name"]' )
			).toHaveValue( 'Shipping First' );
		} );

		await test.step( 'Save the order and confirm addresses saved', async () => {
			// Save the order
			await page.locator( 'button.save_order' ).click();

			// Verify both addresses are saved
			await expect(
				page.getByText(
					'Billing Edit Load billing address Archibald GreenbackAutomatticBilling Address'
				)
			).toBeVisible();
			await expect(
				page.getByText(
					'Shipping Edit Load shipping address Copy billing address Shipping First'
				)
			).toBeVisible();
		} );
	} );

	test( 'can copy billing address to shipping address', async ( {
		page,
	} ) => {
		// click ok on the dialog that pops up
		page.on( 'dialog', ( dialog ) => dialog.accept() );

		await test.step( 'Open our second test order and select the customer we just created.', async () => {
			// Open our second test order
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ secondOrderId }`
			);

			// Assign customer
			await page.locator( '#select2-customer_user-container' ).click();
			await page
				.locator(
					'input[role="combobox"][aria-owns="select2-customer_user-results"]'
				)
				.pressSequentially( username );
			await page.waitForSelector( 'li.select2-results__option' );
			await page.locator( 'li.select2-results__option' ).click();
		} );

		await test.step( 'Update the shipping method name', async () => {
			await page.getByRole( 'button', { name: 'Add item(s)' } ).click();
			await page.getByRole( 'button', { name: 'Add shipping' } ).click();

			const shippingRow = page.locator( 'tr.shipping' ).last();
			await expect( shippingRow ).toBeVisible();
			await shippingRow
				.getByRole( 'link', { name: 'Edit shipping' } )
				.click();

			const method = shippingRow.locator( 'select.shipping_method' );
			const name = shippingRow.locator( 'input.shipping_method_name' );

			await method.selectOption( 'free_shipping' );
			await expect( name ).toHaveValue( 'Free shipping' );

			await method.selectOption( '' );
			await expect( name ).toHaveValue( 'Shipping' );

			await method.selectOption( 'free_shipping' );
			await expect( name ).toHaveValue( 'Free shipping' );
			await method.selectOption( 'other' );
			await expect( name ).toHaveValue( 'Shipping' );

			await method.selectOption( 'free_shipping' );
			await expect( name ).toHaveValue( 'Free shipping' );
			await name.fill( 'Local courier' );
			await method.selectOption( '' );
			await expect( name ).toHaveValue( 'Local courier' );

			await page.locator( 'button.save-action' ).click();
		} );

		await test.step( 'Load the billing address and then copy it to the shipping address', async () => {
			// Click the load billing address button
			await page
				.getByRole( 'link', { name: 'Load billing address' } )
				.click();
			await expect(
				page.locator( '[id="_billing_first_name"]' )
			).toHaveValue( 'Archibald' );

			// Click the copy billing address to shipping address button
			await page
				.getByRole( 'link', { name: 'Copy billing address' } )
				.click();
			await expect(
				page.locator( '[id="_shipping_first_name"]' )
			).toHaveValue( 'Archibald' );
		} );

		await test.step( 'Save the order and confirm addresses saved', async () => {
			// Save the order
			await page.locator( 'button.save_order' ).click();

			// Verify both addresses are saved
			await expect(
				page.getByText(
					'Billing Edit Load billing address Archibald GreenbackAutomatticBilling Address'
				)
			).toBeVisible();
			await expect(
				page.getByText(
					'Shipping Edit Load shipping address Copy billing address Archibald'
				)
			).toBeVisible();
		} );
	} );

	test( 'shows the lost connection notice when the heartbeat request fails', async ( {
		page,
	} ) => {
		if ( process.env.DISABLE_HPOS === '1' ) {
			await page.goto(
				`wp-admin/post.php?post=${ orderId }&action=edit`
			);
		} else {
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);
		}

		const notice = page.locator( '#wc-lost-connection-notice' );
		await expect( notice ).toBeHidden();

		// Dispatch the same event heartbeat.js fires on a real timeout.
		await page.evaluate( () =>
			// @ts-expect-error jQuery isn't typed here.
			jQuery( document ).trigger( 'heartbeat-connection-lost', [
				'timeout',
				0,
			] )
		);

		await expect( notice ).toBeVisible();
		await expect( notice ).toContainText( 'Connection lost.' );

		await page.evaluate( () =>
			// @ts-expect-error jQuery isn't typed here.
			jQuery( document ).trigger( 'heartbeat-connection-restored' )
		);

		await expect( notice ).toBeHidden();
	} );
} );

test.describe(
	'Edit order > Downloadable product permissions',
	{ tag: [ tags.SERVICES, tags.HPOS ] },
	() => {
		const productName = 'TDP 001';
		const product2Name = 'TDP 002';
		const customerBilling = {
			email: 'john.doe@example.com',
		};

		// The downloads box is hidden by default on the order edit screen. These tests run
		// in both the HPOS (woocommerce_page_wc-orders) and HPOS-disabled (shop_order) jobs,
		// so the admin user's hidden-meta-boxes preference is cleared for both screen ids to
		// keep the box visible. Keys are blog-prefixed user meta (single-site wp-env prefix).
		const orderScreenHiddenMetaKeys = [
			'wp_metaboxhidden_woocommerce_page_wc-orders',
			'wp_metaboxhidden_shop_order',
		];

		let orderId: number,
			productId: number,
			product2Id: number,
			noProductOrderId: number,
			initialGrantAccessAfterPaymentSetting: string,
			downloadFile: string;

		/**
		 * Enable the "Grant access to downloadable products after payment" setting in WooCommerce > Settings > Products > Downloadable products.
		 */
		const enableGrantAccessAfterPaymentSetting = async (
			restApi: ApiClient
		) => {
			const endpoint = `${ WC_API_PATH }/settings/products/woocommerce_downloads_grant_access_after_payment`;

			// Get current value
			const response = await restApi.get( endpoint );
			initialGrantAccessAfterPaymentSetting = response.data.value;

			// Enable
			if ( initialGrantAccessAfterPaymentSetting !== 'yes' ) {
				await restApi.put( endpoint, {
					value: 'yes',
				} );
			}
		};

		const revertGrantAccessAfterPaymentSetting = async (
			restApi: ApiClient
		) => {
			const endpoint = `${ WC_API_PATH }/settings/products/woocommerce_downloads_grant_access_after_payment`;

			await restApi.put( endpoint, {
				value: initialGrantAccessAfterPaymentSetting,
			} );
		};

		test.beforeAll( async () => {
			( { source_url: downloadFile } =
				await getMediaBySlug( 'image-01' ) );

			// Persist a Screen Options preference (an empty hidden-meta-boxes list) for the
			// admin user (ID 1) so the box stays visible while the tests navigate between
			// orders. An empty list short-circuits the default_hidden_meta_boxes filter that
			// would otherwise hide it. --skip-plugins/--skip-themes bootstraps core only:
			// the meta write needs no plugins, and loading them all exhausts WP-CLI's memory
			// limit in the @services environment (google-listings-and-ads fatals on boot).
			for ( const key of orderScreenHiddenMetaKeys ) {
				await wpCLI(
					`wp user meta update 1 ${ key } '[]' --format=json --skip-plugins --skip-themes`
				);
			}
		} );

		test.afterAll( async () => {
			// Restore the default-hidden behaviour so the visible state doesn't leak to
			// other order-screen tests.
			for ( const key of orderScreenHiddenMetaKeys ) {
				await wpCLI(
					`wp user meta delete 1 ${ key } --skip-plugins --skip-themes`
				);
			}
		} );

		test.beforeEach( async ( { restApi } ) => {
			await restApi
				.post( `${ WC_API_PATH }/products`, {
					name: productName,
					downloadable: true,
					download_limit: -1,
					downloads: [
						{
							id: random(),
							name: 'Single',
							file: downloadFile,
						},
					],
				} )
				.then( ( response: { data: { id: number } } ) => {
					productId = response.data.id;
				} );

			await enableGrantAccessAfterPaymentSetting( restApi );

			await restApi
				.post( `${ WC_API_PATH }/products`, {
					name: product2Name,
					downloadable: true,
					download_limit: -1,
					downloads: [
						{
							id: random(),
							name: 'Single',
							file: downloadFile,
						},
					],
				} )
				.then( ( response: { data: { id: number } } ) => {
					product2Id = response.data.id;
				} );
			await restApi
				.post( `${ WC_API_PATH }/orders`, {
					status: 'processing',
					line_items: [
						{
							product_id: productId,
							quantity: 1,
						},
					],
					billing: customerBilling,
				} )
				.then( ( response: { data: { id: number } } ) => {
					orderId = response.data.id;
				} );
			await restApi
				.post( `${ WC_API_PATH }/orders`, {
					status: 'processing',
					billing: customerBilling,
				} )
				.then( ( response: { data: { id: number } } ) => {
					noProductOrderId = response.data.id;
				} );
		} );

		test.afterEach( async ( { restApi } ) => {
			await restApi.delete( `${ WC_API_PATH }/products/${ productId }`, {
				force: true,
			} );
			await restApi.delete( `${ WC_API_PATH }/products/${ product2Id }`, {
				force: true,
			} );
			await restApi.delete( `${ WC_API_PATH }/orders/${ orderId }`, {
				force: true,
			} );
			await restApi.delete(
				`${ WC_API_PATH }/orders/${ noProductOrderId }`,
				{ force: true }
			);
			await revertGrantAccessAfterPaymentSetting( restApi );
		} );

		//todo these tests aren't completely independent. Needs some refactoring.

		test( 'can add downloadable product permissions to order without product', async ( {
			page,
		} ) => {
			// go to the order with no products
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ noProductOrderId }`
			);

			// add downloadable product permissions
			await page
				.locator( 'input.select2-search__field' )
				.type( productName );
			await page
				.locator(
					'li.select2-results__option.select2-results__option--highlighted'
				)
				.click();
			await page.locator( 'button.grant_access' ).click();

			// verify new downloadable product permission details
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
			).toContainText( productName );
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(1) > input.short'
				)
			).toHaveAttribute( 'placeholder', 'Unlimited' );
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(2) > input.short'
				)
			).toHaveAttribute( 'placeholder', 'Never' );
			await expect(
				page.locator( 'button.revoke_access' )
			).toBeVisible();
			await expect(
				page.getByRole( 'link', { name: 'Copy link' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'link', { name: 'View report' } )
			).toBeVisible();
		} );

		test( 'can add downloadable product permissions to order with product', async ( {
			page,
		} ) => {
			// open the order that already has a product assigned
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);

			// add downloadable product permissions
			await page
				.locator( 'input.select2-search__field' )
				.type( product2Name );
			await page
				.locator(
					'li.select2-results__option.select2-results__option--highlighted'
				)
				.click();
			await page.locator( 'button.grant_access' ).click();

			// verify new downloadable product permission details
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong',
					{ hasText: product2Name }
				)
			).toBeVisible();

			await expect(
				page.locator(
					'#woocommerce-order-downloads input[name^="downloads_remaining"] >> nth=-1'
				)
			).toHaveAttribute( 'placeholder', 'Unlimited' );
			await expect(
				page.locator(
					'#woocommerce-order-downloads input[name^="access_expires"] >> nth=-1'
				)
			).toHaveAttribute( 'placeholder', 'Never' );
		} );

		test( 'can edit downloadable product permissions', async ( {
			page,
		} ) => {
			const expectedDownloadsRemaining = '10';
			const expectedDownloadsExpirationDate = '2050-01-01';

			// open the order that already has a product assigned
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);

			// expand product download permissions
			await page
				.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
				.click();

			// edit download permissions
			await page
				.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(1) > input.short'
				)
				.fill( expectedDownloadsRemaining );
			await page
				.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(2) > input.short'
				)
				.fill( expectedDownloadsExpirationDate );
			await page.locator( 'button.save_order' ).click();

			// verify new downloadable product permissions
			await page
				.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
				.click();
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(1) > input.short'
				)
			).toHaveValue( expectedDownloadsRemaining );
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(2) > input.short'
				)
			).toHaveValue( expectedDownloadsExpirationDate );
		} );

		test( 'can revoke downloadable product permissions', async ( {
			page,
		} ) => {
			// open the order that already has a product assigned
			await page.goto(
				`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
			);

			// expand product download permissions
			await page
				.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
				.click();

			// verify prior state before revoking
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
			).toHaveCount( 1 );

			// click revoke access
			page.on( 'dialog', ( dialog ) => dialog.accept() );
			await page.locator( 'button.revoke_access' ).click();

			// verify permissions gone
			await expect(
				page.locator(
					'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
				)
			).toHaveCount( 0 );
		} );

		test(
			'should not allow downloading a product if download attempts are exceeded',
			{ tag: [ tags.COULD_BE_LOWER_LEVEL_TEST ] },
			async ( { page } ) => {
				const expectedReason =
					'Sorry, you have reached your download limit for this file';

				// open the order that already has a product assigned
				await page.goto(
					`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
				);

				// set the download limit to 0
				// expand product download permissions
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
					)
					.click();

				// edit download permissions
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(1) > input.short'
					)
					.fill( '0' );
				await page.locator( 'button.save_order' ).click();

				// get the download link
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
					)
					.click();
				const downloadPage = await page
					.locator( 'a#copy-download-link' )
					.getAttribute( 'href' );

				// open download page
				await page.goto( downloadPage );
				await expect(
					page.locator( 'div.wp-die-message' )
				).toContainText( expectedReason );
			}
		);

		test(
			'should not allow downloading a product if expiration date has passed',
			{ tag: [ tags.COULD_BE_LOWER_LEVEL_TEST ] },
			async ( { page } ) => {
				const expectedReason = 'Sorry, this download has expired';

				// open the order that already has a product assigned
				await page.goto(
					`wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
				);

				// set the download limit to 0
				// expand product download permissions
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
					)
					.click();

				// edit download permissions
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > table > tbody > tr > td:nth-child(2) > input.short'
					)
					.fill( '2018-12-14' );
				await page.locator( 'button.save_order' ).click();

				// get the download link
				await page
					.locator(
						'#woocommerce-order-downloads > div.inside > div > div.wc-metaboxes > div > h3 > strong'
					)
					.click();
				const downloadPage = await page
					.locator( 'a#copy-download-link' )
					.getAttribute( 'href' );

				// open download page
				await page.goto( downloadPage );
				await expect(
					page.locator( 'div.wp-die-message' )
				).toContainText( expectedReason );
			}
		);
	}
);
