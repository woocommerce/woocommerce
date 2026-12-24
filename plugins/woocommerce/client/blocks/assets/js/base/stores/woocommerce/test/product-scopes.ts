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
import type { SelectedAttributes, Selection } from '../types';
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
	variation: Selection | null = null,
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

		it( 'writes a named ref to its record', () => {
			draftOf( state.findProductScope( rows.logoCap ) ).quantity = 2;

			expect( state.productScopes[ 'logo-collection/25' ] ).toEqual( {
				draftCartItem: { id: 25, quantity: 2 },
			} );
		} );
	} );

	it( 'resolves the product, variation and lines of a ref with no name, which reads no record and is read-only', () => {
		state.productScopes[ 'single-product-22' ] = {
			draftCartItem: { id: 22, quantity: 3 },
		};

		const product = state.findProductScope( { productId: 22 } );
		const variation = state.findProductScope( {
			productId: 22,
			variation: blueM,
		} );

		expect( draftOf( product ).quantity ).toBe( 1 );
		expect( variation.productVariation?.id ).toBe( 101 );
		expect( variation.cartItems.map( ( { key } ) => key ) ).toEqual( [
			'tshirt-blue-m',
			'tshirt-blue-m-gift',
		] );
		expect( draftOf( variation ).quantity ).toBe( 1 );
		expect( () => {
			draftOf( variation ).quantity = 2;
		} ).toThrow( Error );
		expect( state.productScopes ).toEqual( {
			'single-product-22': { draftCartItem: { id: 22, quantity: 3 } },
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

	it.each( [
		[ 'an element', () => state.productScope ],
		[
			'findProductScope',
			( ref: ProductScopeDeclaration ) => state.findProductScope( ref ),
		],
	] )(
		'reads an id given as text as its number for %s, with and without a record',
		( _, read ) => {
			const ref = scope( '22' as unknown as number, blueM, 'typed' );
			declare( ref );

			expect( read( ref ).productId ).toBe( 22 );
			expect( read( ref ).draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 1,
			} );

			state.productScopes.typed = {
				draftCartItem: { id: 22, quantity: 2 },
			};

			expect( read( ref ).productId ).toBe( 22 );
			expect( read( ref ).product?.name ).toBe( 'T-shirt - Blue, M' );
			expect( draftOf( read( ref ) ).quantity ).toBe( 2 );
		}
	);

	it.each( [
		[
			'productId',
			( target: ProductScope, id: number ) => ( target.productId = id ),
		],
		[
			"the draft's id",
			( target: ProductScope, id: number ) =>
				( draftOf( target ).id = id ),
		],
	] )(
		'stores an id written as text to %s as its number, which keeps the selection of the product the scope has',
		( _, write ) => {
			declare( scope( 22, blueM, 'typed' ) );

			write( state.productScope, '22' as unknown as number );

			expect( state.productScopes.typed ).toEqual( {
				draftCartItem: { id: 22 },
			} );
			expect( state.productScope.product?.name ).toBe(
				'T-shirt - Blue, M'
			);

			write( state.productScope, '25' as unknown as number );

			expect( state.productScopes.typed ).toEqual( {
				draftCartItem: { id: 25, variation: null },
			} );
		}
	);

	describe( 'a scope with no product', () => {
		const noProduct = {
			productId: null,
			variation: null,
			baseProduct: null,
			productVariation: null,
			product: null,
			cartItem: null,
			cartItems: [],
		};
		const surfaces: ProductScopeDeclaration[] = [
			scope( 22, blueM, 'chooser' ),
			scope( 22, blueM, 'chooser', 'tshirt-blue-m-gift' ),
			scope( null, null, 'chooser' ),
		];

		beforeEach( () => {
			publishTemplate( {
				productId: 22,
				variation: blueM,
				scopeName: 'template',
			} );
		} );

		const writes: ( ( target: ProductScope, value: number ) => void )[] = [
			( target, value ) => ( target.productId = value ),
			( target, value ) => ( draftOf( target ).id = value ),
		];

		it.each( [
			[ 'null', null ],
			[ 'an empty text', '' ],
			[ 'the text of 0', '0' ],
			[ 'a text that is not a number', 'Choose a product' ],
			[ '0', 0 ],
			[ 'a value that is neither a text nor a number', true ],
		] )(
			'gives every scope of the name no product, selection or cart line after a block writes %s as the product',
			( _, value ) => {
				for ( const surface of surfaces ) {
					for ( const write of writes ) {
						state.productScopes = {};
						write(
							state.findProductScope( surface ),
							value as unknown as number
						);

						expect(
							state.productScopes.chooser.draftCartItem.id
						).toBeNull();
						for ( const other of surfaces ) {
							const read = state.findProductScope( other );
							expect( read ).toMatchObject( noProduct );
							expect( read.draftCartItem ).toEqual( {
								id: null,
								variation: null,
								quantity: 1,
							} );
						}
					}
				}
			}
		);

		it.each( [ surfaces[ 0 ], surfaces[ 2 ] ] )(
			'returns to its product and selection when the record is deleted, and to the product alone when its id is written',
			( declaration ) => {
				const chooser = state.findProductScope( declaration );

				chooser.productId = null;
				chooser.productId = 22;
				expect( chooser.product?.name ).toBe( 'T-shirt' );
				expect( chooser.variation ).toBeNull();

				chooser.productId = null;
				delete state.productScopes.chooser;
				expect( chooser.product?.name ).toBe( 'T-shirt - Blue, M' );
			}
		);

		it( 'reads a seeded null product as none, and a seeded quantity alone as the declared product and selection', () => {
			state.productScopes = {
				empty: {
					draftCartItem: { id: null, variation: blueM, quantity: 3 },
				},
				typed: { draftCartItem: { quantity: 3 } },
			};

			const empty = state.findProductScope( scope( 22, blueM, 'empty' ) );
			const typed = state.findProductScope( scope( 22, blueM, 'typed' ) );

			expect( empty ).toMatchObject( noProduct );
			expect( draftOf( empty ).quantity ).toBe( 3 );
			expect( typed.product?.name ).toBe( 'T-shirt - Blue, M' );
			expect( typed.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 3,
			} );
		} );

		it( 'records nothing about the product when a quantity is typed where there is none, until a scope that has one writes', () => {
			publishTemplate( {} );
			const productless = state.findProductScope(
				scope( null, null, 'chooser' )
			);
			const tshirt = state.findProductScope( surfaces[ 0 ] );

			draftOf( productless ).quantity = 2;

			expect( state.productScopes.chooser ).toEqual( {
				draftCartItem: { quantity: 2 },
			} );
			expect( productless.productId ).toBeNull();
			expect( tshirt.product?.name ).toBe( 'T-shirt - Blue, M' );

			draftOf( tshirt ).quantity = 3;

			expect( state.productScopes.chooser ).toEqual( {
				draftCartItem: { id: 22, quantity: 3 },
			} );
			expect( productless.productId ).toBe( 22 );
		} );
	} );

	it.each( [
		[ 'declared', scope( 22, blueM, 'picker' ), null ],
		[ 'template', scope( null, null, 'picker' ), null ],
		[ 'written', scope( 22, null, 'picker' ), blueM ],
	] )(
		'changes no scope and no record when the list read from a %s selection is changed in place',
		( _, declaration, written ) => {
			publishTemplate( {
				productId: 22,
				variation: blueM,
				scopeName: 'template',
			} );
			declare( declaration );
			const picker = state.productScope;
			if ( written ) {
				picker.variation = written;
			}
			const records = JSON.parse( JSON.stringify( state.productScopes ) );

			for ( const read of [
				picker.variation,
				draftOf( picker ).variation,
			] ) {
				( read as SelectedAttributes[] )[ 1 ].value = 's';
				( read as SelectedAttributes[] ).pop();
			}

			for ( const other of [ picker, state.productScope ] ) {
				expect( other.variation ).toEqual( blueM );
				expect( draftOf( other ).variation ).toEqual( blueM );
				expect( other.product?.name ).toBe( 'T-shirt - Blue, M' );
			}
			expect( state.productScopes ).toEqual( records );
		}
	);

	describe( 'a selection that is not a list of entries', () => {
		const [ blue, m ] = blueM;
		// As PHP prints them, each with Blue under the key that reads first.
		const unorderedSelections = [
			`{"2":${ JSON.stringify( m ) },"0":${ JSON.stringify( blue ) }}`,
			`{"size":${ JSON.stringify( m ) },"3":${ JSON.stringify( blue ) }}`,
			`{"-1":${ JSON.stringify( m ) },"3":${ JSON.stringify( blue ) }}`,
		];
		// Gives a selection of a product from one place, and returns the scope
		// that reads it.
		const places: [
			string,
			( selection: unknown, productId?: number ) => ProductScope,
		][] = [
			[
				'an element declares',
				( selection, productId = 22 ) => {
					declare(
						scope( productId, selection as typeof blueM, 'odd' )
					);
					return state.productScope;
				},
			],
			[
				'a findProductScope ref gives',
				( selection, productId = 22 ) =>
					state.findProductScope(
						scope( productId, selection as typeof blueM, 'odd' )
					),
			],
			[
				'the template gives',
				( selection, productId = 22 ) => {
					publishTemplate( {
						productId,
						variation: selection,
						scopeName: 'odd',
					} );
					declare();
					return state.productScope;
				},
			],
			[
				'the server seeds in a record',
				( selection, productId = 22 ) => {
					state.productScopes.odd = {
						draftCartItem: {
							id: productId,
							variation: selection as typeof blueM,
						},
					};
					declare( scope( productId, null, 'odd' ) );
					return state.productScope;
				},
			],
			[
				'a block writes',
				( selection, productId = 22 ) => {
					declare( scope( productId, null, 'odd' ) );
					state.productScope.variation = selection as typeof blueM;
					return state.productScope;
				},
			],
		];

		it.each( places )(
			'reads the entries of an object with a gap in its keys, or of a list with an empty entry, that %s',
			( _, give ) => {
				for ( const selection of [
					{ 0: blue, 2: m },
					[ blue, null, m ],
				] ) {
					const given = give( selection );

					expect( given.variation ).toEqual( blueM );
					expect( given.product?.name ).toBe( 'T-shirt - Blue, M' );
					expect( given.cartItems.map( ( { key } ) => key ) ).toEqual(
						[ 'tshirt-blue-m', 'tshirt-blue-m-gift' ]
					);

					draftOf( given ).quantity = 2;
					expect( given.draftCartItem ).toEqual( {
						id: 22,
						variation: blueM,
						quantity: 2,
					} );
				}
			}
		);

		it.each( places )(
			'reads no selection in a text that %s',
			( _, give ) => {
				const given = give( 'blue' );

				expect( given.variation ).toBeNull();
				expect( given.product?.name ).toBe( 'T-shirt' );
			}
		);

		it.each( places )(
			'reads the entries under whole-number keys first, by key, then the others as printed, of an object that %s',
			( _, give ) => {
				for ( const selection of unorderedSelections ) {
					const given = give( JSON.parse( selection ) );

					expect( given.variation ).toEqual( blueM );
					expect( given.product?.name ).toBe( 'T-shirt - Blue, M' );
				}
			}
		);

		it.each( places )(
			'reads a value given as a number as its text in a selection that %s',
			( _, give ) => {
				for ( const [ color, name, keys ] of [
					// Accepts any size, and is in the cart in size 8.
					[ 'black', 'Socks - Black', [ 'socks-black-8' ] ],
					// Names size 8.
					[ 'white', 'Socks - White, 8', [] ],
				] as const ) {
					const given = give(
						[
							{ attribute: 'Color', value: color },
							{ attribute: 'Size', value: 8 },
						],
						27
					);

					expect( draftOf( given ).variation ).toEqual( [
						{ attribute: 'Color', value: color },
						{ attribute: 'Size', value: '8' },
					] );
					expect( given.product?.name ).toBe( name );
					expect( given.cartItems.map( ( { key } ) => key ) ).toEqual(
						keys
					);
				}
			}
		);

		it.each( places )(
			'reads no value in one that is neither a text nor a number, in a selection that %s',
			( _, give ) => {
				for ( const value of [ true, [ '8' ], { slug: '8' } ] ) {
					const given = give(
						[
							{ attribute: 'Color', value: 'black' },
							{ attribute: 'Size', value },
						],
						27
					);

					expect( given.variation?.[ 1 ].value ).toBeNull();
					expect( given.product?.name ).toBe( 'Socks' );
					expect( given.cartItems ).toEqual( [] );
				}
			}
		);
	} );

	it( 'counts no line for a selection that has no value for one of two attributes with the same name', () => {
		declare(
			scope( 28, [
				{ attribute: 'Size', value: '8' },
				{ attribute: 'Size', value: null as unknown as string },
			] )
		);

		expect( state.productScope.product?.id ).toBe( 151 );
		expect( state.productScope.cartItems ).toEqual( [] );
		expect( state.productScope.cartItem ).toBeNull();
	} );

	it( 'counts the line whose value is empty where the selection has no value', () => {
		const line = lineByKey( 'skates-8-9' );
		// As "Order again" leaves an attribute the order has no value for.
		loadStore( [
			{
				...line,
				variation: [
					line.variation[ 0 ],
					{ ...line.variation[ 1 ], value: '' },
				],
			},
		] );
		declare(
			scope( 28, [
				{ attribute: 'Size', value: '8' },
				{ attribute: 'Size', value: null as unknown as string },
			] )
		);

		expect( state.productScope.cartItems ).toHaveLength( 1 );
		expect( state.productScope.cartItem?.key ).toBe( 'skates-8-9' );
	} );

	describe( 'a scope kept in a variable', () => {
		const members = ( {
			productId,
			variation,
			draftCartItem,
			product,
			productVariation,
			cartItem,
			cartItems,
		}: ProductScope ) => ( {
			productId,
			variation,
			draftCartItem,
			product: product?.id,
			productVariation: productVariation?.id,
			cartItem: cartItem?.key,
			cartItems: cartItems.map( ( { key } ) => key ),
		} );

		it( 'follows its own writes through productId, variation or the draft', () => {
			declare( scope( 22, blueM, 'kept' ) );
			const kept = state.productScope;

			draftOf( kept ).quantity = 2;
			expect( members( kept ) ).toEqual( {
				productId: 22,
				variation: blueM,
				draftCartItem: { id: 22, variation: blueM, quantity: 2 },
				product: 101,
				productVariation: 101,
				cartItem: undefined,
				cartItems: [ 'tshirt-blue-m', 'tshirt-blue-m-gift' ],
			} );

			kept.variation = blueS;
			expect( members( kept ) ).toEqual( {
				productId: 22,
				variation: blueS,
				draftCartItem: { id: 22, variation: blueS, quantity: 2 },
				product: 104,
				productVariation: 104,
				cartItem: undefined,
				cartItems: [],
			} );

			kept.productId = 24;
			expect( members( kept ) ).toEqual( {
				productId: 24,
				variation: null,
				draftCartItem: { id: 24, variation: null, quantity: 2 },
				product: 24,
				productVariation: undefined,
				cartItem: undefined,
				cartItems: [],
			} );

			draftOf( kept ).variation = red;
			expect( members( kept ) ).toEqual( {
				productId: 24,
				variation: red,
				draftCartItem: { id: 24, variation: red, quantity: 2 },
				product: 121,
				productVariation: 121,
				cartItem: 'beanie-red',
				cartItems: [ 'beanie-red' ],
			} );
		} );

		it( 'loses what its record loses, with no write in between, and a later write brings nothing back', () => {
			declare( scope( 22, blueM, 'kept' ) );
			const kept = state.productScope;
			const draft = draftOf( kept );
			draft.quantity = 4;
			draft.gift_message = 'Happy birthday';

			delete draftOf( state.productScope ).gift_message;
			expect( draft ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 4,
			} );
			expect( 'gift_message' in draft ).toBe( false );

			draft.gift_message = 'Happy birthday';
			delete state.productScopes.kept;
			const declared = { id: 22, variation: blueM, quantity: 1 };
			expect( kept.draftCartItem ).toEqual( declared );
			expect( draft ).toEqual( declared );
			expect( { ...draft } ).toEqual( declared );
			expect( JSON.parse( JSON.stringify( draft ) ) ).toEqual( declared );

			draft.quantity = 5;
			expect( draft ).toEqual( { ...declared, quantity: 5 } );
		} );

		it( "follows another scope's writes and the cart", () => {
			loadStore( [] );
			declare( scope( 22, null, 'kept' ) );
			const kept = state.productScope;

			state.productScope.variation = blueM;
			draftOf( state.productScope ).quantity = 5;
			state.cart.items.push( { ...lineByKey( 'tshirt-blue-m' ) } );

			expect( members( kept ) ).toEqual( {
				productId: 22,
				variation: blueM,
				draftCartItem: { id: 22, variation: blueM, quantity: 5 },
				product: 101,
				productVariation: 101,
				cartItem: 'tshirt-blue-m',
				cartItems: [ 'tshirt-blue-m' ],
			} );

			state.cart.items[ 0 ].quantity = 7;
			expect( kept.cartItem?.quantity ).toBe( 7 );
		} );

		it( 'reads nothing in a cart row once its line leaves the cart', () => {
			declare( scope( null, null, null, 'cap' ) );
			const kept = state.productScope;
			expect( kept.product?.id ).toBe( 25 );

			state.cart.items = [];

			expect( kept ).toMatchObject( {
				productId: null,
				product: null,
				cartItem: null,
				cartItems: [],
				isCartRow: true,
			} );
		} );

		it( 'stays the scope it was when its element declares another product or another selection', () => {
			const context = declare( scope( 22, [ ...blueM ], 'switcher/22' ) );
			const kept = state.productScope;

			(
				context.productScope as { variation: SelectedAttributes[] }
			 ).variation.pop();
			expect( kept.variation ).toEqual( blueM );

			context.productScope = scope( 23, null, 'switcher/23' );
			draftOf( kept ).quantity = 2;

			expect( kept.product?.id ).toBe( 101 );
			expect( state.productScope.product?.id ).toBe( 23 );
			expect( state.productScopes ).toEqual( {
				'switcher/22': { draftCartItem: { id: 22, quantity: 2 } },
			} );
		} );

		it( "stays the template's product of the page it was read on after client-side navigation", () => {
			publishTemplate( {
				productId: 22,
				variation: blueM,
				scopeName: 't-shirt-page',
			} );
			declare();
			const kept = state.productScope;

			publishTemplate( {
				productId: 23,
				variation: null,
				scopeName: 'hoodie-page',
			} );
			draftOf( kept ).quantity = 2;

			expect( kept.scopeName ).toBe( 't-shirt-page' );
			expect( kept.product?.id ).toBe( 101 );
			expect( kept.draftCartItem ).toEqual( {
				id: 22,
				variation: blueM,
				quantity: 2,
			} );
			expect( state.productScope.product?.id ).toBe( 23 );
			expect( Object.keys( state.productScopes ) ).toEqual( [
				't-shirt-page',
			] );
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
				{
					key: 'socks-black-8',
					productId: 27,
					variation: [
						{ attribute: 'Color', value: 'black' },
						{ attribute: 'Size', value: '8' },
					],
					product: 141,
					scopeName: null,
				},
				{
					key: 'skates-8-9',
					productId: 28,
					variation: [
						{ attribute: 'Size', value: '8' },
						{ attribute: 'Size', value: '9' },
					],
					product: 151,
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
