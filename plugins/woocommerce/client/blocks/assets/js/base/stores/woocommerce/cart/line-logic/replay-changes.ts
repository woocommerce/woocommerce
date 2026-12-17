/**
 * Internal dependencies
 */
import { isAllowed, isQuantityInCartAllowed } from './permissions';
import {
	getItems,
	getItemsCount,
	getParent,
	getQuantity,
	getQuantityInCart,
	readsShownAttributes,
	runChanges,
} from './server-model';
import type { Path, Touch, World } from './server-model';
import { CANT_TELL } from './types';
import type {
	CartChange,
	Known,
	PermissionName,
	Permissions,
	ProductData,
	Replayed,
	ReplayedCart,
	ServerCart,
	Status,
} from './types';

/**
 * The first change the permissions don't allow for a value, or the number of
 * changes when they allow every one.
 *
 * @param path       The carts through the changes.
 * @param allowsWays Whether the permissions allow the value through a change,
 *                   given the ways the server may apply it.
 * @return The change's index.
 */
const getFirstDisallowed = (
	path: Path,
	allowsWays: ( ways: Touch[ 'ways' ] ) => boolean
): number => {
	const index = path.touches.findIndex(
		( touch ) => ! allowsWays( touch.ways )
	);
	return index === -1 ? path.touches.length : index;
};

/**
 * Follows a value through the changes. It stops at the first change the
 * permissions don't allow for it, whether the change touches it or not. A
 * change that touches it moves it when the model knows its value after the
 * change, and stops it otherwise. A value that stops keeps the value it had
 * and is stale.
 *
 * @param path            The carts through the changes.
 * @param read            Reads the value in a cart.
 * @param isTouched       Whether a change touches the value.
 * @param firstDisallowed The first change the permissions don't allow for it.
 * @return The value and its status.
 */
const follow = < T >(
	path: Path,
	read: ( world: World ) => Known< T >,
	isTouched: ( touch: Touch ) => boolean,
	firstDisallowed: number
): Replayed< T > => {
	let value = read( path.worlds[ 0 ] ) as T;
	let status: Status = 'confirmed';
	for ( let index = 0; index < path.touches.length; index++ ) {
		if ( index === firstDisallowed ) {
			return { value, status: 'stale' };
		}
		if ( ! isTouched( path.touches[ index ] ) ) {
			continue;
		}
		const next = read( path.worlds[ index + 1 ] );
		if ( next === CANT_TELL ) {
			return { value, status: 'stale' };
		}
		value = next;
		status = 'optimistic';
	}
	return { value, status };
};

/**
 * Replays the changes the server hasn't answered over the last server cart,
 * in the order the server processes them. A change the server rejects leaves
 * the cart as it was, and the later changes still apply.
 *
 * Each value is predicted only through the changes the permissions allow for
 * it. It stops at the first change they don't allow for it, whether or not
 * the server's default logic changes it with that change, or after which the
 * logic can't tell it, and keeps the value it had. A product's quantity in
 * the cart is allowed where the values it is counted from are; a selection's
 * also stops at any change while the cart holds, or may come to hold, a line
 * whose shown attributes it matches. A value the permissions don't allow for
 * a change is unknown to the later changes, so a later change that reads it
 * can't be told either. With no permissions, nothing is predicted.
 *
 * The inputs are only read, and nothing is sent to the server.
 *
 * @param cart        The last server cart.
 * @param products    The product data of the products the changes add.
 * @param changes     The pending changes, oldest first.
 * @param permissions What the server allows predicting, or `null`.
 * @return The cart after the changes, each value with its status.
 */
export function replayChanges(
	cart: ServerCart,
	products: ProductData,
	changes: readonly CartChange[],
	permissions: Permissions | null
): ReplayedCart {
	// With no permissions, every value stops at the first change, so the
	// model needs none.
	const path = runChanges(
		cart,
		products,
		changes,
		permissions ?? undefined
	);
	const getStop = ( name: PermissionName ) =>
		getFirstDisallowed( path, ( ways ) =>
			isAllowed( name, ways, permissions )
		);
	// The same for every line and product, so it is decided once.
	const quantityStop = getStop( 'items.*.quantity' );
	const parentStop = getStop( 'items.*.parent_item_key' );
	const quantityInCartStop = getFirstDisallowed( path, ( ways ) =>
		isQuantityInCartAllowed( ways, permissions )
	);
	return {
		items: follow(
			path,
			getItems,
			( touch ) => touch.items,
			getStop( 'items' )
		),
		quantities: Object.fromEntries(
			cart.items.map( ( { key } ) => [
				key,
				follow(
					path,
					( world ) => getQuantity( world, key ),
					( touch ) =>
						touch.quantities === 'all' ||
						touch.quantities.has( key ),
					quantityStop
				),
			] )
		),
		parents: Object.fromEntries(
			cart.items.map( ( { key } ) => [
				key,
				follow(
					path,
					( world ) => getParent( world, key ),
					( touch ) =>
						touch.parents === 'all' || touch.parents.has( key ),
					parentStop
				),
			] )
		),
		items_count: follow(
			path,
			getItemsCount,
			() => true,
			getStop( 'items_count' )
		),
		quantityInCart: ( target ) => {
			// A selection's count also reads how the server shows a line's
			// attributes, which every answer shows again and no permission
			// names, so it stops at the first change with such a line before
			// or after it.
			const shownStop = path.touches.findIndex( ( _touch, at ) =>
				[ path.worlds[ at ], path.worlds[ at + 1 ] ].some( ( world ) =>
					readsShownAttributes( world, target, products )
				)
			);
			return follow(
				path,
				( world ) => getQuantityInCart( world, target, products ),
				( touch ) => touch.quantityInCart( target ),
				shownStop === -1
					? quantityInCartStop
					: Math.min( quantityInCartStop, shownStop )
			);
		},
	};
}
