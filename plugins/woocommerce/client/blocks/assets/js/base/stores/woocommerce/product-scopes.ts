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
import type { SelectedAttributes } from './types';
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
	/** The selected attributes, by label, with term slugs as values. */
	variation: SelectedAttributes[] | null;
	/** The name of the scope's record in `state.productScopes`. */
	scopeName: string | null;
	/** The key of a cart line. With a `null` `productId`, a cart row. */
	cartItemKey: string | null;
};

/**
 * The shopper's unsaved input of a scope, shaped as `cart/add-item` takes it.
 */
export type DraftCartItem = {
	id: number | null;
	variation: SelectedAttributes[] | null;
	quantity: number;
	[ extensionProp: string ]: unknown;
};

/**
 * A scope's record in `state.productScopes`, kept by scope name.
 */
export type ProductScopeRecord = {
	draftCartItem: Partial< DraftCartItem > & { id: number | null };
};

/**
 * The product, selection, unsaved input and cart lines of a product scope.
 * `product`, `baseProduct` and `productVariation` are catalog records;
 * `cartItem` and `cartItems` are cart lines.
 */
export type ProductScope = {
	readonly scopeName: string | null;
	/** Writable when the scope has a name. */
	productId: number | null;
	/** Writable when the scope has a name. */
	variation: SelectedAttributes[] | null;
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
	variation: SelectedAttributes[] | null;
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

const toDeclaration = (
	ref: Partial< ProductScopeDeclaration > | null | undefined
): ProductScopeDeclaration => ( {
	productId: ref?.productId ?? null,
	variation: ref?.variation ?? null,
	scopeName: ref?.scopeName ?? null,
	cartItemKey: ref?.cartItemKey ?? null,
} );

const copySelection = (
	selection: SelectedAttributes[] | null | undefined
): SelectedAttributes[] | null =>
	selection
		? selection.map( ( { attribute, value } ) => ( { attribute, value } ) )
		: null;

const selectionsMatch = (
	a: SelectedAttributes[],
	b: SelectedAttributes[]
): boolean =>
	a.length === b.length &&
	a.every( ( entry ) =>
		b.some(
			( other ) =>
				other.attribute === entry.attribute &&
				other.value === entry.value
		)
	);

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
	variation: SelectedAttributes[] | null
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
): SelectedAttributes[] | null => {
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

type RecordDraft = ProductScopeRecord[ 'draftCartItem' ];

/**
 * The draft of a scope: its record's, with the declared product and selection
 * for what the record doesn't say. A record says nothing about the selection
 * until it has a `variation`, and `null` there is an empty selection. The
 * declared selection is the declared product's, so a record of another product
 * never takes it.
 */
const toDraft = (
	recordDraft: RecordDraft | undefined,
	declaredProductId: number | null,
	declaredVariation: SelectedAttributes[] | null
): DraftCartItem => {
	const recordVariation = recordDraft?.variation;
	const id = recordDraft?.id ?? declaredProductId;
	const impliedVariation =
		id === declaredProductId ? declaredVariation : null;
	return {
		...recordDraft,
		id,
		variation:
			recordDraft &&
			( recordVariation !== undefined || 'variation' in recordDraft )
				? ( recordVariation ?? null )
				: impliedVariation,
		quantity: recordDraft?.quantity ?? 1,
	};
};

/**
 * Makes the draft of a scope writable: each write goes to the scope's record,
 * which the first one creates, and the draft then takes what the record says.
 *
 * @param scopeName The scope's name. Without one, every write throws.
 * @param draft     The scope's draft.
 * @param refresh   Gives the draft for the record as it is, or for no record.
 */
const toWritableDraft = (
	scopeName: string | null,
	draft: DraftCartItem,
	refresh: ( recordDraft?: RecordDraft ) => DraftCartItem
): DraftCartItem => {
	const getRecordDraft = () => {
		if ( scopeName === null ) {
			throw new Error(
				'This product scope has no scopeName, so it is read-only.'
			);
		}
		state.productScopes[ scopeName ] ??= {
			draftCartItem: { id: refresh().id },
		};
		return state.productScopes[ scopeName ].draftCartItem;
	};

	// Takes what the record says, and drops the keys it no longer has.
	const sync = ( target: DraftCartItem, recordDraft: RecordDraft ) => {
		const next = refresh( recordDraft );
		Object.keys( target )
			.filter( ( key ) => ! ( key in next ) )
			.forEach( ( key ) => delete target[ key ] );
		Object.assign( target, next );
	};

	return new Proxy( draft, {
		set( target, key, value ) {
			const recordDraft = getRecordDraft();
			if ( key === 'variation' ) {
				recordDraft.variation = copySelection( value );
			} else {
				// An explicit `null`, so that writing the declared product
				// back later does not bring its declared selection back.
				if ( key === 'id' && value !== recordDraft.id ) {
					recordDraft.variation = null;
				}
				recordDraft[ String( key ) ] = value;
			}
			sync( target, recordDraft );
			return true;
		},
		// Removes an extension prop, or returns `quantity` to 1. The product and
		// selection are cleared by writing them, or by deleting the record.
		deleteProperty( target, key ) {
			if ( key === 'id' || key === 'variation' ) {
				throw new Error(
					`A draft's ${ key } cannot be deleted; write it, or delete the scope's record.`
				);
			}
			const recordDraft = getRecordDraft();
			delete recordDraft[ String( key ) ];
			sync( target, recordDraft );
			return true;
		},
	} );
};

/**
 * Resolves the scope a declaration gives.
 *
 * @param declaration The declaration, every key present.
 * @param lookup      Whether an unnamed declaration may read the one record
 *                    whose draft matches its product, as `findProductScope` does.
 */
function resolveScope(
	declaration: ProductScopeDeclaration,
	lookup: boolean
): ProductScope {
	const lines: CartLine[] = state.cart?.items ?? [];

	if ( declaration.productId === null && declaration.cartItemKey !== null ) {
		const line =
			lines.find( ( { key } ) => key === declaration.cartItemKey ) ??
			null;
		const productId = line ? getLineProductId( state, line ) : null;
		const baseProduct =
			productId !== null ? ( state.products[ productId ] ?? null ) : null;
		const productVariation =
			line && isVariationLine( line )
				? ( state.productVariations[ line.id ] ?? null )
				: null;
		const refuseWrite = () => {
			throw new Error( 'A cart row is read-only.' );
		};
		const variation = line ? getLineSelection( line, baseProduct ) : null;
		return {
			scopeName: null,
			get productId() {
				return productId;
			},
			set productId( _value ) {
				refuseWrite();
			},
			get variation() {
				return variation;
			},
			set variation( _value ) {
				refuseWrite();
			},
			draftCartItem: null,
			isCartRow: true,
			baseProduct,
			productVariation,
			product: productVariation ?? baseProduct,
			cartItem: line,
			cartItems: line ? [ line ] : [],
		};
	}

	// Reading the template copies the page's server state, so only a scope that
	// takes its product from it does.
	const declared =
		declaration.productId === null ? state.template : declaration;
	const scopeName = declaration.scopeName ?? declared.scopeName;
	const { productId: declaredProductId, variation: declaredVariation } =
		declared;

	let record: ProductScopeRecord | undefined;
	if ( scopeName !== null ) {
		record = state.productScopes[ scopeName ];
	} else if ( lookup ) {
		const matches = Object.values( state.productScopes ).filter(
			( { draftCartItem } ) =>
				draftCartItem.id === declaredProductId &&
				( declaredVariation === null ||
					selectionsMatch(
						draftCartItem.variation ?? [],
						declaredVariation
					) )
		);
		record = matches.length === 1 ? matches[ 0 ] : undefined;
	}

	const refresh = ( recordDraft?: RecordDraft ) =>
		toDraft( recordDraft, declaredProductId, declaredVariation );
	const draftCartItem = toWritableDraft(
		scopeName,
		refresh( record?.draftCartItem ),
		refresh
	);
	const { id: productId, variation } = draftCartItem;

	const baseProduct =
		productId !== null ? ( state.products[ productId ] ?? null ) : null;
	const productVariation =
		baseProduct?.type === 'variable' && variation?.length
			? productsState.findProduct( {
					id: baseProduct.id,
					selectedAttributes: variation,
				} )
			: null;
	const cartItems = getCountedLines(
		lines,
		baseProduct,
		productVariation,
		variation
	);
	let cartItem: CartLine | null;
	if ( declaration.cartItemKey !== null ) {
		cartItem =
			lines.find( ( { key } ) => key === declaration.cartItemKey ) ??
			null;
	} else {
		cartItem = cartItems.length === 1 ? cartItems[ 0 ] : null;
	}

	return {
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
		baseProduct,
		productVariation,
		product: productVariation ?? baseProduct,
		cartItem,
		cartItems,
	};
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
				return resolveScope(
					toDeclaration( context?.productScope ),
					false
				);
			},

			findProductScope(
				ref: Partial< ProductScopeDeclaration >
			): ProductScope {
				return resolveScope( toDeclaration( ref ), true );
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
