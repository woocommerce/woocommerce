/**
 * Internal dependencies
 */
import type {
	Kind,
	PermissionList,
	PermissionName,
	Permissions,
} from './types';

/** A way the server may apply a change, as the permission lists see it. */
export type ChangeWay = {
	readonly kind: Kind;
	/** The line it is on, whose own list decides when it has one. */
	readonly lineKey: string | null;
	/**
	 * The product types it may add, whose own lists decide when they have one:
	 * none for an update or a removal, and `'any'` when they are unknown.
	 */
	readonly productTypes: readonly string[] | 'any';
};

/**
 * A line's or a product type's own list, if it has one.
 *
 * @param lists The lists, by line key or product type.
 * @param key   The line key or product type.
 * @return The list.
 */
const getOwnList = (
	lists: Readonly< Record< string, PermissionList > > | undefined,
	key: string | null
): PermissionList | undefined =>
	lists && key !== null && Object.prototype.hasOwnProperty.call( lists, key )
		? lists[ key ]
		: undefined;

/**
 * Whether the permissions allow predicting a value through a change, in
 * every way the server may apply it. The list of the line it is on, and for
 * an add the list of its product type, decide for every value instead of the
 * general list, and both must allow it when both apply. With no permissions,
 * nothing is allowed.
 *
 * @param name        The value's name in the lists.
 * @param ways        The ways the server may apply the change, in one reading.
 * @param permissions The permissions.
 * @return Whether it may be predicted.
 */
export const isAllowed = (
	name: PermissionName,
	ways: readonly ChangeWay[],
	permissions: Permissions | null
): boolean => {
	if ( ! permissions ) {
		return false;
	}
	const allTypeLists = Object.values( permissions.productTypes ?? {} );
	return ways.every( ( { kind, lineKey, productTypes } ) => {
		const lineList = getOwnList( permissions.lines, lineKey );
		// `undefined` stands for a product type without its own list.
		let typeLists: ( PermissionList | undefined )[] = [ undefined ];
		if ( productTypes === 'any' ) {
			typeLists = [ ...allTypeLists, undefined ];
		} else if ( productTypes.length ) {
			typeLists = productTypes.map( ( type ) =>
				getOwnList( permissions.productTypes, type )
			);
		}
		return typeLists.every( ( typeList ) => {
			const ownLists = [ lineList, typeList ].filter(
				( list ): list is PermissionList => list !== undefined
			);
			return (
				ownLists.length ? ownLists : [ permissions.properties ]
			).every(
				( list ) =>
					Object.prototype.hasOwnProperty.call( list, name ) &&
					list[ name ].includes( kind )
			);
		} );
	} );
};

/**
 * Whether the permissions allow predicting a product's quantity in the cart
 * through a change: in every way the server may apply it, they must allow
 * the values the count reads, which are line quantities, parent lines and
 * the list of lines. For a way that creates a line, `items_count` takes the
 * place of the list, because it counts the line the list doesn't show.
 *
 * @param ways        The ways the server may apply the change, in one reading.
 * @param permissions The permissions.
 * @return Whether it may be predicted.
 */
export const isQuantityInCartAllowed = (
	ways: readonly ChangeWay[],
	permissions: Permissions | null
): boolean =>
	ways.every( ( way ) =>
		(
			[
				'items.*.quantity',
				'items.*.parent_item_key',
				way.kind === 'add_new' ? 'items_count' : 'items',
			] as const
		 ).every( ( name ) => isAllowed( name, [ way ], permissions ) )
	);
