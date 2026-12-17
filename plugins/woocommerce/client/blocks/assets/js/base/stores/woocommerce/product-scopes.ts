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
import type { OptimisticCartItem, Store } from './cart/types';
import type { ProductDataState } from './products';

/**
 * What a product scope is about. An element declares it as its `woocommerce`
 * context; `state.findProductScope` takes it as its argument.
 */
export type ProductScopeRef = {
	/** The product the scope is about. */
	productId?: number | null;
	/** The selected attributes. */
	variation?: SelectedAttributes[] | null;
	/**
	 * The key of the scope's record in `state.productScopes`. `null` is none:
	 * a context without a name is a read-only scope with no record.
	 */
	scopeName?: string | null;
	/** The key of the cart line the scope is paired with. `null` is none. */
	cartItemKey?: string | null;
};

/**
 * The item a scope would add to the cart, as `state.productScope` reads it.
 */
export type DraftCartItem = {
	/** The same value as the scope's `productId`. */
	id: number | null;
	/** The same value as the scope's `variation`. */
	variation: SelectedAttributes[] | null;
	/** What the shopper typed; 1 until then. */
	quantity: number;
	[ extensionProp: string ]: unknown;
};

/**
 * The product in context: its data, its cart line and the shopper's unsaved
 * input. Nothing is stored in it; every read resolves from the store.
 */
export type ProductScope = {
	/** The key of the scope's record in `state.productScopes`, if it has a name. */
	readonly scopeName: string | null;
	/** The product the scope is about. */
	productId: number | null;
	/** The selected attributes. */
	variation: SelectedAttributes[] | null;
	/** The item as it would be added to the cart. */
	draftCartItem: DraftCartItem;
	/** The product's data; for a variable product, the parent's. */
	readonly baseProduct: ProductResponseItem | null;
	/** The loaded variation the selected attributes match. */
	readonly productVariation: ProductResponseItem | null;
	/** `productVariation` when there is one, else `baseProduct`. */
	readonly product: ProductResponseItem | null;
	/** The scope's cart line. */
	readonly cartItem: CartItem | OptimisticCartItem | null;
};

/**
 * A scope's unsaved input, stored in `state.productScopes` under its name. It
 * holds only what was written or seeded, so it is not the item to add to the
 * cart: that is the scope's `draftCartItem`.
 */
export type ProductScopeRecord = {
	draftCartItem: {
		/** The product, when the scope read one at its first write. */
		id?: number | null;
		variation?: SelectedAttributes[] | null;
		quantity?: number;
		[ extensionProp: string ]: unknown;
	};
};

/**
 * The product scopes part of the `woocommerce` store's state.
 */
export type ProductScopesState = {
	/** Every scope's record, by scope name. Kept across client-side navigation. */
	productScopes: Record< string, ProductScopeRecord >;
	/**
	 * The scope the element's `woocommerce` context declares. Without a
	 * `scopeName`, declared or inherited, it throws a `TypeError` on a write.
	 */
	readonly productScope: ProductScope;
	/** The scope a ref describes, for a product the element does not declare. */
	findProductScope: ( ref: ProductScopeRef ) => Readonly< ProductScope >;
	/** The product the page's template renders. */
	readonly template: {
		readonly productId: number | null;
		readonly variation: SelectedAttributes[] | null;
	};
};

type DraftRecord = ProductScopeRecord[ 'draftCartItem' ];

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

const { state } = store< {
	state: Store[ 'state' ] & ProductDataState & ProductScopesState;
} >( 'woocommerce', {}, { lock: universalLock } );

const isSameSelection = (
	a: SelectedAttributes[],
	b: SelectedAttributes[]
): boolean =>
	a.length === b.length &&
	a.every( ( selected ) =>
		b.some(
			( other ) =>
				other.attribute === selected.attribute &&
				other.value === selected.value
		)
	);

/**
 * Builds the scope object for an element's context or for a ref. Both resolve
 * by the same rule, mirrored on the server by `ProductScopeResolver`, so a ref
 * reads what a context with the same props reads.
 *
 * @param source The element's `woocommerce` context, or the ref. An identity
 *               write also updates the context.
 * @param isRef  Whether `source` is a ref. A ref's scope is read-only.
 * @return The scope object. Its props resolve on each read.
 */
function createProductScope(
	source: ProductScopeRef,
	isRef: boolean
): ProductScope {
	const getScopeName = (): string | null => source.scopeName ?? null;

	const getRecordDraft = (): DraftRecord | undefined => {
		const scopeName = getScopeName();
		if ( scopeName !== null ) {
			return state.productScopes[ scopeName ]?.draftCartItem;
		}
		// A context without a name has no record.
		if ( ! isRef ) {
			return undefined;
		}
		// A ref without a name reads the only record about its product.
		const { productId, variation } = source;
		if ( ! productId ) {
			return undefined;
		}
		const drafts = Object.values( state.productScopes )
			.map( ( record ) => record?.draftCartItem )
			.filter(
				( draft ) =>
					draft?.id === productId &&
					( ! variation ||
						isSameSelection( variation, draft.variation ?? [] ) )
			);
		return drafts.length === 1 ? drafts[ 0 ] : undefined;
	};

	const getProductId = (): number | null =>
		getRecordDraft()?.id ?? source.productId ?? state.template.productId;

	// A record holds a selection when the value is not `undefined`: `null` is
	// an emptied selection. The value is read, not tested with `in`, so
	// elements that read the scope before it was added update when it is.
	const getVariation = (): SelectedAttributes[] | null => {
		const draft = getRecordDraft();
		let variation: unknown = null;
		if ( draft?.variation !== undefined ) {
			variation = draft.variation;
		} else if ( source.variation !== undefined ) {
			variation = source.variation;
		} else if ( ( source.productId ?? null ) === null ) {
			variation = state.template.variation;
		}
		// As on the server, a selection that is not a list is none.
		return Array.isArray( variation ) ? variation : null;
	};

	const getDraftCartItem = (): DraftCartItem => {
		const draft = getRecordDraft();
		return {
			...draft,
			id: getProductId(),
			variation: getVariation(),
			quantity: draft?.quantity ?? 1,
		};
	};

	const writeRecord = (
		scopeName: string,
		props: Partial< DraftRecord >
	) => {
		const record = state.productScopes[ scopeName ];
		if ( record?.draftCartItem ) {
			Object.assign( record.draftCartItem, props );
			return;
		}
		// A scope with no product yet gets a record without one, so it still
		// takes the product its context or the template names later.
		const id = getProductId();
		state.productScopes[ scopeName ] = {
			draftCartItem: {
				...( id !== null && { id } ),
				...props,
			},
		};
	};

	// Only a named scope of a context takes writes. Returns its name.
	const getWritableScopeName = (): string => {
		if ( isRef ) {
			throw new TypeError(
				'The product scope findProductScope returns is read-only.'
			);
		}
		const scopeName = getScopeName();
		if ( scopeName === null ) {
			throw new TypeError(
				'A product scope without a scopeName is read-only. Declare a scopeName in its woocommerce context to write to it.'
			);
		}
		return scopeName;
	};

	const setProductId = ( productId: number | null ) => {
		const scopeName = getWritableScopeName();
		// Another product drops the selection. It is kept as `null`, not
		// removed, so the next page's seed does not bring it back.
		const selection =
			productId === getProductId() ? {} : { variation: null };
		writeRecord( scopeName, { id: productId, ...selection } );
		Object.assign( source, { productId, ...selection } );
	};

	const setVariation = ( variation: SelectedAttributes[] | null ) => {
		const scopeName = getWritableScopeName();
		writeRecord( scopeName, { variation: variation ?? null } );
		source.variation = variation ?? null;
	};

	const draftCartItem = new Proxy( {} as DraftCartItem, {
		get: ( _target, key: string ) => getDraftCartItem()[ key ],
		set: ( _target, key: string, value ) => {
			if ( key === 'id' ) {
				setProductId( value );
			} else if ( key === 'variation' ) {
				setVariation( value );
			} else {
				writeRecord( getWritableScopeName(), { [ key ]: value } );
			}
			return true;
		},
		deleteProperty: ( _target, key: string ) => {
			if ( key === 'id' ) {
				setProductId( null );
			} else if ( key === 'variation' ) {
				setVariation( null );
			} else {
				const record = state.productScopes[ getWritableScopeName() ];
				delete record?.draftCartItem[ key ];
			}
			return true;
		},
		has: ( _target, key ) => key in getDraftCartItem(),
		ownKeys: () => Reflect.ownKeys( getDraftCartItem() ),
		getOwnPropertyDescriptor: ( _target, key ) =>
			Reflect.getOwnPropertyDescriptor( getDraftCartItem(), key ),
	} );

	return {
		get scopeName() {
			return getScopeName();
		},
		get productId() {
			return getProductId();
		},
		set productId( productId ) {
			setProductId( productId );
		},
		get variation() {
			return getVariation();
		},
		set variation( variation ) {
			setVariation( variation );
		},
		get draftCartItem() {
			return draftCartItem;
		},
		get baseProduct() {
			const productId = getProductId();
			return ( productId && state.products[ productId ] ) || null;
		},
		get productVariation() {
			const { baseProduct, variation } = this;
			if ( baseProduct?.type !== 'variable' || ! variation?.length ) {
				return null;
			}
			return productsState.findProduct( {
				id: baseProduct.id,
				selectedAttributes: variation,
			} );
		},
		get product() {
			return this.productVariation ?? this.baseProduct;
		},
		get cartItem() {
			const items = state.cart?.items;
			if ( ! items ) {
				return null;
			}
			if ( source.cartItemKey ) {
				return (
					items.find( ( item ) => item.key === source.cartItemKey ) ??
					null
				);
			}
			// A variable product added through its parent's id is in the
			// cart under the variation's id.
			const id = this.productVariation?.id ?? getProductId();
			if ( ! id ) {
				return null;
			}
			return (
				state.findItemInCart( { id, variation: getVariation() } ) ??
				null
			);
		},
	};
}

store< { state: ProductScopesState } >(
	'woocommerce',
	{
		state: {
			productScopes: {},

			get productScope(): ProductScope {
				return createProductScope(
					getContext< ProductScopeRef >( 'woocommerce' ) ?? {},
					false
				);
			},

			findProductScope( ref: ProductScopeRef ): Readonly< ProductScope > {
				return createProductScope( ref, true );
			},

			// Read from the current page's server state instead of held as
			// client state, which keeps the first page's value after
			// client-side navigation.
			get template() {
				const { template } = getServerState( 'woocommerce' ) as {
					template?: Partial< ProductScopesState[ 'template' ] >;
				};
				return {
					productId: template?.productId ?? null,
					variation: template?.variation ?? null,
				};
			},
		},
	},
	{ lock: universalLock }
);
