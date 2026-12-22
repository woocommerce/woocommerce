/**
 * Actions and readouts for the product scopes test pages.
 */
import { store, getElement } from '@wordpress/interactivity';
import '@woocommerce/stores/woocommerce';

const lock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: wooState, actions: wooActions } = store(
	'woocommerce',
	{},
	{ lock }
);

const { state } = store( 'product-scopes-test', {
	state: {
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
		pickBlueS() {
			wooState.productScope.variation = [
				{ attribute: 'attribute_pa_color', value: 'blue' },
				{ attribute: 'attribute_pa_size', value: 's' },
			];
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
