/**
 * External dependencies
 */
import type { Locator, Page } from '@playwright/test';
import {
	expect,
	test,
	enableTestPlugin,
	guestFile,
	wpCLI,
} from '@woocommerce/e2e-utils';

/**
 * The `product-scopes` test plugin serves pages that declare product scopes in
 * the `woocommerce` store and read them through `state.productScope`. Each
 * readout prints the scope's values from the server, and, once it hydrates,
 * writes what the client resolves to its `data-client` attribute.
 */

type Readout = Record< string, string >;

const pageUrl = ( page: string ) => `/?product-scopes-test=${ page }`;

/**
 * Reads every readout under a root, in document order: the printed fields, the
 * test id of the nearest element that has one, and the client's values.
 *
 * @param root The document or element to read.
 */
const collectReadouts = ( root: Document | Element ) =>
	Array.from(
		root.querySelectorAll( '[data-wp-init$="callbacks.readOnClient"]' )
	).map( ( init ) => {
		const group = init.parentElement as HTMLElement;
		const fields: Record< string, string > = {
			testId:
				group
					.closest( '[data-testid]' )
					?.getAttribute( 'data-testid' ) ?? '',
		};
		group
			.querySelectorAll( ':scope > [data-field]' )
			.forEach( ( field ) => {
				fields[ field.getAttribute( 'data-field' ) as string ] =
					field.textContent ?? '';
			} );
		return { fields, client: group.dataset.client ?? null };
	} );

type CollectReadouts = typeof collectReadouts;

/** The readouts as the server printed them. */
const readServer = async ( page: Page, url: string ): Promise< Readout[] > => {
	const html = await ( await page.request.get( url ) ).text();
	return page.evaluate(
		( [ markup, read ] ) => {
			const doc = new DOMParser().parseFromString( markup, 'text/html' );
			// eslint-disable-next-line no-eval -- The reader is passed as source.
			return ( eval( read ) as CollectReadouts )( doc ).map(
				( { fields } ) => fields
			);
		},
		[ html, collectReadouts.toString() ]
	);
};

/** The readouts once every one has hydrated: the printed fields and the client's values. */
const readHydrated = async ( page: Page ) => {
	await expect
		.poll( () =>
			page.evaluate(
				() =>
					document.querySelectorAll(
						'[data-wp-init$="callbacks.readOnClient"]'
					).length ===
					document.querySelectorAll( '[data-client]' ).length
			)
		)
		.toBe( true );
	return page.evaluate(
		( read ) =>
			// eslint-disable-next-line no-eval -- The reader is passed as source.
			( eval( read ) as CollectReadouts )( document ).map(
				( { fields, client } ) => ( {
					fields,
					client: JSON.parse( client as string ),
				} )
			),
		collectReadouts.toString()
	);
};

/** What the test plugin's module does with a kept scope, outside any element. */
type KeptScope = {
	read: () => Record< string, unknown >;
	setQuantity: ( quantity: number ) => void;
	addThenSetQuantity: ( quantity: number ) => Promise< unknown >;
	deleteRecord: () => void;
};

declare global {
	interface Window {
		productScopesTest: KeptScope;
	}
}

const field = ( scope: Locator, name: string ) =>
	scope.locator( `:scope > [data-field="${ name }"]` ).first();

test.describe( 'Product scopes in the woocommerce store', () => {
	test.use( { storageState: guestFile } );

	test.beforeEach( async ( { context } ) => {
		await enableTestPlugin( context, 'product-scopes' );
	} );

	test( 'the server prints what the client renders first, for nested scopes, cart rows and template scopes (use cases 2, 6 and 8)', async ( {
		page,
	} ) => {
		const errors: string[] = [];
		page.on( 'pageerror', ( error ) => errors.push( error.message ) );
		const server = await readServer( page, pageUrl( 'parity' ) );
		await page.goto( pageUrl( 'parity' ) );
		const hydrated = await readHydrated( page );

		expect( errors ).toEqual( [] );
		expect( hydrated.map( ( { fields } ) => fields ) ).toEqual( server );
		for ( const { fields, client } of hydrated ) {
			expect( {
				scopeName: fields[ 'scope-name' ],
				productId: fields[ 'product-id' ],
				variationLength: fields[ 'variation-length' ],
				product: fields.product,
				price: fields.price,
				cartItem: fields[ 'cart-item' ],
			} ).toEqual( {
				scopeName: client.scopeName ?? '',
				productId: String( client.productId ?? '' ),
				variationLength: String( client.variation?.length ?? '' ),
				product: client.product ?? '',
				price: client.price ?? '',
				cartItem: client.cartItem ?? '',
			} );
		}

		const byTestId = ( testId: string ) =>
			server.filter( ( fields ) => fields.testId === testId );
		expect( byTestId( 'tshirt' )[ 0 ] ).toMatchObject( {
			product: 'T-shirt - Blue, M',
			'variation-length': '2',
		} );
		expect( byTestId( 'hoodie' )[ 0 ] ).toMatchObject( {
			product: 'Hoodie',
			price: '4000',
			'variation-length': '1',
			'variation-1': '',
		} );
		expect( byTestId( 'beanie' )[ 0 ] ).toMatchObject( {
			product: 'Beanie - Red',
		} );
		expect( byTestId( 'template' )[ 0 ] ).toMatchObject( {
			'scope-name': 't-shirt-page',
			product: 'T-shirt - Blue, S',
		} );
		expect( byTestId( 'text-id' )[ 0 ] ).toMatchObject( {
			'product-id': '22',
			product: 'T-shirt - Blue, M',
			quantity: '2',
		} );
		expect( byTestId( 'filtered-selection' )[ 0 ] ).toMatchObject( {
			product: 'T-shirt - Blue, M',
			'variation-length': '2',
			'variation-1': 'm',
		} );
		expect( byTestId( 'unordered-selection' )[ 0 ] ).toMatchObject( {
			product: 'T-shirt - Blue, M',
			'variation-1': 'm',
		} );
		expect( byTestId( 'number-value' )[ 0 ] ).toMatchObject( {
			product: 'Socks - Black',
			'variation-1': '8',
			'cart-item': 'socks-black-8',
			'line-quantity': '1',
		} );
		expect( byTestId( 'missing-value' )[ 0 ] ).toMatchObject( {
			product: 'Skates - Any',
			'cart-item': '',
			'cart-lines': '0',
		} );
		expect( byTestId( 'missing-row' )[ 0 ] ).toMatchObject( {
			'product-id': '',
			product: '',
			'cart-item': '',
		} );
		expect(
			byTestId( 'rows' ).map( ( fields ) => [
				fields[ 'cart-item' ],
				fields[ 'product-id' ],
				fields.product,
				fields[ 'scope-name' ],
				fields.quantity,
			] )
		).toEqual( [
			[ 'tshirt-blue-m', '22', 'T-shirt - Blue, M', '', '' ],
			[ 'tshirt-blue-m-gift', '22', 'T-shirt - Blue, M', '', '' ],
			[ 'cap', '25', 'Cap', '', '' ],
			[ 'beanie-red', '24', 'Beanie - Red', '', '' ],
			[ 'bundle', '40', '', '', '' ],
			[ 'beanie-red-child', '24', 'Beanie - Red', '', '' ],
			[ 'mug-pequeno', '26', 'Mug - Pequeño', '', '' ],
			[ 'socks-black-8', '27', 'Socks - Black', '', '' ],
			[ 'skates-8-9', '28', 'Skates - Any', '', '' ],
		] );
	} );

	test( 'an element that declares a scope with the key rule, and one that declares nothing, read each page after client-side navigation (use cases 1, 2 and 10)', async ( {
		page,
	} ) => {
		await page.goto( pageUrl( 'tshirt' ) );
		const product = page.getByTestId( 'product' );
		const template = page.getByTestId( 'template' );
		await readHydrated( page );
		await expect( field( template, 'scope-name' ) ).toHaveText(
			'tshirt-template'
		);
		await expect( field( template, 'product' ) ).toHaveText( 'T-shirt' );

		await expect( field( product, 'product' ) ).toHaveText(
			'T-shirt - Blue, M'
		);
		await product.locator( '[data-action="pick"]' ).click();
		await expect( field( product, 'product' ) ).toHaveText(
			'T-shirt - Blue, S'
		);

		await page.getByTestId( 'to-tshirt-green' ).click();
		await expect( field( product, 'product' ) ).toHaveText(
			'T-shirt - Green, M'
		);
		await expect( field( product, 'scope-name' ) ).toHaveText(
			'tshirt-page-green'
		);

		await page.getByTestId( 'to-hoodie' ).click();
		await expect( field( product, 'product' ) ).toHaveText( 'Hoodie' );
		await expect( field( product, 'variation-length' ) ).toHaveText( '' );
		await expect( field( template, 'scope-name' ) ).toHaveText(
			'hoodie-template'
		);
		await expect( field( template, 'product' ) ).toHaveText( 'Hoodie' );

		await page.getByTestId( 'to-tshirt' ).click();
		await expect( field( product, 'product' ) ).toHaveText(
			'T-shirt - Blue, S'
		);
	} );

	test( 'a selection read from a scope can be kept in a context or a state, and changing it changes no scope', async ( {
		page,
	} ) => {
		await page.goto( pageUrl( 'tshirt' ) );
		await readHydrated( page );
		const product = page.getByTestId( 'product' );

		await product.locator( '[data-action="change-in-place"]' ).click();

		await expect( page.getByTestId( 'picked-in-context' ) ).toHaveText(
			's'
		);
		await expect( page.getByTestId( 'picked-in-state' ) ).toHaveText( 'm' );
		await expect( field( product, 'product' ) ).toHaveText(
			'T-shirt - Blue, M'
		);
		await expect( field( product, 'variation-1' ) ).toHaveText( 'm' );
	} );

	test( 'tile drafts survive paging away and back (use case 4)', async ( {
		page,
	} ) => {
		await page.goto( pageUrl( 'tiles-1' ) );
		await readHydrated( page );
		const tile = page.getByTestId( 'tile-22' );

		await tile.locator( '[data-action="more"]' ).click();
		await tile.locator( '[data-action="more"]' ).click();
		await expect( field( tile, 'quantity' ) ).toHaveText( '3' );

		await page.getByTestId( 'to-tiles-2' ).click();
		await expect( page.getByTestId( 'tile-24' ) ).toBeVisible();
		await page.getByTestId( 'to-tiles-1' ).click();

		await expect( field( tile, 'quantity' ) ).toHaveText( '3' );
		await expect(
			field( page.getByTestId( 'tile-25' ), 'quantity' )
		).toHaveText( '1' );
	} );

	test( 'code that runs without its element reads, writes and adds the scope it kept, also after client-side navigation', async ( {
		page,
	} ) => {
		const template = page.getByTestId( 'template' );
		const readKept = () =>
			page.evaluate( () => window.productScopesTest.read() );
		const addThenSetQuantity = async ( quantity: number ) => {
			const request = page.waitForRequest(
				( sent ) =>
					sent.method() === 'POST' &&
					sent.url().includes( '/wc/store/v1/batch' )
			);
			const outcome = await page.evaluate(
				( value ) =>
					window.productScopesTest.addThenSetQuantity( value ),
				quantity
			);
			expect( outcome ).toEqual( { success: true } );
			return ( await request ).postDataJSON().requests[ 0 ].body;
		};

		await page.goto( pageUrl( 'beanie-with-logo' ) );
		await readHydrated( page );
		await template.locator( '[data-action="keep"]' ).click();

		await page.evaluate( () => window.productScopesTest.setQuantity( 2 ) );
		await expect( field( template, 'quantity' ) ).toHaveText( '2' );
		await template.locator( '[data-action="more"]' ).click();
		expect( await readKept() ).toEqual( {
			product: 'Beanie with Logo',
			quantity: 3,
			lineQuantity: null,
		} );

		const posted = await addThenSetQuantity( 9 );
		expect( posted ).toEqual( { id: expect.any( Number ), quantity: 3 } );
		await expect( field( template, 'line-quantity' ) ).toHaveText( '3' );
		await expect( field( template, 'quantity' ) ).toHaveText( '9' );
		await template.locator( '[data-action="increment-line"]' ).click();
		await expect
			.poll( readKept )
			.toMatchObject( { quantity: 9, lineQuantity: 4 } );

		await page.evaluate( () => window.productScopesTest.deleteRecord() );
		await expect( field( template, 'quantity' ) ).toHaveText( '1' );
		expect( await readKept() ).toMatchObject( { quantity: 1 } );

		await page.getByTestId( 'to-belt' ).click();
		await expect( field( template, 'product' ) ).toHaveText( 'Belt' );
		expect( await readKept() ).toEqual( {
			product: 'Beanie with Logo',
			quantity: 1,
			lineQuantity: 4,
		} );
		expect( await addThenSetQuantity( 2 ) ).toEqual( {
			id: posted.id,
			quantity: 1,
		} );
		expect( await readKept() ).toEqual( {
			product: 'Beanie with Logo',
			quantity: 2,
			lineQuantity: 5,
		} );
		await expect( field( template, 'quantity' ) ).toHaveText( '1' );
	} );

	test( "a third party's client-rendered list writes and posts each row's own draft (use case 7)", async ( {
		page,
	} ) => {
		await page.goto( pageUrl( 'search' ) );
		const row = page.getByTestId( 'search/22' );
		await expect( page.getByTestId( 'search/25' ) ).toBeVisible();

		await row.locator( '[data-action="pick"]' ).click();
		await row.locator( '[data-action="more"]' ).click();
		await expect( field( row, 'product' ) ).toHaveText(
			'T-shirt - Blue, S'
		);
		await expect( field( row, 'quantity' ) ).toHaveText( '2' );
		await expect(
			field( page.getByTestId( 'search/25' ), 'quantity' )
		).toHaveText( '1' );

		const request = page.waitForRequest(
			( sent ) =>
				sent.method() === 'POST' &&
				sent.url().includes( '/wc/store/v1/batch' )
		);
		await row.locator( '[data-action="add"]' ).click();
		const { requests } = ( await request ).postDataJSON();
		expect( requests ).toEqual( [
			expect.objectContaining( {
				path: '/wc/store/v1/cart/add-item',
				body: {
					id: 22,
					quantity: 2,
					variation: [
						{ attribute: 'Color', value: 'blue' },
						{ attribute: 'Size', value: 's' },
					],
				},
			} ),
		] );

		await page.locator( '[data-action="narrow"]' ).click();
		await expect( page.getByTestId( 'search/25' ) ).toBeHidden();
		await expect( field( row, 'quantity' ) ).toHaveText( '2' );
	} );

	test( 'cart rows show their own lines and keep their elements when another line changes (use case 8)', async ( {
		page,
	} ) => {
		const ids: number[] = [];
		for ( const slug of [ 'beanie-with-logo', 'belt' ] ) {
			const { stdout } = await wpCLI(
				`post list --post_type=product --field=ID --name="${ slug }" --format=ids`
			);
			ids.push( Number( stdout.trim().split( '\n' ).pop() ) );
		}
		for ( const id of ids ) {
			await page.goto( `/?add-to-cart=${ id }` );
		}

		await page.goto( pageUrl( 'cart' ) );
		await readHydrated( page );
		const rows = page.locator( '[data-testid="rows"] > li' );
		await expect( rows ).toHaveCount( 2 );
		await expect( field( rows.nth( 0 ), 'cart-item-name' ) ).toHaveText(
			'Beanie with Logo'
		);
		await expect( field( rows.nth( 0 ), 'product' ) ).toHaveText( '' );

		await rows
			.nth( 1 )
			.evaluate( ( row ) =>
				Object.assign( row, { productScopesTestMarker: true } )
			);
		const response = page.waitForResponse(
			( received ) =>
				received.request().method() === 'POST' &&
				received.url().includes( '/wc/store/v1/batch' )
		);
		await rows.nth( 0 ).locator( '[data-action="increment-line"]' ).click();
		await response;

		await expect( field( rows.nth( 0 ), 'line-quantity' ) ).toHaveText(
			'2'
		);
		expect(
			await rows
				.nth( 1 )
				.evaluate(
					( row ) =>
						( row as unknown as Record< string, unknown > )
							.productScopesTestMarker
				)
		).toBe( true );
	} );
} );
