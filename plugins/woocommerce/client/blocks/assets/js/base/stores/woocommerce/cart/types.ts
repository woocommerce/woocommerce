/**
 * External dependencies
 */
import type {
	Cart,
	CartItem,
	CartVariationItem,
	ApiErrorResponse,
	CartResponseTotals,
} from '@woocommerce/types';
import type { Notice } from '@woocommerce/stores/store-notices';

/**
 * Internal dependencies
 */
import type { Selection } from '../types';

export type OptimisticCartItem = {
	key?: string | undefined;
	id: number;
	quantity: number;
	variation?: CartVariationItem[];
};

/**
 * The product `addCartItem` and `batchAddCartItems` add to the cart.
 */
export type AddCartItemPayload = {
	/** The product or variation id. The add actions refuse one that is not a positive whole number, such as the `null` of a scope with no product. */
	id: number | null;
	/** The amount to add to the cart. Defaults to 1 when omitted. */
	quantity?: number;
	/** The selected attributes, when the product is a variation. */
	variation?: Selection | null;
	/** Other `cart/add-item` props, such as those an extension accepts. */
	[ extensionProp: string ]: unknown;
};

export type CartUpdateOptions = { showCartUpdatesNotices?: boolean };

/**
 * The failure detail carried by a rejected `CartItemOutcome`.
 */
export type CartItemError = {
	/**
	 * Server error code for a per-item rejection (e.g.
	 * `woocommerce_rest_product_out_of_stock`), or the batcher's
	 * `unknown_error` fallback. Absent on whole-batch/transport failures.
	 */
	code?: string;
	/** Human-readable failure description, as HTML. Always non-empty. */
	message: string;
};

/**
 * The per-call outcome `addCartItem` and `updateCartItem` resolve with,
 * captured at the moment their own request settles (accepted or rejected). A
 * later throw in post-success processing (notices) never downgrades an
 * already-captured success into a failure.
 */
export type CartItemOutcome =
	{ success: true } | { success: false; error: CartItemError };

export type Store = {
	state: {
		restUrl: string;
		nonce: string;
		// Whether a cart update request is in progress.
		isCartUpdating?: boolean;
		findItemInCart: ( args: {
			id: number;
			key?: string | undefined;
			variation?: Selection | undefined;
		} ) => CartItem | OptimisticCartItem | undefined;
		cart: Omit< Cart, 'items' > & {
			items: ( OptimisticCartItem | CartItem )[];
			totals: CartResponseTotals;
		};
	};
	actions: {
		removeCartItem: ( key: string ) => Promise< void >;
		/**
		 * Sets the quantity of the cart line with the given key. Resolves the
		 * outcome and never rejects on a request failure. Rejects when `key`
		 * is missing.
		 */
		updateCartItem: (
			args: {
				key: string;
				quantity: number;
			},
			options?: CartUpdateOptions
		) => Promise< CartItemOutcome >;
		/**
		 * Adds `quantity` units (1 when omitted) of a product to the cart.
		 * Resolves the outcome and never rejects on a request failure or
		 * because of what the payload holds.
		 */
		addCartItem: (
			args: AddCartItemPayload,
			options?: CartUpdateOptions
		) => Promise< CartItemOutcome >;
		/**
		 * Adds several products to the cart in one cycle, each by its
		 * `quantity` (1 when omitted).
		 */
		batchAddCartItems: (
			items: AddCartItemPayload[],
			options?: CartUpdateOptions
		) => Promise< void >;
		// Todo: Check why if I switch to an async function here the types of the store stop working.
		refreshCart: () => Promise< void >;
		waitForIdle: () => Promise< void >;
		showNoticeError: ( error: Error | ApiErrorResponse ) => Promise< void >;
		updateNotices: (
			notices: Notice[],
			removeOthers?: boolean
		) => Promise< void >;
	};
};
