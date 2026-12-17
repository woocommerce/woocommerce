/**
 * External dependencies
 */
import type { Page } from '@playwright/test';
import {
	test,
	expect,
	enableTestPlugin,
	guestFile,
} from '@woocommerce/e2e-utils';

/**
 * No block uses the product scopes of the `woocommerce` store yet, so these
 * tests read and write them through the panel the `product-scopes` test plugin
 * renders: one card per scope, described in the page's URL.
 */

type Scope = {
	productId?: number;
	scopeName?: string;
	variation?: { attribute: string; value: string }[] | null;
	cartItemKey?: string | null;
	// The scopes of the cards nested in this scope's card.
	children?: Scope[];
};
type Panel = {
	scopes: Scope[];
	seeds?: Record< string, { draftCartItem: Record< string, unknown > } >;
};

// Sample data: a variable product, one of its variations, and a simple product.
const HOODIE = { id: 7, path: '/product/hoodie/', name: 'Hoodie' };
const BLUE_HOODIE_WITH_LOGO = {
	id: 30,
	selection: [
		{ attribute: 'Color', value: 'blue' },
		{ attribute: 'Logo', value: 'Yes' },
	],
};
const BEANIE = { id: 10, path: '/product/beanie/', name: 'Beanie' };

const panelUrl = ( path: string, panel: Panel ) =>
	`${ path }?product-scopes=${ encodeURIComponent(
		JSON.stringify( panel )
	) }`;

// A nested card is addressed by its path, such as '0-1'.
const card = ( page: Page, index: number | string ) =>
	page.getByTestId( `scope-${ index }` );

const goToPanel = async ( page: Page, url: string ) => {
	await page.goto( url );
	await expect( page.getByTestId( 'hydrated' ) ).toHaveText( 'yes' );
};

/**
 * Reads what every card shows of the props the server also resolves.
 */
const readResolvedScopes = ( page: Page ) =>
	page
		.locator( '[data-wp-context][data-testid^="scope-"]' )
		.evaluateAll( ( cards ) =>
			cards.map( ( element ) => ( {
				...Object.fromEntries(
					Array.from(
						element.querySelectorAll< HTMLElement >(
							':scope > [data-wp-text^="state.productScope."]'
						),
						( bound ) => [ bound.dataset.testid, bound.textContent ]
					)
				),
				addDisabled: element
					.querySelector( ':scope > [data-testid="add-draft"]' )
					?.hasAttribute( 'disabled' ),
			} ) )
		);

const write = async (
	page: Page,
	index: number | string,
	control:
		'set-quantity' | 'set-gift-message' | 'set-selection' | 'set-product',
	value: string
) => {
	const input = card( page, index ).getByTestId( control );
	await input.fill( value );
	await input.blur();
};

const navigateClientSide = async ( page: Page, url: string ) => {
	await page.getByTestId( 'navigate-url' ).fill( url );
	await page.getByTestId( 'navigate' ).click();
	await page.waitForURL( ( current ) => current.href.endsWith( url ) );
};

/**
 * Marks the document, so a later check tells client-side navigation from a
 * page load.
 */
const markDocument = ( page: Page ) =>
	page.evaluate( () => {
		document.body.dataset.sameDocument = 'yes';
	} );
const isSameDocument = ( page: Page ) =>
	page.evaluate( () => document.body.dataset.sameDocument === 'yes' );

test.describe( 'woocommerce store product scopes', () => {
	// A guest context, so each test starts with an empty cart.
	test.use( { storageState: guestFile } );

	test.beforeEach( async ( { context } ) => {
		await enableTestPlugin( context, 'product-scopes' );
	} );

	test( 'the served HTML shows what the browser resolves', async ( {
		page,
		browser,
	} ) => {
		// Put the variation in the cart as a form would: the parent's id with
		// a selection of term slugs.
		await goToPanel(
			page,
			panelUrl( HOODIE.path, {
				scopes: [ { variation: BLUE_HOODIE_WITH_LOGO.selection } ],
			} )
		);
		await card( page, 0 ).getByTestId( 'add-draft' ).click();
		// The line has a key once the server has answered.
		await expect( card( page, 0 ).getByTestId( 'cart-key' ) ).toHaveText(
			/^[0-9a-f]{32}$/
		);

		const url = panelUrl( HOODIE.path, {
			scopes: [
				{ productId: BEANIE.id, scopeName: 'declared' },
				{ scopeName: 'template' },
				{
					productId: HOODIE.id,
					scopeName: 'in-cart',
					variation: BLUE_HOODIE_WITH_LOGO.selection,
				},
				// A scope without a name reads no seed.
				{ productId: BEANIE.id },
			],
			seeds: {
				declared: { draftCartItem: { id: BEANIE.id, quantity: 4 } },
				'wc:': { draftCartItem: { id: HOODIE.id, quantity: 9 } },
			},
		} );

		const noJsContext = await browser.newContext( {
			javaScriptEnabled: false,
		} );
		let served;
		try {
			await noJsContext.addCookies( await page.context().cookies() );
			const noJsPage = await noJsContext.newPage();
			await noJsPage.goto( url, { waitUntil: 'domcontentloaded' } );
			served = await readResolvedScopes( noJsPage );
			await expect(
				noJsPage.getByTestId( 'template-product-id' )
			).toHaveText( String( HOODIE.id ) );
		} finally {
			await noJsContext.close();
		}

		expect( served ).toEqual( [
			{
				'scope-name': 'declared',
				'product-id': String( BEANIE.id ),
				'product-name': BEANIE.name,
				'base-product-name': BEANIE.name,
				'variation-id': '',
				quantity: '4',
				'cart-quantity': '',
				'cart-key': '',
				addDisabled: true,
			},
			{
				'scope-name': 'template',
				'product-id': String( HOODIE.id ),
				'product-name': HOODIE.name,
				'base-product-name': HOODIE.name,
				'variation-id': '',
				quantity: '1',
				'cart-quantity': '',
				'cart-key': '',
				addDisabled: true,
			},
			{
				'scope-name': 'in-cart',
				'product-id': String( HOODIE.id ),
				'product-name': HOODIE.name,
				'base-product-name': HOODIE.name,
				'variation-id': String( BLUE_HOODIE_WITH_LOGO.id ),
				quantity: '1',
				'cart-quantity': '1',
				'cart-key': expect.stringMatching( /^[0-9a-f]{32}$/ ),
				addDisabled: false,
			},
			{
				'scope-name': '',
				'product-id': String( BEANIE.id ),
				'product-name': BEANIE.name,
				'base-product-name': BEANIE.name,
				'variation-id': '',
				quantity: '1',
				'cart-quantity': '',
				'cart-key': '',
				addDisabled: true,
			},
		] );

		await goToPanel( page, url );

		expect( await readResolvedScopes( page ) ).toEqual( served );
		await expect( page.getByTestId( 'template-product-id' ) ).toHaveText(
			String( HOODIE.id )
		);
	} );

	test( 'a scope without a name rejects a write', async ( { page } ) => {
		await goToPanel(
			page,
			panelUrl( HOODIE.path, {
				scopes: [ { productId: BEANIE.id }, { scopeName: 'named' } ],
			} )
		);

		const error = page.waitForEvent( 'pageerror' );
		await write( page, 0, 'set-quantity', '3' );

		expect( ( await error ).message ).toContain( 'scopeName' );
		await expect( card( page, 0 ).getByTestId( 'quantity' ) ).toHaveText(
			'1'
		);

		// A named scope on the same page takes the same write.
		await write( page, 1, 'set-quantity', '3' );
		await expect( card( page, 1 ).getByTestId( 'quantity' ) ).toHaveText(
			'3'
		);
		await expect( card( page, 0 ).getByTestId( 'quantity' ) ).toHaveText(
			'1'
		);
	} );

	test( 'a selection written after a quantity reaches every surface of the scope', async ( {
		page,
	} ) => {
		await goToPanel(
			page,
			panelUrl( HOODIE.path, {
				scopes: [
					{ productId: HOODIE.id, scopeName: 'shared' },
					{ scopeName: 'shared' },
				],
			} )
		);

		await write( page, 0, 'set-quantity', '3' );
		await write(
			page,
			1,
			'set-selection',
			JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection )
		);

		for ( const index of [ 0, 1 ] ) {
			await expect(
				card( page, index ).getByTestId( 'selection' )
			).toHaveText( JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection ) );
			await expect(
				card( page, index ).getByTestId( 'variation-id' )
			).toHaveText( String( BLUE_HOODIE_WITH_LOGO.id ) );
			await expect(
				card( page, index ).getByTestId( 'quantity' )
			).toHaveText( '3' );
		}
		// `state.findProductScope( { scopeName } )`.
		await expect( card( page, 0 ).getByTestId( 'found' ) ).toHaveText(
			JSON.stringify( {
				productId: HOODIE.id,
				variation: BLUE_HOODIE_WITH_LOGO.selection,
				variationId: BLUE_HOODIE_WITH_LOGO.id,
				quantity: 3,
			} )
		);
	} );

	test( 'a nested scope that declares all its props reads and writes its own', async ( {
		page,
		browser,
	} ) => {
		const url = panelUrl( HOODIE.path, {
			scopes: [
				{
					productId: HOODIE.id,
					scopeName: 'outer',
					variation: BLUE_HOODIE_WITH_LOGO.selection,
					children: [
						{ productId: BEANIE.id },
						{
							productId: BEANIE.id,
							scopeName: 'inner',
							variation: null,
							cartItemKey: null,
						},
					],
				},
			],
		} );

		const noJsContext = await browser.newContext( {
			javaScriptEnabled: false,
		} );
		let served;
		try {
			await noJsContext.addCookies( await page.context().cookies() );
			const noJsPage = await noJsContext.newPage();
			await noJsPage.goto( url, { waitUntil: 'domcontentloaded' } );
			served = await readResolvedScopes( noJsPage );
		} finally {
			await noJsContext.close();
		}
		await goToPanel( page, url );

		expect( await readResolvedScopes( page ) ).toEqual( served );
		// A nested context inherits the props it does not declare.
		await expect(
			card( page, '0-0' ).getByTestId( 'scope-name' )
		).toHaveText( 'outer' );
		await expect(
			card( page, '0-0' ).getByTestId( 'selection' )
		).toHaveText( JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection ) );
		await expect(
			card( page, '0-1' ).getByTestId( 'scope-name' )
		).toHaveText( 'inner' );
		await expect(
			card( page, '0-1' ).getByTestId( 'product-name' )
		).toHaveText( BEANIE.name );
		await expect(
			card( page, '0-1' ).getByTestId( 'selection' )
		).toHaveText( 'null' );

		await write( page, '0-1', 'set-quantity', '3' );
		await write( page, '0-1', 'set-product', String( HOODIE.id ) );
		await write(
			page,
			'0-1',
			'set-selection',
			JSON.stringify( [ { attribute: 'Color', value: 'red' } ] )
		);

		await expect( card( page, '0-1' ).getByTestId( 'record' ) ).toHaveText(
			JSON.stringify( {
				draftCartItem: {
					id: HOODIE.id,
					quantity: 3,
					variation: [ { attribute: 'Color', value: 'red' } ],
				},
			} )
		);
		// The outer scope, and the nested one that shares its name, are untouched.
		await expect( card( page, '0-0' ).getByTestId( 'record' ) ).toHaveText(
			'null'
		);
		await expect(
			card( page, '0-0' ).getByTestId( 'selection' )
		).toHaveText( JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection ) );
	} );

	test( 'a record survives client-side navigation and not a page load', async ( {
		page,
	} ) => {
		const url = panelUrl( HOODIE.path, {
			scopes: [ { scopeName: 'kept' } ],
		} );
		await goToPanel( page, url );
		await markDocument( page );

		await write( page, 0, 'set-quantity', '3' );
		await write(
			page,
			0,
			'set-selection',
			JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection )
		);
		await write( page, 0, 'set-gift-message', 'Happy birthday!' );

		await navigateClientSide( page, '/shop/' );
		await expect( card( page, 0 ) ).toBeHidden();
		await navigateClientSide( page, url );

		await expect( card( page, 0 ).getByTestId( 'quantity' ) ).toHaveText(
			'3'
		);
		await expect(
			card( page, 0 ).getByTestId( 'variation-id' )
		).toHaveText( String( BLUE_HOODIE_WITH_LOGO.id ) );
		await expect(
			card( page, 0 ).getByTestId( 'gift-message' )
		).toHaveText( 'Happy birthday!' );
		expect( await isSameDocument( page ) ).toBe( true );

		await page.reload();
		await expect( page.getByTestId( 'hydrated' ) ).toHaveText( 'yes' );

		await expect( card( page, 0 ).getByTestId( 'quantity' ) ).toHaveText(
			'1'
		);
		await expect(
			card( page, 0 ).getByTestId( 'variation-id' )
		).toHaveText( '' );
		await expect(
			card( page, 0 ).getByTestId( 'gift-message' )
		).toHaveText( '' );
	} );

	test( "the next page's seed fills the fields the shopper never wrote", async ( {
		page,
	} ) => {
		const scopes = [ { scopeName: 'seeded-later' } ];
		await goToPanel( page, panelUrl( HOODIE.path, { scopes } ) );
		await markDocument( page );
		await write( page, 0, 'set-quantity', '3' );

		await navigateClientSide(
			page,
			panelUrl( HOODIE.path, {
				scopes,
				seeds: {
					'seeded-later': {
						draftCartItem: {
							id: HOODIE.id,
							quantity: 9,
							variation: BLUE_HOODIE_WITH_LOGO.selection,
						},
					},
				},
			} )
		);

		await expect( card( page, 0 ).getByTestId( 'selection' ) ).toHaveText(
			JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection )
		);
		await expect( card( page, 0 ).getByTestId( 'quantity' ) ).toHaveText(
			'3'
		);
		expect( await isSameDocument( page ) ).toBe( true );
	} );

	for ( const { title, clear, productId } of [
		{
			title: 'written to none',
			clear: ( page: Page ) =>
				card( page, 0 ).getByTestId( 'clear-selection' ).click(),
			productId: HOODIE.id,
		},
		{
			title: 'dropped by writing another product',
			clear: ( page: Page ) =>
				write( page, 0, 'set-product', String( BEANIE.id ) ),
			productId: BEANIE.id,
		},
	] ) {
		test( `a selection ${ title } stays cleared when the next page seeds one`, async ( {
			page,
		} ) => {
			const seeds = {
				cleared: {
					draftCartItem: {
						id: HOODIE.id,
						variation: BLUE_HOODIE_WITH_LOGO.selection,
					},
				},
			};
			await goToPanel(
				page,
				panelUrl( HOODIE.path, {
					scopes: [ { scopeName: 'cleared' } ],
					seeds,
				} )
			);
			await markDocument( page );
			await expect(
				card( page, 0 ).getByTestId( 'variation-id' )
			).toHaveText( String( BLUE_HOODIE_WITH_LOGO.id ) );

			await clear( page );
			await expect(
				card( page, 0 ).getByTestId( 'selection' )
			).toHaveText( 'null' );

			await navigateClientSide(
				page,
				panelUrl( BEANIE.path, {
					scopes: [
						{ scopeName: 'cleared' },
						{ productId: HOODIE.id, scopeName: 'cleared' },
					],
					seeds,
				} )
			);

			// The second card is on the next page only.
			await expect( card( page, 1 ) ).toBeVisible();
			for ( const index of [ 0, 1 ] ) {
				await expect(
					card( page, index ).getByTestId( 'selection' )
				).toHaveText( 'null' );
				await expect(
					card( page, index ).getByTestId( 'variation-id' )
				).toHaveText( '' );
			}
			await expect( card( page, 1 ).getByTestId( 'found' ) ).toHaveText(
				JSON.stringify( {
					productId,
					variation: null,
					variationId: null,
					quantity: 1,
				} )
			);
			expect( await isSameDocument( page ) ).toBe( true );
		} );
	}

	test( 'state.template follows client-side navigation', async ( {
		page,
	} ) => {
		const scopes = [ { scopeName: 'template' } ];
		await goToPanel( page, panelUrl( HOODIE.path, { scopes } ) );
		await markDocument( page );
		await expect( page.getByTestId( 'template-product-id' ) ).toHaveText(
			String( HOODIE.id )
		);

		await navigateClientSide( page, panelUrl( BEANIE.path, { scopes } ) );

		await expect( page.getByTestId( 'template-product-id' ) ).toHaveText(
			String( BEANIE.id )
		);
		await expect(
			card( page, 0 ).getByTestId( 'product-name' )
		).toHaveText( BEANIE.name );

		await navigateClientSide( page, '/shop/' );

		await expect( page.getByTestId( 'template-product-id' ) ).toHaveText(
			''
		);
		expect( await isSameDocument( page ) ).toBe( true );
	} );

	test( 'adding a draft posts its id, quantity and variation and keeps the record', async ( {
		page,
	} ) => {
		await goToPanel(
			page,
			panelUrl( HOODIE.path, { scopes: [ { scopeName: 'draft' } ] } )
		);
		await write(
			page,
			0,
			'set-selection',
			JSON.stringify( BLUE_HOODIE_WITH_LOGO.selection )
		);
		await write( page, 0, 'set-quantity', '2' );
		await write( page, 0, 'set-gift-message', 'Happy birthday!' );
		const record = JSON.stringify( {
			draftCartItem: {
				id: HOODIE.id,
				variation: BLUE_HOODIE_WITH_LOGO.selection,
				quantity: 2,
				'wc-gift-demo/message': 'Happy birthday!',
			},
		} );
		await expect( card( page, 0 ).getByTestId( 'record' ) ).toHaveText(
			record
		);

		const batchRequest = page.waitForRequest( ( request ) =>
			( request.postData() ?? '' ).includes( 'cart/add-item' )
		);
		await card( page, 0 ).getByTestId( 'add-draft' ).click();

		const posted = ( await batchRequest )
			.postDataJSON()
			.requests.map( ( request: { body: unknown } ) => request.body );
		expect( posted ).toEqual( [
			{
				id: HOODIE.id,
				quantity: 2,
				variation: BLUE_HOODIE_WITH_LOGO.selection,
			},
		] );
		await expect(
			card( page, 0 ).getByTestId( 'cart-quantity' )
		).toHaveText( '2' );
		await expect( card( page, 0 ).getByTestId( 'record' ) ).toHaveText(
			record
		);
	} );
} );
