/**
 * Internal dependencies
 */
import { CANT_TELL, computeChange } from '../index';
import type { ServerCart } from '../types';
import {
	LINE_VALUES,
	cases,
	getLineValueName,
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

describe( 'computeChange', () => {
	describe.each(
		cases.map( ( parityCase ) => [ parityCase.id, parityCase ] )
	)( '%s', ( _id, parityCase ) => {
		const recorded = getRecorded( parityCase );

		it.each(
			recorded.changes.map( ( _step, index ) => [ index + 1, index ] )
		)(
			'returns the server answer to change %i, or CANT_TELL where the case expects it',
			( _number, index ) => {
				const { change } = recorded.changes[ index ];
				const before = index
					? recorded.changes[ index - 1 ].cart
					: recorded.cart;
				// Every recorded case that gives the logic the same inputs
				// is a server state they admit, so its answer must match.
				const answers = cases
					.map( getRecorded )
					.filter( ( other ) =>
						haveSameInputs( recorded, other, index, 1 )
					)
					.map( ( other ) => other.changes[ index ].cart );
				const result = computeChange(
					before,
					recorded.products,
					change
				);
				const { cantTell } = parityCase.changes[ index ];

				// The values of a line the case names are checked like any
				// value. Those of a line an earlier change created may be
				// CANT_TELL; otherwise they must be the server's.
				const values: [
					string,
					unknown,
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
					...before.items.flatMap( ( { key } ) =>
						LINE_VALUES.map(
							( value ) =>
								[
									getLineValueName( recorded, key, value ),
									result[ value ][ key ],
									( cart: ServerCart ) =>
										readLineValue( cart, key, value ),
								] as [
									string,
									unknown,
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
								unknown,
								( cart: ServerCart ) => unknown,
							]
					),
				];

				for ( const answer of answers ) {
					expect(
						Object.fromEntries(
							values.map( ( [ name, value ] ) => [ name, value ] )
						)
					).toEqual(
						Object.fromEntries(
							values.map( ( [ name, value, readServer ] ) => [
								name,
								cantTell.includes( name ) ||
								( name.startsWith( 'line ' ) &&
									value === CANT_TELL )
									? CANT_TELL
									: readServer( answer ),
							] )
						)
					);
				}
			}
		);
	} );
} );
