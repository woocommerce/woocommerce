/**
 * External dependencies
 */
import { store, getContext } from '@wordpress/interactivity';
import type { SelectedAttributes } from '@woocommerce/stores/woocommerce';
import '@woocommerce/stores/woocommerce/products';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';

/**
 * Internal dependencies
 */
import { attributeNamesMatch } from '../../../base/utils/variations/attribute-matching';

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

export type BackInStockFormStore = {
	state: {
		isVisible: boolean;
		isSignedUpNoticeVisible: boolean;
		selectedAttributeValue: string;
	};
};

// Set by the server on the form and on each variation's "already joined" notice.
type BackInStockFormContext = {
	// Out of stock variations the shopper already signed up for. A notice lists only its own.
	signedUpVariationIds: number[];
};

// Whether the selected variation can't be bought.
const isOutOfStock = (): boolean => {
	const variation = productsState.productVariationInContext;

	return (
		!! variation && ! ( variation.is_in_stock && variation.is_purchasable )
	);
};

// Whether the shopper already signed up for the selected variation.
const isSignedUp = (): boolean => {
	const variation = productsState.productVariationInContext;

	return (
		!! variation &&
		getContext< BackInStockFormContext >().signedUpVariationIds.includes(
			variation.id
		)
	);
};

/**
 * Drives the Back in Stock form rendered after the Add to Cart + Options block
 * of a variable product, see templates/single-product/back-in-stock-form.php.
 */
store< BackInStockFormStore >(
	'woocommerce/back-in-stock-form',
	{
		state: {
			/**
			 * Whether shoppers can sign up for the selected variation.
			 */
			get isVisible(): boolean {
				return isOutOfStock() && ! isSignedUp();
			},
			/**
			 * Whether the "already joined" notice replaces the form.
			 */
			get isSignedUpNoticeVisible(): boolean {
				return isOutOfStock() && isSignedUp();
			},
			/**
			 * Selected value of the attribute in context, read from the
			 * Add to Cart + Options block the input renders in.
			 */
			get selectedAttributeValue(): string {
				const { attribute } = getContext< { attribute: string } >();
				const { selectedAttributes = [] } =
					getContext< { selectedAttributes?: SelectedAttributes[] } >(
						'woocommerce/add-to-cart-with-options'
					) ?? {};

				return (
					selectedAttributes.find( ( selected ) =>
						attributeNamesMatch( selected.attribute, attribute )
					)?.value ?? ''
				);
			},
		},
	},
	{ lock: universalLock }
);
