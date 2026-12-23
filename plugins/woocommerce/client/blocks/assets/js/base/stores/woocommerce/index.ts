/**
 * Registers the `woocommerce` store.
 *
 * Each file below contributes its members to the store through its own
 * `store( 'woocommerce', … )` call, so loading this module is what assembles
 * the store. These imports are side-effect-only: they survive production
 * tree-shaking only because `package.json` lists
 * `./assets/js/base/stores/woocommerce/**` in `sideEffects`.
 */
import './cart/notices';
import './cart/actions';
import './products';
import './product-scopes';

export type { WooCommerceConfig, SelectedAttributes, Selection } from './types';
export type { ProductDataState } from './products';
export type {
	ProductScopeDeclaration,
	ProductScope,
	DraftCartItem,
	ProductScopeRecord,
	ProductScopeTemplate,
	ProductScopesState,
} from './product-scopes';
export type {
	OptimisticCartItem,
	AddCartItemPayload,
	CartItemError,
	CartItemOutcome,
	Store,
} from './cart/types';
