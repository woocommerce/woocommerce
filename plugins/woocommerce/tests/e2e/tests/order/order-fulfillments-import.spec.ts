/**
 * External dependencies
 */
import { readFile } from 'node:fs/promises';
import type { Locator, Page } from '@playwright/test';
import { ApiClient, WC_API_PATH } from '@woocommerce/e2e-utils-playwright';

/**
 * Internal dependencies
 */
import { tags, expect, request, test } from '../../fixtures/fixtures';
import { ADMIN_STATE_PATH } from '../../playwright.config';
import { setOption, deleteOption } from '../../utils/options';

const FEATURE_OPTION = 'woocommerce_feature_fulfillments_enabled';

const ORDERS_LIST_PATH =
	process.env.DISABLE_HPOS === '1'
		? 'wp-admin/edit.php?post_type=shop_order'
		: 'wp-admin/admin.php?page=wc-orders';

const CSV_HEADER =
	'order_number,tracking_number,shipment_provider,tracking_url';

const BOM = String.fromCharCode( 0xfeff );

type Fulfillment = {
	status: string;
	meta_data: Array< { key: string; value: unknown } >;
};

const getFulfillments = async (
	restApi: ApiClient,
	orderId: number
): Promise< Fulfillment[] > =>
	( await restApi.get( `${ WC_API_PATH }/orders/${ orderId }/fulfillments` ) )
		.data;

const metaValue = ( fulfillment: Fulfillment, key: string ) =>
	fulfillment.meta_data.find( ( meta ) => meta.key === key )?.value;

// Each counter is a dt/dd pair: the term holds the label and the definition
// holds the number.
const counter = ( dialog: Locator, label: string ) =>
	dialog
		.getByRole( 'term' )
		.and( dialog.getByText( label, { exact: true } ) )
		.locator( 'xpath=following-sibling::dd[1]' );

const uploadCsv = async (
	page: Page,
	dialog: Locator,
	fileName: string,
	rows: string[]
) => {
	const fileChooserPromise = page.waitForEvent( 'filechooser' );
	await dialog.getByRole( 'button', { name: 'Choose CSV file' } ).click();
	const fileChooser = await fileChooserPromise;
	await fileChooser.setFiles( {
		name: fileName,
		mimeType: 'text/csv',
		buffer: Buffer.from( [ CSV_HEADER, ...rows ].join( '\n' ) ),
	} );
	await expect( dialog.getByText( `${ fileName } (` ) ).toBeVisible();

	await dialog.getByRole( 'button', { name: 'Continue' } ).click();
	await expect(
		dialog.getByRole( 'heading', { name: 'Map your columns' } )
	).toBeVisible();
};

test.describe(
	'Import fulfillments from a CSV file',
	{ tag: [ tags.SERVICES, tags.HPOS ] },
	() => {
		test.use( { storageState: ADMIN_STATE_PATH } );

		let productId: number;
		const orderIds: number[] = [];

		// Each test seeds its own orders, so a retry or another test never
		// sees fulfillments it did not import.
		const createOrders = async ( restApi: ApiClient, count: number ) => {
			const ids: number[] = [];
			for ( let i = 0; i < count; i++ ) {
				// An order without items has nothing to fulfill.
				const response = await restApi.post(
					`${ WC_API_PATH }/orders`,
					{
						status: 'processing',
						line_items: [ { product_id: productId, quantity: 1 } ],
					}
				);
				ids.push( response.data.id );
				orderIds.push( response.data.id );
			}
			return ids;
		};

		test.beforeAll( async ( { baseURL, restApi } ) => {
			await setOption( request, baseURL || '', FEATURE_OPTION, 'yes' );

			const response = await restApi.post( `${ WC_API_PATH }/products`, {
				name: `Fulfillments import product ${ Date.now() }`,
				type: 'simple',
				regular_price: '10.00',
			} );
			productId = response.data.id;
		} );

		test.afterAll( async ( { baseURL, restApi } ) => {
			const paths = orderIds.map(
				( id ) => `${ WC_API_PATH }/orders/${ id }`
			);
			if ( productId ) {
				paths.push( `${ WC_API_PATH }/products/${ productId }` );
			}
			// Every delete is tried, even when another one fails.
			const results = await Promise.allSettled(
				paths.map( ( path ) => restApi.delete( path, { force: true } ) )
			);
			// Deleting an order deletes its fulfillments only while the
			// feature is on, so the option goes last.
			await deleteOption( request, baseURL || '', FEATURE_OPTION );

			const failed = results.find(
				( result ): result is PromiseRejectedResult =>
					result.status === 'rejected'
			);
			if ( failed ) {
				throw failed.reason;
			}
		} );

		test( 'imports a file from the orders list and reports the failed row', async ( {
			page,
			restApi,
		} ) => {
			const ids = await createOrders( restApi, 2 );

			await page.goto( ORDERS_LIST_PATH );
			await page
				.getByRole( 'button', {
					name: 'Import fulfillments',
					exact: true,
				} )
				.click();
			const dialog = page.getByRole( 'dialog', {
				name: 'Import fulfillments',
			} );

			await uploadCsv( page, dialog, 'fulfillments.csv', [
				`${ ids[ 0 ] },TRACK-1,UPS,`,
				`${ ids[ 1 ] },TRACK-2,UPS,`,
				'missing-order,TRACK-MISSING,UPS,',
			] );
			await expect( dialog.getByText( '3 rows found.' ) ).toBeVisible();
			for ( const header of CSV_HEADER.split( ',' ) ) {
				await expect(
					dialog.getByRole( 'combobox', {
						name: `Map column ${ header }`,
					} )
				).toHaveValue( header );
			}

			await dialog
				.getByRole( 'button', { name: 'Start import' } )
				.click();

			await expect(
				dialog.getByRole( 'heading', {
					name: 'Import finished with errors',
				} )
			).toBeVisible();
			await expect(
				counter( dialog, 'Fulfillments created' )
			).toHaveText( '2' );
			await expect( counter( dialog, 'Row failed' ) ).toHaveText( '1' );
			await expect(
				dialog
					.getByRole( 'table', { name: 'Import results' } )
					.getByRole( 'row' )
					.filter( {
						hasText:
							'Order not found for order number "missing-order".',
					} )
			).toContainText( 'Failed' );

			const downloadPromise = page.waitForEvent( 'download' );
			await dialog
				.getByRole( 'button', { name: 'Download failed rows' } )
				.click();
			const download = await downloadPromise;
			expect( download.suggestedFilename() ).toBe(
				'fulfillments-failed-rows.csv'
			);
			// The file starts with a byte order mark, so spreadsheets read it as UTF-8.
			const failedRows = new TextDecoder( 'utf-8', {
				ignoreBOM: true,
			} ).decode( await readFile( await download.path() ) );
			expect( failedRows.split( '\r\n' ) ).toEqual( [
				`${ BOM }${ CSV_HEADER },Import error`,
				'missing-order,TRACK-MISSING,UPS,,"Order not found for order number ""missing-order""."',
			] );

			// Closing after an import reloads the orders list.
			const reload = page.waitForEvent( 'load' );
			await dialog
				.getByRole( 'button', { name: 'Close', exact: true } )
				.click();
			await reload;

			for ( const [ index, id ] of ids.entries() ) {
				const fulfillments = await getFulfillments( restApi, id );
				expect( fulfillments ).toHaveLength( 1 );
				expect( fulfillments[ 0 ].status ).toBe( 'fulfilled' );
				expect(
					metaValue( fulfillments[ 0 ], '_tracking_number' )
				).toBe( `TRACK-${ index + 1 }` );
				expect(
					metaValue( fulfillments[ 0 ], '_shipment_provider' )
				).toBe( 'ups' );
			}
		} );

		test( 'opens the wizard from Tools > Import', async ( { page } ) => {
			await page.goto( 'wp-admin/import.php' );
			await page
				.getByRole( 'link', {
					name: 'Run WooCommerce fulfillments (CSV)',
				} )
				.click();

			await expect( page ).toHaveURL( ( url ) =>
				url.href.includes( ORDERS_LIST_PATH )
			);
			await expect(
				page
					.getByRole( 'dialog', { name: 'Import fulfillments' } )
					.getByRole( 'heading', { name: 'Upload a CSV file' } )
			).toBeVisible();
		} );

		test( 'updates the matching fulfillments when the same rows are imported again', async ( {
			page,
			restApi,
		} ) => {
			const ids = await createOrders( restApi, 2 );
			const rows = ( trackingUrl: string ) =>
				ids.map(
					( id, index ) =>
						`${ id },TRACK-${ index + 1 },UPS,${ trackingUrl }`
				);

			await page.goto( ORDERS_LIST_PATH );
			await page
				.getByRole( 'button', {
					name: 'Import fulfillments',
					exact: true,
				} )
				.click();
			const dialog = page.getByRole( 'dialog', {
				name: 'Import fulfillments',
			} );

			await uploadCsv(
				page,
				dialog,
				'first.csv',
				rows( 'https://example.com/track/first' )
			);
			await dialog
				.getByRole( 'button', { name: 'Start import' } )
				.click();
			await expect(
				dialog.getByRole( 'heading', { name: 'Import complete' } )
			).toBeVisible();
			await expect(
				counter( dialog, 'Fulfillments created' )
			).toHaveText( '2' );

			await dialog
				.getByRole( 'button', { name: 'Import another file' } )
				.click();
			await expect(
				dialog.getByRole( 'checkbox', {
					name: 'Update existing fulfillments when the tracking number matches.',
				} )
			).toBeChecked();
			await uploadCsv(
				page,
				dialog,
				'second.csv',
				rows( 'https://example.com/track/second' )
			);
			await dialog
				.getByRole( 'button', { name: 'Start import' } )
				.click();
			await expect(
				dialog.getByRole( 'heading', { name: 'Import complete' } )
			).toBeVisible();
			await expect(
				counter( dialog, 'Fulfillments updated' )
			).toHaveText( '2' );
			await expect(
				counter( dialog, 'Fulfillments created' )
			).toHaveText( '0' );

			for ( const id of ids ) {
				const fulfillments = await getFulfillments( restApi, id );
				expect( fulfillments ).toHaveLength( 1 );
				expect( metaValue( fulfillments[ 0 ], '_tracking_url' ) ).toBe(
					'https://example.com/track/second'
				);
			}
		} );
	}
);
