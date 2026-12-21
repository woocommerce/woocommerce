/**
 * Internal dependencies
 */
import type { SelectedAttributes } from '../../types';

/**
 * The answer for a value the inputs don't establish. The logic never guesses:
 * a value is the server's or this.
 */
export const CANT_TELL: unique symbol = Symbol( 'CANT_TELL' );

/** A value, or `CANT_TELL` when the inputs don't establish it. */
export type Known< T > = T | typeof CANT_TELL;

/**
 * A change to the cart, as a mutation record holds it: its kind and exactly
 * what was posted to `cart/add-item`, `cart/update-item` or
 * `cart/remove-item`.
 */
export type CartChange =
	| {
			readonly kind: 'add';
			readonly input: {
				readonly id: number;
				readonly quantity: number;
				readonly variation?: readonly SelectedAttributes[];
			};
	  }
	| {
			readonly kind: 'update';
			readonly input: { readonly key: string; readonly quantity: number };
	  }
	| { readonly kind: 'remove'; readonly input: { readonly key: string } };

/** The fields of a Store API cart line the logic reads. */
export type ServerCartItem = {
	readonly key: string;
	readonly parent_item_key?: string | null;
	readonly id: number;
	readonly type: string;
	readonly quantity: number;
	readonly quantity_limits: {
		readonly minimum: number;
		readonly maximum: number;
		readonly multiple_of: number;
		readonly editable: boolean;
	};
	readonly sold_individually: boolean;
	readonly variation: readonly {
		readonly attribute: string;
		readonly value: string;
	}[];
};

/** The fields of a Store API cart the logic reads. `CartResponse` fits it. */
export type ServerCart = {
	readonly items: readonly ServerCartItem[];
	readonly items_count: number;
};

/** The fields of a Store API product attribute the logic reads. */
export type ProductAttributeInput = {
	readonly name: string;
	readonly taxonomy: string | null;
	readonly has_variations: boolean;
	readonly terms: readonly { readonly name: string; readonly slug: string }[];
};

/**
 * The fields of a Store API product or variation the logic reads.
 * `ProductResponseItem` fits it. `is_password_protected` is sent by the Store
 * API; when it is missing, the product is read as possibly protected.
 */
export type ProductInput = {
	readonly id: number;
	readonly parent: number;
	readonly type: string;
	readonly is_purchasable: boolean;
	readonly is_in_stock: boolean;
	readonly sold_individually: boolean;
	readonly is_password_protected?: boolean;
	readonly add_to_cart: {
		readonly minimum: number;
		readonly maximum: number;
		readonly multiple_of: number;
	};
	readonly attributes: readonly ProductAttributeInput[];
	readonly variations: readonly {
		readonly id: number;
		readonly attributes: readonly {
			readonly name: string;
			readonly value: string | null;
		}[];
	}[];
};

/**
 * The product data a page has, shaped as the `woocommerce` store's
 * `ProductDataState`: products and variations keyed by ID.
 */
export type ProductData = {
	readonly products: Readonly< Record< number, ProductInput > >;
	readonly productVariations: Readonly< Record< number, ProductInput > >;
};

/**
 * A product or variation whose quantity in the cart is asked, with the
 * shopper's selected attributes when there is a selection.
 */
export type QuantityTarget = {
	readonly id: number;
	readonly selectedAttributes?: readonly SelectedAttributes[];
};

/** The kinds of change the server's permissions name. */
export type Kind = 'add_new' | 'add_existing' | 'update' | 'remove';

/**
 * The names, in a permission list, of the cart values the server allows
 * predicting. A product's quantity in the cart has no name: it may be
 * predicted through a change when the values it is counted from may.
 */
export type PermissionName =
	'items' | 'items.*.quantity' | 'items.*.parent_item_key' | 'items_count';

/**
 * For each value it names, the kinds of change that may predict it. A list
 * can name other values too, which the logic ignores.
 */
export type PermissionList = Readonly< Record< string, readonly Kind[] > >;

/**
 * What the server allows the client to predict: a general list, and the
 * lists of some lines, by key, and of some product types.
 */
export type Permissions = {
	readonly properties: PermissionList;
	readonly lines?: Readonly< Record< string, PermissionList > >;
	readonly productTypes?: Readonly< Record< string, PermissionList > >;
};

/** The cart after one change, as the server's default logic returns it. */
export type ComputedCart = {
	/** The keys of the server cart's lines the cart holds, in order. */
	readonly items: Known< readonly string[] >;
	/** Each server cart line's quantity, by key, or `null` once removed. */
	readonly quantities: Readonly< Record< string, Known< number | null > > >;
	/**
	 * The key of the server cart line each server cart line names as its
	 * parent, by key, or `null` when it names none or once it is removed.
	 */
	readonly parents: Readonly< Record< string, Known< string | null > > >;
	readonly items_count: Known< number >;
	/** A product's quantity in the cart, as the Product Button counts it. */
	quantityInCart: ( target: QuantityTarget ) => Known< number >;
};

/**
 * - `confirmed`: the permissions allow every pending change for the value,
 *   and none affects it.
 * - `optimistic`: the permissions allow every pending change for it, and
 *   those that affect it were predicted.
 * - `stale`: a change isn't allowed for it, or could not be predicted for it,
 *   so it keeps the value the changes before that one gave it.
 */
export type Status = 'confirmed' | 'optimistic' | 'stale';

export type Replayed< T > = { readonly value: T; readonly status: Status };

/** The cart after the pending changes, each value with its status. */
export type ReplayedCart = {
	readonly items: Replayed< readonly string[] >;
	readonly quantities: Readonly<
		Record< string, Replayed< number | null > >
	>;
	readonly parents: Readonly< Record< string, Replayed< string | null > > >;
	readonly items_count: Replayed< number >;
	quantityInCart: ( target: QuantityTarget ) => Replayed< number >;
};
