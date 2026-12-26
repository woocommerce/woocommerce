/**
 * External dependencies
 */
import type { Cart, CartItem } from '@woocommerce/types';
import type { Notice } from '@woocommerce/stores/store-notices';
import { getConfig } from '@wordpress/interactivity';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import type {
	Store,
	OptimisticCartItem,
	CartItemOutcome,
	AddCartItemPayload,
} from '../types';
import type { DraftCartItem, ProductScopesState } from '../../product-scopes';
import type { SelectedAttributes } from '../../types';
import { triggerAddedToCartEvent } from '../legacy-events';

type MockStore = { state: Store[ 'state' ]; actions: Store[ 'actions' ] };

let mockRegisteredStore: MockStore | null = null;
const mockState = {
	restUrl: 'https://example.com/wp-json/',
	nonce: 'test-nonce-123',
} as Store[ 'state' ];
const mockActions = {} as Store[ 'actions' ];
const mockOtherStates: Record< string, object > = {};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getConfig: jest.fn(),
		// No page publishes server state in these tests.
		getServerState: jest.fn( () => ( {} ) ),
		store: jest.fn( ( name: string, definition ) => {
			// The `woocommerce` store is assembled from several `store()`
			// calls, one per file, which the library merges into one store.
			// Mirror that: merge each call's `state` descriptors (e.g. the
			// `findItemInCart` selector) onto the shared mock state so the real
			// selector runs against seeded cart lines, and merge each call's
			// `actions` into one object that every call returns. Actions
			// registered by one file are then reachable from the others, and a
			// spy assigned to the object replaces the action for all of them.
			// Other namespaces (e.g. `woocommerce/products`) keep their own state.
			const state =
				name === 'woocommerce'
					? mockState
					: ( mockOtherStates[ name ] ??= {} );
			if ( definition?.state ) {
				Object.defineProperties(
					state,
					Object.getOwnPropertyDescriptors( definition.state )
				);
			}
			if ( name !== 'woocommerce' ) {
				return { state, actions: mockActions };
			}
			if ( definition?.actions ) {
				Object.defineProperties(
					mockActions,
					Object.getOwnPropertyDescriptors( definition.actions )
				);
			}
			mockRegisteredStore = {
				state: mockState,
				actions: mockActions,
			} as MockStore;
			return mockRegisteredStore;
		} ),
	} ),
	{ virtual: true }
);

jest.mock( '../legacy-events', () => ( {
	triggerAddedToCartEvent: jest.fn(),
} ) );

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

/**
 * Captured representation of a single mutation sent through the batch endpoint.
 */
type CapturedRequest = {
	/** The Store API path the mutation targeted, e.g. `/wc/store/v1/cart/add-item`. */
	path: string;
	/** The HTTP method of the mutation. */
	method: string;
	/** The parsed JSON body posted for the mutation. */
	body: OptimisticCartItem;
};

/**
 * Drives an Interactivity API async action generator to completion.
 *
 * Async actions are typed as `void` (or a resolved value) for consumers but
 * are generators internally. Each yielded value is awaited (resolving the
 * batched cart request and any dynamic imports) and the resolved value is fed
 * back into the generator until it is done.
 *
 * When a yielded promise rejects, the rejection is routed back into the
 * generator via `iterator.throw()` (mirroring the real Interactivity runtime),
 * so the action's own `try/catch` runs — e.g. `addCartItem` catching a capped
 * request and emitting an error notice. A rejection the generator does not
 * catch re-throws here so `await runAction(...)` still rejects.
 *
 * @param action The async action return value cast to a generator.
 * @return A promise resolving to the generator's final (`done`) return value.
 */
async function runAction( action: unknown ): Promise< unknown > {
	const iterator = action as Generator< unknown, unknown, unknown >;
	let next = iterator.next();
	while ( ! next.done ) {
		try {
			const resolved = await next.value;
			next = iterator.next( resolved );
		} catch ( error ) {
			// Feed the rejection into the generator so its try/catch handles it.
			next = iterator.throw( error );
		}
	}
	return next.value;
}

/**
 * Installs a `global.fetch` mock that records every mutation routed through the
 * batch endpoint and replies with canned successful responses.
 *
 * The mock answers two request shapes the store issues:
 * - The initial `GET /cart` refresh (no request body): returns an empty cart
 *   with a `Nonce` header so the store's nonce-ready gate resolves and queued
 *   mutations are allowed to flush.
 * - The batch `POST` (a `{ requests: [...] }` body): records each mutation and
 *   replies with one successful `responses` entry per request, each carrying
 *   the current optimistic cart as the server state. Echoing the optimistic
 *   cart makes the mutation queue commit (rather than roll back), so the
 *   optimistic line changes the action applied survive reconciliation.
 *
 * @return The array that accumulates captured mutation requests.
 */
function mockBatchFetch(): CapturedRequest[] {
	const captured: CapturedRequest[] = [];
	global.fetch = jest.fn(
		async ( _url: RequestInfo | URL, init?: RequestInit ) => {
			// The GET refresh has no body; reply with an empty cart and a nonce.
			if ( ! init?.body ) {
				return new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } ),
					{ headers: { Nonce: 'test-nonce-123' } }
				);
			}
			const parsed = JSON.parse( init.body as string ) as {
				requests: CapturedRequest[];
			};
			parsed.requests.forEach( ( request ) => captured.push( request ) );
			// Echo the post-optimistic cart so the queue commits it as the
			// server state instead of rolling back.
			const serverCart = JSON.parse( JSON.stringify( mockState.cart ) );
			const responses = parsed.requests.map( () => ( {
				status: 200,
				body: serverCart,
			} ) );
			return new Response( JSON.stringify( { responses } ), {
				headers: { Nonce: 'test-nonce-123' },
			} );
		}
	) as unknown as typeof fetch;
	return captured;
}

/**
 * Loads a fresh copy of the cart store, resolves its nonce gate, and returns
 * its registered actions.
 *
 * The module is re-required in isolation so each test starts from a clean
 * mutation queue and a fresh module-level nonce-ready promise. The initial
 * `refreshCart()` is then driven to completion so that the singleton
 * nonce-ready promise resolves and queued mutations are allowed to flush; tests
 * seed `state.cart` afterwards via {@link seedCart}.
 *
 * @return A promise resolving to the freshly registered cart store actions.
 */
async function loadCartStore(): Promise< Store[ 'actions' ] > {
	jest.isolateModules( () => require( '../../index' ) );
	const actions = mockRegisteredStore?.actions as Store[ 'actions' ];
	// Drive the refresh so the module-level nonce-ready promise resolves.
	await runAction( actions.refreshCart() );
	return actions;
}

/**
 * Seeds the shared mock state with the provided cart lines.
 *
 * @param items The cart lines to expose via `state.cart.items`.
 */
function seedCart( items: ( CartItem | OptimisticCartItem )[] ): void {
	mockState.cart = {
		items,
		totals: {},
		errors: [],
	} as unknown as Store[ 'state' ][ 'cart' ];
}

/**
 * Builds a minimal successful server cart payload from the provided lines.
 *
 * @param items The cart lines the server should report.
 * @return A cart object shaped like a successful Store API cart response.
 */
function makeServerCart( items: CartItem[] ): Cart {
	return {
		items,
		totals: {},
		errors: [],
	} as unknown as Cart;
}

/**
 * Installs a `global.fetch` mock whose batch responses return a caller-supplied
 * server cart instead of echoing the post-optimistic cart.
 *
 * This lets a test reproduce a server response that diverges from the
 * optimistic state — e.g. an add that the server resolves as a brand new
 * standalone line while leaving a matched keyed meta line at its pre-add
 * quantity. Each successful batch response carries `serverCart` as its body, so
 * it becomes the action's `result.data` used for the notice diff.
 *
 * @param serverCart The cart the batch endpoint should report as server state.
 */
function mockBatchFetchReturning( serverCart: Cart ): void {
	global.fetch = jest.fn(
		async ( _url: RequestInfo | URL, init?: RequestInit ) => {
			// The GET refresh has no body; reply with an empty cart and a nonce.
			if ( ! init?.body ) {
				return new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } ),
					{ headers: { Nonce: 'test-nonce-123' } }
				);
			}
			const parsed = JSON.parse( init.body as string ) as {
				requests: CapturedRequest[];
			};
			const responses = parsed.requests.map( () => ( {
				status: 200,
				body: serverCart,
			} ) );
			return new Response( JSON.stringify( { responses } ), {
				headers: { Nonce: 'test-nonce-123' },
			} );
		}
	) as unknown as typeof fetch;
}

/**
 * Replaces the registered `updateNotices` action with a spy and returns the
 * flat list of notices it receives across all invocations.
 *
 * The cart actions funnel every info/error notice through
 * `actions.updateNotices`, resolved by property access at call time on the
 * registered actions object. The caller `yield`s the result, and {@link
 * runAction} only `await`s each yielded value; a yielded generator object would
 * not be driven, so the spy records synchronously at call time and returns
 * `undefined`. The spy is installed after {@link loadCartStore}.
 *
 * @return The accumulating list of notices passed to `updateNotices`.
 */
function spyOnUpdateNotices(): Notice[] {
	const received: Notice[] = [];
	const actions = mockRegisteredStore?.actions as Store[ 'actions' ];
	actions.updateNotices = jest.fn( ( notices: Notice[] = [] ) => {
		received.push( ...notices );
		return undefined;
	} ) as unknown as Store[ 'actions' ][ 'updateNotices' ];
	return received;
}

/**
 * Replaces the registered `showNoticeError` action with a spy and returns the
 * list of errors it receives.
 *
 * The error/`catch` path of the cart actions surfaces a failed mutation by
 * calling `actions.showNoticeError( error )` — the error-notice boundary,
 * distinct from the auto-update info-notice boundary `actions.updateNotices`.
 * Asserting on this spy proves a genuine cap surfaced as an error notice rather
 * than an auto-update notice. The spy is installed after {@link loadCartStore}.
 *
 * @return The accumulating list of errors passed to `showNoticeError`.
 */
function spyOnShowNoticeError(): Error[] {
	const received: Error[] = [];
	const actions = mockRegisteredStore?.actions as Store[ 'actions' ];
	actions.showNoticeError = jest.fn( ( error: Error ) => {
		received.push( error );
		return undefined;
	} ) as unknown as Store[ 'actions' ][ 'showNoticeError' ];
	return received;
}

/**
 * Runs the real `showNoticeError` action whenever the store calls it, which the
 * library does in production, and records the notices it adds.
 *
 * @param actions The loaded actions.
 * @return A function that waits for the calls so far and gives the texts shown.
 */
function recordShownNotices(
	actions: Store[ 'actions' ]
): () => Promise< string[] > {
	const shown: string[] = [];
	const calls: Promise< unknown >[] = [];
	Object.assign( actions, {
		addNotice: ( { notice }: Notice ) => shown.push( notice ),
	} );
	const { showNoticeError } = actions;
	actions.showNoticeError = ( ( error: Error ) => {
		calls.push( runAction( showNoticeError( error ) ) );
	} ) as unknown as Store[ 'actions' ][ 'showNoticeError' ];
	return async () => {
		await Promise.all( calls );
		return shown;
	};
}

/**
 * Installs a `global.fetch` mock whose batch responses reject one targeted
 * mutation with an HTTP error status, reproducing a genuine server cap.
 *
 * The GET refresh still resolves the nonce gate. Each batch request whose body
 * targets `failForPath` gets a non-2xx response entry carrying the supplied
 * error `code`/`message`; every other request echoes the post-optimistic cart
 * as a success. A failed entry makes the mutation queue roll the optimistic
 * change back (no successful server state for it) and reject that request's
 * promise, which surfaces through the action's `catch` path.
 *
 * @param options             Failure configuration.
 * @param options.failForPath The Store API path whose mutation should fail,
 *                            e.g. `/wc/store/v1/cart/add-item`.
 * @param options.status      The HTTP status to report for the failed mutation.
 * @param options.code        The error code carried in the failed response body.
 * @param options.message     The human-readable error message in the body.
 * @return The array that accumulates captured mutation requests.
 */
function mockBatchFetchFailing( {
	failForPath,
	status = 400,
	code = 'woocommerce_rest_cart_product_no_stock',
	message = 'You cannot add that amount to the cart.',
}: {
	failForPath: string;
	status?: number;
	code?: string;
	message?: string;
} ): CapturedRequest[] {
	const captured: CapturedRequest[] = [];
	global.fetch = jest.fn(
		async ( _url: RequestInfo | URL, init?: RequestInit ) => {
			// The GET refresh has no body; reply with an empty cart and a nonce.
			if ( ! init?.body ) {
				return new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } ),
					{ headers: { Nonce: 'test-nonce-123' } }
				);
			}
			const parsed = JSON.parse( init.body as string ) as {
				requests: CapturedRequest[];
			};
			parsed.requests.forEach( ( request ) => captured.push( request ) );
			const serverCart = JSON.parse( JSON.stringify( mockState.cart ) );
			const responses = parsed.requests.map( ( request ) =>
				request.path === failForPath
					? { status, body: { code, message } }
					: { status: 200, body: serverCart }
			);
			return new Response( JSON.stringify( { responses } ), {
				headers: { Nonce: 'test-nonce-123' },
			} );
		}
	) as unknown as typeof fetch;
	return captured;
}

/**
 * Installs a `global.fetch` mock whose batch responses reject only the
 * mutation(s) targeting a specific product id, letting every other mutation
 * in the same batch succeed.
 *
 * Unlike {@link mockBatchFetchFailing} (which fails every request matching a
 * given path), this discriminates by the posted product id so two mutations
 * hitting the same endpoint (e.g. two `add-item` calls) can settle
 * differently within one batch — reproducing one accepted and one rejected
 * product in the same request cycle.
 *
 * @param options           Failure configuration.
 * @param options.failForId The product id whose mutation(s) should fail.
 * @param options.status    The HTTP status to report for the failed mutation.
 * @param options.code      The error code carried in the failed response body.
 * @param options.message   The human-readable error message in the body.
 */
function mockBatchFetchFailingProduct( {
	failForId,
	status = 400,
	code = 'woocommerce_rest_cart_product_no_stock',
	message = 'You cannot add that amount to the cart.',
}: {
	failForId: number;
	status?: number;
	code?: string;
	message?: string;
} ): void {
	global.fetch = jest.fn(
		async ( _url: RequestInfo | URL, init?: RequestInit ) => {
			// The GET refresh has no body; reply with an empty cart and a nonce.
			if ( ! init?.body ) {
				return new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } ),
					{ headers: { Nonce: 'test-nonce-123' } }
				);
			}
			const parsed = JSON.parse( init.body as string ) as {
				requests: CapturedRequest[];
			};
			const serverCart = JSON.parse( JSON.stringify( mockState.cart ) );
			const responses = parsed.requests.map( ( request ) =>
				request.body.id === failForId
					? { status, body: { code, message } }
					: { status: 200, body: serverCart }
			);
			return new Response( JSON.stringify( { responses } ), {
				headers: { Nonce: 'test-nonce-123' },
			} );
		}
	) as unknown as typeof fetch;
}

/**
 * Installs a `global.fetch` mock whose batch request fails entirely — a
 * non-2xx response to the outer `/batch` POST itself, not a per-item
 * rejection — reproducing a whole-batch/transport failure with no
 * per-product server error code.
 *
 * The GET refresh still resolves the nonce gate. The batch POST resolves with
 * a non-2xx HTTP status, which the mutation queue reports as one `Error`
 * (lacking a `code` property) shared by every tracked request in the cycle.
 */
function mockBatchFetchWholeBatchFailure(): void {
	global.fetch = jest.fn(
		async ( _url: RequestInfo | URL, init?: RequestInit ) => {
			// The GET refresh has no body; reply with an empty cart and a nonce.
			if ( ! init?.body ) {
				return new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } ),
					{ headers: { Nonce: 'test-nonce-123' } }
				);
			}
			// The whole batch request fails at the HTTP level (no per-item
			// responses are ever parsed).
			return new Response( 'Internal Server Error', { status: 500 } );
		}
	) as unknown as typeof fetch;
}

/**
 * The `quantityChanges` shape carried by the sync event's detail. Mirrors the
 * cart module's internal (unexported) `QuantityChanges` type.
 */
type QuantityChangesLike = {
	cartItemsPendingQuantity?: string[];
	cartItemsPendingDelete?: string[];
	productsPendingAdd?: number[];
};

/**
 * Installs a listener that captures every `wc-blocks_store_sync_required`
 * event dispatched on `window`, in dispatch order.
 *
 * @return An object with the accumulating `events` list and a `cleanup`
 *         function the caller must invoke once the test is done asserting,
 *         so the listener does not leak into later tests.
 */
function captureSyncEvents(): {
	events: Array< { type: string; quantityChanges: QuantityChangesLike } >;
	cleanup: () => void;
} {
	const events: Array< {
		type: string;
		quantityChanges: QuantityChangesLike;
	} > = [];
	const listener = ( event: Event ) => {
		events.push(
			(
				event as CustomEvent< {
					type: string;
					quantityChanges: QuantityChangesLike;
				} >
			 ).detail
		);
	};
	window.addEventListener( 'wc-blocks_store_sync_required', listener );
	return {
		events,
		cleanup: () =>
			window.removeEventListener(
				'wc-blocks_store_sync_required',
				listener
			),
	};
}

/**
 * A native cart event observed at its public DOM dispatch boundary.
 */
type NativeCartEventObservation = {
	/** A short name identifying which cart event was observed. */
	name: 'added' | 'sync';
	/** The event target at the point of dispatch. */
	target: EventTarget | null;
	/** Whether the event bubbles through the DOM. */
	bubbles: boolean;
	/** Whether a listener can cancel the event. */
	cancelable: boolean;
	/** The native custom-event detail payload. */
	detail: unknown;
};

/**
 * Captures native added-to-cart and store-sync events at their documented DOM
 * targets, preserving their dispatch order and event envelopes.
 *
 * @param onAdded Optional callback invoked synchronously from the added-event
 *                listener.
 * @param onSync  Optional callback invoked synchronously from the sync-event
 *                listener.
 * @return The observations and a cleanup callback that removes both listeners.
 */
function captureNativeCartEvents(
	onAdded?: () => void,
	onSync?: () => void
): {
	events: NativeCartEventObservation[];
	cleanup: () => void;
} {
	const events: NativeCartEventObservation[] = [];
	const capture = ( name: 'added' | 'sync' ) => ( event: Event ) => {
		events.push( {
			name,
			target: event.target,
			bubbles: event.bubbles,
			cancelable: event.cancelable,
			detail: ( event as CustomEvent< unknown > ).detail,
		} );
		if ( name === 'added' ) {
			onAdded?.();
		} else {
			onSync?.();
		}
	};
	const addedListener = capture( 'added' );
	const syncListener = capture( 'sync' );
	document.body.addEventListener( 'wc-blocks_added_to_cart', addedListener );
	window.addEventListener( 'wc-blocks_store_sync_required', syncListener );
	return {
		events,
		cleanup: () => {
			document.body.removeEventListener(
				'wc-blocks_added_to_cart',
				addedListener
			);
			window.removeEventListener(
				'wc-blocks_store_sync_required',
				syncListener
			);
		},
	};
}

/**
 * Waits for a macrotask boundary, letting every microtask (promise
 * `.then`/`.catch` chain) queued so far run to completion.
 *
 * Used after driving an action to its generator's `done` return value, since
 * the screen-reader announcement may still be chained on the a11y module's
 * import promise and settle in a microtask queued during — but not
 * necessarily flushed by the end of — the action's own settlement.
 *
 * @return A promise that resolves after the next macrotask tick.
 */
function flushMicrotasks(): Promise< void > {
	return new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

/**
 * Builds a minimal server-confirmed cart line carrying a key.
 *
 * @param overrides Partial cart-line fields to override the defaults.
 * @return A cart line suitable for seeding `state.cart.items`.
 */
function makeKeyedLine( overrides: Partial< CartItem > = {} ): CartItem {
	return {
		key: 'server-key-abc',
		id: 42,
		type: 'simple',
		quantity: 3,
		name: 'Test Product',
		sold_individually: false,
		variation: [],
		item_data: [],
		...overrides,
	} as CartItem;
}

describe( 'WooCommerce Cart Interactivity API Store', () => {
	beforeEach( () => {
		( getConfig as jest.Mock ).mockReturnValue( {} );
	} );

	afterEach( () => {
		jest.clearAllMocks();
		// `getConfig` may have been given a per-test `mockReturnValue` (e.g. to
		// configure `addedToCartText`); `clearAllMocks` only clears call
		// history, so reset it explicitly to avoid leaking config into later
		// tests.
		( getConfig as jest.Mock ).mockReset();
		delete ( mockState as Partial< Store[ 'state' ] > ).cart;
	} );

	it( 'refreshCart passes cache: no-store to fetch to prevent browser caching', () => {
		const mockFetch = jest
			.fn()
			.mockResolvedValue(
				new Response(
					JSON.stringify( { items: [], totals: {}, errors: [] } )
				)
			);
		global.fetch = mockFetch;

		jest.isolateModules( () => require( '../../index' ) );

		const iterator = mockRegisteredStore?.actions.refreshCart();

		// Async actions are typed as void for consumers, but are actually generators internally.
		( iterator as unknown as Iterator< void > ).next();

		expect( mockFetch ).toHaveBeenCalledWith(
			'https://example.com/wp-json/wc/store/v1/cart',
			expect.objectContaining( {
				method: 'GET',
				cache: 'no-store',
			} )
		);
	} );

	describe( 'refreshCart without restUrl in the interactivity state', () => {
		const originalRestUrl = mockState.restUrl;

		afterEach( () => {
			mockState.restUrl = originalRestUrl;
		} );

		it( 'skips the cart fetch instead of requesting a malformed URL', async () => {
			mockState.restUrl = '';
			const mockFetch = jest.fn();
			global.fetch = mockFetch;

			jest.isolateModules( () => require( '../../index' ) );
			await runAction( mockRegisteredStore?.actions.refreshCart() );

			expect( mockFetch ).not.toHaveBeenCalled();
		} );

		it( 'lets a queued mutation settle instead of waiting forever for a nonce', async () => {
			mockState.restUrl = '';
			global.fetch = jest
				.fn()
				.mockRejectedValue( new TypeError( 'Failed to fetch' ) );

			jest.isolateModules( () => require( '../../index' ) );
			const actions = mockRegisteredStore?.actions as Store[ 'actions' ];
			await runAction( actions.refreshCart() );
			seedCart( [] );

			const outcome = await Promise.race( [
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				).then( () => 'settled' ),
				new Promise( ( resolve ) =>
					setTimeout( () => resolve( 'pending' ), 500 )
				),
			] );

			expect( outcome ).toBe( 'settled' );
		} );
	} );

	describe( 'addCartItem endpoint selection', () => {
		it( 'issues add-item (never update-item) for an add that matches a keyed line by product id', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].path ).toBe( '/wc/store/v1/cart/add-item' );
			expect( captured[ 0 ].path ).not.toContain( 'update-item' );
		} );

		it( 'posts the requested delta (not the matched line absolute quantity) for an add against a keyed line', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( captured[ 0 ].body.quantity ).toBe( 1 );
			expect( captured[ 0 ].body.quantity ).not.toBe( 4 );
		} );

		it( 'accumulates the running optimistic delta across rapid adds', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			// Two rapid adds queued before the batch flushes. Each must
			// post its own delta (1) computed against the running optimistic
			// quantity, never an absolute quantity off the matched line.
			await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
			] );

			expect( captured ).toHaveLength( 2 );
			expect(
				captured.every( ( r ) => r.path.endsWith( 'add-item' ) )
			).toBe( true );
			expect( captured[ 0 ].body.quantity ).toBe( 1 );
			expect( captured[ 1 ].body.quantity ).toBe( 1 );
		} );

		it( 'never includes the matched line key in the request body for an add', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, key: 'server-key-abc' } ),
			] );

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( captured[ 0 ].body.key ).toBeUndefined();
		} );

		it( 'issues update-item with the absolute quantity for an updateCartItem key', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, key: 'server-key-abc' } ),
			] );

			await runAction(
				actions.updateCartItem( {
					key: 'server-key-abc',
					quantity: 5,
				} )
			);

			expect( captured[ 0 ].path ).toBe(
				'/wc/store/v1/cart/update-item'
			);
			expect( captured[ 0 ].body.quantity ).toBe( 5 );
			expect( captured[ 0 ].body.key ).toBe( 'server-key-abc' );
		} );

		it( 'optimistically bumps a matched keyed line in place on a re-add (no duplicate line)', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( mockState.cart.items ).toHaveLength( 1 );
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 4 );
		} );

		it( 'optimistically pushes a new line when no line matches an add', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.addCartItem( {
					id: 99,
					quantity: 2,
				} )
			);

			expect( mockState.cart.items ).toHaveLength( 2 );
			const added = mockState.cart.items.find(
				( item ) => item.id === 99
			);
			expect( added ).toBeDefined();
			expect( added?.quantity ).toBe( 2 );
		} );

		it( 'ignores the matched line item_data when deciding the endpoint and body for an add', async () => {
			const captured = mockBatchFetch();

			// Same product id and quantity, only item_data differs. The
			// add/update decision must not depend on item_data, so both adds
			// must produce an identical endpoint and request body.
			const richItemData = [
				{ key: 'subscription', value: 'monthly' },
			] as CartItem[ 'item_data' ];

			const withEmptyItemData = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, item_data: [] } ),
			] );
			await runAction(
				withEmptyItemData.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			const withRichItemData = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					id: 42,
					quantity: 3,
					item_data: richItemData,
				} ),
			] );
			await runAction(
				withRichItemData.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( captured ).toHaveLength( 2 );
			expect( captured[ 0 ].path ).toBe( '/wc/store/v1/cart/add-item' );
			expect( captured[ 1 ].path ).toBe( captured[ 0 ].path );
			expect( captured[ 1 ].body ).toEqual( captured[ 0 ].body );
		} );
	} );

	describe( 'isCartUpdating', () => {
		it( 'is true while a cart update request is in progress and false once it settles', async () => {
			mockBatchFetch();
			const batchFetch = global.fetch;
			const duringRequest: Array< boolean | undefined > = [];
			global.fetch = jest.fn(
				async ( url: RequestInfo | URL, init?: RequestInit ) => {
					if ( init?.body ) {
						duringRequest.push( mockState.isCartUpdating );
					}
					return batchFetch( url, init );
				}
			) as typeof fetch;
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, key: 'server-key-abc' } ),
			] );

			await runAction(
				actions.updateCartItem( {
					key: 'server-key-abc',
					quantity: 5,
				} )
			);

			expect( duringRequest ).toEqual( [ true ] );
			expect( mockState.isCartUpdating ).toBe( false );
		} );
	} );

	describe( 'addCartItem add-only contract', () => {
		it( 'posts exactly { id, quantity }', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );

			await runAction( actions.addCartItem( { id: 42, quantity: 3 } ) );

			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].path ).toBe( '/wc/store/v1/cart/add-item' );
			expect( captured[ 0 ].body ).toEqual( { id: 42, quantity: 3 } );
		} );

		it( 'posts exactly { id, quantity, variation } when a variation is given', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const variation = [ { attribute: 'Color', value: 'Red' } ];

			await runAction(
				actions.addCartItem( { id: 55, quantity: 2, variation } )
			);

			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].body ).toEqual( {
				id: 55,
				quantity: 2,
				variation,
			} );
		} );

		it( 'posts quantity 1 and adds one line of 1 when quantity is omitted', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );

			await runAction( actions.addCartItem( { id: 77 } ) );

			expect( captured[ 0 ].body ).toEqual( { id: 77, quantity: 1 } );
			expect( mockState.cart.items ).toHaveLength( 2 );
			expect(
				mockState.cart.items.find( ( item ) => item.id === 77 )
					?.quantity
			).toBe( 1 );
		} );
	} );

	describe( "adding a product scope's draft (use cases 1 and 10)", () => {
		const selection = [
			{ attribute: 'Color', value: 'blue' },
			{ attribute: 'Size', value: 'm' },
		];

		/**
		 * Loads the store with a named scope whose record holds a quantity of 2
		 * and a gift message, writes a selection through the scope, and returns
		 * the draft of that same scope object.
		 *
		 * @return The loaded actions and the draft, as the scope gives it.
		 */
		async function loadDraft() {
			const actions = await loadCartStore();
			// Written into the object the loaded stores read.
			Object.assign( mockOtherStates[ 'woocommerce/products' ], {
				products: {},
				productVariations: {},
			} );
			const state = mockState as Store[ 'state' ] & ProductScopesState;
			state.productScopes = {
				gift: {
					draftCartItem: {
						id: 22,
						quantity: 2,
						gift_message: 'Happy birthday',
					},
				},
			};
			const productScope = state.findProductScope( {
				productId: 22,
				scopeName: 'gift',
			} );
			productScope.variation = selection;
			const record = JSON.parse( JSON.stringify( state.productScopes ) );
			const draft = productScope.draftCartItem;
			if ( ! draft ) {
				throw new Error( 'The scope has no draft.' );
			}
			return { actions, state, record, draft };
		}

		it( 'addCartItem posts the draft once with its extension props, pushes a line of its own and leaves the record', async () => {
			const captured = mockBatchFetch();
			const { actions, state, record, draft } = await loadDraft();
			seedCart( [ makeKeyedLine( { key: 'K', id: 25, quantity: 1 } ) ] );

			const outcome = await runAction( actions.addCartItem( draft ) );

			expect( outcome ).toEqual( { success: true } );
			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].body ).toEqual( {
				id: 22,
				quantity: 2,
				variation: selection,
				gift_message: 'Happy birthday',
			} );
			const pending = state.cart.items[ 1 ];
			expect( pending ).toEqual( {
				id: 22,
				quantity: 2,
				variation: selection,
			} );
			expect( pending.variation ).not.toBe(
				state.productScopes.gift.draftCartItem.variation
			);
			expect( state.productScopes ).toEqual( record );

			await runAction(
				actions.updateCartItem( { key: 'K', quantity: 3 } )
			);
			expect( captured[ 1 ].path ).toBe(
				'/wc/store/v1/cart/update-item'
			);
			expect( state.cart.items[ 0 ].quantity ).toBe( 3 );
		} );

		it( 'posts what a kept draft has after its record is deleted, with no write in between', async () => {
			const captured = mockBatchFetch();
			const { actions, state, draft } = await loadDraft();
			seedCart( [] );

			delete state.productScopes.gift;
			await runAction( actions.addCartItem( draft ) );

			expect( captured[ 0 ].body ).toEqual( { id: 22, quantity: 1 } );
		} );

		it.each( [ 'addCartItem', 'batchAddCartItems' ] as const )(
			'%s posts and shows what a kept draft has when it is called, whatever changes while the add is pending',
			async ( action ) => {
				const captured = mockBatchFetch();
				const { actions, state, draft } = await loadDraft();
				const engraving = { lines: [ 'Happy' ] };
				draft.engraving = engraving;
				seedCart( [
					makeKeyedLine( { key: 'K', id: 25, quantity: 1 } ),
				] );

				const add = runAction(
					action === 'addCartItem'
						? actions.addCartItem( draft )
						: actions.batchAddCartItems( [ draft ] )
				);
				draft.quantity = 9;
				engraving.lines.push( 'birthday' );
				draft.variation = [ { attribute: 'Color', value: 'green' } ];
				delete state.productScopes.gift;
				await add;

				expect( captured.map( ( { body } ) => body ) ).toEqual( [
					{
						id: 22,
						quantity: 2,
						variation: selection,
						gift_message: 'Happy birthday',
						engraving: { lines: [ 'Happy' ] },
					},
				] );
				expect( state.cart.items[ 1 ] ).toEqual( {
					id: 22,
					quantity: 2,
					variation: selection,
				} );

				await runAction(
					actions.updateCartItem( { key: 'K', quantity: 3 } )
				);
				expect( state.cart.items[ 0 ].quantity ).toBe( 3 );
			}
		);

		it( 'batchAddCartItems posts each draft with its extension props', async () => {
			const captured = mockBatchFetch();
			const { actions, draft } = await loadDraft();
			seedCart( [] );

			await runAction(
				actions.batchAddCartItems( [
					draft,
					{ id: 25, variation: null },
				] )
			);

			expect( captured.map( ( request ) => request.body ) ).toEqual( [
				{
					id: 22,
					quantity: 2,
					variation: selection,
					gift_message: 'Happy birthday',
				},
				{ id: 25, quantity: 1 },
			] );
		} );

		it.each( [ 'addCartItem', 'batchAddCartItems' ] as const )(
			"%s raises the line of the variation a variable product's draft selects, with only the product's record loaded",
			async ( action ) => {
				const captured = mockBatchFetch();
				const { actions, state, draft } = await loadDraft();
				Object.assign( mockOtherStates[ 'woocommerce/products' ], {
					products: {
						22: {
							id: 22,
							type: 'variable',
							variations: [
								{
									id: 221,
									attributes: [
										{ name: 'Color', value: 'blue' },
										{ name: 'Size', value: 'm' },
									],
								},
							],
						},
					},
				} );
				seedCart( [
					makeKeyedLine( {
						key: 'V',
						id: 221,
						type: 'variation',
						quantity: 1,
						variation: [
							{
								raw_attribute: 'attribute_pa_color',
								attribute: 'Color',
								value: 'blue',
							},
							{
								raw_attribute: 'attribute_pa_size',
								attribute: 'Size',
								value: 'm',
							},
						],
					} ),
				] );
				let shownWhileSending: unknown;
				const batchFetch = global.fetch;
				global.fetch = jest.fn(
					async ( ...args: Parameters< typeof fetch > ) => {
						if ( args[ 1 ]?.body ) {
							shownWhileSending = state.cart.items.map(
								( line ) => [ line.key, line.id, line.quantity ]
							);
						}
						return batchFetch( ...args );
					}
				);

				await runAction(
					action === 'addCartItem'
						? actions.addCartItem( draft )
						: actions.batchAddCartItems( [ draft ] )
				);

				expect( captured[ 0 ].body ).toMatchObject( { id: 22 } );
				expect( shownWhileSending ).toEqual( [ [ 'V', 221, 3 ] ] );
			}
		);

		it( 'posts the declared selection when the list read from the draft was changed in place', async () => {
			const captured = mockBatchFetch();
			const { actions, state } = await loadDraft();
			seedCart( [] );
			const draft = state.findProductScope( {
				productId: 22,
				variation: selection,
				scopeName: 'picker',
			} ).draftCartItem as DraftCartItem;

			( draft.variation as SelectedAttributes[] )[ 1 ].value = 's';
			await runAction( actions.addCartItem( draft ) );

			expect( captured[ 0 ].body ).toEqual( {
				id: 22,
				quantity: 1,
				variation: selection,
			} );
		} );

		it( 'posts the text of a value the scope declares as a number', async () => {
			const captured = mockBatchFetch();
			const { actions, state } = await loadDraft();
			seedCart( [] );
			const [ color, size ] = selection;
			const { draftCartItem } = state.findProductScope( {
				productId: 22,
				variation: [
					color,
					{ ...size, value: 8 as unknown as string },
				],
			} );

			await runAction(
				actions.addCartItem( draftCartItem as AddCartItemPayload )
			);

			expect( captured[ 0 ].body.variation ).toEqual( [
				color,
				{ ...size, value: '8' },
			] );
		} );

		it( 'adds an id given as text as its number, to the line of that product', async () => {
			const captured = mockBatchFetch();
			const { actions, state } = await loadDraft();
			seedCart( [ makeKeyedLine( { key: 'K', id: 25, quantity: 1 } ) ] );

			await runAction(
				actions.addCartItem( { id: '25' as unknown as number } )
			);

			expect( captured[ 0 ].body ).toEqual( { id: 25, quantity: 1 } );
			expect(
				state.cart.items.map( ( { key, quantity } ) => [
					key,
					quantity,
				] )
			).toEqual( [ [ 'K', 2 ] ] );
		} );

		it( 'raises the line of a product written to the scope as text, with no second line and no notice', async () => {
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( { key: 'K', id: 25, quantity: 3 } ),
				] )
			);
			const { actions, state } = await loadDraft();
			const notices = spyOnUpdateNotices();
			seedCart( [ makeKeyedLine( { key: 'K', id: 25, quantity: 1 } ) ] );
			let shownWhileSending: unknown;
			const batchFetch = global.fetch;
			global.fetch = jest.fn(
				async ( ...args: Parameters< typeof fetch > ) => {
					shownWhileSending = state.cart.items.map(
						( { key, quantity } ) => [ key, quantity ]
					);
					return batchFetch( ...args );
				}
			);
			const productScope = state.findProductScope( {
				productId: 22,
				scopeName: 'gift',
			} );

			productScope.productId = '25' as unknown as number;
			await runAction(
				actions.addCartItem(
					productScope.draftCartItem as AddCartItemPayload
				)
			);

			expect( shownWhileSending ).toEqual( [ [ 'K', 3 ] ] );
			expect( notices ).toEqual( [] );
		} );

		it.each( [
			[ 'null', null ],
			[ 'a single payload', { id: 25 } ],
		] )(
			'batchAddCartItems adds nothing, shows no notice and logs an error for %s in place of a list',
			async ( _, items ) => {
				const captured = mockBatchFetch();
				const { actions, state } = await loadDraft();
				const errors = spyOnShowNoticeError();
				const notices = spyOnUpdateNotices();
				seedCart( [
					makeKeyedLine( { key: 'K', id: 25, quantity: 1 } ),
				] );
				const cart = JSON.parse( JSON.stringify( state.cart ) );

				await runAction(
					actions.batchAddCartItems(
						items as unknown as AddCartItemPayload[]
					)
				);

				expect( captured ).toHaveLength( 0 );
				expect( state.cart ).toEqual( cart );
				expect( errors ).toEqual( [] );
				expect( notices ).toEqual( [] );
				expect( console ).toHaveErroredWith(
					'batchAddCartItems: a list of products is required.'
				);
			}
		);

		it( "posts the draft of a scope that declares a variation in the cart with no value for an attribute, and gives the server's answer", async () => {
			const error = {
				code: 'woocommerce_rest_missing_variation_data',
				message: 'Missing attributes for variable product.',
			};
			const captured = mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/add-item',
				...error,
			} );
			const { actions, state } = await loadDraft();
			const shown = recordShownNotices( actions );
			const variation = [
				{ attribute: 'Color', value: 'blue' },
				{ attribute: 'Size', value: null as unknown as string },
			];
			seedCart( [
				makeKeyedLine( {
					id: 101,
					type: 'variation',
					variation: [
						{
							raw_attribute: 'attribute_pa_color',
							attribute: 'Color',
							value: 'Blue',
						},
						{
							raw_attribute: 'attribute_pa_size',
							attribute: 'Size',
							value: 'M',
						},
					],
				} ),
			] );

			const outcome = await runAction(
				actions.addCartItem(
					state.findProductScope( { productId: 101, variation } )
						.draftCartItem as AddCartItemPayload
				)
			);

			expect( captured.map( ( { body } ) => body ) ).toEqual( [
				{ id: 101, quantity: 1, variation },
			] );
			expect( outcome ).toEqual( { success: false, error } );
			expect( await shown() ).toEqual( [ error.message ] );
			// The notice action logs the error.
			expect( console ).toHaveErrored();
		} );

		describe( 'with no product', () => {
			const missingProduct =
				'Dieses Produkt kann nicht hinzugefügt werden.';

			beforeEach( () => {
				( getConfig as jest.Mock ).mockReturnValue( {
					errorMessages: { missing_product: missingProduct },
				} );
			} );

			it.each( [
				[ 'a null payload', null ],
				[ 'a payload with no id', { quantity: 2 } ],
				[ 'a payload with a null id', { id: null, quantity: 2 } ],
				[ 'a payload with an id of 0', { id: 0 } ],
				[ 'a payload with an empty text as its id', { id: '' } ],
				[ 'a payload whose id is not a number', { id: 'abc' } ],
			] )(
				'addCartItem refuses %s with the configured notice, before anything is posted or shown',
				async ( _, payload ) => {
					const captured = mockBatchFetch();
					const { actions, state } = await loadDraft();
					const shown = recordShownNotices( actions );
					seedCart( [] );

					const outcome = await runAction(
						actions.addCartItem( payload as AddCartItemPayload )
					);

					expect( outcome ).toEqual( {
						success: false,
						error: {
							code: 'missing_product',
							message: missingProduct,
						},
					} );
					expect( captured ).toHaveLength( 0 );
					expect( state.cart.items ).toHaveLength( 0 );
					expect( await shown() ).toEqual( [ missingProduct ] );
					// The notice action logs the error.
					expect( console ).toHaveErrored();
				}
			);

			it( "addCartItem refuses a scope's draft after null is written as its product", async () => {
				const captured = mockBatchFetch();
				const { actions, state } = await loadDraft();
				const shown = recordShownNotices( actions );
				seedCart( [] );
				const chooser = state.findProductScope( {
					productId: 22,
					scopeName: 'chooser',
				} );

				chooser.productId = null;
				await runAction(
					actions.addCartItem(
						chooser.draftCartItem as AddCartItemPayload
					)
				);

				expect( captured ).toHaveLength( 0 );
				expect( state.cart.items ).toHaveLength( 0 );
				expect( await shown() ).toEqual( [ missingProduct ] );
				expect( console ).toHaveErrored();
			} );

			it( "batchAddCartItems shows the configured notice for a cart row's draft and an id of 0, and adds the other items", async () => {
				const captured = mockBatchFetch();
				const { actions, state } = await loadDraft();
				const notices = spyOnUpdateNotices();
				seedCart( [] );
				const { draftCartItem } = state.findProductScope( {
					cartItemKey: 'K',
				} );

				await runAction(
					actions.batchAddCartItems( [
						draftCartItem as unknown as AddCartItemPayload,
						{ id: 25 },
						{ id: 0 },
					] )
				);

				expect( captured.map( ( { body } ) => body ) ).toEqual( [
					{ id: 25, quantity: 1 },
				] );
				expect( state.cart.items.map( ( { id } ) => id ) ).toEqual( [
					25,
				] );
				const notice = {
					notice: missingProduct,
					type: 'error',
					dismissible: true,
				};
				expect( notices ).toEqual( [ notice, notice ] );
			} );
		} );

		it( 'refuses an add in English on a page without the configured texts', async () => {
			const { actions } = await loadDraft();
			const shown = recordShownNotices( actions );

			await runAction( actions.addCartItem( { id: null } ) );

			expect( await shown() ).toEqual( [
				'This product cannot be added to the cart.',
			] );
			expect( console ).toHaveErrored();
		} );

		it.each( [ 'invalid_payload', 'missing_product' ] )(
			"both actions show the message of an error the server answers with the code of the store's own refusal, %s",
			async ( code ) => {
				const message =
					'The gift message is longer than 80 characters.';
				( getConfig as jest.Mock ).mockReturnValue( {
					errorMessages: { [ code ]: 'The text of a refusal.' },
				} );
				mockBatchFetchFailing( {
					failForPath: '/wc/store/v1/cart/add-item',
					code,
					message,
				} );
				const { actions, draft } = await loadDraft();
				const shown = recordShownNotices( actions );
				const notices = spyOnUpdateNotices();
				seedCart( [] );

				await runAction( actions.addCartItem( draft ) );
				await runAction( actions.batchAddCartItems( [ draft ] ) );

				expect( await shown() ).toEqual( [ message ] );
				expect( notices.map( ( { notice } ) => notice ) ).toEqual( [
					message,
				] );
				// The notice action logs the error.
				expect( console ).toHaveErrored();
			}
		);

		describe( 'with a payload that cannot be sent', () => {
			const invalidPayload =
				'Dieses Produkt kann nicht hinzugefügt werden.';
			const circular: AddCartItemPayload = { id: 22 };
			circular.engraving = { of: circular };
			const payloads: [ string, AddCartItemPayload ][] = [
				[ 'a prop that refers back to its payload', circular ],
				[ 'a BigInt', { id: 22, serial: BigInt( 1 ) } ],
				[
					'an empty entry in its selection',
					{
						id: 22,
						variation: [ null ] as unknown as SelectedAttributes[],
					},
				],
				...[ null, 'text', 5, [ 'text' ] ].map(
					( copy ): [ string, AddCartItemPayload ] => [
						`a toJSON that gives ${ JSON.stringify( copy ) }`,
						{
							id: 22,
							variation: selection,
							gift_message: 'Happy birthday',
							toJSON: () => copy,
						},
					]
				),
			];

			beforeEach( () => {
				( getConfig as jest.Mock ).mockReturnValue( {
					errorMessages: { invalid_payload: invalidPayload },
				} );
			} );

			it.each( payloads )(
				'addCartItem refuses %s with the configured notice, before anything is posted or shown',
				async ( _, payload ) => {
					const captured = mockBatchFetch();
					const { actions, state } = await loadDraft();
					const shown = recordShownNotices( actions );
					seedCart( [] );

					const outcome = await runAction(
						actions.addCartItem( payload )
					);

					expect( outcome ).toEqual( {
						success: false,
						error: {
							code: 'invalid_payload',
							message: invalidPayload,
						},
					} );
					expect( captured ).toHaveLength( 0 );
					expect( state.cart.items ).toHaveLength( 0 );
					expect( await shown() ).toEqual( [ invalidPayload ] );
					// The refusal, and the raw error for the block's author.
					expect( console ).toHaveErrored();
				}
			);

			it.each( payloads )(
				'batchAddCartItems shows the configured notice for %s and adds the items before and after it',
				async ( _, payload ) => {
					const captured = mockBatchFetch();
					const { actions, state } = await loadDraft();
					const notices = spyOnUpdateNotices();
					seedCart( [] );

					await runAction(
						actions.batchAddCartItems( [
							{ id: 25 },
							payload,
							{ id: 23 },
						] )
					);

					expect( captured.map( ( { body } ) => body ) ).toEqual( [
						{ id: 25, quantity: 1 },
						{ id: 23, quantity: 1 },
					] );
					expect( state.cart.items.map( ( { id } ) => id ) ).toEqual(
						[ 25, 23 ]
					);
					expect( notices ).toEqual( [
						{
							notice: invalidPayload,
							type: 'error',
							dismissible: true,
						},
					] );
					expect( console ).toHaveErrored();
				}
			);
		} );
	} );

	describe( 'numeric-string amounts to add', () => {
		/**
		 * Installs {@link mockBatchFetch} and records, for each batch request,
		 * the quantity of line `K` the store shows while the request is in
		 * flight.
		 *
		 * @return The captured requests and the recorded quantities.
		 */
		function mockBatchFetchRecordingLineK(): {
			captured: CapturedRequest[];
			shownWhileSending: unknown[];
		} {
			const captured = mockBatchFetch();
			const batchFetch = global.fetch;
			const shownWhileSending: unknown[] = [];
			global.fetch = jest.fn(
				async ( ...args: Parameters< typeof fetch > ) => {
					if ( args[ 1 ]?.body ) {
						shownWhileSending.push(
							mockState.cart.items.find(
								( item ) => item.key === 'K'
							)?.quantity
						);
					}
					return batchFetch( ...args );
				}
			) as typeof fetch;
			return { captured, shownWhileSending };
		}

		it( 'addCartItem raises the line by the number and posts the number', async () => {
			const { captured, shownWhileSending } =
				mockBatchFetchRecordingLineK();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 1 } ) ] );

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: '2' as unknown as number,
				} )
			);

			expect( shownWhileSending ).toEqual( [ 3 ] );
			expect( captured[ 0 ].body.quantity ).toBe( 2 );
		} );

		it( 'batchAddCartItems raises the line by the number and posts the number', async () => {
			const { captured, shownWhileSending } =
				mockBatchFetchRecordingLineK();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 1 } ) ] );

			await runAction(
				actions.batchAddCartItems( [
					{ id: 42, quantity: '2' as unknown as number },
				] )
			);

			expect( shownWhileSending ).toEqual( [ 3 ] );
			expect( captured[ 0 ].body.quantity ).toBe( 2 );
		} );
	} );

	describe( 'variation lines', () => {
		it( 'raises only the line of the variation with the same attributes before the server replies', async () => {
			const captured = mockBatchFetch();
			const batchFetch = global.fetch;
			const shownWhileSending: Record< string, number >[] = [];
			global.fetch = jest.fn(
				async ( ...args: Parameters< typeof fetch > ) => {
					if ( args[ 1 ]?.body ) {
						shownWhileSending.push(
							Object.fromEntries(
								mockState.cart.items.map( ( item ) => [
									item.key,
									item.quantity,
								] )
							)
						);
					}
					return batchFetch( ...args );
				}
			) as typeof fetch;
			const actions = await loadCartStore();
			const variationLine = ( key: string, value: string ) =>
				makeKeyedLine( {
					key,
					id: 55,
					type: 'variation',
					quantity: 1,
					variation: [
						{
							attribute: 'Color',
							raw_attribute: 'attribute_color',
							value,
						},
					],
				} );
			seedCart( [
				variationLine( 'R', 'Red' ),
				variationLine( 'B', 'Blue' ),
			] );

			await runAction(
				actions.addCartItem( {
					id: 55,
					quantity: 2,
					variation: [ { attribute: 'Color', value: 'Blue' } ],
				} )
			);

			expect( captured ).toHaveLength( 1 );
			expect( shownWhileSending ).toEqual( [ { R: 1, B: 3 } ] );
		} );
	} );

	describe( 'updateCartItem', () => {
		it( 'posts the rendered line with the new quantity as the update-item body', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			const line = makeKeyedLine( { key: 'K', id: 42, quantity: 2 } );
			seedCart( [ line ] );

			await runAction(
				actions.updateCartItem( { key: 'K', quantity: 3 } )
			);

			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].body ).toEqual( { ...line, quantity: 3 } );
		} );

		it( 'resolves { success: true } and keeps the server quantity when the Store API accepts the update', async () => {
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( { key: 'K', id: 42, quantity: 3 } ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );

			// The server sets 3 for the 5 requested, so the line shows its quantity.
			const outcome = await runAction(
				actions.updateCartItem( { key: 'K', quantity: 5 } )
			);

			expect( outcome ).toEqual( { success: true } );
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 3 );
		} );

		it( 'resolves { success: false, error } with the server code and message, shows an error notice and restores the line when the Store API rejects the update', async () => {
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/update-item',
				status: 409,
				code: 'woocommerce_rest_cart_invalid_key',
				message: 'Cart item no longer exists or is invalid.',
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );
			const errors = spyOnShowNoticeError();

			const outcome = await runAction(
				actions.updateCartItem( { key: 'K', quantity: 3 } )
			);

			expect( outcome ).toEqual( {
				success: false,
				error: {
					code: 'woocommerce_rest_cart_invalid_key',
					message: 'Cart item no longer exists or is invalid.',
				},
			} );
			expect( errors ).toHaveLength( 1 );
			expect( errors[ 0 ].message ).toBe(
				'Cart item no longer exists or is invalid.'
			);
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 2 );
			expect( triggerAddedToCartEvent ).not.toHaveBeenCalled();
		} );

		it( 'resolves { success: false, error } with a message and no code, shows an error notice and restores the line when the whole request fails', async () => {
			mockBatchFetchWholeBatchFailure();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );
			const errors = spyOnShowNoticeError();

			const outcome = await runAction(
				actions.updateCartItem( { key: 'K', quantity: 3 } )
			);

			// `toEqual` fails on any defined `code`, so this also proves it is absent.
			expect( outcome ).toEqual( {
				success: false,
				error: { message: expect.stringMatching( /\S/ ) },
			} );
			expect( errors ).toHaveLength( 1 );
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 2 );
		} );

		it( 'resolves each of two updates sent together with its own outcome', async () => {
			mockBatchFetchFailingProduct( {
				failForId: 99,
				status: 409,
				code: 'woocommerce_rest_cart_invalid_key',
				message: 'Cart item no longer exists or is invalid.',
			} );
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'A', id: 42, quantity: 1 } ),
				makeKeyedLine( { key: 'B', id: 99, quantity: 1 } ),
			] );
			spyOnShowNoticeError();

			const [ acceptedOutcome, rejectedOutcome ] = await Promise.all( [
				runAction(
					actions.updateCartItem( { key: 'A', quantity: 2 } )
				),
				runAction(
					actions.updateCartItem( { key: 'B', quantity: 2 } )
				),
			] );

			const batchRequests = (
				global.fetch as jest.Mock
			 ).mock.calls.filter( ( [ , init ] ) => init?.body );
			expect( batchRequests ).toHaveLength( 1 );
			expect( acceptedOutcome ).toEqual( { success: true } );
			expect( rejectedOutcome ).toEqual( {
				success: false,
				error: {
					code: 'woocommerce_rest_cart_invalid_key',
					message: 'Cart item no longer exists or is invalid.',
				},
			} );
		} );

		it( 'rejects without a request or a change to state.cart when no key is given', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			const line = makeKeyedLine( { key: 'K', id: 42, quantity: 2 } );
			seedCart( [ line ] );
			const cartBefore = JSON.parse( JSON.stringify( mockState.cart ) );
			const fetchCallsBefore = ( global.fetch as jest.Mock ).mock.calls
				.length;

			await expect(
				runAction(
					actions.updateCartItem( {
						quantity: 3,
					} as unknown as Parameters<
						Store[ 'actions' ][ 'updateCartItem' ]
					>[ 0 ] )
				)
			).rejects.toThrow();
			await flushMicrotasks();

			expect( captured ).toHaveLength( 0 );
			expect( ( global.fetch as jest.Mock ).mock.calls.length ).toBe(
				fetchCallsBefore
			);
			expect( mockState.cart ).toEqual( cartBefore );
		} );
	} );

	describe( 'updateCartItem showCartUpdatesNotices', () => {
		/**
		 * Installs a batch response that sets the line to 3 instead of the 5
		 * requested and reports one `cart.errors` entry, and returns the
		 * seeded store's actions.
		 *
		 * @return The cart store actions.
		 */
		async function loadWithCappedUpdate(): Promise< Store[ 'actions' ] > {
			mockBatchFetchReturning( {
				items: [ makeKeyedLine( { key: 'K', id: 42, quantity: 3 } ) ],
				totals: {},
				errors: [
					{
						code: 'woocommerce_rest_cart_coupon_error',
						message: 'The coupon has expired.',
					},
				],
			} as unknown as Cart );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );
			return actions;
		}

		it( 'shows no info or cart.errors notice and leaves the shown notices in place when off', async () => {
			const actions = await loadWithCappedUpdate();
			const notices = spyOnUpdateNotices();

			const outcome = await runAction(
				actions.updateCartItem(
					{ key: 'K', quantity: 5 },
					{ showCartUpdatesNotices: false }
				)
			);

			expect( outcome ).toEqual( { success: true } );
			expect( actions.updateNotices ).not.toHaveBeenCalled();
			expect( notices ).toHaveLength( 0 );
		} );

		it( 'replaces the shown notices with the quantity-changed and cart.errors notices by default', async () => {
			const actions = await loadWithCappedUpdate();
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.updateCartItem( { key: 'K', quantity: 5 } )
			);

			expect( actions.updateNotices ).toHaveBeenCalledTimes( 1 );
			expect( actions.updateNotices ).toHaveBeenCalledWith(
				expect.any( Array ),
				true
			);
			expect( notices ).toEqual( [
				expect.objectContaining( {
					notice: 'The quantity of "Test Product" was changed to 3.',
					type: 'notice',
				} ),
				expect.objectContaining( {
					notice: 'The coupon has expired.',
					type: 'error',
				} ),
			] );
		} );

		it( 'still shows the rejection error notice when off', async () => {
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/update-item',
				status: 400,
				message: 'You cannot add that amount to the cart.',
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );
			const errors = spyOnShowNoticeError();

			await runAction(
				actions.updateCartItem(
					{ key: 'K', quantity: 3 },
					{ showCartUpdatesNotices: false }
				)
			);

			expect( errors ).toHaveLength( 1 );
			expect( errors[ 0 ].message ).toBe(
				'You cannot add that amount to the cart.'
			);
		} );

		it( 'still fires the added-to-cart event, the sync event and the announcement when off', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'K', id: 42, quantity: 2 } ) ] );
			spyOnUpdateNotices();
			const { events, cleanup } = captureSyncEvents();

			await runAction(
				actions.updateCartItem(
					{ key: 'K', quantity: 3 },
					{ showCartUpdatesNotices: false }
				)
			);
			await flushMicrotasks();

			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				cartItemsPendingQuantity: [ 'K' ],
			} );
			expect( speak ).toHaveBeenCalledWith(
				'Added to your cart.',
				'polite'
			);

			cleanup();
		} );
	} );

	describe( 'addCartItem resolved outcome', () => {
		it( 'resolves { success: true } when the Store API accepts the request', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			const outcome = await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( outcome ).toEqual( { success: true } );
		} );

		it( 'resolves { success: false, error: { code, message } } carrying the server-supplied code and message on a per-item rejection, without the promise rejecting', async () => {
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/add-item',
				status: 400,
				code: 'woocommerce_rest_product_out_of_stock',
				message: 'You cannot add that amount to the cart.',
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			spyOnShowNoticeError();

			const outcome = await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( outcome ).toEqual( {
				success: false,
				error: {
					code: 'woocommerce_rest_product_out_of_stock',
					message: 'You cannot add that amount to the cart.',
				},
			} );
		} );

		it( 'resolves { success: false, error } with a non-empty message and no code on a whole-batch/transport failure', async () => {
			mockBatchFetchWholeBatchFailure();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			spyOnShowNoticeError();

			const outcome = ( await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			) ) as CartItemOutcome;

			if ( outcome.success ) {
				throw new Error(
					'expected a failure outcome for a whole-batch/transport failure'
				);
			}
			expect( typeof outcome.error.message ).toBe( 'string' );
			expect( outcome.error.message.length ).toBeGreaterThan( 0 );
			expect( outcome.error.code ).toBeUndefined();
		} );

		it( 'resolves each call in a shared batch with only its own product outcome, never a shared or last-write-wins value', async () => {
			mockBatchFetchFailingProduct( {
				failForId: 99,
				code: 'woocommerce_rest_cart_product_no_stock',
				message: 'You cannot add that amount to the cart.',
			} );
			const actions = await loadCartStore();
			seedCart( [] );
			spyOnShowNoticeError();

			const [ acceptedOutcome, rejectedOutcome ] = await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 99,
						quantity: 1,
					} )
				),
			] );

			expect( acceptedOutcome ).toEqual( { success: true } );
			expect( rejectedOutcome ).toEqual( {
				success: false,
				error: {
					code: 'woocommerce_rest_cart_product_no_stock',
					message: 'You cannot add that amount to the cart.',
				},
			} );
		} );

		it( 'still resolves { success: true } when a step after the successful request throws (post-success client bug)', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			spyOnShowNoticeError();
			// Simulate a client bug in post-success processing (e.g. a notices
			// import rejection or a11y chunk-load failure): the captured
			// success outcome must survive this throw.
			actions.updateNotices = jest.fn( () => {
				throw new Error( 'post-success client bug' );
			} ) as unknown as Store[ 'actions' ][ 'updateNotices' ];

			const outcome = await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( outcome ).toEqual( { success: true } );
		} );

		it( 'resolves { success: true } and omits unrelated cart.errors from the outcome', async () => {
			mockBatchFetchReturning( {
				items: [ makeKeyedLine( { id: 42, quantity: 4 } ) ],
				totals: {},
				errors: [
					{
						code: 'woocommerce_rest_cart_coupon_error',
						message: 'The coupon has expired.',
					},
				],
			} as unknown as Cart );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			const outcome = await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( outcome ).toEqual( { success: true } );
		} );
	} );

	describe( 'batchAddCartItems endpoint selection', () => {
		it( 'issues add-item (never update-item) for a batch item that matches a keyed line by product id', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect( captured ).toHaveLength( 1 );
			expect( captured[ 0 ].path ).toBe( '/wc/store/v1/cart/add-item' );
			expect( captured[ 0 ].path ).not.toContain( 'update-item' );
		} );

		it( 'posts the requested delta (not the matched line absolute quantity) for a batch item against a keyed line', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect( captured[ 0 ].body.quantity ).toBe( 1 );
			expect( captured[ 0 ].body.quantity ).not.toBe( 4 );
		} );

		it( 'never includes the matched line key in the request body for a batch item', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, key: 'server-key-abc' } ),
			] );

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect( captured[ 0 ].body.key ).toBeUndefined();
		} );

		it( 'posts each item as exactly { id, quantity } or { id, quantity, variation }, with quantity 1 when omitted', async () => {
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { id: 42, quantity: 3, key: 'server-key-abc' } ),
			] );
			const variation = [ { attribute: 'Color', value: 'Red' } ];

			await runAction(
				actions.batchAddCartItems( [
					{ id: 42, quantity: 2 },
					{ id: 55, quantity: 1, variation },
					{ id: 66 },
				] )
			);

			expect( captured.map( ( request ) => request.path ) ).toEqual( [
				'/wc/store/v1/cart/add-item',
				'/wc/store/v1/cart/add-item',
				'/wc/store/v1/cart/add-item',
			] );
			expect( captured.map( ( request ) => request.body ) ).toEqual( [
				{ id: 42, quantity: 2 },
				{ id: 55, quantity: 1, variation },
				{ id: 66, quantity: 1 },
			] );
		} );

		it( 'derives the add-item delta identically to the single-item addCartItem path', async () => {
			// Same seeded keyed line and same request through both
			// paths must produce the same endpoint and posted quantity.
			const singleCaptured = mockBatchFetch();
			const singleActions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			await runAction(
				singleActions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			const batchCaptured = mockBatchFetch();
			const batchActions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			await runAction(
				batchActions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect( batchCaptured ).toHaveLength( 1 );
			expect( singleCaptured ).toHaveLength( 1 );
			expect( batchCaptured[ 0 ].path ).toBe( singleCaptured[ 0 ].path );
			expect( batchCaptured[ 0 ].body.quantity ).toBe(
				singleCaptured[ 0 ].body.quantity
			);
			expect( batchCaptured[ 0 ].body.key ).toBe(
				singleCaptured[ 0 ].body.key
			);
		} );

		it( 'optimistically bumps a matched keyed line in place on a batch re-add (no duplicate line)', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect( mockState.cart.items ).toHaveLength( 1 );
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 4 );
		} );

		it( 'optimistically pushes a new line when no line matches a batch item', async () => {
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 99,
						quantity: 2,
					},
				] )
			);

			expect( mockState.cart.items ).toHaveLength( 2 );
			const added = mockState.cart.items.find(
				( item ) => item.id === 99
			);
			expect( added ).toBeDefined();
			expect( added?.quantity ).toBe( 2 );
		} );
	} );

	describe( 'notice-diff suppression for meta-only adds', () => {
		// The quantity-changed info notice template the auto-UPDATE branch emits.
		const QUANTITY_CHANGED = 'was changed to';

		it( 'emits no quantity-changed notice for an add resolved server-side as a new standalone line', async () => {
			// The product is present only as a single keyed meta line at qty 3.
			// An add optimistically bumps that line to 4, but the server
			// keeps the meta line at 3 and adds a separate standalone line. The
			// pre-add baseline (3) must be compared against the server
			// quantity (3) so no spurious "quantity changed" notice fires.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 3,
					} ),
					makeKeyedLine( {
						key: 'server-key-new',
						id: 42,
						quantity: 1,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'emits no quantity-changed notice when only the first of two meta lines for the same product is bumped optimistically', async () => {
			// The product is present as two distinct keyed meta lines (qty 3 and
			// qty 2). An add matches and optimistically bumps only the
			// first line (server-key-1) to 4. The server keeps both meta lines at
			// their pre-add quantities and adds a separate standalone line. The
			// bumped line's pre-optimistic baseline (3) must be diffed against the
			// server quantity (3) so no spurious notice fires; the untouched
			// second line (still 2 in both snapshots) must not notify either.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-1',
						id: 42,
						quantity: 3,
					} ),
					makeKeyedLine( {
						key: 'server-key-2',
						id: 42,
						quantity: 2,
					} ),
					makeKeyedLine( {
						key: 'server-key-new',
						id: 42,
						quantity: 1,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-1', id: 42, quantity: 3 } ),
				makeKeyedLine( { key: 'server-key-2', id: 42, quantity: 2 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'still emits the quantity-changed notice for an updateCartItem change returned at its pre-stepper quantity', async () => {
			// An update (explicit key + absolute quantity) is never recorded
			// in the suppression set, so the override does not apply. The
			// server returning the line at its pre-stepper quantity (3) must still
			// diff against the post-optimistic snapshot (5) and notify.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 3,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.updateCartItem( {
					key: 'server-key-abc',
					quantity: 5,
				} )
			);

			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( true );
		} );

		it( 'still emits the quantity-changed notice when an add-bumped line diverges from its captured baseline', async () => {
			// A genuine concurrent server change: the matched keyed line is
			// reported at quantity 7, which differs from its pre-optimistic
			// baseline of 3. The notice must still fire for that line.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 7,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect(
				notices.some(
					( n ) =>
						n.notice.includes( QUANTITY_CHANGED ) &&
						n.notice.includes( '7' )
				)
			).toBe( true );
		} );

		it( 'suppresses the notice for a batch add resolved server-side as a new standalone line', async () => {
			// Same meta-only scenario through the batch path: the matched keyed
			// line is bumped optimistically to 4, the server keeps it at 3 and
			// adds a standalone line. The batch must capture the baseline (3) and
			// suppress the spurious notice.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 3,
					} ),
					makeKeyedLine( {
						key: 'server-key-new',
						id: 42,
						quantity: 1,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.batchAddCartItems( [
					{
						id: 42,
						quantity: 1,
					},
				] )
			);

			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'suppresses the quantity-changed notice for a re-add when the server returns the line at pre-add + delta', async () => {
			// Pre-add: matched line at qty 3. Add delta: +1.
			// Expected total: 3 + 1 = 4. Server returns the line at 4.
			// Since serverTotal (4) === expectedTotal (4), the add was exact →
			// no "quantity changed" notice must fire.
			// This also indirectly guards the by-value pre-add capture: if
			// preAddTotal were captured after the optimistic bump (reading 4
			// instead of 3), expectedTotal would be 4+1=5 ≠ server 4, which
			// would keep the key un-suppressed and fire the notice, failing
			// this assertion.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 4,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			// Server total (4) === expected total (3+1=4) → suppress.
			// No "quantity changed" notice must fire.
			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'suppresses the quantity-changed notice for a batch re-add when the server total matches pre-add + sum of deltas', async () => {
			// Pre-add: matched line at qty 3. Batch deltas: +1 and +1.
			// A real /batch endpoint compounds server-side: each add-item
			// sub-request runs sequentially against one WC_Cart session, so the
			// server accumulates both deltas and lands at 5, not 4.
			// Expected total: 3 + (1+1) = 5. Server returns the line at 5.
			// Since serverTotal (5) === expectedTotal (5), suppress → no notice.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 5,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.batchAddCartItems( [
					{ id: 42, quantity: 1 },
					{ id: 42, quantity: 1 },
				] )
			);

			// Server total (5) === expected total (3+1+1=5) → suppress.
			// No "quantity changed" notice must fire.
			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'still emits the quantity-changed notice for a batch re-add when the server total diverges from expected', async () => {
			// Same setup: pre-add qty 3, batch (+1,+1), expectedTotal = 5.
			// Server returns 6 (a genuine concurrent change or cap artefact).
			// Since serverTotal (6) !== expectedTotal (5), do not suppress →
			// the notice must fire reporting the server quantity 6.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-abc',
						id: 42,
						quantity: 6,
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( { key: 'server-key-abc', id: 42, quantity: 3 } ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.batchAddCartItems( [
					{ id: 42, quantity: 1 },
					{ id: 42, quantity: 1 },
				] )
			);

			expect(
				notices.some(
					( n ) =>
						n.notice.includes( QUANTITY_CHANGED ) &&
						n.notice.includes( '6' )
				)
			).toBe( true );
		} );

		it( 'suppresses the notice for an add when the client bumps a meta line but the server grows the standalone line', async () => {
			// Product 42 occupies two lines: a meta-differentiated line ordered
			// first (server-key-meta, qty 1) and a plain standalone line second
			// (server-key-standalone, qty 1). findItemInCart matches the meta line
			// first, so addCartItem bumps it optimistically. The server, however,
			// grows the standalone line instead and leaves the meta line unchanged.
			// Pre-add total: 1+1=2. Delta: +1. Expected total: 3.
			// Server returns meta(1) + standalone(2) = 3 === expected → suppress
			// for both pre-existing keys. No "quantity changed" notice must fire.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-meta',
						id: 42,
						quantity: 1,
						name: 'Test Product',
					} ),
					makeKeyedLine( {
						key: 'server-key-standalone',
						id: 42,
						quantity: 2,
						name: 'Test Product',
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-meta',
					id: 42,
					quantity: 1,
				} ),
				makeKeyedLine( {
					key: 'server-key-standalone',
					id: 42,
					quantity: 1,
				} ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			// Server total (1+2=3) === expected total (1+1+1=3) → suppress.
			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'suppresses the notice for a batch add when the client bumps a meta line but the server grows the standalone line, through the batch path', async () => {
			// Same meta-line/standalone-line scenario through the batch path.
			// Product 42 occupies two
			// lines: meta first (qty 1) then standalone (qty 1). The batch item
			// bumps the meta line optimistically; the server grows the standalone
			// line. Pre-add total: 1+1=2. Delta: +1. Expected total: 3.
			// Server returns meta(1)+standalone(2)=3 === expected → suppress.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-meta',
						id: 42,
						quantity: 1,
						name: 'Test Product',
					} ),
					makeKeyedLine( {
						key: 'server-key-standalone',
						id: 42,
						quantity: 2,
						name: 'Test Product',
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-meta',
					id: 42,
					quantity: 1,
				} ),
				makeKeyedLine( {
					key: 'server-key-standalone',
					id: 42,
					quantity: 1,
				} ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.batchAddCartItems( [ { id: 42, quantity: 1 } ] )
			);

			// Server total (1+2=3) === expected total (1+1+1=3) → suppress.
			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'suppresses the quantity-changed notice for a variation re-add when the server returns the line at pre-add + delta', async () => {
			// A variation line (type: variation, id: 42, variation: [Color:Red])
			// is matched by id+variation. Add delta: +1. Pre-add qty: 2.
			// Expected total: 2+1=3. Server returns the variation line at 3.
			// Since serverTotal (3) === expectedTotal (3) → suppress.
			const colorRedVariation = [
				{ attribute: 'Color', value: 'Red' },
			] as CartItem[ 'variation' ];
			mockBatchFetchReturning(
				makeServerCart( [
					{
						...makeKeyedLine( {
							key: 'server-key-var',
							id: 42,
							quantity: 3,
						} ),
						type: 'variation',
						variation: colorRedVariation,
					} as CartItem,
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				{
					...makeKeyedLine( {
						key: 'server-key-var',
						id: 42,
						quantity: 2,
					} ),
					type: 'variation',
					variation: colorRedVariation,
				} as CartItem,
			] );
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
					variation: colorRedVariation,
				} )
			);

			// Server total (3) === expected total (2+1=3) → suppress.
			expect(
				notices.some( ( n ) => n.notice.includes( QUANTITY_CHANGED ) )
			).toBe( false );
		} );

		it( 'leaves removeCartItem notice behavior unchanged (auto-DELETE still fires)', async () => {
			// removeCartItem must not pass the new baseline; the auto-DELETE
			// branch is untouched. Removing one of two lines while the server
			// reports the OTHER line auto-removed must still emit a removal
			// notice for that server-removed line.
			mockBatchFetchReturning(
				makeServerCart( [
					makeKeyedLine( {
						key: 'server-key-keep',
						id: 42,
						quantity: 3,
						name: 'Kept Product',
					} ),
				] )
			);
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-keep',
					id: 42,
					quantity: 3,
					name: 'Kept Product',
				} ),
				makeKeyedLine( {
					key: 'server-key-gone',
					id: 7,
					quantity: 1,
					name: 'Vanished Product',
				} ),
			] );
			const notices = spyOnUpdateNotices();

			await runAction( actions.removeCartItem( 'server-key-keep' ) );

			// The server-removed line (server-key-gone) was present in the
			// post-optimistic snapshot and absent from the server cart, so the
			// auto-DELETE notice must still fire.
			expect(
				notices.some( ( n ) => n.notice.includes( 'Vanished Product' ) )
			).toBe( true );
		} );
	} );

	describe( 'genuine add-path cap surfaces as an error notice (not an auto-update notice)', () => {
		// The quantity-changed info notice template the auto-UPDATE branch emits.
		const QUANTITY_CHANGED = 'was changed to';

		it( 'routes an HTTP 400 add-item failure to an error notice and never to an auto-update notice', async () => {
			// A plain re-add the server caps (e.g. out of stock) returns a
			// non-2xx batch entry. That rejects the mutation, so the action takes
			// the throw/catch path: the failure must surface as an error notice
			// via showNoticeError, not as an auto-update "quantity changed" notice
			// through updateNotices.
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/add-item',
				status: 400,
				code: 'woocommerce_rest_cart_product_no_stock',
				message: 'You cannot add that amount to the cart.',
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			const autoUpdateNotices = spyOnUpdateNotices();
			const errors = spyOnShowNoticeError();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			// The cap surfaced through the error-notice boundary carrying the
			// server-supplied message and code.
			expect( errors ).toHaveLength( 1 );
			expect( errors[ 0 ].message ).toBe(
				'You cannot add that amount to the cart.'
			);
			expect( ( errors[ 0 ] as Error & { code?: string } ).code ).toBe(
				'woocommerce_rest_cart_product_no_stock'
			);

			// No auto-update "quantity changed" notice was emitted for the cap.
			expect(
				autoUpdateNotices.some( ( n ) =>
					n.notice.includes( QUANTITY_CHANGED )
				)
			).toBe( false );
		} );

		it( 'rolls the optimistic bump back when the add-item request is capped (HTTP 400)', async () => {
			// The optimistic update bumps the matched line 3 -> 4 before the
			// request flushes. Because the only mutation fails, the queue has no
			// successful server state and must roll the cart back to its
			// pre-cycle snapshot, leaving the line at its original quantity 3.
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/add-item',
				status: 400,
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			spyOnShowNoticeError();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);

			expect( mockState.cart.items ).toHaveLength( 1 );
			expect( mockState.cart.items[ 0 ].quantity ).toBe( 3 );
		} );
	} );

	describe( 'onCycleSettled cross-cutting effects', () => {
		it( 'dispatches exactly one sync event, one legacy event, and one announcement for a single successful addCartItem call', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();

			await runAction(
				actions.addCartItem( {
					id: 1,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].type ).toBe( 'from_iAPI' );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledWith( {
				preserveCartData: true,
			} );
			expect( speak ).toHaveBeenCalledTimes( 1 );
			expect( speak ).toHaveBeenCalledWith(
				'Added to your cart.',
				'polite'
			);

			cleanup();
		} );

		it( 'dispatches exactly one sync event, one legacy event, and one announcement for a cycle of concurrent successful addCartItem calls', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();

			await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 1,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 2,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 3,
						quantity: 1,
					} )
				),
			] );
			await flushMicrotasks();

			// Sanity check: all three mutations landed in the same cycle/batch.
			expect( captured ).toHaveLength( 3 );
			expect( events ).toHaveLength( 1 );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( speak ).toHaveBeenCalledTimes( 1 );

			cleanup();
		} );

		it( 'still dispatches exactly one sync event for a cycle mixing a successful and a failed mutation, and surfaces the failure as its own error notice', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			mockBatchFetchFailingProduct( { failForId: 99 } );
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();
			const errors = spyOnShowNoticeError();

			const [ acceptedOutcome, rejectedOutcome ] = await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 99,
						quantity: 1,
					} )
				),
			] );
			await flushMicrotasks();

			expect( acceptedOutcome ).toEqual( { success: true } );
			expect( rejectedOutcome ).toEqual( {
				success: false,
				error: {
					code: 'woocommerce_rest_cart_product_no_stock',
					message: 'You cannot add that amount to the cart.',
				},
			} );
			expect( events ).toHaveLength( 1 );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( errors ).toHaveLength( 1 );

			cleanup();
		} );

		it( 'dispatches no sync event and no announcement when every mutation in the cycle fails, while the failed mutation still surfaces its own error notice', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetchFailing( {
				failForPath: '/wc/store/v1/cart/add-item',
				status: 400,
			} );
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { id: 42, quantity: 3 } ) ] );
			const { events, cleanup } = captureSyncEvents();
			const errors = spyOnShowNoticeError();

			await runAction(
				actions.addCartItem( {
					id: 42,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			expect( events ).toHaveLength( 0 );
			expect( triggerAddedToCartEvent ).not.toHaveBeenCalled();
			expect( speak ).not.toHaveBeenCalled();
			expect( errors ).toHaveLength( 1 );

			cleanup();
		} );

		it( 'unions and deduplicates only successful quantityChanges across add, update, and remove mutations in the same cycle', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			mockBatchFetchFailingProduct( { failForId: 100 } );
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-abc',
					id: 42,
					quantity: 3,
				} ),
				makeKeyedLine( {
					key: 'server-key-gone',
					id: 7,
					quantity: 1,
				} ),
			] );
			const { events, cleanup } = captureSyncEvents();
			spyOnShowNoticeError();

			const outcomes = await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 99,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 99,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 100,
						quantity: 1,
					} )
				),
				runAction(
					actions.updateCartItem( {
						key: 'server-key-abc',
						quantity: 5,
					} )
				),
				runAction(
					actions.updateCartItem( {
						key: 'server-key-abc',
						quantity: 6,
					} )
				),
				runAction( actions.removeCartItem( 'server-key-gone' ) ),
				runAction( actions.removeCartItem( 'server-key-gone' ) ),
			] );

			expect( outcomes.slice( 0, 2 ) ).toEqual( [
				{ success: true },
				{ success: true },
			] );
			expect( ( outcomes[ 2 ] as CartItemOutcome ).success ).toBe(
				false
			);
			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				productsPendingAdd: [ 99 ],
				cartItemsPendingQuantity: [ 'server-key-abc' ],
				cartItemsPendingDelete: [ 'server-key-gone' ],
			} );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );

			cleanup();
		} );

		it( 'treats a successful keyed quantity update as add-origin while reporting only its cart-item key', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [ makeKeyedLine( { key: 'quantity-key', id: 42 } ) ] );
			const { events, cleanup } = captureSyncEvents();

			await runAction(
				actions.updateCartItem( {
					key: 'quantity-key',
					quantity: 4,
				} )
			);

			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				cartItemsPendingQuantity: [ 'quantity-key' ],
			} );
			expect(
				events[ 0 ].quantityChanges.productsPendingAdd
			).toBeUndefined();

			cleanup();
		} );

		it( 'preserves submitted simple and selected-variation identities in requests and successful sync metadata', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			const captured = mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();
			const selection = [
				{ attribute: 'Color', value: 'Blue' },
				{ attribute: 'Size', value: 'Large' },
			];

			await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 501,
						quantity: 1,
						variation: selection,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 77,
						quantity: 1,
					} )
				),
			] );

			expect( captured[ 0 ].body ).toEqual( {
				id: 501,
				quantity: 1,
				variation: selection,
			} );
			expect( captured[ 1 ].body ).toEqual( { id: 77, quantity: 1 } );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				productsPendingAdd: [ 501, 77 ],
			} );

			cleanup();
		} );

		it( 'dispatches native added then sync events synchronously with their public envelopes', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const triggerAddedToCartEventMock =
				triggerAddedToCartEvent as jest.MockedFunction<
					typeof triggerAddedToCartEvent
				>;
			const priorImplementation =
				triggerAddedToCartEventMock.getMockImplementation();
			const realTriggerAddedToCartEvent =
				jest.requireActual< typeof import( '../legacy-events' ) >(
					'../legacy-events'
				).triggerAddedToCartEvent;
			triggerAddedToCartEventMock.mockImplementation(
				realTriggerAddedToCartEvent
			);
			let syncCountSeenByAdded = -1;
			let addedListenerMicrotaskHasRun = false;
			let microtaskStateSeenBySync: boolean | undefined;
			const native = captureNativeCartEvents(
				() => {
					syncCountSeenByAdded = native.events.filter(
						( event ) => event.name === 'sync'
					).length;
					Promise.resolve().then( () => {
						addedListenerMicrotaskHasRun = true;
					} );
				},
				() => {
					microtaskStateSeenBySync = addedListenerMicrotaskHasRun;
				}
			);

			try {
				await runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				);
				const orderImmediatelyAfterSettlement = [
					...native.events.map( ( event ) => event.name ),
					'after-settlement',
				];

				expect( orderImmediatelyAfterSettlement ).toEqual( [
					'added',
					'sync',
					'after-settlement',
				] );
				expect( syncCountSeenByAdded ).toBe( 0 );
				expect( microtaskStateSeenBySync ).toBe( false );
				expect( addedListenerMicrotaskHasRun ).toBe( true );
				expect( native.events[ 0 ] ).toEqual( {
					name: 'added',
					target: document.body,
					bubbles: true,
					cancelable: true,
					detail: { preserveCartData: true },
				} );
				expect( native.events[ 1 ] ).toEqual( {
					name: 'sync',
					target: window,
					bubbles: false,
					cancelable: false,
					detail: {
						type: 'from_iAPI',
						quantityChanges: { productsPendingAdd: [ 42 ] },
					},
				} );
			} finally {
				native.cleanup();
				if ( priorImplementation ) {
					triggerAddedToCartEventMock.mockImplementation(
						priorImplementation
					);
				} else {
					triggerAddedToCartEventMock.mockReset();
				}
			}
		} );

		it( 'dedupes a repeated product id in the sync event quantityChanges when the same product succeeds twice in one cycle', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();

			await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
				runAction(
					actions.addCartItem( {
						id: 42,
						quantity: 1,
					} )
				),
			] );
			await flushMicrotasks();

			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				productsPendingAdd: [ 42 ],
			} );

			cleanup();
		} );

		it( 'dispatches the sync event but not the legacy event or announcement for a successful remove-only cycle', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-abc',
					id: 42,
					quantity: 3,
				} ),
			] );
			const { events, cleanup } = captureSyncEvents();

			await runAction( actions.removeCartItem( 'server-key-abc' ) );
			await flushMicrotasks();

			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				cartItemsPendingDelete: [ 'server-key-abc' ],
			} );
			expect( triggerAddedToCartEvent ).not.toHaveBeenCalled();
			expect( speak ).not.toHaveBeenCalled();

			cleanup();
		} );

		it( 'dispatches one merged sync event, one legacy event, and one announcement for a cycle mixing a successful add and a successful remove', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [
				makeKeyedLine( {
					key: 'server-key-gone',
					id: 7,
					quantity: 1,
				} ),
			] );
			const { events, cleanup } = captureSyncEvents();

			await Promise.all( [
				runAction(
					actions.addCartItem( {
						id: 99,
						quantity: 1,
					} )
				),
				runAction( actions.removeCartItem( 'server-key-gone' ) ),
			] );
			await flushMicrotasks();

			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				productsPendingAdd: [ 99 ],
				cartItemsPendingDelete: [ 'server-key-gone' ],
			} );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( speak ).toHaveBeenCalledTimes( 1 );

			cleanup();
		} );

		it( "dispatches exactly one sync/legacy/announcement for a batchAddCartItems call where the last item fails but an earlier item succeeds, unioning only the successful item's changes", async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetchFailingProduct( { failForId: 99 } );
			const actions = await loadCartStore();
			seedCart( [] );
			const { events, cleanup } = captureSyncEvents();
			const notices = spyOnUpdateNotices();

			await runAction(
				actions.batchAddCartItems( [
					{ id: 42, quantity: 1 },
					{ id: 99, quantity: 1 },
				] )
			);
			await flushMicrotasks();

			expect( events ).toHaveLength( 1 );
			expect( events[ 0 ].quantityChanges ).toEqual( {
				productsPendingAdd: [ 42 ],
			} );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 1 );
			expect( speak ).toHaveBeenCalledTimes( 1 );
			// The failed item (id 99) still surfaces its own error notice.
			expect(
				notices.some(
					( n ) => n.type === 'error' && n.notice.includes( '99' )
				) ||
					notices.some(
						( n ) =>
							n.type === 'error' &&
							n.notice.includes( 'cannot add' )
					)
			).toBe( true );

			cleanup();
		} );

		it( 'announces once via the already-resolved a11y binding on a later call in the same store instance', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );

			// First call kicks off — and, given the many awaits already
			// driven through by `runAction`, very likely resolves — the
			// preloaded a11y module import.
			await runAction(
				actions.addCartItem( {
					id: 1,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			// A second call's announcement — whether it takes the
			// already-resolved synchronous branch or still has to chain on
			// the import promise — must still fire exactly once more.
			await runAction(
				actions.addCartItem( {
					id: 2,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			expect( speak ).toHaveBeenCalledTimes( 2 );
			expect( speak ).toHaveBeenNthCalledWith(
				2,
				'Added to your cart.',
				'polite'
			);
		} );

		it( 'does not let an a11y announcement failure affect the mutation outcome or the already-dispatched sync/legacy events', async () => {
			( getConfig as jest.Mock ).mockReturnValue( {
				messages: { addedToCartText: 'Added to your cart.' },
			} );
			mockBatchFetch();
			const actions = await loadCartStore();
			seedCart( [] );

			// Warm up: resolve the a11y binding via a first successful call.
			await runAction(
				actions.addCartItem( {
					id: 1,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			const announcementError = new Error( 'a11y unavailable' );
			( speak as jest.Mock ).mockImplementationOnce( () => {
				throw announcementError;
			} );

			const { events, cleanup } = captureSyncEvents();
			const outcome = await runAction(
				actions.addCartItem( {
					id: 2,
					quantity: 1,
				} )
			);
			await flushMicrotasks();

			expect( outcome ).toEqual( { success: true } );
			expect( events ).toHaveLength( 1 );
			expect( triggerAddedToCartEvent ).toHaveBeenCalledTimes( 2 );
			expect( console ).toHaveErroredWith( announcementError );

			cleanup();
		} );
	} );
} );
