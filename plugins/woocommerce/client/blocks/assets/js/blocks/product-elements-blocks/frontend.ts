/**
 * External dependencies
 */
import { getElement, store, getContext } from '@wordpress/interactivity';
import '@woocommerce/stores/woocommerce/products';
import type { ProductsStore } from '@woocommerce/stores/woocommerce/products';
import type { ProductResponseItem } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import {
	swapPreformattedHtml,
	PRODUCT_ELEMENT_HTML_CONFIG,
} from '../../base/utils/preformatted-html';

// Stores are locked to prevent 3PD usage until the API is stable.
const universalLock =
	'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';

const { state: productsState } = store< ProductsStore >(
	'woocommerce/products',
	{},
	{ lock: universalLock }
);

type Context = {
	productElementKey: keyof ProductResponseItem;
};

store(
	'woocommerce/product-elements',
	{
		state: {
			// Stock Indicator text with "Only show low or no stock" on: empty for
			// plain in stock, so the block is hidden but screen readers still
			// read the label of a low or out of stock variation once picked.
			get stockIndicatorText(): string {
				const product = productsState.productInContext;

				if (
					product?.stock_availability.class === 'in-stock' &&
					product.low_stock_remaining === null
				) {
					return '';
				}

				return product?.stock_availability.text ?? '';
			},
		},
		callbacks: {
			updateValue: () => {
				const product = productsState.productInContext;

				if ( ! product ) {
					return;
				}

				const { productElementKey } = getContext< Context >();

				swapPreformattedHtml(
					getElement().ref,
					product[ productElementKey ],
					PRODUCT_ELEMENT_HTML_CONFIG
				);
			},
		},
	},
	{ lock: true }
);
