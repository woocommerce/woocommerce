/**
 * External dependencies
 */
import {
	expect,
	guestFile,
	overrideOptions,
	test as base,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { CheckoutPage } from '../checkout/checkout.page';

const test = base.extend< { checkoutPageObject: CheckoutPage } >( {
	checkoutPageObject: async ( { page, requestUtils }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
			requestUtils,
		} );
		await use( pageObject );
	},
} );

test.describe( 'Shopper → Taxes', () => {
	// A guest cart, because all workers share the admin cart.
	test.use( { storageState: guestFile } );

	// The sample data has a 20% standard rate, which applies to the product.
	test( 'Tax visibility on Cart/Checkout/OrderSummary blocks depends on "Enable tax rate calculations" option in WC settings -> general', async ( {
		context,
		frontendUtils,
		page,
		checkoutPageObject,
		createHiddenProduct,
	} ) => {
		const { id: productId } = await createHiddenProduct( {
			name: 'Taxable product',
			regular_price: '20',
		} );
		const cartTaxRow = page
			.locator( '.wp-block-woocommerce-cart-totals-block' )
			.locator( '.wc-block-components-totals-taxes' )
			.getByText( 'Tax' );
		const checkoutTaxRow = page
			.locator( '.wp-block-woocommerce-checkout-totals-block' )
			.locator( '.wc-block-components-totals-taxes' )
			.getByText( 'Tax' );
		const orderTaxRow = page.getByText( 'Tax:' );

		await test.step( 'tax is hidden when the option is off', async () => {
			await overrideOptions( context, { woocommerce_calc_taxes: 'no' } );
			await page.goto( `/?add-to-cart=${ productId }` );

			await frontendUtils.goToCart();
			await expect(
				page.locator( '.wp-block-woocommerce-cart-totals-block' )
			).toBeVisible();
			await expect( cartTaxRow ).toBeHidden();

			await frontendUtils.goToCheckout();
			await expect(
				page.locator( '.wp-block-woocommerce-checkout-totals-block' )
			).toBeVisible();
			await expect( checkoutTaxRow ).toBeHidden();

			await checkoutPageObject.fillInCheckoutWithTestData();
			await checkoutPageObject.placeOrder();
			await expect( orderTaxRow ).toBeHidden();
		} );

		await test.step( 'tax is visible when the option is on', async () => {
			await overrideOptions( context, { woocommerce_calc_taxes: 'yes' } );
			await page.goto( `/?add-to-cart=${ productId }` );

			await frontendUtils.goToCart();
			await expect( cartTaxRow ).toBeVisible();

			await frontendUtils.goToCheckout();
			await expect( checkoutTaxRow ).toBeVisible();

			await checkoutPageObject.fillInCheckoutWithTestData();
			await checkoutPageObject.placeOrder();
			await expect( orderTaxRow ).toBeVisible();
		} );
	} );
} );
