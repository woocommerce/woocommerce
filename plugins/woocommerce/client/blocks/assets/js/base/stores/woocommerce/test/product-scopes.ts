/**
 * External dependencies
 */
import type { CartItem, ProductResponseItem } from '@woocommerce/types';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';

/**
 * Internal dependencies
 */
import type { AddCartItemPayload, Store } from '../cart/types';
import type { ProductDataState } from '../products';
import type { ProductScopeRef, ProductScopesState } from '../product-scopes';

type State = Store[ 'state' ] & ProductDataState & ProductScopesState;

const mockStates: Record< string, Record< string, unknown > > = {};
const mockActions = {};
let mockContext: ProductScopeRef | undefined;
let mockServerState: Record< string, unknown > = {};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getConfig: jest.fn( () => ( {} ) ),
		getContext: jest.fn( () => mockContext ),
		getServerState: jest.fn( () => mockServerState ),
		// Each namespace gets one state object, and every `store()` call for it
		// merges its `state` descriptors (getters included) onto that object, as
		// the library does when several modules contribute to the same store.
		// Actions are merged too, and never run: the cart part calls one on load.
		store: jest.fn( ( namespace: string, definition ) => {
			mockStates[ namespace ] ??= {};
			if ( definition?.state ) {
				Object.defineProperties(
					mockStates[ namespace ],
					Object.getOwnPropertyDescriptors( definition.state )
				);
			}
			Object.assign( mockActions, definition?.actions );
			return { state: mockStates[ namespace ], actions: mockActions };
		} ),
	} ),
	{ virtual: true }
);

const HOODIE = 7;
const BLUE_HOODIE = 30;
const BEANIE = 10;
const CAP = 11;

const blue = [ { attribute: 'Color', value: 'blue' } ];
const blueWithLogo = [ ...blue, { attribute: 'Logo', value: 'yes' } ];

const hoodie = {
	id: HOODIE,
	name: 'Hoodie',
	type: 'variable',
	attributes: [
		{ name: 'Color', terms: [ { name: 'Blue', slug: 'blue' } ] },
		{ name: 'Logo', terms: [ { name: 'Yes', slug: 'yes' } ] },
	],
	variations: [
		{
			id: BLUE_HOODIE,
			attributes: [
				{ name: 'Color', value: 'blue' },
				{ name: 'Logo', value: 'yes' },
			],
		},
	],
} as unknown as ProductResponseItem;
const blueHoodie = {
	id: BLUE_HOODIE,
	name: 'Hoodie - Blue, Yes',
	type: 'variation',
	parent: HOODIE,
} as unknown as ProductResponseItem;
const beanie = {
	id: BEANIE,
	name: 'Beanie',
	type: 'simple',
} as unknown as ProductResponseItem;

const blueHoodieLine = {
	key: 'hoodie-line',
	id: BLUE_HOODIE,
	name: 'Hoodie',
	type: 'variation',
	quantity: 2,
	variation: [
		{ attribute: 'Color', value: 'Blue' },
		{ attribute: 'Logo', value: 'Yes' },
	],
} as unknown as CartItem;
const beanieLine = {
	key: 'beanie-line',
	id: BEANIE,
	name: 'Beanie',
	type: 'simple',
	quantity: 1,
} as unknown as CartItem;

describe( 'woocommerce store – product scopes', () => {
	let state: State;

	beforeAll( () => {
		require( '../index' );
		state = mockStates.woocommerce as State;
		const productsState = mockStates[
			'woocommerce/products'
		] as ProductsStore[ 'state' ];
		productsState.products = { [ HOODIE ]: hoodie, [ BEANIE ]: beanie };
		productsState.productVariations = { [ BLUE_HOODIE ]: blueHoodie };
	} );

	beforeEach( () => {
		state.productScopes = {};
		state.cart = { items: [] } as unknown as State[ 'cart' ];
		mockContext = undefined;
		mockServerState = {};
	} );

	describe( 'reading a scope', () => {
		it( 'resolves the declared product without creating a record', () => {
			mockContext = { productId: BEANIE, scopeName: 'form' };

			const scope = state.productScope;

			expect( scope.scopeName ).toBe( 'form' );
			expect( scope.productId ).toBe( BEANIE );
			expect( scope.variation ).toBeNull();
			expect( scope.baseProduct ).toBe( beanie );
			expect( scope.productVariation ).toBeNull();
			expect( scope.product ).toBe( beanie );
			expect( scope.cartItem ).toBeNull();
			expect( { ...scope.draftCartItem } ).toEqual( {
				id: BEANIE,
				variation: null,
				quantity: 1,
			} );
			expect( state.productScopes ).toEqual( {} );
		} );

		it( 'reads only what its context declares when it has no name', () => {
			state.cart.items = [ blueHoodieLine ];
			state.productScopes = {
				'wc:': {
					draftCartItem: {
						id: BEANIE,
						quantity: 4,
						'wc-gift-demo/message': 'Hi',
					},
				},
				form: { draftCartItem: { id: BEANIE, quantity: 5 } },
			};
			mockContext = { productId: HOODIE, variation: blueWithLogo };

			const scope = state.productScope;

			expect( scope.scopeName ).toBeNull();
			expect( scope.productId ).toBe( HOODIE );
			expect( scope.product ).toBe( blueHoodie );
			expect( scope.cartItem ).toBe( blueHoodieLine );
			expect( { ...scope.draftCartItem } ).toEqual( {
				id: HOODIE,
				variation: blueWithLogo,
				quantity: 1,
			} );
		} );

		it( 'reads and writes the record of the name it inherits', () => {
			state.productScopes = {
				outer: { draftCartItem: { id: BEANIE, quantity: 5 } },
			};
			// The runtime reads a prop the element's context lacks from the
			// enclosing one.
			mockContext = Object.create( { scopeName: 'outer' } );

			expect( state.productScope.scopeName ).toBe( 'outer' );
			expect( state.productScope.draftCartItem.quantity ).toBe( 5 );

			state.productScope.draftCartItem.quantity = 2;

			expect( state.productScopes.outer ).toEqual( {
				draftCartItem: { id: BEANIE, quantity: 2 },
			} );
		} );

		it( 'reads the record first, then the context, then the template', () => {
			mockServerState = {
				template: { productId: HOODIE, variation: blueWithLogo },
			};

			// No context at all: the template's product and selection.
			expect( state.productScope.productId ).toBe( HOODIE );
			expect( state.productScope.variation ).toEqual( blueWithLogo );
			expect( state.productScope.product ).toBe( blueHoodie );

			// A declared product wins, and the template's selection is not its.
			mockContext = { productId: BEANIE, scopeName: 'form' };
			expect( state.productScope.productId ).toBe( BEANIE );
			expect( state.productScope.variation ).toBeNull();

			// The record wins over the context, field by field.
			state.productScopes.form = {
				draftCartItem: { id: HOODIE, quantity: 3 },
			};
			mockContext.variation = blue;
			expect( state.productScope.productId ).toBe( HOODIE );
			expect( state.productScope.baseProduct ).toBe( hoodie );
			expect( state.productScope.variation ).toEqual( blue );
			expect( { ...state.productScope.draftCartItem } ).toEqual( {
				id: HOODIE,
				variation: blue,
				quantity: 3,
			} );

			state.productScopes.form.draftCartItem.variation = null;
			expect( state.productScope.variation ).toBeNull();
		} );

		it( 'reads a selection that is not a list as none', () => {
			mockContext = {
				productId: HOODIE,
				variation: 'blue',
			} as unknown as ProductScopeRef;

			expect( state.productScope.variation ).toBeNull();
			expect( state.productScope.product ).toBe( hoodie );
			expect( state.productScope.cartItem ).toBeNull();
		} );

		it( 'names no template product on a page that publishes none', () => {
			expect( state.template ).toEqual( {
				productId: null,
				variation: null,
			} );
			expect( state.productScope.productId ).toBeNull();
			expect( state.productScope.product ).toBeNull();
		} );

		it( 'follows a context that page code points at another record', () => {
			state.productScopes = {
				'switcher:7': { draftCartItem: { id: HOODIE, quantity: 2 } },
				'switcher:10': { draftCartItem: { id: BEANIE, quantity: 5 } },
			};
			mockContext = { productId: HOODIE, scopeName: 'switcher:7' };
			expect( state.productScope.draftCartItem.quantity ).toBe( 2 );

			mockContext.productId = BEANIE;
			mockContext.scopeName = 'switcher:10';

			expect( state.productScope.product ).toBe( beanie );
			expect( state.productScope.draftCartItem.quantity ).toBe( 5 );
			expect( state.productScopes[ 'switcher:7' ] ).toEqual( {
				draftCartItem: { id: HOODIE, quantity: 2 },
			} );
		} );
	} );

	describe( 'writing to a scope', () => {
		it( 'writes a selection to the record and the context, and resolves its variation', () => {
			mockContext = { productId: HOODIE, scopeName: 'form' };

			state.productScope.variation = blue;

			// An incomplete selection matches no variation.
			expect( state.productScope.productVariation ).toBeNull();
			expect( state.productScope.product ).toBe( hoodie );

			state.productScope.draftCartItem.variation = blueWithLogo;

			expect( state.productScope.productVariation ).toBe( blueHoodie );
			expect( state.productScope.product ).toBe( blueHoodie );
			expect( state.productScope.baseProduct ).toBe( hoodie );
			expect( state.productScopes.form ).toEqual( {
				draftCartItem: { id: HOODIE, variation: blueWithLogo },
			} );
			expect( mockContext.variation ).toEqual( blueWithLogo );
		} );

		it( 'writes a quantity and an extension prop to the record only', () => {
			mockContext = { productId: BEANIE, scopeName: 'form' };

			state.productScope.draftCartItem.quantity = 2;
			state.productScope.draftCartItem[ 'wc-gift-demo/message' ] = 'Hi';

			expect( state.productScopes.form ).toEqual( {
				draftCartItem: {
					id: BEANIE,
					quantity: 2,
					'wc-gift-demo/message': 'Hi',
				},
			} );
			expect( state.productScope.draftCartItem.quantity ).toBe( 2 );
			expect(
				state.productScope.draftCartItem[ 'wc-gift-demo/message' ]
			).toBe( 'Hi' );
			expect( mockContext ).toEqual( {
				productId: BEANIE,
				scopeName: 'form',
			} );
		} );

		it( 'removes a deleted prop from the record', () => {
			mockContext = { productId: BEANIE, scopeName: 'form' };
			state.productScope.draftCartItem.quantity = 2;
			state.productScope.draftCartItem[ 'wc-gift-demo/message' ] = 'Hi';

			delete state.productScope.draftCartItem[ 'wc-gift-demo/message' ];

			expect( state.productScopes.form ).toEqual( {
				draftCartItem: { id: BEANIE, quantity: 2 },
			} );
		} );

		it( 'drops the selection and keeps the rest when another product is written', () => {
			mockContext = { productId: HOODIE, scopeName: 'form' };
			state.productScope.variation = blueWithLogo;
			state.productScope.draftCartItem.quantity = 3;
			state.productScope.draftCartItem[ 'wc-gift-demo/message' ] = 'Hi';

			state.productScope.productId = BEANIE;

			expect( state.productScopes.form ).toEqual( {
				draftCartItem: {
					id: BEANIE,
					variation: null,
					quantity: 3,
					'wc-gift-demo/message': 'Hi',
				},
			} );
			expect( state.productScope.product ).toBe( beanie );
			expect( mockContext ).toEqual( {
				productId: BEANIE,
				variation: null,
				scopeName: 'form',
			} );
		} );

		it( 'reads the written identity and the defaults again once the record is deleted', () => {
			mockContext = { productId: BEANIE, scopeName: 'form' };
			state.productScope.productId = HOODIE;
			state.productScope.variation = blueWithLogo;
			state.productScope.draftCartItem.quantity = 3;
			state.productScope.draftCartItem[ 'wc-gift-demo/message' ] = 'Hi';

			delete state.productScopes.form;

			expect( state.productScope.productId ).toBe( HOODIE );
			expect( { ...state.productScope.draftCartItem } ).toEqual( {
				id: HOODIE,
				variation: blueWithLogo,
				quantity: 1,
			} );
			expect( state.productScopes ).toEqual( {} );
		} );

		it( 'leaves the product out of the record of a scope that has none yet', () => {
			mockContext = { scopeName: 'page' };

			state.productScope.draftCartItem.quantity = 2;

			expect( state.productScopes ).toEqual( {
				page: { draftCartItem: { quantity: 2 } },
			} );

			// The scope takes the product of the next page's template.
			mockServerState = { template: { productId: BEANIE } };

			expect( state.productScope.product ).toBe( beanie );
			expect( { ...state.productScope.draftCartItem } ).toEqual( {
				id: BEANIE,
				variation: null,
				quantity: 2,
			} );
		} );

		it( 'throws on every write through a scope that has no name', () => {
			const beanieContext = { productId: BEANIE };
			const hoodieContext = { productId: HOODIE };
			mockContext = beanieContext;
			const { draftCartItem } = state.productScope;

			const writes = [
				() => {
					state.productScope.productId = HOODIE;
				},
				() => {
					state.productScope.variation = blue;
				},
				() => {
					draftCartItem.quantity = 2;
				},
				() => {
					draftCartItem[ 'wc-gift-demo/message' ] = 'Hi';
				},
				() => {
					delete draftCartItem.quantity;
				},
			];
			writes.forEach( ( write ) => {
				expect( write ).toThrow( TypeError );
				expect( write ).toThrow( /scopeName/ );
			} );

			expect( state.productScopes ).toEqual( {} );
			expect( beanieContext ).toEqual( { productId: BEANIE } );
			expect( hoodieContext ).toEqual( { productId: HOODIE } );
			expect( { ...state.productScope.draftCartItem } ).toEqual( {
				id: BEANIE,
				variation: null,
				quantity: 1,
			} );
			mockContext = hoodieContext;
			expect( { ...state.productScope.draftCartItem } ).toEqual( {
				id: HOODIE,
				variation: null,
				quantity: 1,
			} );
		} );
	} );

	describe( 'findProductScope', () => {
		it( 'reads the record a scope with the same name wrote', () => {
			mockServerState = { template: { productId: HOODIE } };
			mockContext = { scopeName: 'page' };
			state.productScope.draftCartItem.quantity = 2;
			state.productScope.variation = blueWithLogo;

			const found = state.findProductScope( { scopeName: 'page' } );

			expect( found.scopeName ).toBe( 'page' );
			expect( found.productVariation ).toBe( blueHoodie );
			expect( { ...found.draftCartItem } ).toEqual( {
				id: HOODIE,
				variation: blueWithLogo,
				quantity: 2,
			} );
		} );

		it( 'takes a draft, for a ref without a name, only from the one record about its product', () => {
			state.cart.items = [ beanieLine ];
			state.productScopes = {
				'logo:10': { draftCartItem: { id: BEANIE, quantity: 2 } },
				'travel:10': { draftCartItem: { id: BEANIE, quantity: 4 } },
				'form:7': {
					draftCartItem: {
						id: HOODIE,
						variation: blueWithLogo,
						quantity: 5,
					},
				},
			};

			const ambiguous = state.findProductScope( { productId: BEANIE } );
			expect( ambiguous.scopeName ).toBeNull();
			expect( ambiguous.cartItem ).toBe( beanieLine );
			expect( { ...ambiguous.draftCartItem } ).toEqual( {
				id: BEANIE,
				variation: null,
				quantity: 1,
			} );

			delete state.productScopes[ 'travel:10' ];
			expect(
				state.findProductScope( { productId: BEANIE } ).draftCartItem
					.quantity
			).toBe( 2 );

			// A ref's selection must be the record's.
			expect(
				state.findProductScope( {
					productId: HOODIE,
					variation: blueWithLogo,
				} ).draftCartItem.quantity
			).toBe( 5 );
			expect(
				state.findProductScope( { productId: HOODIE, variation: blue } )
					.draftCartItem.quantity
			).toBe( 1 );
		} );

		it( 'reads no record for a ref that names neither a scope nor a product', () => {
			state.productScopes = {
				'wc:': { draftCartItem: { quantity: 4 } },
			};

			expect(
				state.findProductScope( { cartItemKey: 'beanie-line' } )
					.draftCartItem.quantity
			).toBe( 1 );
		} );

		it( 'returns a read-only scope', () => {
			const found = state.findProductScope( {
				productId: BEANIE,
				scopeName: 'form',
			} ) as State[ 'productScope' ];

			expect( () => {
				found.productId = HOODIE;
			} ).toThrow( TypeError );
			expect( () => {
				found.draftCartItem.quantity = 2;
			} ).toThrow( TypeError );
			expect( state.productScopes ).toEqual( {} );
		} );
	} );

	describe( 'cart line', () => {
		it( 'pairs a scope with its line by key, by variation, or by product id', () => {
			state.cart.items = [ blueHoodieLine, beanieLine ];

			// A variable product added through its parent's id, with slugs.
			expect(
				state.findProductScope( {
					productId: HOODIE,
					variation: blueWithLogo,
				} ).cartItem
			).toBe( blueHoodieLine );
			expect(
				state.findProductScope( { productId: HOODIE } ).cartItem
			).toBeNull();

			expect(
				state.findProductScope( { productId: BEANIE } ).cartItem
			).toBe( beanieLine );
			expect(
				state.findProductScope( {
					productId: CAP,
					cartItemKey: 'hoodie-line',
				} ).cartItem
			).toBe( blueHoodieLine );
			expect(
				state.findProductScope( { productId: CAP } ).cartItem
			).toBeNull();
		} );

		it( 'reads no line when the page loaded no cart', () => {
			delete ( state as Partial< State > ).cart;

			expect(
				state.findProductScope( { productId: BEANIE } ).cartItem
			).toBeNull();
		} );
	} );

	it( 'gives a draft whose props addCartItem accepts in a payload', () => {
		mockContext = { productId: BEANIE, scopeName: 'form' };
		state.productScope.draftCartItem.quantity = 2;

		const { id, quantity, variation } = state.productScope.draftCartItem;
		const payload: AddCartItemPayload | null =
			id === null ? null : { id, quantity, variation };

		expect( payload ).toEqual( {
			id: BEANIE,
			quantity: 2,
			variation: null,
		} );
	} );
} );
