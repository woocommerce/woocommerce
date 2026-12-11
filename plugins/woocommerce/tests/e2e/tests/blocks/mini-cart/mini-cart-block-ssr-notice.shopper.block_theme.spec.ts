/**
 * External dependencies
 */
import { expect, test, guestFile } from '@woocommerce/e2e-utils';

test.describe( 'Shopper → Notices', () => {
	// A guest cart, because all workers share the admin cart.
	test.use( { storageState: guestFile } );

	test( 'Shopper sees an error notice in mini cart when product goes out of stock', async ( {
		page,
		browser,
		frontendUtils,
		miniCartUtils,
		requestUtils,
		createHiddenProduct,
	} ) => {
		const productName = 'Limited Stock Product';

		// A hidden product, so `/shop` stays the same for other workers.
		const { id: productId } = await createHiddenProduct( {
			name: productName,
			regular_price: '10',
			manage_stock: true,
			stock_quantity: 1,
		} );

		await page.goto( `/?add-to-cart=${ productId }` );
		await frontendUtils.goToShop();

		// Set product to out of stock while it's in cart.
		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/products/${ productId }`,
			data: { stock_quantity: 0 },
		} );

		// Get the current URL to revisit with JS disabled.
		const currentUrl = page.url();

		// Create a new context with JavaScript disabled to verify SSR output.
		const noJsContext = await browser.newContext( {
			javaScriptEnabled: false,
		} );

		try {
			const noJsPage = await noJsContext.newPage();

			// Copy cookies to maintain cart session.
			const cookies = await page.context().cookies();
			await noJsContext.addCookies( cookies );

			await noJsPage.goto( currentUrl, {
				waitUntil: 'domcontentloaded',
			} );

			// Verify error notice banner is rendered in SSR output (not client-side JS).
			// Note: The notice text content contains HTML and is rendered client-side via
			// data-wp-init callback, so we only verify the banner structure exists in SSR.
			const miniCartNotice = noJsPage.locator(
				'.wp-block-woocommerce-filled-mini-cart-contents-block .wc-block-components-notice-banner'
			);
			await expect( miniCartNotice ).toBeVisible();
		} finally {
			await noJsContext.close();
		}

		// With JavaScript enabled, the notice also shows its text.
		await page.reload();
		await miniCartUtils.openMiniCart();

		const miniCartNoticeContent = page.locator(
			'.wp-block-woocommerce-filled-mini-cart-contents-block .wc-block-components-notice-banner__content'
		);
		await expect( miniCartNoticeContent ).toContainText( productName );
		await expect( miniCartNoticeContent ).toContainText( 'out of stock' );
	} );
} );
