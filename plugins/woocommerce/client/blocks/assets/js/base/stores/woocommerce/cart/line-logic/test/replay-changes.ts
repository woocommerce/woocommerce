/**
 * Internal dependencies
 */
import { replayChanges } from '../index';
import type {
	CartChange,
	Kind,
	ProductData,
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
