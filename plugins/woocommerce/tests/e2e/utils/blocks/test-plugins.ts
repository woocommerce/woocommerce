/**
 * External dependencies
 */
import type { BrowserContext } from '@playwright/test';

/**
 * Internal dependencies
 */
import { BASE_URL } from './constants';

/**
 * Test plugins that `blocks setup` activates for all specs. Each one acts only
 * on requests that send a cookie with the plugin slug as its name, so a spec
 * enables it for its own browser context with `enableTestPlugin()`.
 */
export const COOKIE_GATED_TEST_PLUGINS = [
	'additional-checkout-fields',
	'cart-extensions-test-helper',
	'custom-add-to-cart-button-text',
	'custom-place-order-button-test',
	'custom-product-type',
	'extension-cart-update',
	'item-data-display',
	'locale-hide-country',
	'option-override',
	'order-confirmation-filters',
	'product-collection-compatibility-layer',
	'product-scopes',
	'quantity-constraints',
	'register-product-collection',
	'single-product-template-compatibility-layer',
	'update-price',
] as const;

export async function enableTestPlugin(
	context: BrowserContext,
	plugin: ( typeof COOKIE_GATED_TEST_PLUGINS )[ number ]
) {
	await context.addCookies( [
		{
			name: `woocommerce-blocks-test-${ plugin }`,
			value: '1',
			url: BASE_URL,
		},
	] );
}

/**
 * Overrides store options only for requests from this browser context, so a spec
 * can run in `blocks-parallel` instead of writing options that other workers read.
 * Each call replaces the overrides of the previous call. `option-override.php` has
 * the list of allowed options. `requestUtils` and WP-CLI still get the stored values.
 */
export async function overrideOptions(
	context: BrowserContext,
	options: Record< string, unknown >
) {
	await context.addCookies( [
		{
			name: 'woocommerce-blocks-test-option-override',
			value: encodeURIComponent( JSON.stringify( options ) ),
			url: BASE_URL,
		},
	] );
}
