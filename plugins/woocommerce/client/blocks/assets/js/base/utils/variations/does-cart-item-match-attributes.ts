/**
 * External dependencies
 */
import { store } from '@wordpress/interactivity';
import type {
	OptimisticCartItem,
	Selection,
} from '@woocommerce/stores/woocommerce';
import '@woocommerce/stores/woocommerce/products';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';

/**
 * Internal dependencies
 */
import { attributeNamesMatch } from './attribute-matching';

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

/**
 * Tells whether a variation line's attributes match a selection.
 *
 * @param cartItem           The cart line.
 * @param selectedAttributes The selection. An entry whose value is `null`
 *                           matches only an attribute whose value in the line
 *                           is missing or empty.
 * @return `true` when every attribute of the line is selected.
 */
export const doesCartItemMatchAttributes = (
	cartItem: OptimisticCartItem,
	selectedAttributes: Selection
) => {
	if (
		! Array.isArray( cartItem.variation ) ||
		! Array.isArray( selectedAttributes )
	) {
		return false;
	}

	if ( cartItem.variation.length !== selectedAttributes.length ) {
		return false;
	}

	const parentProductId =
		productsState.productVariations[ cartItem.id ]?.parent;
	const productAttributes =
		productsState.products[ parentProductId ]?.attributes ?? [];

	return cartItem.variation.every( ( { attribute, value: termName } ) =>
		selectedAttributes.some( ( selectedAttr ) => {
			// Find the term matching the cart item's value label.
			const terms = productAttributes.find( ( attr ) =>
				attributeNamesMatch( attribute, attr.name )
			)?.terms;
			const termSlug =
				terms?.find( ( term ) => term.name === termName )?.slug ||
				termName; // Fallback to termName if no matching term is found.
			if ( ! attributeNamesMatch( selectedAttr.attribute, attribute ) ) {
				return false;
			}
			// A product scope's selection can have an entry with no value.
			if ( ( selectedAttr.value ?? null ) === null ) {
				return ! termSlug;
			}
			return selectedAttr.value.toLowerCase() === termSlug?.toLowerCase();
		} )
	);
};
