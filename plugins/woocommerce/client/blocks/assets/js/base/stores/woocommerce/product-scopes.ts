/**
 * External dependencies
 */
import { getContext, getServerState, store } from '@wordpress/interactivity';
import type { CartItem, ProductResponseItem } from '@woocommerce/types';
import '@woocommerce/stores/woocommerce/products';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';

/**
 * Internal dependencies
 */
import type { Selection } from './types';
import type { ProductDataState } from './products';
import type { OptimisticCartItem, Store as CartStore } from './cart/types';
import { isCartItem } from './cart/utils';
import { doesCartItemMatchAttributes } from '../../utils/variations/does-cart-item-match-attributes';
import { attributeNamesMatch } from '../../utils/variations/attribute-matching';

/**
 * A product scope, as an element declares it in its `woocommerce` context
 * under `productScope`. A key that is missing or `null` means none.
 */
export type ProductScopeDeclaration = {
	/** The product, or `null` to take it from `state.template`. */
	productId: number | null;
	variation: Selection | null;
	/** The name of the scope's record in `state.productScopes`. */
	scopeName: string | null;
	/** The key of a cart line. With a `null` `productId`, a cart row. */
	cartItemKey: string | null;
};

/**
 * The shopper's unsaved input of a scope, shaped as `cart/add-item` takes it. A
 * live view of the scope's record, also when it is kept in a variable.
 */
export type DraftCartItem = {
	id: number | null;
	variation: Selection | null;
	quantity: number;
	[ extensionProp: string ]: unknown;
};

/**
 * A scope's record in `state.productScopes`, kept by scope name. A missing `id`
 * or `variation` says nothing about it, and `null` means the scope has none.
 */
export type ProductScopeRecord = {
	draftCartItem: Partial< DraftCartItem >;
};

/**
 * The product, selection, unsaved input and cart lines of a product scope.
 * `product`, `baseProduct` and `productVariation` are catalog records;
 * `cartItem` and `cartItems` are cart lines. Which scope it is stays fixed;
 * each property gives what it resolves to when it is read.
 */
export type ProductScope = {
	readonly scopeName: string | null;
	/** Writable when the scope has a name. Once `null`, or anything that is not a positive number, is written, the scope has no product. */
	productId: number | null;
	/** A copy on each read. Writable, as a whole, when the scope has a name. */
	variation: Selection | null;
	/** `null` in a cart row. Its keys are writable when the scope has a name. */
	readonly draftCartItem: DraftCartItem | null;
	readonly isCartRow: boolean;
	readonly baseProduct: ProductResponseItem | null;
	readonly productVariation: ProductResponseItem | null;
	readonly product: ProductResponseItem | null;
	readonly cartItem: CartItem | OptimisticCartItem | null;
	readonly cartItems: ( CartItem | OptimisticCartItem )[];
};

/**
 * The product a page publishes for scopes that declare no product, each key
 * `null` when the page publishes none.
 */
export type ProductScopeTemplate = {
	productId: number | null;
	variation: Selection | null;
	scopeName: string | null;
};

/**
 * The product scopes members of the `woocommerce` store's state.
 */
export type ProductScopesState = {
	/** Records by scope name. Kept across client-side navigation. */
	productScopes: Record< string, ProductScopeRecord >;
	/**
	 * The current page's product, for scopes that take it from the template.
	 * Read from the page's server state, so it follows client-side navigation.
	 */
	readonly template: ProductScopeTemplate;
	/** The scope the element being rendered belongs to. */
	readonly productScope: ProductScope;
	/** The scope a declaration would give, without reading the context. */
	findProductScope: (
		ref: Partial< ProductScopeDeclaration >
	) => ProductScope;
	/** One cart row declaration per cart line that has a key. */
	readonly cartItemScopes: ProductScopeDeclaration[];
};

type State = ProductScopesState &
	ProductDataState &
	Partial< Pick< CartStore[ 'state' ], 'cart' > >;

type CartLine = CartItem | OptimisticCartItem;

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

// Untyped code can declare an id as text, such as one from a data attribute.
const toProductId = ( id: number | null | undefined ): number | null =>
	( id ?? null ) === null ? null : Number( id );

// Anything written as the product that is not a positive number, or the text of
// one, means that nothing is chosen, such as the value of a `<select>`'s
// placeholder, which is its label when the option has no `value`.
const readWrittenProductId = ( value: unknown ): number | null => {
	const id =
		typeof value === 'number' || typeof value === 'string'
			? Number( value )
			: 0;
	return id > 0 ? id : null;
};

const toDeclaration = (
	ref: Partial< ProductScopeDeclaration > | null | undefined
): ProductScopeDeclaration => ( {
	productId: toProductId( ref?.productId ),
	variation: ref?.variation ?? null,
	scopeName: ref?.scopeName ?? null,
	cartItemKey: ref?.cartItemKey ?? null,
} );

// PHP prints a slug such as `8` as a number once it has been an array key.
const readValue = ( value: unknown ): string | null => {
	if ( typeof value === 'number' ) {
		return String( value );
	}
	return typeof value === 'string' ? value : null;
};

/**
 * Reads a selection as a new list, as `ProductScopes::read_selection()` does on
 * the server. PHP prints a list with a gap in its keys, such as the result of
 * `array_filter()`, as an object. An entry that names no attribute is left out,
 * and a value that is neither a text nor a number is `null`.
 *
 * @param selection The selection, wherever it comes from.
 * @return The list, or `null` when it is neither a list nor an object.
 */
const readSelection = ( selection: unknown ): Selection | null =>
	selection && typeof selection === 'object'
		? Object.values( selection )
				.filter(
					( entry ) =>
						entry?.attribute && typeof entry.attribute === 'string'
				)
				.map( ( { attribute, value } ) => ( {
					attribute,
					// `null`, no value, matches no term and no value of a cart line.
					value: readValue( value ) as string,
				} ) )
		: null;

const isChildLine = ( line: CartLine ): boolean =>
	'parent_item_key' in line && !! line.parent_item_key;

const isVariationLine = ( line: CartLine ): line is CartItem =>
	isCartItem( line ) && line.type === 'variation';

/**
 * The lines the Product Button counts for a product and selection: no child
 * lines, and for a variable product only the lines of the variation the
 * selection matches.
 */
const getCountedLines = (
	lines: CartLine[],
	baseProduct: ProductResponseItem | null,
	productVariation: ProductResponseItem | null,
	variation: Selection | null
): CartLine[] => {
	if ( ! baseProduct ) {
		return [];
	}
	if ( baseProduct.type !== 'variable' ) {
		return lines.filter(
			( line ) => ! isChildLine( line ) && line.id === baseProduct.id
		);
	}
	if ( ! productVariation ) {
		return [];
	}
	return lines.filter(
		( line ) =>
			! isChildLine( line ) &&
			line.id === productVariation.id &&
			( ! isVariationLine( line ) ||
				doesCartItemMatchAttributes( line, variation ?? [] ) )
	);
};

/**
 * The product of a variation line: the variation's parent, or the loaded
 * product that lists the variation.
 */
const getLineProductId = ( state: State, line: CartLine ): number | null => {
	if ( ! isVariationLine( line ) ) {
		return line.id;
	}
	const parent = state.productVariations[ line.id ]?.parent;
	if ( parent ) {
		return parent;
	}
	const listing = Object.values( state.products ).find( ( product ) =>
		product.variations?.some( ( { id } ) => id === line.id )
	);
	return listing?.id ?? null;
};

/**
 * The selection of a variation line: attribute labels and term slugs. The line
 * shows term names, so the slugs come from the parent's record.
 */
const getLineSelection = (
	line: CartLine,
	parent: ProductResponseItem | null
): Selection | null => {
	if ( ! isVariationLine( line ) || ! parent ) {
		return null;
	}
	const listed = parent.variations?.find( ( { id } ) => id === line.id );
	return line.variation.map( ( { attribute, value } ) => {
		const slug =
			listed?.attributes.find( ( { name } ) =>
				attributeNamesMatch( name, attribute )
			)?.value ??
			( parent.attributes
				?.find( ( { name } ) => attributeNamesMatch( name, attribute ) )
				?.terms.find( ( { name } ) => name === value )?.slug ||
				value );
		return { attribute, value: slug };
	} );
};

// Todo: export this store once the store is public.
const { state } = store< { state: State } >(
	'woocommerce',
	{},
	{ lock: universalLock }
);

const getLines = (): CartLine[] => state.cart?.items ?? [];

const findLine = ( cartItemKey: string ): CartLine | null =>
	getLines().find( ( { key } ) => key === cartItemKey ) ?? null;

const getProduct = ( id: number | null ): ProductResponseItem | null =>
	id !== null ? ( state.products[ id ] ?? null ) : null;

/**
 * Gives the draft of a scope as a live view: every read resolves the scope's
 * record as it is then, with the declared product and selection for what the
 * record doesn't say, and every write goes to the record, which the first one
 * creates.
 *
 * @param scopeName         The scope's name. Without one, every write throws.
 * @param declaredProductId The product the scope declares.
 * @param declaredVariation The selection the scope declares.
 */
const createDraft = (
	scopeName: string | null,
	declaredProductId: number | null,
	declaredVariation: Selection | null
): DraftCartItem => {
	const getRecordDraft = () =>
		scopeName !== null
			? state.productScopes[ scopeName ]?.draftCartItem
			: undefined;

	// The keys every draft has. A record says nothing about the product or the
	// selection until it has the key, and `null` there means none. The declared
	// selection is the declared product's, so a record of another product, or of
	// none, never takes it.
	const coreProps = {
		get id() {
			const recordId = getRecordDraft()?.id;
			return recordId !== undefined ? recordId : declaredProductId;
		},
		get variation() {
			if ( getRecordDraft()?.id === null ) {
				return null;
			}
			const recordVariation = getRecordDraft()?.variation;
			if ( recordVariation !== undefined ) {
				return readSelection( recordVariation );
			}
			return coreProps.id === declaredProductId
				? readSelection( declaredVariation )
				: null;
		},
		get quantity() {
			return getRecordDraft()?.quantity ?? 1;
		},
	};
	const readDraft = (): DraftCartItem => ( {
		...getRecordDraft(),
		...coreProps,
	} );

	const getWritableRecordDraft = () => {
		if ( scopeName === null ) {
			throw new Error(
				'This product scope has no scopeName, so it is read-only.'
			);
		}
		state.productScopes[ scopeName ] ??= { draftCartItem: {} };
		const { draftCartItem } = state.productScopes[ scopeName ];
		// A scope with no product leaves the record saying nothing about it.
		if ( draftCartItem.id === undefined && declaredProductId !== null ) {
			draftCartItem.id = declaredProductId;
		}
		return draftCartItem;
	};

	return new Proxy( {} as DraftCartItem, {
		// Reads only the key, so what reads it follows no other key.
		get: ( _target, key ) =>
			key in coreProps
				? Reflect.get( coreProps, key )
				: getRecordDraft()?.[ String( key ) ],
		has: ( _target, key ) => key in readDraft(),
		ownKeys: () => Reflect.ownKeys( readDraft() ),
		getOwnPropertyDescriptor: ( _target, key ) =>
			Reflect.getOwnPropertyDescriptor( readDraft(), key ),
		set( _target, key, value ) {
			const recordDraft = getWritableRecordDraft();
			if ( key === 'variation' ) {
				recordDraft.variation = readSelection( value );
			} else if ( key === 'id' ) {
				const id = readWrittenProductId( value );
				// An explicit `null`, so that writing the declared product
				// back later does not bring its declared selection back.
				if ( id !== recordDraft.id ) {
					recordDraft.variation = null;
				}
				recordDraft.id = id;
			} else {
				recordDraft[ String( key ) ] = value;
			}
			return true;
		},
		// Removes an extension prop, or returns `quantity` to 1. The product and
		// selection are cleared by writing them, or by deleting the record.
		deleteProperty( _target, key ) {
			if ( key === 'id' || key === 'variation' ) {
				throw new Error(
					`A draft's ${ key } cannot be deleted; write it, or delete the scope's record.`
				);
			}
			delete getWritableRecordDraft()[ String( key ) ];
			return true;
		},
	} );
};

const refuseRowWrite = () => {
	throw new Error( 'A cart row is read-only.' );
};

/**
 * Gives the scope of a cart row, a live view of the line with a key.
 *
 * @param cartItemKey The key of the line.
 */
const createCartRow = ( cartItemKey: string ): ProductScope => {
	const row: ProductScope = {
		scopeName: null,
		get productId() {
			const line = findLine( cartItemKey );
			return line ? getLineProductId( state, line ) : null;
		},
		set productId( _value ) {
			refuseRowWrite();
		},
		get variation() {
			const line = findLine( cartItemKey );
			return line ? getLineSelection( line, row.baseProduct ) : null;
		},
		set variation( _value ) {
			refuseRowWrite();
		},
		draftCartItem: null,
		isCartRow: true,
		get baseProduct() {
			return getProduct( row.productId );
		},
		get productVariation() {
			const line = findLine( cartItemKey );
			return line && isVariationLine( line )
				? ( state.productVariations[ line.id ] ?? null )
				: null;
		},
		get product() {
			return row.productVariation ?? row.baseProduct;
		},
		get cartItem() {
			return findLine( cartItemKey );
		},
		get cartItems() {
			const line = findLine( cartItemKey );
			return line ? [ line ] : [];
		},
	};
	return row;
};

/**
 * Gives the scope of a declaration. Which scope it is stays as it is now, with
 * its own copy of the selection, even if the declaration or the page's template
 * changes. Everything else is resolved each time a property is read, so the
 * scope can be kept in a variable, also by code that runs without its element.
 *
 * @param declaration The declaration, every key present.
 */
function createScope( declaration: ProductScopeDeclaration ): ProductScope {
	const { cartItemKey } = declaration;
	if ( declaration.productId === null && cartItemKey !== null ) {
		return createCartRow( cartItemKey );
	}

	// Reading the template copies the page's server state, so only a scope that
	// takes its product from it does.
	const declared =
		declaration.productId === null ? state.template : declaration;
	const scopeName = declaration.scopeName ?? declared.scopeName;
	const draftCartItem = createDraft(
		scopeName,
		declared.productId,
		readSelection( declared.variation )
	);

	const scope: ProductScope = {
		scopeName,
		get productId() {
			return draftCartItem.id;
		},
		set productId( value ) {
			draftCartItem.id = value;
		},
		get variation() {
			return draftCartItem.variation;
		},
		set variation( value ) {
			draftCartItem.variation = value;
		},
		draftCartItem,
		isCartRow: false,
		get baseProduct() {
			return getProduct( scope.productId );
		},
		get productVariation() {
			const { baseProduct, variation } = scope;
			return baseProduct?.type === 'variable' && variation?.length
				? productsState.findProduct( {
						id: baseProduct.id,
						selectedAttributes: variation,
					} )
				: null;
		},
		get product() {
			return scope.productVariation ?? scope.baseProduct;
		},
		get cartItem() {
			if ( cartItemKey !== null ) {
				// `null` only when it was written, since the scope declares one.
				return scope.productId !== null
					? findLine( cartItemKey )
					: null;
			}
			const { cartItems } = scope;
			return cartItems.length === 1 ? cartItems[ 0 ] : null;
		},
		get cartItems() {
			return getCountedLines(
				getLines(),
				scope.baseProduct,
				scope.productVariation,
				scope.variation
			);
		},
	};
	return scope;
}

store< { state: State } >(
	'woocommerce',
	{
		state: {
			productScopes: {},

			// A getter, so the router's merge of each new page's server state,
			// which never overrides an existing key, cannot leave it stale.
			get template(): ProductScopeTemplate {
				const { template } = getServerState< {
					template?: Partial< ProductScopeTemplate > | null;
				} >( 'woocommerce' );
				return {
					productId: template?.productId ?? null,
					variation: template?.variation ?? null,
					scopeName: template?.scopeName ?? null,
				};
			},

			get productScope(): ProductScope {
				const context = getContext< {
					productScope?: Partial< ProductScopeDeclaration > | null;
				} >( 'woocommerce' );
				return createScope( toDeclaration( context?.productScope ) );
			},

			findProductScope(
				ref: Partial< ProductScopeDeclaration >
			): ProductScope {
				return createScope( toDeclaration( ref ) );
			},

			get cartItemScopes(): ProductScopeDeclaration[] {
				return ( state.cart?.items ?? [] )
					.filter( ( line ) => !! line.key )
					.map( ( line ) => ( {
						productId: null,
						variation: null,
						scopeName: null,
						cartItemKey: line.key as string,
					} ) );
			},
		},
	},
	{ lock: universalLock }
);
