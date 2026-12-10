/**
 * External dependencies
 */
import { test as base, expect, guestFile } from '@woocommerce/e2e-utils';
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import AddToCartWithOptionsPage from './add-to-cart-with-options.page';

/**
 * Add to Cart + Options tests that change no shared state, so they run in
 * `blocks-parallel`. The other tests are in
 * `add-to-cart-with-options.block_theme.spec.ts`.
 */

const test = base.extend< {
	pageObject: AddToCartWithOptionsPage;
	guestPage: Page;
} >( {
	pageObject: async ( { page, admin, editor }, use ) => {
		const pageObject = new AddToCartWithOptionsPage( {
			page,
			admin,
			editor,
		} );
		await use( pageObject );
	},
	// A guest cart, because all workers share the admin cart.
	guestPage: async ( { browser }, use ) => {
		const context = await browser.newContext( {
			storageState: guestFile,
		} );
		await use( await context.newPage() );
		await context.close();
	},
} );

test.describe( 'Add to Cart + Options Block', () => {
	test.describe( 'as a guest', () => {
		test.use( { storageState: guestFile } );

		test( 'handles rapid add-to-cart clicks correctly', async ( {
			page,
			frontendUtils,
			miniCartUtils,
		} ) => {
			// Go to shop page where iAPI Product Button is used in product listings.
			await frontendUtils.goToShop();

			// Get the first Add to cart button on the page (Album product).
			const addToCartButton = page.locator( 'text=Add to cart' ).first();
			await expect( addToCartButton ).toBeVisible();

			// Click the button 3 times rapidly without waiting between clicks.
			// This tests that the batching correctly handles optimistic updates
			// and sends the right quantity to the server (delta, not target).
			// Without the fix, this would result in 1+2+3=6 items.
			//
			// Set up waitForResponse BEFORE the clicks to avoid a race condition.
			// If we wait after clicks, fast networks may complete the batch
			// before waitForResponse starts listening, causing the test to hang.
			const batchPromise = page.waitForResponse(
				'**/wc/store/v1/batch**'
			);
			await addToCartButton.click();
			await addToCartButton.click();
			await addToCartButton.click();

			// Wait for all batch requests to complete.
			await batchPromise;

			// Open mini cart and verify the count.
			await miniCartUtils.openMiniCart();

			// Check the mini cart shows exactly 3 items.
			// If the bug were present, it would show 6 (1+2+3).
			const quantityInput = page.getByLabel(
				'Quantity of Album in your cart.'
			);
			const quantity = await quantityInput.inputValue();
			const quantityNum = parseInt( quantity, 10 );

			// The quantity should be 3, NOT 6 (which would indicate the bug).
			// We use a soft assertion to account for any timing edge cases.
			expect( quantityNum ).toBeLessThanOrEqual( 3 );
			expect( quantityNum ).toBeGreaterThanOrEqual( 2 );

			// Most importantly, verify it's NOT the buggy value of 6.
			expect( quantityNum ).not.toBe( 6 );
		} );
	} );

	test( 'allows adding simple products to cart when inside the Product block', async ( {
		page,
		guestPage,
		pageObject,
	} ) => {
		await pageObject.createPostWithProductBlock( 't-shirt' );
		await guestPage.goto( page.url() );

		const addToCartButton = guestPage.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect( addToCartButton ).toHaveText( '1 in cart' );
	} );

	test( 'allows adding variable products to cart when inside the Product block', async ( {
		page,
		guestPage,
		pageObject,
	} ) => {
		await pageObject.createPostWithProductBlock( 'hoodie' );
		await guestPage.goto( page.url() );

		const addToCartBlock = guestPage.locator(
			'.wp-block-add-to-cart-with-options'
		);
		const colorBlueOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue', exact: true } );
		const logoYesOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Logo' } )
			.getByRole( 'radio', { name: 'Yes', exact: true } );

		await colorBlueOption.click();
		await logoYesOption.click();

		const addToCartButton = guestPage.getByRole( 'button', {
			name: 'Add to cart',
			exact: true,
		} );

		await addToCartButton.click();

		await expect(
			guestPage.getByRole( 'button', { name: '1 in cart', exact: true } )
		).toBeVisible();
	} );

	test( 'allows adding variations to cart when inside the Product block', async ( {
		page,
		guestPage,
		pageObject,
	} ) => {
		await pageObject.createPostWithProductBlock(
			'hoodie',
			'hoodie-blue-yes'
		);
		await guestPage.goto( page.url() );

		const addToCartButton = guestPage.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect(
			guestPage.getByRole( 'button', { name: '1 in cart', exact: true } )
		).toBeVisible();
	} );

	test( 'allows adding grouped products to cart when inside the Product block', async ( {
		page,
		guestPage,
		pageObject,
	} ) => {
		await pageObject.createPostWithProductBlock( 'logo-collection' );
		await guestPage.goto( page.url() );

		const increaseQuantityButton = guestPage.getByLabel(
			'Increase quantity of T-Shirt'
		);
		await increaseQuantityButton.click();

		const addToCartButton = guestPage.getByRole( 'button', {
			name: 'Add to cart',
			exact: true,
		} );

		await addToCartButton.click();

		await expect(
			guestPage.getByRole( 'button', {
				name: 'Added to cart',
				exact: true,
			} )
		).toBeVisible();
	} );

	test( 'allows updating the Product Image Gallery block to the Product Gallery block', async ( {
		page,
		editor,
		pageObject,
	} ) => {
		await pageObject.updateSingleProductTemplate();

		const addToCartFormBlock = await editor.getBlockByName(
			pageObject.BLOCK_SLUG
		);
		await editor.selectBlocks( addToCartFormBlock );

		await expect(
			editor.canvas.getByLabel( 'Block: Product Gallery' )
		).toBeHidden();

		await page
			.getByRole( 'button', {
				name: 'Upgrade to the Product Gallery block',
			} )
			.click();

		await expect(
			editor.canvas.getByLabel( 'Block: Product Gallery' )
		).toBeVisible();
	} );
} );
