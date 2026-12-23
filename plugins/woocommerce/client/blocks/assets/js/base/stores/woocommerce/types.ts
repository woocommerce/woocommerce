/**
 * External dependencies
 */
import type { CartVariationItem, Currency } from '@woocommerce/types';

export type WooCommerceConfig = {
	messages?: {
		addedToCartText?: string;
	};
	/** Translated texts of error notices, by error code. */
	errorMessages?: Record< string, string >;
	placeholderImgSrc?: string;
	currency?: Currency;
	nonOptimisticProperties?: string[];
};

export type SelectedAttributes = Omit< CartVariationItem, 'raw_attribute' >;
