/**
 * Client logic for cart lines and quantities: what the Store API cart routes
 * return for each kind of change when only WooCommerce's own callbacks run on
 * the cart's hooks, and the replay of the changes the server hasn't answered.
 * Which cases it covers is stated in `test/README.md`.
 */
export { computeChange } from './compute-change';
export { replayChanges } from './replay-changes';
export { CANT_TELL } from './types';
export type {
	CartChange,
	ComputedCart,
	Kind,
	Known,
	PermissionList,
	PermissionName,
	Permissions,
	ProductData,
	ProductInput,
	QuantityTarget,
	Replayed,
	ReplayedCart,
	ServerCart,
	ServerCartItem,
	Status,
} from './types';
