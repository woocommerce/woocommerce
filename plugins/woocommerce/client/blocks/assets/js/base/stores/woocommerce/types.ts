/**
 * External dependencies
 */
import type { CartVariationItem, Currency } from '@woocommerce/types';

export type WooCommerceConfig = {
	messages?: {
		addedToCartText?: string;
	};
	/** Translated texts of the add actions' refusals, by code. */
	errorMessages?: Record< string, string >;
	placeholderImgSrc?: string;
	currency?: Currency;
	nonOptimisticProperties?: string[];
};

export type SelectedAttributes = Omit< CartVariationItem, 'raw_attribute' >;

/**
 * The selected attributes of a product, by label, with term slugs as values. To
 * change a selection, assign a new list.
 */
export type Selection = readonly Readonly< SelectedAttributes >[];
