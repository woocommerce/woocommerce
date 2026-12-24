/**
 * Internal dependencies
 */
import { replayChanges } from '../index';
import { getLineKey } from '../line-key';
import type {
	CartChange,
	Kind,
	ProductData,
	ProductInput,
	Replayed,
	ServerCart,
} from '../types';
import {
	LINE_VALUES,
	cases,
	getLineValueName,
	getPermissions,
	getRecorded,
	getTargets,
	haveSameInputs,
	readLineValue,
} from './helpers/parity';
import { countInCart } from './helpers/product-button';
import type { ProductsStoreData } from './helpers/product-button';

const mockProductsStoreData: ProductsStoreData = {
	current: { products: {}, productVariations: {} },
};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: () => ( {
			state: {
				get products() {
					return mockProductsStoreData.current.products;
				},
				get productVariations() {
					return mockProductsStoreData.current.productVariations;
				},
			},
		} ),
	} ),
	{ virtual: true }
);

jest.mock( '@woocommerce/stores/woocommerce/products', () => ( {} ) );

// Each replay runs over every prefix of the case's changes, so each change is
// compared with the server's answer to it, batch parts included. The case
// describes the statuses after all of them in `expect`, and after fewer in
// `prefixes`, by the number of changes.
const replays = cases.flatMap( ( parityCase ) =>
	( parityCase.replays ?? [] ).flatMap( ( replay, index ) =>
		parityCase.changes.map(
			( _change, last ) =>
				[
					`${ parityCase.id } #${ index + 1 }, ${ last + 1 } of ${
						parityCase.changes.length
					} changes`,
					parityCase,
					replay,
					last + 1,
				] as const
		)
	)
);

describe( 'replayChanges', () => {
	it.each( replays )(
		'%s: each value is the server answer after the changes it went through, with the expected status',
		( _name, parityCase, replay, count ) => {
			const recorded = getRecorded( parityCase );
			const changes = recorded.changes
				.slice( 0, count )
				.map( ( { change } ) => change );
			const expected =
				count === recorded.changes.length
					? replay.expect
					: ( replay.prefixes?.[ count ] ?? {} );
			const result = replayChanges(
				recorded.cart,
				recorded.products,
				changes,
				getPermissions( replay.permissions, recorded )
			);
			// The server carts after 0, 1, 2… changes, in every recorded case
			// that gives the logic the same inputs.
			const sequences = cases
				.map( getRecorded )
				.filter( ( other ) =>
					haveSameInputs( recorded, other, 0, changes.length )
				)
				.map( ( other ) => [
					other.cart,
					...other.changes
						.slice( 0, count )
						.map( ( { cart } ) => cart ),
				] );

			const values: [
				string,
				Replayed< unknown >,
				( cart: ServerCart ) => unknown,
			][] = [
				[
					'items',
					result.items,
					( cart ) => cart.items.map( ( item ) => item.key ),
				],
				[
					'items_count',
					result.items_count,
					( cart ) => cart.items_count,
				],
				...Object.values( recorded.refs.lines ).flatMap( ( key ) =>
					LINE_VALUES.map(
						( value ) =>
							[
								getLineValueName( recorded, key, value ),
								result[ value ][ key ],
								( cart: ServerCart ) =>
									readLineValue( cart, key, value ),
							] as [
								string,
								Replayed< unknown >,
								( cart: ServerCart ) => unknown,
							]
					)
				),
				...Object.entries( getTargets( parityCase, recorded ) ).map(
					( [ name, target ] ) =>
						[
							name,
							result.quantityInCart( target ),
							( cart: ServerCart ) =>
								countInCart(
									mockProductsStoreData,
									cart,
									recorded.products,
									target
								),
						] as [
							string,
							Replayed< unknown >,
							( cart: ServerCart ) => unknown,
						]
				),
			];

			// A batch case states every value after every part, so each part's
			// prediction is checked on its own.
			const isBatchCase = parityCase.changes.some(
				( { batch } ) => batch
			);
			expect(
				values
					.map( ( [ name ] ) => name )
					.filter( ( name ) => isBatchCase && ! ( name in expected ) )
			).toEqual( [] );

			for ( const sequence of sequences ) {
				expect(
					Object.fromEntries(
						values.map( ( [ name, replayed ] ) => [
							name,
							replayed,
						] )
					)
				).toEqual(
					Object.fromEntries(
						values.map( ( [ name, replayed, readServer ] ) => {
							const [ status, after ] = (
								expected[ name ] ?? replayed.status
							).split( '@' );
							const serverValues = sequence.map( readServer );
							// A confirmed value is the server's before and after
							// the changes, an optimistic one after them, and a
							// stale one after the changes it went through. A
							// stale value the case doesn't describe must be one
							// the server returned along the way.
							const value =
								status !== 'stale' ||
								after !== undefined ||
								! serverValues.some(
									( serverValue ) =>
										JSON.stringify( serverValue ) ===
										JSON.stringify( replayed.value )
								)
									? serverValues[
											status === 'stale'
												? Number( after )
												: changes.length
										]
									: replayed.value;
							return [
								name,
								{
									value:
										status === 'confirmed' &&
										JSON.stringify( value ) !==
											JSON.stringify( serverValues[ 0 ] )
											? 'a value the changes changed'
											: value,
									status,
								},
							];
						} )
					)
				);
			}
		}
	);
} );

describe( "replayChanges with an add whose line the logic can't establish", () => {
	const getCaseRecording = ( caseId: string ) =>
		getRecorded(
			cases.find(
				( { id } ) => id === caseId
			) as ( typeof cases )[ number ]
		);
	const withoutProduct = (
		recorded: ReturnType< typeof getRecorded >,
		ref: string
	): ProductData => ( {
		...recorded.products,
		products: Object.fromEntries(
			Object.entries( recorded.products.products ).filter(
				( [ id ] ) => Number( id ) !== recorded.refs.products[ ref ]
			)
		),
	} );

	const recorded = getCaseRecording(
		'quantity-in-cart-as-product-button-counts'
	);
	const plainLine = recorded.refs.lines[ 'plain-line' ];

	it.each( [
		[ 'with', recorded.products ],
		[ 'without', withoutProduct( recorded, 'tshirt' ) ],
	] )(
		"stops a value at an add that may grow a line whose own list doesn't allow it, %s the parent product data",
		( _name, products ) => {
			// The add grows `red-large-line`, and its list allows nothing.
			const changes: CartChange[] = [
				recorded.changes[ 1 ].change,
				{ kind: 'update', input: { key: plainLine, quantity: 6 } },
			];
			const result = replayChanges(
				recorded.changes[ 0 ].cart,
				products,
				changes,
				getPermissions(
					{ properties: 'all', lines: { '@red-large-line': {} } },
					recorded
				)
			);

			expect( result.quantities[ plainLine ] ).toEqual( {
				value: 5,
				status: 'stale',
			} );
		}
	);

	it( "doesn't stop a value at an add that can grow no line, without the parent product data", () => {
		// The cart holds only the polo, so the add can only create a line.
		const withoutTarget = getCaseRecording(
			'add-any-variation-with-empty-value'
		);
		const poloLine = withoutTarget.refs.lines[ 'polo-line' ];
		const kinds: Kind[] = [ 'add_new', 'update' ];
		const changes: CartChange[] = [
			withoutTarget.changes[ 0 ].change,
			{ kind: 'update', input: { key: poloLine, quantity: 2 } },
		];
		const result = replayChanges(
			withoutTarget.cart,
			withoutProduct( withoutTarget, 'tote' ),
			changes,
			getPermissions(
				{ properties: { 'items.*.quantity': kinds } },
				withoutTarget
			)
		);

		expect( result.quantities[ poloLine ] ).toEqual( {
			value: 2,
			status: 'optimistic',
		} );
	} );
} );

describe( 'replayChanges after an add whose acceptance is open', () => {
	const allKinds: Kind[] = [ 'add_new', 'add_existing', 'update', 'remove' ];
	const allowAll = {
		properties: {
			items: allKinds,
			'items.*.quantity': allKinds,
			'items.*.parent_item_key': allKinds,
			items_count: allKinds,
		},
	};
	const getProduct = (
		id: number,
		maximum: number,
		overrides: Partial< ProductInput > = {}
	): ProductInput => ( {
		id,
		parent: 0,
		type: 'simple',
		is_purchasable: true,
		is_in_stock: true,
		sold_individually: false,
		is_password_protected: false,
		add_to_cart: { minimum: 1, maximum, multiple_of: 1 },
		attributes: [],
		variations: [],
		...overrides,
	} );

	// Variation 2 (Size: large) is listed before the "any" variation 3, which
	// has 5 left in stock. The product data doesn't show whether variation 2
	// is available, which decides whether an add of 3 as large is rejected.
	const products: ProductData = {
		products: {
			1: getProduct( 1, 9999, {
				type: 'variable',
				attributes: [
					{
						name: 'Size',
						taxonomy: null,
						has_variations: true,
						terms: [
							{ name: 'large', slug: 'large' },
							{ name: 'small', slug: 'small' },
						],
					},
				],
				variations: [
					{ id: 2, attributes: [ { name: 'Size', value: 'large' } ] },
					{ id: 3, attributes: [ { name: 'Size', value: null } ] },
				],
			} ),
		},
		productVariations: {
			2: getProduct( 2, 9999, { type: 'variation', parent: 1 } ),
			3: getProduct( 3, 5, { type: 'variation', parent: 1 } ),
		},
	};
	const smallKey = getLineKey( 1, 3, [ [ 'attribute_size', 'small' ] ] );
	const largeKey = getLineKey( 1, 3, [ [ 'attribute_size', 'large' ] ] );
	const cart: ServerCart = {
		items: [
			{
				key: smallKey,
				parent_item_key: null,
				id: 3,
				type: 'variation',
				quantity: 2,
				quantity_limits: {
					minimum: 1,
					maximum: 5,
					multiple_of: 1,
					editable: true,
				},
				sold_individually: false,
				variation: [ { attribute: 'Size', value: 'small' } ],
			},
		],
		items_count: 2,
	};
	const getAdd = ( value: string, quantity: number ): CartChange => ( {
		kind: 'add',
		input: { id: 3, quantity, variation: [ { attribute: 'Size', value } ] },
	} );

	it.each( [
		[
			'an add whose stock check counts the line it may create',
			[ getAdd( 'large', 2 ), getAdd( 'small', 1 ) ],
		],
		[
			// Accepted, the large line is 3 and the add of small is rejected
			// (2 + 3 + 1 > 5). Rejected, the update gets 409 and the add of
			// small takes its line to 3.
			'an update posted to the key of the line it may create, and an add sharing its stock',
			[
				getAdd( 'large', 2 ),
				{ kind: 'update', input: { key: largeKey, quantity: 3 } },
				getAdd( 'small', 1 ),
			],
		],
		[
			'a removal posted to the key of the line it may create',
			[
				getAdd( 'large', 2 ),
				{ kind: 'remove', input: { key: largeKey } },
			],
		],
	] as [ string, CartChange[] ][] )(
		"doesn't predict what depends on whether that line exists, through %s",
		( _name, changes ) => {
			const result = replayChanges( cart, products, changes, allowAll );

			expect( result.items_count ).toEqual( {
				value: 2,
				status: 'stale',
			} );
			expect( result.quantityInCart( { id: 3 } ) ).toEqual( {
				value: 2,
				status: 'stale',
			} );
			expect( result.quantities[ smallKey ] ).toEqual(
				changes.length === 2 && changes[ 1 ].kind === 'remove'
					? { value: 2, status: 'confirmed' }
					: { value: 2, status: 'stale' }
			);
		}
	);

	it( 'predicts a later add whose stock check counts no line the open add touches', () => {
		// Variation 4 (Size: small) has 8 left of its own stock, so the
		// line of variation 3 the open add may create doesn't share it.
		const smallVariationKey = getLineKey( 1, 4, [
			[ 'attribute_size', 'small' ],
		] );
		const withOwnStock: ProductData = {
			products: {
				1: {
					...products.products[ 1 ],
					variations: [
						...products.products[ 1 ].variations,
						{
							id: 4,
							attributes: [ { name: 'Size', value: 'small' } ],
						},
					],
				},
			},
			productVariations: {
				...products.productVariations,
				4: getProduct( 4, 8, { type: 'variation', parent: 1 } ),
			},
		};
		const before: ServerCart = {
			items: [
				{
					...cart.items[ 0 ],
					key: smallVariationKey,
					id: 4,
					quantity_limits: {
						...cart.items[ 0 ].quantity_limits,
						maximum: 8,
					},
				},
			],
			items_count: 2,
		};

		const result = replayChanges(
			before,
			withOwnStock,
			[
				getAdd( 'large', 2 ),
				{
					kind: 'add',
					input: {
						id: 4,
						quantity: 1,
						variation: [ { attribute: 'Size', value: 'small' } ],
					},
				},
			],
			allowAll
		);

		expect( result.quantities[ smallVariationKey ] ).toEqual( {
			value: 3,
			status: 'optimistic',
		} );
		expect( result.items_count ).toEqual( { value: 2, status: 'stale' } );
	} );

	it( 'keeps the list of lines known through open adds that can only grow a line', () => {
		// Each add of the password-protected product grows its line or is
		// rejected, and the server's list for an add that creates a line
		// doesn't allow the list of lines.
		const protectedProducts: ProductData = {
			products: {
				5: getProduct( 5, 9999, { is_password_protected: true } ),
				6: getProduct( 6, 9999 ),
			},
			productVariations: {},
		};
		const protectedKey = getLineKey( 5, 0, [] );
		const otherKey = getLineKey( 6, 0, [] );
		const getLine = ( key: string, id: number ) => ( {
			...cart.items[ 0 ],
			key,
			id,
			type: 'simple',
			quantity: 1,
			variation: [],
		} );
		const addProtected: CartChange = {
			kind: 'add',
			input: { id: 5, quantity: 1 },
		};

		const result = replayChanges(
			{
				items: [ getLine( protectedKey, 5 ), getLine( otherKey, 6 ) ],
				items_count: 2,
			},
			protectedProducts,
			[
				addProtected,
				addProtected,
				{ kind: 'remove', input: { key: otherKey } },
			],
			{
				properties: {
					...allowAll.properties,
					items: [ 'add_existing', 'update', 'remove' ],
				},
			}
		);

		expect( result.items ).toEqual( {
			value: [ protectedKey ],
			status: 'optimistic',
		} );
		expect( result.quantities[ protectedKey ] ).toEqual( {
			value: 1,
			status: 'stale',
		} );
	} );
} );
