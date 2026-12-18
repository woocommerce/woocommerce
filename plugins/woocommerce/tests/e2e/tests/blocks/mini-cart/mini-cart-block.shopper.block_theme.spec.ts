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
	test.beforeEach( async () => {
		await wpCLI( 'option set woocommerce_prices_include_tax no' );
		await wpCLI( 'option set woocommerce_tax_display_cart incl' );
	} );

	test( 'User can see tax label and price including tax', async ( {
		frontendUtils,
		page,
	} ) => {
		await frontendUtils.emptyCart();
		await frontendUtils.goToShop();
		await frontendUtils.addToCart( REGULAR_PRICED_PRODUCT_NAME );
		await frontendUtils.goToMiniCart();

		const miniCartLocator = page
			.getByTestId( 'mini-cart' )
			.getByLabel( 'Number of items in the cart: 1' );

		await expect( miniCartLocator ).toContainText( '(incl. tax)' );

		// Hovering over the mini cart should not change the label,
		// see https://github.com/woocommerce/woocommerce/issues/43691
		await miniCartLocator.dispatchEvent( 'mouseover' );

		await expect( miniCartLocator ).toContainText( '(incl. tax)' );

		await wpCLI( 'option set woocommerce_prices_include_tax yes' );
		await wpCLI( 'option set woocommerce_tax_display_cart excl' );
		await page.reload();

		await expect( miniCartLocator ).toContainText( '(excl. tax)' );
	} );
} );
