/**
 * The client side of the product scopes test plugin: values that only the
 * browser resolves, and the writes a block would make to a product scope.
 */

/* eslint-disable import/no-unresolved -- The page's import map resolves these script modules. */
import { store } from '@wordpress/interactivity';
import '@woocommerce/stores/woocommerce';

const { state: wooState, actions: wooActions } = store(
	'woocommerce',
	{},
	{
		lock: 'I acknowledge that using a private store means my plugin will inevitably break on the next store release.',
	}
);

store( 'wc-product-scopes-test', {
	state: {
		hydrated: 'yes',
		get selection() {
			return JSON.stringify( wooState.productScope.variation );
		},
		get giftMessage() {
			return wooState.productScope.draftCartItem[
				'wc-gift-demo/message'
			];
		},
		get record() {
			const { scopeName } = wooState.productScope;
			return JSON.stringify(
				wooState.productScopes[ scopeName ] ?? null
			);
		},
		get found() {
			const { scopeName } = wooState.productScope;
			const scope = wooState.findProductScope( { scopeName } );
			return JSON.stringify( {
				productId: scope.productId,
				variation: scope.variation,
				variationId: scope.productVariation?.id ?? null,
				quantity: scope.draftCartItem.quantity,
			} );
		},
	},
	actions: {
		setQuantity( event ) {
			wooState.productScope.draftCartItem.quantity = Number(
				event.target.value
			);
		},
		setGiftMessage( event ) {
			wooState.productScope.draftCartItem[ 'wc-gift-demo/message' ] =
				event.target.value;
		},
		setSelection( event ) {
			wooState.productScope.variation = JSON.parse( event.target.value );
		},
		clearSelection() {
			wooState.productScope.variation = null;
		},
		setProduct( event ) {
			wooState.productScope.productId = Number( event.target.value );
		},
		*addDraft() {
			const { id, quantity, variation } =
				wooState.productScope.draftCartItem;
			yield wooActions.addCartItem( { id, quantity, variation } );
		},
		*navigate() {
			const { actions } =
				yield import( '@wordpress/interactivity-router' );
			yield actions.navigate(
				document.getElementById( 'wc-product-scopes-test-url' ).value
			);
		},
	},
} );
