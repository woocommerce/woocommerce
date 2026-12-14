/**
 * Internal dependencies
 */
import {
	getItems,
	getItemsCount,
	getParent,
	getQuantity,
	getQuantityInCart,
	runChanges,
} from './server-model';
import type { World } from './server-model';
import { CANT_TELL } from './types';
import type {
	CartChange,
	ComputedCart,
	Known,
	ProductData,
	ServerCart,
} from './types';

/**
 * Whether two values are the same, comparing lists of keys by their items.
 *
 * @param a A value.
 * @param b Another value.
 * @return Whether they are the same.
 */
const isSameValue = < T >( a: T, b: T ): boolean =>
	Array.isArray( a ) && Array.isArray( b )
		? a.length === b.length &&
			a.every( ( item, index ) => item === b[ index ] )
		: a === b;

/**
 * The value every reading gives, or `CANT_TELL` when they differ or one of
 * them can't tell.
 *
 * @param worlds The readings.
 * @param read   Reads the value in a reading.
 * @return The value.
 */
export const getAgreedValue = < T >(
	worlds: readonly World[],
	read: ( world: World ) => Known< T >
): Known< T > => {
	const values = worlds.map( read );
	const [ first ] = values;
	return values.every(
		( value ) => value !== CANT_TELL && isSameValue( value, first )
	)
		? first
		: CANT_TELL;
};

/**
 * Computes the cart after one change, as the server's default logic returns
 * it: the lines of the server cart it holds, their quantities, the line each
 * names as its parent, `items_count` and a product's quantity in the cart.
 * Each value is the server's, or `CANT_TELL` when the inputs don't establish
 * it. A line the change creates isn't returned, so the list of lines after it
 * is `CANT_TELL`.
 *
 * The inputs are only read, and nothing is sent to the server.
 *
 * @param cart     The server cart before the change.
 * @param products The product data of the products the change adds.
 * @param change   The change.
 * @return The cart after the change.
 */
export function computeChange(
	cart: ServerCart,
	products: ProductData,
	change: CartChange
): ComputedCart {
	const worlds = runChanges( cart, products, [ change ] ).map(
		( path ) => path.worlds[ 1 ]
	);
	return {
		items: getAgreedValue( worlds, getItems ),
		quantities: Object.fromEntries(
			cart.items.map( ( { key } ) => [
				key,
				getAgreedValue( worlds, ( world ) =>
					getQuantity( world, key )
				),
			] )
		),
		parents: Object.fromEntries(
			cart.items.map( ( { key } ) => [
				key,
				getAgreedValue( worlds, ( world ) => getParent( world, key ) ),
			] )
		),
		items_count: getAgreedValue( worlds, getItemsCount ),
		quantityInCart: ( target ) =>
			getAgreedValue( worlds, ( world ) =>
				getQuantityInCart( world, target, products )
			),
	};
}
