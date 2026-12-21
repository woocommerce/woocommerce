/**
 * External dependencies
 */
import { expect, test as base, wpCLI } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import {
	REGULAR_PRICED_PRODUCT_NAME,
	SIMPLE_PHYSICAL_PRODUCT_NAME,
} from '../checkout/constants';
import ProductCollectionPage from '../product-collection/product-collection.page';

const test = base.extend< { productCollectionPage: ProductCollectionPage } >( {
	productCollectionPage: async ( { page, admin, editor }, use ) => {
		const pageObject = new ProductCollectionPage( {
			page,
			admin,
			editor,
		} );
		await use( pageObject );
	},
} );

test.describe( 'Shopper → Notices', () => {
	test( 'Shopper can add item to cart, and will not see a notice in the mini cart', async ( {
		page,
		editor,
		admin,
		productCollectionPage,
	} ) => {
		const checkMiniCartTitle = async ( itemCount: number ) => {
			const miniCartTitleLabelBlock = page.locator(
				'[data-block-name="woocommerce/mini-cart-title-label-block"]'
			);

			// `count()` samples the DOM once and never waits, so a title block
			// that is still rendering would send us down the legacy branch and
			// fail there on markup that was never going to appear. Wait for it
			// instead, and treat the timeout as "this build ships the legacy
			// Mini Cart".
			const usesIapiMiniCart = await miniCartTitleLabelBlock
				.waitFor( { state: 'visible', timeout: 5000 } )
				.then(
					() => true,
					() => false
				);

			if ( usesIapiMiniCart ) {
				// iAPI Mini Cart.
				const miniCartTitleItemsCounterBlock = page.locator(
					'[data-block-name="woocommerce/mini-cart-title-items-counter-block"]'
				);
				await expect( miniCartTitleLabelBlock ).toHaveText(
					'Your cart'
				);
				await expect( miniCartTitleItemsCounterBlock ).toBeVisible();
				await expect( miniCartTitleItemsCounterBlock ).toContainText(
					String( itemCount )
				);
			} else {
				// Legacy React Mini Cart.
				await expect(
					page.getByText( 'Your cart', { exact: true } )
				).toBeVisible();
				await expect(
					page.getByText(
						`(${ itemCount } item${ itemCount > 1 ? 's' : '' })`
					)
				).toBeVisible();
			}
		};

		await admin.visitSiteEditor( {
			postId: `twentytwentyfour//header`,
			postType: 'wp_template_part',
			canvas: 'edit',
		} );
		const miniCart = await editor.getBlockByName( 'woocommerce/mini-cart' );
		await editor.selectBlocks( miniCart );
		const openDrawerControl = editor.page.getByLabel(
			'Open drawer when adding'
		);
		await openDrawerControl.check();
		await editor.page
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();
		await productCollectionPage.createNewPostAndInsertBlock(
			'productCatalog'
		);
		await productCollectionPage.publishAndGoToFrontend();
		await page
			.getByLabel( `Add to cart: “${ SIMPLE_PHYSICAL_PRODUCT_NAME }”` )
			.click();

		await checkMiniCartTitle( 1 );

		await page.getByLabel( 'Close', { exact: true } ).click();
		// Mini cart gets out of sync if triggered to open and close very quickly. PW interacts too quickly
		// and this isn't something that you'll see often in real use. This waits for the mini cart to close.
		await expect( page.getByRole( 'dialog' ) ).toBeHidden();
		await page
			.getByLabel( `Add to cart: “${ SIMPLE_PHYSICAL_PRODUCT_NAME }”` )
			.click();

		await checkMiniCartTitle( 2 );

		await expect(
			page
				.getByRole( 'dialog' )
				.getByText(
					`The quantity of "${ SIMPLE_PHYSICAL_PRODUCT_NAME }" was`
				)
		).toBeHidden();
	} );
} );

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
