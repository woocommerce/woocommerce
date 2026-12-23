/**
 * External dependencies
 */
import { getContext, getServerState } from '@wordpress/interactivity';
import type { CartItem } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import type {
	DraftCartItem,
	ProductScope,
	ProductScopeDeclaration,
	ProductScopesState,
} from '../product-scopes';
import type { ProductDataState } from '../products';
import type { SelectedAttributes } from '../types';
import type { getInCartQuantity as GetInCartQuantity } from '../../../../blocks/product-elements-blocks/button/utils';
import fixture from '../../../../../../../../tests/e2e/test-plugins/blocks/product-scopes.json';

const mockStates: Record< string, Record< string, unknown > > = {};
// The current page's server state, by namespace, as `getServerState()` reads it.
const mockServerStates: Record< string, Record< string, unknown > > = {};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getContext: jest.fn(),
		getServerState: jest.fn(
			( namespace: string ) => mockServerStates[ namespace ] ?? {}
		),
		// Each namespace gets one state object, and every `store()` call for it
		// merges its `state` descriptors (getters included) onto that object, as
		// the library does when several modules contribute to the same store.
		store: jest.fn( ( namespace: string, definition ) => {
			mockStates[ namespace ] ??= {};
			if ( definition?.state ) {
				Object.defineProperties(
					mockStates[ namespace ],
					Object.getOwnPropertyDescriptors( definition.state )
				);
			}
			return { state: mockStates[ namespace ] };
		} ),
	} ),
	{ virtual: true }
);

type State = ProductScopesState &
	ProductDataState & { cart: { items: CartItem[] } };

const blueM: SelectedAttributes[] = [
	{ attribute: 'Color', value: 'blue' },
	{ attribute: 'Size', value: 'm' },
];
const blueS: SelectedAttributes[] = [
	{ attribute: 'Color', value: 'blue' },
	{ attribute: 'Size', value: 's' },
];
const red: SelectedAttributes[] = [ { attribute: 'Color', value: 'red' } ];
// The attribute's label differs from its slug, `pa_tamano`.
const pequeno: SelectedAttributes[] = [
	{ attribute: 'Tamaño', value: 'pequeno' },
];

const lines = fixture.cartItems as unknown as CartItem[];
const lineByKey = ( key: string ) =>
	lines.find( ( line ) => line.key === key ) as CartItem;

let state: State;
let getInCartQuantity: typeof GetInCartQuantity;

/**
 * Loads a fresh `woocommerce` store with the fixture's product data and the
 * given cart lines.
 *
 * @param items The cart lines.
 */
function loadStore( items: CartItem[] = lines ) {
	Object.keys( mockStates ).forEach( ( key ) => delete mockStates[ key ] );
	Object.keys( mockServerStates ).forEach(
		( key ) => delete mockServerStates[ key ]
	);
	jest.isolateModules( () => {
		require( '../products' );
		require( '../product-scopes' );
		// The Product Button's count, reading the same product data.
		( {
			getInCartQuantity,
		} = require( '../../../../blocks/product-elements-blocks/button/utils' ) );
	} );
	Object.assign( mockStates[ 'woocommerce/products' ], {
		products: JSON.parse( JSON.stringify( fixture.products ) ),
		productVariations: JSON.parse(
			JSON.stringify( fixture.productVariations )
		),
	} );
	state = mockStates.woocommerce as unknown as State;
	state.cart = { items: JSON.parse( JSON.stringify( items ) ) };
}

/**
 * Makes the current page publish `template` in its server state, as
 * `wp_interactivity_state( 'woocommerce', array( 'template' => … ) )` does.
 *
 * @param template The page's template.
 */
function publishTemplate( template: Record< string, unknown > ) {
	mockServerStates.woocommerce = { template };
}

/**
 * Makes the element being rendered declare `productScope`.
 *
 * @param productScope The declaration, or `undefined` for none.
 * @return The element's `woocommerce` context.
 */
function declare(
	productScope?: Partial< ProductScopeDeclaration > | null
): Record< string, unknown > {
	const context = productScope === undefined ? {} : { productScope };
	jest.mocked( getContext ).mockReturnValue( context );
	return context;
}

const scope = (
	productId: number | null,
	variation: SelectedAttributes[] | null = null,
	scopeName: string | null = null,
	cartItemKey: string | null = null
): ProductScopeDeclaration => ( {
	productId,
	variation,
	scopeName,
	cartItemKey,
} );

/**
 * Returns the draft of a scope that is not a cart row.
 *
 * @param productScope The scope.
 * @return Its draft.
 */
const draftOf = ( productScope: ProductScope ) =>
	productScope.draftCartItem as DraftCartItem;

const sumQuantities = ( items: { quantity: number }[] ) =>
	items.reduce( ( sum, { quantity } ) => sum + quantity, 0 );

describe( 'woocommerce store – product scopes', () => {
	beforeEach( () => loadStore() );

	describe( 'use case 1: Single Product block, variable', () => {
		it( 'resolves the catalog half from the selection and keeps the line prices on the cart half', () => {
			loadStore( [ lineByKey( 'tshirt-blue-m' ) ] );
			declare( scope( 22, blueM, 'single-product-22' ) );

			const { product, baseProduct, productVariation, cartItem } =
				state.productScope;

			expect( baseProduct?.id ).toBe( 22 );
			expect( productVariation?.id ).toBe( 101 );
			expect( product ).toBe( productVariation );
			expect( product?.prices.price ).toBe( '2000' );
			expect( ( cartItem as CartItem ).prices.price ).toBe( '1800' );
		} );

		it( 'writes the selection and quantity to the record only, and reads the declaration again once the record is deleted', () => {
			const context = declare( scope( 22, blueM, 'single-product-22' ) );

			state.productScope.variation = blueS;
			draftOf( state.productScope ).quantity = 2;

			expect( state.productScopes[ 'single-product-22' ] ).toEqual( {
				draftCartItem: { id: 22, variation: blueS, quantity: 2 },
			} );
			expect( state.productScope.productVariation?.id ).toBe( 104 );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 22,
				variation: blueS,
				quantity: 2,
			} );
			expect( context ).toEqual( {
				productScope: scope( 22, blueM, 'single-product-22' ),
			} );

			delete state.productScopes[ 'single-product-22' ];

			expect( state.productScope.variation ).toEqual( blueM );
			expect( draftOf( state.productScope ).quantity ).toBe( 1 );
		} );

		it( 'keeps its own copy of an assigned selection', () => {
			declare( scope( 22, blueM, 'single-product-22' ) );
			const selection = blueS.map( ( entry ) => ( { ...entry } ) );

			state.productScope.variation = selection;
			selection[ 0 ].value = 'red';

			expect( state.productScopes[ 'single-product-22' ] ).toEqual( {
				draftCartItem: { id: 22, variation: blueS },
			} );
		} );
	} );

	describe( 'use case 2: product page through the template, plus a sticky bar', () => {
		beforeEach( () => {
			publishTemplate( {
				productId: 22,
				variation: blueM,
				scopeName: 't-shirt-page',
			} );
		} );

		it.each( [
			[ 'declare nothing', undefined ],
			[
				'declare the template name',
				scope( null, null, 't-shirt-page' ),
			],
		] )(
			'shares one record between a form and a bar that %s',
			( _, declaration ) => {
				declare( declaration );
				expect( state.productScope.scopeName ).toBe( 't-shirt-page' );
				expect( state.productScope.product?.id ).toBe( 101 );

				// The form picks a size.
				state.productScope.variation = blueS;
				// The bar sets a quantity.
				declare( declaration );
				draftOf( state.productScope ).quantity = 3;

				declare( declaration );
				expect( state.productScope.draftCartItem ).toEqual( {
					id: 22,
					variation: blueS,
					quantity: 3,
				} );
				expect( state.template.variation ).toEqual( blueM );
			}
		);

		it( 'reads the template of the page it is on after client-side navigation', () => {
			declare();
			draftOf( state.productScope ).quantity = 2;

			// The router brings the Hoodie page's server state.
			publishTemplate( {
				productId: 23,
				variation: null,
				scopeName: 'hoodie-page',
			} );
			declare();
			expect( state.productScope.scopeName ).toBe( 'hoodie-page' );
			expect( state.productScope.product?.name ).toBe( 'Hoodie' );
			expect( draftOf( state.productScope ).quantity ).toBe( 1 );
			expect( state.productScopes[ 't-shirt-page' ] ).toBeDefined();
		} );
	} );

	it( "does not read the page's server state, which is copied on each read, for a scope that declares its product", () => {
		jest.mocked( getServerState ).mockClear();
		declare( scope( 22, blueM, 'single-product-22' ) );

		expect( state.productScope.product?.id ).toBe( 101 );
		expect( getServerState ).not.toHaveBeenCalled();
	} );

	describe( 'use case 3: grouped product', () => {
		const rows = {
			logoBeanie: scope( 24, red, 'logo-collection/24' ),
			logoCap: scope( 25, null, 'logo-collection/25' ),
			winterBeanie: scope( 24, red, 'winter-set/24' ),
		};

		it( 'gives each row its own record and lets the group read only its rows by their declarations', () => {
			declare( rows.logoBeanie );
			draftOf( state.productScope ).quantity = 2;
			declare( rows.logoCap );
			draftOf( state.productScope ).quantity = 1;
			declare( rows.winterBeanie );
			draftOf( state.productScope ).quantity = 5;

			const logoDrafts = [ rows.logoBeanie, rows.logoCap ].map(
				( row ) => state.findProductScope( row ).draftCartItem
			);

			expect( logoDrafts ).toEqual( [
				{ id: 24, variation: red, quantity: 2 },
				{ id: 25, variation: null, quantity: 1 },
			] );
			expect(
				state.findProductScope( rows.logoBeanie ).productVariation?.id
			).toBe( 121 );
		} );

		it( 'finds an unnamed ref only when one record matches its product', () => {
			declare( rows.logoCap );
			draftOf( state.productScope ).quantity = 3;
			declare( rows.logoBeanie );
			draftOf( state.productScope ).quantity = 2;
			declare( rows.winterBeanie );
			draftOf( state.productScope ).quantity = 5;

			expect(
				draftOf( state.findProductScope( { productId: 25 } ) ).quantity
			).toBe( 3 );
			expect(
				draftOf( state.findProductScope( { productId: 24 } ) ).quantity
			).toBe( 1 );
			expect(
				draftOf(
					state.findProductScope( { productId: 24, variation: red } )
				).quantity
			).toBe( 1 );
		} );

		it( 'finds a record with no written selection only for an unnamed ref that gives none', () => {
			declare( scope( 22, blueM, 'single-product-22' ) );
			draftOf( state.productScope ).quantity = 3;

			expect(
				draftOf( state.findProductScope( { productId: 22 } ) ).quantity
			).toBe( 3 );
			expect(
				draftOf(
					state.findProductScope( {
						productId: 22,
						variation: blueM,
					} )
				).quantity
			).toBe( 1 );
		} );

		it( 'writes a named ref to its record and refuses writes to an unnamed one', () => {
			draftOf( state.findProductScope( rows.logoCap ) ).quantity = 2;

			expect( state.productScopes[ 'logo-collection/25' ] ).toEqual( {
				draftCartItem: { id: 25, quantity: 2 },
			} );
			expect( () => {
				draftOf(
					state.findProductScope( { productId: 25 } )
				).quantity = 1;
			} ).toThrow( Error );
		} );
	} );

	describe( 'use case 4: Product Collection tiles', () => {
		it( 'shows the product for a tile without a selector and the selected variation for a tile with one', () => {
			declare( scope( 22, null, 'collection/22' ) );
			expect( state.productScope.product?.id ).toBe( 22 );
			expect( state.productScope.productVariation ).toBeNull();

			declare( scope( 22, blueM, 'collection/22-selector' ) );
			expect( state.productScope.product?.id ).toBe( 101 );
		} );

		it( 'keeps a tile draft by name while other tiles are rendered', () => {
			declare( scope( 22, blueM, 'collection/22-selector' ) );
			draftOf( state.productScope ).quantity = 4;

			declare( scope( 25, null, 'collection/25' ) );
			expect( draftOf( state.productScope ).quantity ).toBe( 1 );

			declare( scope( 22, blueM, 'collection/22-selector' ) );
			expect( draftOf( state.productScope ).quantity ).toBe( 4 );
		} );
	} );

	describe( 'a tile and the form with a preselection nested in it, under one name', () => {
		const tile = scope( 22, null, 'collection/22' );
		const form = scope( 22, blueM, 'collection/22' );
		const read = ( declaration: ProductScopeDeclaration ) => {
			declare( declaration );
			return state.productScope.draftCartItem;
		};

		it( 'keeps the preselection after a quantity is set in the tile, and shares the selection once one is written', () => {
			declare( tile );
			draftOf( state.productScope ).quantity = 3;

			expect( state.productScopes[ 'collection/22' ] ).toEqual( {
				draftCartItem: { id: 22, quantity: 3 },
			} );
			expect( read( form ) ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 3,
			} );
			expect( read( tile )?.variation ).toBeNull();

			declare( form );
			state.productScope.variation = blueS;

			expect( read( form )?.variation ).toEqual( blueS );
			expect( read( tile )?.variation ).toEqual( blueS );
		} );
	} );

	it.each( [
		[ 'a scope declares', scope( 22, blueS, 'shared' ) ],
		[ 'the template gives', undefined ],
	] )(
		'does not apply the selection %s to a record of another product',
		( _, declaration ) => {
			publishTemplate( {
				productId: 22,
				variation: blueS,
				scopeName: 'shared',
			} );
			state.productScopes.shared = {
				draftCartItem: { id: 23, quantity: 2 },
			};

			declare( declaration );

			expect( state.productScope.productId ).toBe( 23 );
			expect( state.productScope.variation ).toBeNull();
			expect( state.productScope.productVariation ).toBeNull();
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 23,
				variation: null,
				quantity: 2,
			} );
		}
	);

	describe( 'a scope object held in a variable', () => {
		const members = ( {
			productId,
			variation,
			draftCartItem,
		}: ProductScope ) => ( {
			productId,
			variation,
			draftCartItem,
		} );

		it( 'agrees with its own writes through productId, variation or the draft', () => {
			declare( scope( 22, blueM, 'held' ) );
			const held = state.productScope;

			draftOf( held ).quantity = 2;
			expect( members( held ) ).toEqual( {
				productId: 22,
				variation: blueM,
				draftCartItem: { id: 22, variation: blueM, quantity: 2 },
			} );

			held.variation = blueS;
			expect( members( held ) ).toEqual( {
				productId: 22,
				variation: blueS,
				draftCartItem: { id: 22, variation: blueS, quantity: 2 },
			} );

			held.productId = 23;
			expect( members( held ) ).toEqual( {
				productId: 23,
				variation: null,
				draftCartItem: { id: 23, variation: null, quantity: 2 },
			} );

			draftOf( held ).variation = red;
			expect( members( held ) ).toEqual( {
				productId: 23,
				variation: red,
				draftCartItem: { id: 23, variation: red, quantity: 2 },
			} );

			draftOf( held ).gift_message = 'Happy birthday';
			delete state.productScopes.held;
			draftOf( held ).quantity = 4;
			expect( members( held ) ).toEqual( {
				productId: 22,
				variation: blueM,
				draftCartItem: { id: 22, variation: blueM, quantity: 4 },
			} );

			draftOf( held ).gift_message = 'Happy birthday';
			delete draftOf( state.productScope ).gift_message;
			draftOf( held ).quantity = 5;
			expect( held.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 5,
			} );
		} );
	} );

	describe( 'use case 5: "in cart" stepper and badge on a tile', () => {
		it( 'has no cart item and every counted line for a product in the cart twice', () => {
			declare( scope( 22, blueM ) );

			expect( state.productScope.cartItem ).toBeNull();
			expect(
				state.productScope.cartItems.map( ( { key } ) => key )
			).toEqual( [ 'tshirt-blue-m', 'tshirt-blue-m-gift' ] );
		} );

		it( 'leaves a bundle child line out, so the standalone line is the cart item', () => {
			declare( scope( 24, red ) );

			expect( state.productScope.cartItem?.key ).toBe( 'beanie-red' );
			expect(
				state.productScope.cartItems.map( ( { key } ) => key )
			).toEqual( [ 'beanie-red' ] );
		} );

		it( 'reads the line with the declared key when a product scope declares one', () => {
			declare( scope( 22, blueM, null, 'tshirt-blue-m-gift' ) );

			expect( state.productScope.cartItem?.key ).toBe(
				'tshirt-blue-m-gift'
			);
			expect( state.productScope.isCartRow ).toBe( false );
		} );

		it.each( [
			[
				'a variation',
				22,
				blueM,
				{ id: 101, selectedAttributes: blueM },
			],
			[
				'a one-attribute variation',
				24,
				red,
				{ id: 121, selectedAttributes: red },
			],
			[ 'a simple product', 25, null, { id: 25 } ],
			[ 'a variable product with no selection', 22, null, { id: 22 } ],
		] )(
			'sums cartItems to the Product Button count for %s',
			( _, productId, variation, target ) => {
				declare( scope( productId, variation ) );

				expect( sumQuantities( state.productScope.cartItems ) ).toBe(
					getInCartQuantity( state.cart.items, target )
				);
			}
		);
	} );

	it( 'resolves the variation and lines of a selection that names a label unlike the slug, as a cart row gives it', () => {
		declare( scope( null, null, null, 'mug-pequeno' ) );
		const { productId, variation } = state.productScope;

		declare( scope( productId, variation ) );

		expect( variation ).toEqual( pequeno );
		expect( state.productScope.product?.id ).toBe( 131 );
		expect( state.productScope.cartItem?.key ).toBe( 'mug-pequeno' );
	} );

	describe( 'use case 6: nested scopes with shared attributes', () => {
		it( 'reads only the nested declaration, never the enclosing selection', () => {
			declare( scope( 23, null, 'look/23' ) );

			expect( state.productScope.productId ).toBe( 23 );
			expect( state.productScope.variation ).toBeNull();
			expect( state.productScope.productVariation ).toBeNull();
		} );

		it( 'matches no variation for a shorter selection, and the variation of a product with fewer attributes', () => {
			declare( scope( 23, red, 'look/23' ) );
			expect( state.productScope.productVariation ).toBeNull();
			expect( state.productScope.product?.prices.price ).toBe( '4000' );

			declare( scope( 24, red, 'look/24' ) );
			expect( state.productScope.product?.id ).toBe( 121 );
		} );
	} );

	describe( "use case 7: a third party's client-rendered list", () => {
		it( 'writes a row to its own record, which stays when the list narrows', () => {
			const results = [
				scope( 22, null, 'search/22' ),
				scope( 24, null, 'search/24' ),
			];

			declare( results[ 0 ] );
			state.productScope.variation = blueM;
			draftOf( state.productScope ).quantity = 2;

			declare( results[ 1 ] );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 24,
				variation: null,
				quantity: 1,
			} );

			declare( results[ 0 ] );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 2,
			} );
		} );
	} );

	describe( 'use case 8: Mini-Cart rows as scopes', () => {
		beforeEach( () => {
			publishTemplate( {
				productId: 22,
				variation: blueS,
				scopeName: 't-shirt-page',
			} );
		} );

		it( 'lists one cart row declaration per keyed line, in cart order', () => {
			state.cart.items.unshift( {
				id: 25,
				quantity: 1,
			} as unknown as CartItem );

			expect( state.cartItemScopes ).toEqual(
				lines.map( ( { key } ) => scope( null, null, null, key ) )
			);
		} );

		it( 'resolves each row from its own line, never from the template', () => {
			const rows = state.cartItemScopes.map( ( declaration ) => {
				declare( declaration );
				const { productId, variation, product, cartItem, scopeName } =
					state.productScope;
				return {
					key: cartItem?.key,
					productId,
					variation,
					product: product?.id ?? null,
					scopeName,
				};
			} );

			expect( rows ).toEqual( [
				{
					key: 'tshirt-blue-m',
					productId: 22,
					variation: blueM,
					product: 101,
					scopeName: null,
				},
				{
					key: 'tshirt-blue-m-gift',
					productId: 22,
					variation: blueM,
					product: 101,
					scopeName: null,
				},
				{
					key: 'cap',
					productId: 25,
					variation: null,
					product: 25,
					scopeName: null,
				},
				{
					key: 'beanie-red',
					productId: 24,
					variation: red,
					product: 121,
					scopeName: null,
				},
				{
					key: 'bundle',
					productId: 40,
					variation: null,
					product: null,
					scopeName: null,
				},
				{
					key: 'beanie-red-child',
					productId: 24,
					variation: red,
					product: 121,
					scopeName: null,
				},
				{
					key: 'mug-pequeno',
					productId: 26,
					variation: pequeno,
					product: 131,
					scopeName: null,
				},
			] );
		} );

		it( 'binds the line on the cart half and tells a row from a tile', () => {
			declare( scope( null, null, null, 'cap' ) );
			expect( state.productScope.isCartRow ).toBe( true );
			expect( state.productScope.cartItems ).toEqual( [
				lineByKey( 'cap' ),
			] );
			expect(
				( state.productScope.cartItem as CartItem ).quantity_limits
					.maximum
			).toBe( 3 );

			declare( scope( 25 ) );
			expect( state.productScope.isCartRow ).toBe( false );
		} );

		it( 'resolves nothing for a key that names no line', () => {
			declare( scope( null, null, null, 'removed' ) );

			expect( state.productScope ).toMatchObject( {
				productId: null,
				variation: null,
				product: null,
				baseProduct: null,
				productVariation: null,
				cartItem: null,
				cartItems: [],
				draftCartItem: null,
				isCartRow: true,
			} );
		} );

		it( 'finds the product of a variation line through the listing product when the variation is not loaded', () => {
			mockStates[ 'woocommerce/products' ].productVariations = {};
			declare( scope( null, null, null, 'beanie-red' ) );

			expect( state.productScope.productId ).toBe( 24 );
			expect( state.productScope.variation ).toEqual( red );
			expect( state.productScope.product?.id ).toBe( 24 );
		} );

		it( 'has no draft in a row and refuses every write', () => {
			declare( scope( null, null, null, 'cap' ) );

			expect( state.productScope.draftCartItem ).toBeNull();
			expect( () => {
				state.productScope.productId = 22;
			} ).toThrow( Error );
			expect( () => {
				// @ts-expect-error A row has no draft to write.
				state.productScope.draftCartItem.quantity = 2;
			} ).toThrow( TypeError );
			expect( state.productScopes ).toEqual( {} );
		} );
	} );

	describe( 'use case 9: product switcher', () => {
		it( 'keeps a draft per declared product while the form switches between them', () => {
			declare( scope( 22, blueM, 'switcher/22' ) );
			draftOf( state.productScope ).quantity = 2;

			declare( scope( 23, null, 'switcher/23' ) );
			state.productScope.variation = red;

			declare( scope( 22, blueM, 'switcher/22' ) );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 2,
			} );

			declare( scope( 23, null, 'switcher/23' ) );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 23,
				variation: red,
				quantity: 1,
			} );
		} );
	} );

	describe( 'use case 10: unchanged from the original proposal', () => {
		it( 'keeps two variations of one product apart under two names', () => {
			declare( scope( 22, blueM, 'variation-a' ) );
			draftOf( state.productScope ).quantity = 2;
			const a = state.productScope;

			declare(
				scope(
					22,
					[
						{ attribute: 'Color', value: 'green' },
						{ attribute: 'Size', value: 'm' },
					],
					'variation-b'
				)
			);
			const b = state.productScope;

			expect( [ a.product?.id, draftOf( a ).quantity ] ).toEqual( [
				101, 2,
			] );
			expect( [ b.product?.id, draftOf( b ).quantity ] ).toEqual( [
				102, 1,
			] );
		} );

		it( 'keeps a draft per bundle slot', () => {
			declare( scope( 24, red, 'bundle/slot-1' ) );
			state.productScope.variation = [
				{ attribute: 'Color', value: 'blue' },
			];
			declare( scope( 24, red, 'bundle/slot-2' ) );

			expect( state.productScope.product?.id ).toBe( 121 );
			declare( scope( 24, red, 'bundle/slot-1' ) );
			expect( state.productScope.product?.id ).toBe( 122 );
		} );

		it( 'keeps a gift message as an extension prop of the draft', () => {
			declare( scope( 22, blueM, 'gift' ) );
			draftOf( state.productScope ).gift_message = 'Happy birthday';

			expect( state.productScope.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 1,
				gift_message: 'Happy birthday',
			} );
		} );

		it( 'removes a gift message and returns the quantity to 1 when they are deleted from the draft', () => {
			declare( scope( 22, blueM, 'gift' ) );
			const draft = draftOf( state.productScope );
			draft.gift_message = 'Happy birthday';
			draft.quantity = 2;

			delete draft.gift_message;
			delete ( draft as Partial< typeof draft > ).quantity;

			const expected = { id: 22, variation: blueM, quantity: 1 };
			expect( draft ).toEqual( expected );
			expect( state.productScope.draftCartItem ).toEqual( expected );
			expect( () => {
				delete ( draft as Partial< typeof draft > ).id;
			} ).toThrow( Error );
		} );

		it( 'drops the selection and keeps the quantity when a product selector writes another product', () => {
			declare( scope( 22, blueM, 'selector' ) );
			const draft = draftOf( state.productScope );
			draft.quantity = 2;

			draft.id = 23;

			const expected = { id: 23, variation: null, quantity: 2 };
			expect( draft ).toEqual( expected );
			expect( state.productScope.draftCartItem ).toEqual( expected );
		} );

		it( 'keeps reading the record when the declaration under the same name changes (navigation sync)', () => {
			declare( scope( 22, blueM, 'synced' ) );
			state.productScope.variation = blueS;

			declare( scope( 23, null, 'synced' ) );

			expect( state.productScope.productId ).toBe( 22 );
			expect( state.productScope.variation ).toEqual( blueS );
		} );
	} );

	describe( 'read-only unnamed scopes', () => {
		it.each( [
			[ 'productId', () => ( state.productScope.productId = 23 ) ],
			[ 'variation', () => ( state.productScope.variation = blueS ) ],
			[
				'draftCartItem.quantity',
				() => ( draftOf( state.productScope ).quantity = 2 ),
			],
		] )( 'throws on a %s write and creates no record', ( _, write ) => {
			declare( scope( 22, blueM ) );

			expect( write ).toThrow( Error );
			expect( state.productScopes ).toEqual( {} );
			expect( state.productScope.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 1,
			} );
		} );
	} );
} );
