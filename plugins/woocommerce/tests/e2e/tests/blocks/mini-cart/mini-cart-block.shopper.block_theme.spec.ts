/**
 * External dependencies
 */
import { expect, test, wpCLI } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { REGULAR_PRICED_PRODUCT_NAME } from '../checkout/constants';

test.describe( 'Shopper → Tax', () => {
	// Polo costs $20 and the Blocks fixture's standard tax rate is 20%.
	const taxSettings = [
		{
			taxesEnabled: 'yes',
			pricesIncludeTax: 'no',
			displayCart: 'incl',
			expectedPrice: '$24.00',
			expectedLabels: [ '(incl. tax)' ],
		},
		{
			taxesEnabled: 'yes',
			pricesIncludeTax: 'no',
			displayCart: 'excl',
			expectedPrice: '$20.00',
			expectedLabels: [],
		},
		{
			taxesEnabled: 'yes',
			pricesIncludeTax: 'yes',
			displayCart: 'incl',
			expectedPrice: '$20.00',
			expectedLabels: [],
		},
		{
			taxesEnabled: 'yes',
			pricesIncludeTax: 'yes',
			displayCart: 'excl',
			expectedPrice: '$16.67',
			expectedLabels: [ '(excl. tax)' ],
		},
		{
			taxesEnabled: 'no',
			pricesIncludeTax: 'no',
			displayCart: 'incl',
			expectedPrice: '$20.00',
			expectedLabels: [],
		},
		{
			taxesEnabled: 'no',
			pricesIncludeTax: 'yes',
			displayCart: 'excl',
			expectedPrice: '$20.00',
			expectedLabels: [],
		},
	];

	for ( const {
		taxesEnabled,
		pricesIncludeTax,
		displayCart,
		expectedPrice,
		expectedLabels,
	} of taxSettings ) {
		test( `Taxes ${ taxesEnabled }, prices include tax ${ pricesIncludeTax }, cart display ${ displayCart }`, async ( {
			frontendUtils,
			page,
		} ) => {
			await wpCLI(
				`option set woocommerce_calc_taxes ${ taxesEnabled }`
			);
			await wpCLI(
				`option set woocommerce_prices_include_tax ${ pricesIncludeTax }`
			);
			await wpCLI(
				`option set woocommerce_tax_display_cart ${ displayCart }`
			);
			// Shop display must not override the cart display setting.
			await wpCLI(
				`option set woocommerce_tax_display_shop ${
					displayCart === 'incl' ? 'excl' : 'incl'
				}`
			);
			await frontendUtils.emptyCart();
			await frontendUtils.goToShop();
			await frontendUtils.addToCart( REGULAR_PRICED_PRODUCT_NAME );
			await frontendUtils.goToMiniCart();

			const miniCartButton = page
				.getByTestId( 'mini-cart' )
				.getByRole( 'button' );
			const checkMiniCartButton = async () => {
				await expect( miniCartButton ).toContainText( expectedPrice );
				await expect( miniCartButton ).toHaveAccessibleName(
					`Number of items in the cart: 1. Total price of ${ expectedPrice }`
				);
				await expect(
					miniCartButton.locator(
						'.wc-block-mini-cart__tax-label:visible'
					)
				).toHaveText( expectedLabels );
			};

			await checkMiniCartButton();
			await page.reload();
			await checkMiniCartButton();

			// Lazy hydration must preserve the server-rendered price and label.
			await miniCartButton.hover();
			await checkMiniCartButton();
			await miniCartButton.click();

			const drawer = page.getByRole( 'dialog' );
			await expect( drawer ).toBeVisible();
			await expect(
				drawer.locator( '.wc-block-components-product-price:visible' )
			).toHaveText( [ expectedPrice, expectedPrice ] );
			await expect(
				drawer.locator( '.wc-block-mini-cart__footer-subtotal' )
			).toContainText( expectedPrice );
			await drawer.getByRole( 'button', { name: 'Close' } ).click();
			await expect( drawer ).toBeHidden();
			await checkMiniCartButton();
		} );
	}
} );
