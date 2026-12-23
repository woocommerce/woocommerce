/**
 * Actions and readouts for the product scopes test pages.
 */
import { store, getContext, getElement } from '@wordpress/interactivity';
import '@woocommerce/stores/woocommerce';

const lock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: wooState, actions: wooActions } = store(
	'woocommerce',
	{},
	{ lock }
);

// The scope an element kept, for code that runs without that element, as a timer
// or a promise callback does. A spec calls it with `page.evaluate()`.
let kept = null;
window.productScopesTest = {
	read: () => ( {
		product: kept.product?.name ?? null,
		quantity: kept.draftCartItem.quantity,
		lineQuantity: kept.cartItem?.quantity ?? null,
	} ),
	setQuantity: ( quantity ) => {
		kept.draftCartItem.quantity = quantity;
	},
	// Adds the kept draft, then changes it while the add is pending.
	addThenSetQuantity: async ( quantity ) => {
		const add = wooActions.addCartItem( kept.draftCartItem );
		kept.draftCartItem.quantity = quantity;
		return add;
	},
	deleteRecord: () => {
		delete wooState.productScopes[ kept.scopeName ];
	},
};

const { state } = store( 'product-scopes-test', {
	state: {
		picked: null,
		results: [
			{
				productId: 22,
				variation: null,
				scopeName: 'search/22',
				cartItemKey: null,
			},
			{
				productId: 25,
				variation: null,
				scopeName: 'search/25',
				cartItemKey: null,
			},
		],
	},
	actions: {
		keep() {
			kept = wooState.productScope;
		},
		pickBlueS() {
			wooState.productScope.variation = [
				{ attribute: 'Color', value: 'blue' },
				{ attribute: 'Size', value: 's' },
			];
		},
		// Changes the list it read, then keeps lists it read in both places.
		changeInPlace() {
			const { variation } = wooState.productScope;
			variation[ 1 ].value = 's';
			getContext().picked = variation;
			state.picked = wooState.productScope.variation;
		},
		addOne() {
			wooState.productScope.draftCartItem.quantity += 1;
		},
		*addDraft() {
			yield wooActions.addCartItem( wooState.productScope.draftCartItem );
		},
		*incrementLine() {
			const { cartItem } = wooState.productScope;
			yield wooActions.updateCartItem( {
				key: cartItem.key,
				quantity: cartItem.quantity + 1,
			} );
		},
		narrow() {
			state.results = state.results.slice( 0, 1 );
		},
		*navigate( event ) {
			event.preventDefault();
			const { actions } =
				yield import( '@wordpress/interactivity-router' );
			yield actions.navigate( event.target.href );
		},
	},
	callbacks: {
		// What the client resolves for the element, written where a spec reads it.
		readOnClient() {
			const scope = wooState.productScope;
			getElement().ref.parentElement.dataset.client = JSON.stringify( {
				scopeName: scope.scopeName,
				productId: scope.productId,
				variation: scope.variation,
				product: scope.product?.name ?? null,
				price: scope.product?.prices.price ?? null,
				cartItem: scope.cartItem?.key ?? null,
				isCartRow: scope.isCartRow,
			} );
		},
	},
} );

// A third party's list of declarations, iterated in the `woocommerce` namespace.
store(
	'woocommerce',
	{
		state: {
			get productScopesTestResults() {
				return state.results;
			},
		},
	},
	{ lock }
);
