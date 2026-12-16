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
import type {
	CartChange,
	ComputedCart,
	ProductData,
	ServerCart,
} from './types';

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
	const [ , world ] = runChanges( cart, products, [ change ] ).worlds;
	return {
		items: getItems( world ),
		quantities: Object.fromEntries(
			cart.items.map( ( { key } ) => [ key, getQuantity( world, key ) ] )
		),
		parents: Object.fromEntries(
			cart.items.map( ( { key } ) => [ key, getParent( world, key ) ] )
		),
		items_count: getItemsCount( world ),
		quantityInCart: ( target ) =>
			getQuantityInCart( world, target, products ),
	};
}
