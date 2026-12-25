/**
 * External dependencies
 */
import {
	expect,
	guestFile,
	overrideOptions,
	test,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { blockData } from './utils';

test.describe( `${ blockData.name } Block with AJAX add to cart disabled`, () => {
	// A guest cart, because all workers share the admin cart.
	test.use( { storageState: guestFile } );

	test( 'should add product to the cart - with ajax disabled', async ( {
		frontendUtils,
		page,
		context,
	} ) => {
		await overrideOptions( context, {
			woocommerce_enable_ajax_add_to_cart: 'no',
		} );
		await frontendUtils.goToShop();

		const blocks = await frontendUtils.getBlockByName( blockData.slug );
		const block = blocks.first();
		const button = block.getByRole( 'link' );

		const productId = await button.getAttribute( 'data-product_id' );

		const productNameLocator = page.locator( `li.post-${ productId } h2` );
		await expect( productNameLocator ).not.toBeEmpty();

		const productName =
			( await productNameLocator.textContent() ) as string;

		await block.click();

		// Without AJAX, the button links to the product page, which adds the product.
		await expect(
			page.getByText( `“${ productName }” has been added to your cart.` )
		).toBeVisible();

		await frontendUtils.goToCheckout();

		const productElement = page.getByText( productName, {
			exact: true,
		} );

		await expect( productElement ).toBeVisible();
	} );
} );
