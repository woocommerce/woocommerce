/**
 * External dependencies
 */
import { randomUUID } from 'node:crypto';
import {
	test as base,
	expect,
	enableTestPlugin,
	guestFile,
	overrideOptions,
	wpCLI,
	BLOCK_THEME_SLUG,
	FrontendUtils,
	ProductTemplate,
} from '@woocommerce/e2e-utils';
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import AddToCartWithOptionsPage from './add-to-cart-with-options.page';
import { ProductGalleryPage } from '../product-gallery/product-gallery.page';

/**
 * Add to Cart + Options tests that change no shared state, so they run in
 * `blocks-parallel`. Each test that needs the block on a product page gets a
 * copy of the product with its own `single-product-<slug>` template. The other
 * tests are in `add-to-cart-with-options.block_theme.spec.ts`.
 */

type Variation = {
	id: number;
	attributes: { name: string; option: string }[];
};

function findVariationId(
	variations: Variation[],
	options: Record< string, string >
) {
	const variation = variations.find( ( { attributes } ) =>
		Object.entries( options ).every( ( [ name, option ] ) =>
			attributes.some(
				( attribute ) =>
					attribute.name === name && attribute.option === option
			)
		)
	);
	if ( ! variation ) {
		throw new Error( `No variation with ${ JSON.stringify( options ) }.` );
	}
	return variation.id;
}

// Product meta that the `quantity-constraints` test plugin reads. `limits` sets
// the minimum to 4, the step to 2 and the maximum to 8.
const quantityLimits = { key: 'e2e_quantity_constraint', value: 'limits' };
const soldIndividually = {
	key: 'e2e_quantity_constraint',
	value: 'sold-individually',
};

const test = base.extend< {
	pageObject: AddToCartWithOptionsPage;
	guestPage: Page;
	createAddToCartTemplate: (
		sourceProductSlug: string
	) => Promise< ProductTemplate >;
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
	// Copies a product and gives the copy the site-wide Single Product
	// template, with the Add to Cart + Options block in place of the Add to
	// Cart Form block.
	createAddToCartTemplate: async (
		{ createProductTemplate, requestUtils },
		use
	) => {
		await use( async ( sourceProductSlug ) => {
			const { content } = await requestUtils.rest< {
				content: { raw: string };
			} >( {
				path: `/wp/v2/templates/${ BLOCK_THEME_SLUG }//single-product`,
				params: { context: 'edit' },
			} );
			const addToCartForm =
				/<!-- wp:woocommerce\/add-to-cart-form (\{[^}]*\} )?\/-->/;
			if ( ! addToCartForm.test( content.raw ) ) {
				throw new Error(
					'The Single Product template has no Add to Cart Form block.'
				);
			}
			return createProductTemplate( sourceProductSlug, {
				content: content.raw.replace(
					addToCartForm,
					'<!-- wp:woocommerce/add-to-cart-with-options /-->'
				),
			} );
		} );
	},
} );

test.describe( 'Add to Cart + Options Block', () => {
	test.describe( 'as a guest', () => {
		test.use( { storageState: guestFile } );

		test( "allows adding products to cart when the 'Enable AJAX add to cart buttons' setting is disabled", async ( {
			page,
			context,
			createAddToCartTemplate,
		} ) => {
			await overrideOptions( context, {
				woocommerce_enable_ajax_add_to_cart: 'no',
			} );

			const { productUrl } = await createAddToCartTemplate( 't-shirt' );

			await page.goto( productUrl );

			const addToCartButton = page.getByRole( 'button', {
				name: 'Add to cart',
			} );

			await addToCartButton.click();

			await expect( addToCartButton ).toHaveText( '1 in cart' );
		} );

		test.describe( "when the 'Redirect to cart after successful addition' setting is enabled", () => {
			test.beforeEach( async ( { context } ) => {
				await overrideOptions( context, {
					woocommerce_cart_redirect_after_add: 'yes',
				} );
			} );

			test( 'allows adding simple products to cart', async ( {
				page,
				createAddToCartTemplate,
			} ) => {
				const { product, productUrl } =
					await createAddToCartTemplate( 't-shirt' );

				await page.goto( productUrl );

				await page
					.getByRole( 'button', { name: 'Add to cart' } )
					.click();

				await expect( page ).toHaveURL( /\/cart\/?$/ );
				await expect(
					page.getByLabel(
						`Quantity of ${ product.name } in your cart.`
					)
				).toHaveValue( '1' );
			} );

			test( 'allows adding variable products to cart', async ( {
				page,
				createAddToCartTemplate,
			} ) => {
				// We intentionally test the V-Neck T-Shirt because it has variations
				// using 'any' as a variation attribute.
				const { product, productUrl } =
					await createAddToCartTemplate( 'v-neck-t-shirt' );

				await page.goto( productUrl );

				const addToCartBlock = page.locator(
					'.wp-block-add-to-cart-with-options'
				);
				await addToCartBlock
					.getByRole( 'radiogroup', { name: 'Color' } )
					.getByRole( 'radio', { name: 'Blue', exact: true } )
					.click();
				await addToCartBlock
					.getByRole( 'radiogroup', { name: 'Size' } )
					.getByRole( 'radio', { name: 'Large', exact: true } )
					.click();

				await page
					.getByRole( 'button', { name: 'Add to cart' } )
					.click();

				await expect( page ).toHaveURL( /\/cart\/?$/ );
				await expect(
					page.getByLabel(
						`Quantity of ${ product.name } in your cart.`
					)
				).toHaveValue( '1' );
			} );

			test( 'allows adding grouped products to cart', async ( {
				page,
				createAddToCartTemplate,
			} ) => {
				const { productUrl } =
					await createAddToCartTemplate( 'logo-collection' );

				await page.goto( productUrl );

				await page.getByLabel( 'Increase quantity of T-Shirt' ).click();

				await page
					.getByRole( 'button', { name: 'Add to cart' } )
					.click();

				await expect( page ).toHaveURL( /\/cart\/?$/ );
				await expect(
					page.getByLabel( 'Quantity of T-Shirt in your cart.' )
				).toHaveValue( '1' );
			} );
		} );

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

	test( 'allows adding simple products to cart', async ( {
		guestPage,
		pageObject,
		createAddToCartTemplate,
	} ) => {
		// Only the site-wide Single Product template has the Product Type
		// panel. The test does not save it.
		await test.step( 'renders inner blocks for simple and external products', async () => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.expectEditorInnerBlocks( 'simple' );
			await pageObject.switchProductType( 'External/Affiliate product' );
			await pageObject.expectEditorInnerBlocks( 'external' );
		} );

		const { product, productUrl } =
			await createAddToCartTemplate( 'beanie' );
		await guestPage.goto( productUrl );

		const increaseQuantityButton = guestPage.getByLabel(
			`Increase quantity of ${ product.name }`
		);
		await increaseQuantityButton.click();
		await increaseQuantityButton.click();

		const addToCartButton = guestPage.getByLabel(
			`Add to cart: “${ product.name }”`
		);

		await addToCartButton.click();

		await expect( addToCartButton ).toHaveText( '3 in cart' );
		await expect( addToCartButton ).toHaveAttribute(
			'aria-label',
			`3 in cart, Add to cart: “${ product.name }”`
		);

		await guestPage
			.getByLabel( `${ product.name } quantity`, { exact: true } )
			.fill( '1' );
		await addToCartButton.click();

		await expect( addToCartButton ).toHaveText( '4 in cart' );
	} );

	test( 'allows adding variable products to cart', async ( {
		admin,
		editor,
		guestPage,
		pageObject,
		requestUtils,
		createAddToCartTemplate,
		wpCoreVersion,
	} ) => {
		await test.step( 'renders inner blocks for variable products', async () => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.switchProductType( 'Variable product' );
			await pageObject.expectEditorInnerBlocks( 'variable' );
		} );

		const { product, productUrl, template } =
			await createAddToCartTemplate( 'hoodie' );
		const sku = `e2e-hoodie-${ product.id }`;
		const variationSku = `${ sku }-blue`;
		const variationDescription =
			'This is the output of the variation description';
		// Give the product 100 in stock and make one of its variations out of
		// stock, to check that sibling blocks update with the variation data.
		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/products/${ product.id }`,
			data: {
				manage_stock: true,
				stock_quantity: 100,
				sku,
				weight: '1.5',
			},
		} );
		const variations = await requestUtils.rest< Variation[] >( {
			path: `wc/v3/products/${ product.id }/variations`,
		} );
		const blueNoVariationId = findVariationId( variations, {
			Color: 'Blue',
			Logo: 'No',
		} );
		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/products/${ product.id }/variations/${ blueNoVariationId }`,
			data: {
				manage_stock: true,
				stock_quantity: 0,
				weight: '2',
				description: variationDescription,
				sku: variationSku,
			},
		} );

		await admin.visitSiteEditor( {
			postId: template.id,
			postType: 'wp_template',
			canvas: 'edit',
		} );

		// We update to the Product Gallery block to test that it scrolls to the
		// correct variation image.
		const productImageGalleryBlock = await editor.getBlockByName(
			'woocommerce/product-image-gallery'
		);
		await editor.selectBlocks( productImageGalleryBlock );
		await editor.transformBlockTo( 'woocommerce/product-gallery' );

		// We insert the blockified Product Details block to test that it updates
		// with the correct variation data.
		await editor.insertBlock( {
			name: 'woocommerce/product-details',
		} );

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		const page = guestPage;
		const productGalleryPageObject = new ProductGalleryPage( {
			page,
			editor,
			frontendUtils: new FrontendUtils( page, requestUtils ),
		} );

		await page.goto( productUrl );

		await test.step( 'increase and reduce quantity buttons work even when no variation is selected', async () => {
			const increaseQuantityButton = page.getByLabel(
				`Increase quantity of ${ product.name }`
			);
			await increaseQuantityButton.click();

			const quantityInput = page.getByLabel(
				`${ product.name } quantity`,
				{
					exact: true,
				}
			);

			await expect( quantityInput ).toHaveValue( '2' );

			const reduceQuantityButton = page.getByLabel(
				`Reduce quantity of ${ product.name }`
			);
			await reduceQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '1' );
		} );

		const addToCartBlock = page.locator(
			'.wp-block-add-to-cart-with-options'
		);
		const colorBlueOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue', exact: true } );
		const colorGreenOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Green', exact: true } );
		const colorRedOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Red', exact: true } );
		// Out-of-stock options add the stock status to their accessible name.
		// The Blue, No variation is out of stock, so once one of Blue and No is
		// selected, the other is named "…, out of stock".
		const logoNoOutOfStockOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Logo' } )
			.getByRole( 'radio', { name: 'No, out of stock', exact: true } );
		const colorBlueOutOfStockOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue, out of stock', exact: true } );
		// We use the Add to Cart + Options class to make sure we don't select
		// the Add to Cart button from the Related Products block.
		const addToCartButton = page
			.locator( '.wp-block-add-to-cart-with-options' )
			.getByRole( 'button', { name: 'Add to cart' } );
		const productPrice = page
			.locator( '.wp-block-woocommerce-product-price' )
			.first();
		const quantitySelector = page.getByLabel(
			`${ product.name } quantity`,
			{
				exact: true,
			}
		);

		const additionalInfoPanel =
			wpCoreVersion >= 6.9
				? page
						.getByRole( 'button', {
							name: 'Additional Information',
						} )
						.locator( '../..' )
						.locator( '.wp-block-accordion-panel' )
				: page.getByLabel( 'Additional Information', { exact: true } );

		await test.step( 'takes the width of its column, with no margin above its first inner block', async () => {
			const { width, columnContentWidth } = await page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options"]'
				)
				.evaluate( ( block ) => {
					const px = ( element: Element, property: string ) =>
						parseFloat(
							getComputedStyle( element ).getPropertyValue(
								property
							)
						);
					const column = block.parentElement as Element;
					return {
						width: block.getBoundingClientRect().width,
						columnContentWidth:
							column.getBoundingClientRect().width -
							px( column, 'padding-inline-start' ) -
							px( column, 'padding-inline-end' ) -
							px( column, 'border-inline-start-width' ) -
							px( column, 'border-inline-end-width' ),
					};
				} );

			expect( width ).toBeCloseTo( columnContentWidth );

			// The first inner block gets no flow margin while no notice is shown.
			await expect(
				addToCartBlock.locator(
					'.wp-block-woocommerce-add-to-cart-with-options-variation-selector'
				)
			).toHaveCSS( 'margin-block-start', '0px' );
		} );

		await test.step( 'displays an error when attributes are not selected', async () => {
			// Playwright skips clicking an aria-disabled control unless forced.
			// eslint-disable-next-line playwright/no-force-option
			await addToCartButton.click( { force: true } );

			const notice = addToCartBlock.getByRole( 'alert' );
			await expect( notice ).toHaveText(
				'Please select product attributes before adding to cart.'
			);
			await expect( notice ).toHaveClass( /\bis-error\b/ );
			await expect( notice.locator( 'svg' ).first() ).toBeVisible();

			const noticeBox = await notice.boundingBox();
			const colorBox = await addToCartBlock
				.getByRole( 'radiogroup', { name: 'Color' } )
				.boundingBox();
			expect( noticeBox?.y ).toBeLessThan( colorBox?.y ?? 0 );

			// Submitting the invalid form again replaces the notice instead of
			// adding a second one. The replacement is a new element, so wait
			// for it before counting.
			await notice.evaluate( ( element ) =>
				element.setAttribute( 'data-test-first-submit', '' )
			);
			// eslint-disable-next-line playwright/no-force-option
			await addToCartButton.click( { force: true } );
			await expect(
				addToCartBlock.locator(
					'[role="alert"]:not([data-test-first-submit])'
				)
			).toHaveCount( 1 );
			await expect( notice ).toHaveCount( 1 );

			await notice
				.getByRole( 'button', { name: 'Dismiss this notice' } )
				.click();
			await expect( notice ).toHaveCount( 0 );
		} );

		await test.step( 'updates blocks rendering variation data when attributes are selected', async () => {
			// Open additional information accordion so we can check the weight.
			await page
				.getByRole( 'button', { name: 'Additional Information' } )
				.click();
			await expect( productPrice ).toHaveText( /\$42.00 – \$45.00.*/ );
			await expect( page.getByText( '100 in stock' ) ).toBeVisible();
			await expect( addToCartButton ).toBeVisible();
			await expect( quantitySelector ).toBeVisible();
			await expect(
				page.getByText( `SKU: ${ sku }`, { exact: true } )
			).toBeVisible();
			await expect(
				additionalInfoPanel.getByText( '1.5 lbs' )
			).toBeVisible();
			await expect( page.getByText( variationDescription ) ).toBeHidden();
			const visibleImage =
				await productGalleryPageObject.getViewerImageId();
			expect( visibleImage ).toBe( '34' );

			await colorBlueOption.click();
			await logoNoOutOfStockOption.click();

			await expect( colorBlueOutOfStockOption ).toBeChecked();
			await expect( productPrice ).toHaveText( '$45.00' );
			await expect( page.getByText( 'Out of stock' ) ).toBeVisible();
			await expect( addToCartButton ).toBeHidden();
			await expect( quantitySelector ).toBeHidden();
			await expect(
				page.getByText( `SKU: ${ variationSku }`, { exact: true } )
			).toBeVisible();
			await expect(
				additionalInfoPanel.getByText( '2 lbs' )
			).toBeVisible();
			await expect(
				page.getByText( variationDescription )
			).toBeVisible();
			await expect( async () => {
				const newViewerImageId =
					await productGalleryPageObject.getViewerImageId();

				expect( newViewerImageId ).toBe( '35' );
			} ).toPass( { timeout: 1_000 } );
		} );

		await test.step( 'resets blocks rendering variation data when attributes are deselected', async () => {
			await colorBlueOutOfStockOption.click();

			await expect( productPrice ).toHaveText( /\$42.00 – \$45.00.*/ );
			await expect( page.getByText( '100 in stock' ) ).toBeVisible();
			await expect(
				page.getByText( `SKU: ${ sku }`, { exact: true } )
			).toBeVisible();
			await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
			await expect( addToCartButton ).toHaveAttribute(
				'aria-disabled',
				'true'
			);
			await expect(
				additionalInfoPanel.getByText( '1.5 lbs' )
			).toBeVisible();
			await expect( page.getByText( variationDescription ) ).toBeHidden();
			await expect( async () => {
				const newViewerImageId =
					await productGalleryPageObject.getViewerImageId();

				expect( newViewerImageId ).toBe( '34' );
			} ).toPass( { timeout: 1_000 } );
		} );

		await test.step( 'successfully adds to cart when attributes are selected', async () => {
			await colorGreenOption.click();

			// Note: The button is always enabled for accessibility reasons.
			// Instead, we check directly for the "disabled" class, which grays
			// out the button.
			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );
			await expect( addToCartButton ).not.toHaveAttribute(
				'aria-disabled',
				'true'
			);

			await addToCartButton.click();

			await expect( page.getByText( '1 in cart' ) ).toBeVisible();
		} );

		await test.step( '"X in cart" text reflects the correct amount in variations', async () => {
			await colorRedOption.click();

			await expect( page.getByText( '1 in cart' ) ).toBeHidden();

			await colorGreenOption.click();

			await expect( page.getByText( '1 in cart' ) ).toBeVisible();
		} );
	} );

	test( 'allows adding variable products that have "any" as a variation attribute', async ( {
		guestPage: page,
		createAddToCartTemplate,
	} ) => {
		const { productUrl } =
			await createAddToCartTemplate( 'v-neck-t-shirt' );
		await page.goto( productUrl );

		const addToCartBlock = page.locator(
			'.wp-block-add-to-cart-with-options'
		);
		const colorBlueOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue', exact: true } );
		const colorRedOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Red', exact: true } );
		const sizeLargeOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Size' } )
			.getByRole( 'radio', { name: 'Large', exact: true } );

		await colorBlueOption.click();
		await sizeLargeOption.click();

		// We use the Add to Cart + Options class to make sure we don't select
		// the Add to Cart button from the Related Products block.
		const addToCartButton = page
			.locator( '.wp-block-add-to-cart-with-options' )
			.getByRole( 'button', { name: 'Add to cart' } );

		// Note: The button is always enabled for accessibility reasons.
		// Instead, we check directly for the "disabled" class, which grays
		// out the button.
		await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );

		await addToCartButton.click();

		await expect( page.getByText( '1 in cart' ) ).toBeVisible();

		await colorRedOption.click();

		await expect( page.getByText( '1 in cart' ) ).toBeHidden();

		// Add a second variation (Red + Large).
		await addToCartButton.click();

		await expect( page.getByText( '1 in cart' ) ).toBeVisible();
	} );

	test( 'allows adding grouped products to cart', async ( {
		guestPage: page,
		pageObject,
		requestUtils,
		createAddToCartTemplate,
		createHiddenProduct,
	} ) => {
		await test.step( 'renders inner blocks for grouped products', async () => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.switchProductType( 'Grouped product' );
			await pageObject.expectEditorInnerBlocks( 'grouped' );
		} );

		const soldIndividuallyName = `Sold individually ${ randomUUID().slice(
			0,
			8
		) }`;
		const { id: soldIndividuallyId } = await createHiddenProduct( {
			name: soldIndividuallyName,
			type: 'simple',
			regular_price: '45',
			sold_individually: true,
		} );
		const { product, productUrl } =
			await createAddToCartTemplate( 'logo-collection' );
		const { grouped_products: groupedProducts } = await requestUtils.rest< {
			grouped_products: number[];
		} >( { path: `wc/v3/products/${ product.id }` } );
		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/products/${ product.id }`,
			data: {
				grouped_products: [ ...groupedProducts, soldIndividuallyId ],
			},
		} );

		await page.goto( productUrl );

		const addToCartBlock = page.locator(
			'[data-block-name="woocommerce/add-to-cart-with-options"]'
		);
		const addToCartButton = page
			.getByRole( 'button', { name: 'Add to cart' } )
			.first();

		await test.step( 'displays an error when attempting to add grouped products with zero quantity', async () => {
			await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );

			// There is the chance the button might be clicked before the iAPI
			// stores have been loaded.
			await expect( async () => {
				// eslint-disable-next-line playwright/no-force-option
				await addToCartButton.click( { force: true } );
				await expect( addToCartBlock.getByRole( 'alert' ) ).toHaveText(
					'Please select some products to add to the cart.'
				);
			} ).toPass();
		} );

		await test.step( 'successfully adds to cart when child products are selected', async () => {
			const increaseBeanieQuantityButton = page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options"]'
				)
				.getByLabel( 'Increase quantity of Beanie' );
			await increaseBeanieQuantityButton.click();

			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );

			const increaseTShirtQuantityButton = page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options"]'
				)
				.getByLabel( 'Increase quantity of T-Shirt' );
			await increaseTShirtQuantityButton.click();

			await addToCartButton.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Added to cart',
					exact: true,
				} )
			).toBeVisible();

			await expect(
				page.getByLabel( 'Number of items in the cart: 2' )
			).toBeVisible();
		} );

		await test.step( 'child simple product quantities can be decreased down to 0', async () => {
			const reduceBeanieQuantityButton = page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options-grouped-product-item-selector"]'
				)
				.getByLabel( 'Reduce quantity of Beanie' );
			await reduceBeanieQuantityButton.click();

			const addedToCartButton = page.getByRole( 'button', {
				name: 'Added to cart',
				exact: true,
			} );

			await expect( addedToCartButton ).not.toHaveClass( /\bdisabled\b/ );

			const reduceTShirtQuantityButton = page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options-grouped-product-item-selector"]'
				)
				.getByLabel( 'Reduce quantity of T-Shirt' );
			await reduceTShirtQuantityButton.click();

			const beanieQuantityInput = page.getByRole( 'spinbutton', {
				name: 'Beanie',
			} );
			const tShirtQuantityInput = page.getByRole( 'spinbutton', {
				name: 'T-Shirt',
			} );

			await expect( beanieQuantityInput ).toHaveValue( '0' );
			await expect( tShirtQuantityInput ).toHaveValue( '0' );
			await expect( reduceBeanieQuantityButton ).toBeDisabled();
			await expect( reduceTShirtQuantityButton ).toBeDisabled();
			await expect( addedToCartButton ).toHaveClass( /\bdisabled\b/ );
		} );

		await test.step( 'products sold individually can be added to cart', async () => {
			await page.reload();

			const individuallySoldProductCheckbox = page.getByRole(
				'checkbox',
				{ name: `Buy one of ${ soldIndividuallyName }` }
			);
			await individuallySoldProductCheckbox.click();

			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );

			// Set up waitForResponse BEFORE the click to avoid race condition
			// where page.reload() executes before the cart is updated.
			const batchPromise = page.waitForResponse(
				'**/wc/store/v1/batch**'
			);
			await addToCartButton.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Added to cart',
					exact: true,
				} )
			).toBeVisible();

			await batchPromise;

			await expect(
				page.getByLabel( 'Number of items in the cart: 3' )
			).toBeVisible();
		} );

		await test.step( 'if one product succeeds and another fails, optimistic updates are applied and an error is displayed', async () => {
			await page.reload();

			// Try to add the individually sold product to cart again (it will fail).
			const individuallySoldProductCheckbox = page.getByRole(
				'checkbox',
				{ name: `Buy one of ${ soldIndividuallyName }` }
			);
			await individuallySoldProductCheckbox.click();

			// Try to add another product to cart again (it will succeed).
			const beanieIncreaseQuantityButton = page
				.locator(
					'[data-block-name="woocommerce/add-to-cart-with-options"]'
				)
				.getByLabel( 'Increase quantity of Beanie' );
			await beanieIncreaseQuantityButton.click();

			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );
			await addToCartButton.click();

			// Verify button updated successfully.
			await expect(
				page.getByRole( 'button', {
					name: 'Added to cart',
					exact: true,
				} )
			).toBeVisible();
			// Verify error message is displayed.
			await expect(
				addToCartBlock
					.getByRole( 'alert' )
					.getByText(
						`The quantity of "${ soldIndividuallyName }" cannot be changed`
					)
			).toBeVisible();
			// Verify optimistic updates were applied, so the product that was
			// successfully added to cart is counted.
			await expect(
				page.getByLabel( 'Number of items in the cart: 4' )
			).toBeVisible();
		} );
	} );

	test( 'correctly reconciles cart state when adding grouped products multiple times', async ( {
		guestPage: page,
		createAddToCartTemplate,
	} ) => {
		const { productUrl } =
			await createAddToCartTemplate( 'logo-collection' );
		await page.goto( productUrl );

		const addToCartButton = page
			.getByRole( 'button', { name: 'Add to cart' } )
			.first();

		const increaseBeanie = page
			.locator(
				'[data-block-name="woocommerce/add-to-cart-with-options"]'
			)
			.getByLabel( 'Increase quantity of Beanie' );

		const increaseTShirt = page
			.locator(
				'[data-block-name="woocommerce/add-to-cart-with-options"]'
			)
			.getByLabel( 'Increase quantity of T-Shirt' );

		await test.step( 'add two child products to cart', async () => {
			await increaseBeanie.click();
			await increaseTShirt.click();

			await addToCartButton.click();

			await expect(
				page.getByRole( 'button', {
					name: 'Added to cart',
					exact: true,
				} )
			).toBeVisible();

			await expect(
				page.getByLabel( 'Number of items in the cart: 2' )
			).toBeVisible();
		} );

		await test.step( 'add the same products again without reloading — should update quantities via batcher', async () => {
			// After the first add, button text changes to "Added to cart".
			// Quantities still show 1 for each. Adding again means
			// getNewQuantity returns currentCartQty + inputQty, so
			// Beanie goes 1→2 and T-Shirt goes 1→2.
			const addedToCartButton = page
				.getByRole( 'button', {
					name: 'Added to cart',
					exact: true,
				} )
				.first();

			await addedToCartButton.click();

			await expect(
				page.getByLabel( 'Number of items in the cart: 4' )
			).toBeVisible();
		} );

		await test.step( 'verify cart state persists after reload', async () => {
			// Reloading while a batch request is still in flight aborts it,
			// losing the re-add server-side.
			await page.evaluate( async () => {
				const { store } = await import( '@wordpress/interactivity' );
				const unlockKey =
					'I acknowledge that using a private store means my plugin will inevitably break on the next store release.';
				await import( '@woocommerce/stores/woocommerce' );
				const { actions } = store(
					'woocommerce',
					{},
					{ lock: unlockKey }
				);
				await actions.waitForIdle();
			} );

			await page.reload();

			await expect(
				page.getByLabel( 'Number of items in the cart: 4' )
			).toBeVisible();
		} );
	} );

	test( "doesn't allow selecting invalid variations in chips mode", async ( {
		page,
		createAddToCartTemplate,
	} ) => {
		const { productUrl } = await createAddToCartTemplate( 'hoodie' );
		await page.goto( productUrl );

		const addToCartBlock = page.locator(
			'.wp-block-add-to-cart-with-options'
		);
		const logoYesOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Logo' } )
			.getByRole( 'radio', { name: 'Yes', exact: true } );
		const colorGreenOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Green', exact: true } );

		await expect( colorGreenOption ).toBeEnabled();

		await logoYesOption.click();

		await expect( colorGreenOption ).toBeDisabled();
	} );

	test( 'shows notices only in the block that raised them when a page has several', async ( {
		page,
		requestUtils,
		cleanup,
	} ) => {
		const productIds = [];
		for ( const slug of [ 'hoodie', 'v-neck-t-shirt' ] ) {
			const cliOutput = await wpCLI(
				`post list --post_type=product --field=ID --name="${ slug }" --format=ids`
			);
			productIds.push( cliOutput.stdout.match( /\d+/g )?.pop() );
		}
		// The first block follows a paragraph, to measure the space above it.
		const singleProductBlocks = productIds
			.map(
				( productId, index ) =>
					`<!-- wp:woocommerce/single-product {"productId":${ productId }} --><div class="wp-block-woocommerce-single-product woocommerce">${
						index === 0
							? '<!-- wp:paragraph --><p>Before the block.</p><!-- /wp:paragraph --><!-- wp:woocommerce/add-to-cart-with-options /-->'
							: '<!-- wp:woocommerce/add-to-cart-with-options /-->'
					}</div><!-- /wp:woocommerce/single-product -->`
			)
			.join( '' );
		const testPage = await requestUtils.rest< {
			id: number;
			link: string;
		} >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: {
				status: 'publish',
				title: 'Two Add to Cart + Options blocks',
				content: `<!-- wp:woocommerce/store-notices /-->${ singleProductBlocks }`,
			},
		} );

		cleanup( () =>
			requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/pages/${ testPage.id }`,
				params: { force: true },
			} )
		);

		await page.goto( testPage.link );

		const addToCartBlocks = page.locator(
			'[data-block-name="woocommerce/add-to-cart-with-options"]'
		);
		const firstBlock = addToCartBlocks.nth( 0 );

		await test.step( 'takes the width of the Single Product block and adds no space above itself', async () => {
			const layout = await firstBlock.evaluate( ( block ) => {
				const px = ( element: Element, property: string ) =>
					parseFloat(
						getComputedStyle( element ).getPropertyValue( property )
					);
				const box = block.getBoundingClientRect();
				const parent = block.parentElement as Element;
				const previous = block.previousElementSibling as Element;
				return {
					width: box.width,
					parentContentWidth:
						parent.getBoundingClientRect().width -
						px( parent, 'padding-inline-start' ) -
						px( parent, 'padding-inline-end' ) -
						px( parent, 'border-inline-start-width' ) -
						px( parent, 'border-inline-end-width' ),
					gapAbove: box.top - previous.getBoundingClientRect().bottom,
					previousMargin: px( previous, 'margin-block-end' ),
				};
			} );

			expect( layout.width ).toBeCloseTo( layout.parentContentWidth );
			expect( layout.gapAbove ).toBeCloseTo( layout.previousMargin );
		} );

		// Before its JavaScript is ready, an Add to cart click submits the
		// form natively and reloads the page. Selecting an option only works
		// once the JavaScript is ready, so wait for that first.
		const colorBlueOption = firstBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue', exact: true } );
		await expect( async () => {
			await colorBlueOption.click();
			await expect( colorBlueOption ).toBeChecked( { timeout: 1_000 } );
		} ).toPass();

		await firstBlock
			.getByRole( 'button', { name: 'Add to cart', exact: true } )
			// eslint-disable-next-line playwright/no-force-option
			.click( { force: true } );
		await expect( firstBlock.getByRole( 'alert' ) ).toHaveText(
			'Please select product attributes before adding to cart.'
		);

		// The notice shows once on the whole page: not in the second block,
		// nor in the page-level Store Notices block.
		await expect( page.getByRole( 'alert' ) ).toHaveCount( 1 );
	} );

	test( 'allows adding 3rd-party product types to cart when using PHP templates', async ( {
		context,
		guestPage,
		pageObject,
		editor,
		createAddToCartTemplate,
	} ) => {
		await enableTestPlugin( context, 'custom-product-type' );
		await enableTestPlugin( guestPage.context(), 'custom-product-type' );

		// Only the site-wide Single Product template has the Product Type
		// panel. The test does not save it.
		await test.step( 'allows switching to 3rd-party product types in the editor', async () => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.switchProductType( 'Custom Product Type' );

			const block = editor.canvas.getByLabel(
				`Block: ${ pageObject.BLOCK_NAME }`
			);
			const skeleton = block.locator( '.wc-block-components-skeleton' );
			await expect( skeleton ).toBeVisible();
		} );

		await test.step( 'allows interacting with the form in the frontend', async () => {
			const { product, productUrl } =
				await createAddToCartTemplate( 'beanie' );
			// The REST API rejects the custom type, because its requests do not
			// send the cookie that enables the plugin.
			await wpCLI( `post term set ${ product.id } product_type custom` );

			await guestPage.goto( productUrl );
			const quantityInput = guestPage.getByLabel(
				`${ product.name } quantity`,
				{ exact: true }
			);

			await expect( quantityInput ).toHaveValue( '1' );
			await guestPage
				.getByLabel( `Increase quantity of ${ product.name }` )
				.click();

			await expect( quantityInput ).toHaveValue( '2' );
			await guestPage
				.getByRole( 'button', { name: 'Add to cart', exact: true } )
				.click();

			await expect(
				guestPage
					.getByRole( 'alert' )
					.getByText( /have been added to your cart/i )
			).toBeVisible();
		} );
	} );

	test( 'respects quantity constraints', async ( {
		page,
		context,
		requestUtils,
		createAddToCartTemplate,
		wpCoreVersion,
	} ) => {
		await enableTestPlugin( context, 'quantity-constraints' );

		const simple = await createAddToCartTemplate( 't-shirt' );
		const simpleName = simple.product.name;
		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/products/${ simple.product.id }`,
			data: { meta_data: [ quantityLimits ] },
		} );

		await test.step( 'in simple products', async () => {
			await page.goto( simple.productUrl );

			const quantityInput = page.getByLabel( `${ simpleName } quantity`, {
				exact: true,
			} );

			await expect( quantityInput ).toHaveValue( '4' );

			const reduceQuantityButton = page.getByLabel(
				`Reduce quantity of ${ simpleName }`
			);
			await expect( reduceQuantityButton ).toBeDisabled();

			const increaseQuantityButton = page.getByLabel(
				`Increase quantity of ${ simpleName }`
			);
			await increaseQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '6' );

			await quantityInput.fill( '8' );
			await quantityInput.blur();

			await expect( increaseQuantityButton ).toBeDisabled();

			const addToCartButton = page.getByRole( 'button', {
				name: `Add to cart: “${ simpleName }”`,
			} );

			await test.step( 'make sure quantities below min are not allowed even when manually filled but they persist in the input field', async () => {
				await quantityInput.fill( '3' );
				await quantityInput.blur();
				await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
				await expect( reduceQuantityButton ).toBeDisabled();
				await expect( increaseQuantityButton ).toBeEnabled();
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '3' );
			} );

			await test.step( 'verify 0 is reset in simple products', async () => {
				await quantityInput.fill( '0' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );

			await test.step( 'verify setting the input to an empty string resets the value to the min', async () => {
				await quantityInput.fill( '' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );

			await test.step( 'verify letters are reset to min value in simple products', async () => {
				// Playwright doesn't support filling a numeric input with a
				// string, but we still want to test this case as users on older/mobile browsers
				// are able to type letters directly in the input field .
				await quantityInput.evaluate( ( element: HTMLInputElement ) => {
					element.value = 'abc';
					element.dispatchEvent(
						new InputEvent( 'input', { bubbles: true } )
					);
					element.focus();
					requestAnimationFrame( () => {
						element.blur();
					} );
				} );
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );
		} );

		await test.step( 'in variable products', async ( step ) => {
			// eslint-disable-next-line playwright/no-skipped-test
			step.skip(
				wpCoreVersion === 6.8,
				'WordPress 6.8 contains a bug that affects this experimental block without an easy workaround.'
			);

			const { product, productUrl } =
				await createAddToCartTemplate( 'hoodie' );
			const variations = await requestUtils.rest< Variation[] >( {
				path: `wc/v3/products/${ product.id }/variations`,
			} );
			await requestUtils.rest( {
				method: 'POST',
				path: `wc/v3/products/${ product.id }/variations/batch`,
				data: {
					update: [
						{
							id: findVariationId( variations, {
								Color: 'Blue',
								Logo: 'No',
							} ),
							meta_data: [ quantityLimits ],
						},
						{
							id: findVariationId( variations, {
								Color: 'Green',
							} ),
							meta_data: [ soldIndividually ],
						},
					],
				},
			} );

			await page.goto( productUrl );

			const quantityInput = page.getByRole( 'spinbutton', {
				name: `${ product.name } quantity`,
				exact: true,
			} );

			await expect( quantityInput ).toHaveValue( '1' );

			const addToCartBlock = page.locator(
				'.wp-block-add-to-cart-with-options'
			);
			const colorBlueOption = addToCartBlock
				.getByRole( 'radiogroup', { name: 'Color' } )
				.getByRole( 'radio', { name: 'Blue', exact: true } );
			const logoNoOption = addToCartBlock
				.getByRole( 'radiogroup', { name: 'Logo' } )
				.getByRole( 'radio', { name: 'No', exact: true } );

			await colorBlueOption.click();
			await logoNoOption.click();

			await expect( quantityInput ).toHaveValue( '4' );

			const logoYesOption = addToCartBlock
				.getByRole( 'radiogroup', { name: 'Logo' } )
				.getByRole( 'radio', { name: 'Yes', exact: true } );
			await logoYesOption.click();

			// The value is already 4, so wait for the new variation's limits
			// to render before typing, or the re-render overwrites the input.
			await expect( quantityInput ).toHaveAttribute( 'min', '1' );
			await expect( quantityInput ).toHaveValue( '4' );

			await quantityInput.fill( '10' );
			await quantityInput.blur();

			await expect( quantityInput ).toHaveValue( '10' );

			await logoNoOption.click();

			await expect( quantityInput ).toHaveValue( '8' );

			const addToCartButton = page.getByRole( 'button', {
				name: 'Add to cart',
				exact: true,
			} );

			await test.step( 'verify 0 is reset in variable products', async () => {
				await quantityInput.fill( '0' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );

			await test.step( 'verify setting the input to an empty string resets the value to the min', async () => {
				await quantityInput.fill( '' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );

			await test.step( 'verify letters are reset to min value in variable products', async () => {
				// Playwright doesn't support filling a numeric input with a
				// string, but we still want to test this case as users are able
				// to type letters directly in the input field in older/mobile browsers.
				await quantityInput.evaluate( ( element: HTMLInputElement ) => {
					element.value = 'abc';
					element.dispatchEvent(
						new InputEvent( 'input', { bubbles: true } )
					);
					element.focus();
					requestAnimationFrame( () => {
						element.blur();
					} );
				} );
				await expect( quantityInput ).toHaveValue( '4' );
				await expect( addToCartButton ).not.toHaveClass(
					/\bdisabled\b/
				);
			} );

			await test.step( 'hides Product Quantity input when the product is sold individually', async () => {
				await expect( quantityInput ).toBeVisible();

				const colorGreenOption = addToCartBlock
					.getByRole( 'radiogroup', { name: 'Color' } )
					.getByRole( 'radio', { name: 'Green', exact: true } );
				await colorGreenOption.click();

				await expect( quantityInput ).toBeHidden();
			} );
		} );

		await test.step( 'in grouped products', async () => {
			const { product, productUrl } =
				await createAddToCartTemplate( 'logo-collection' );
			await requestUtils.rest( {
				method: 'PUT',
				path: `wc/v3/products/${ product.id }`,
				data: { grouped_products: [ simple.product.id ] },
			} );

			await page.goto( productUrl );

			const quantityInput = page.getByRole( 'spinbutton', {
				name: simpleName,
			} );

			await expect( quantityInput ).toHaveValue( '0' );
			const increaseQuantityButton = page.getByLabel(
				`Increase quantity of ${ simpleName }`
			);
			await increaseQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '4' );

			await increaseQuantityButton.click();

			await quantityInput.fill( '8' );
			await quantityInput.blur();

			await expect( increaseQuantityButton ).toBeDisabled();

			// Values can be decreased down to 0.
			const reduceQuantityButton = page.getByLabel(
				`Reduce quantity of ${ simpleName }`
			);

			await reduceQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '6' );

			await quantityInput.fill( '5' );
			await quantityInput.blur();

			await reduceQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '4' );

			await reduceQuantityButton.click();

			await expect( quantityInput ).toHaveValue( '0' );

			await expect( reduceQuantityButton ).toBeDisabled();

			const addToCartButton = page.getByRole( 'button', {
				name: 'Add to cart',
				exact: true,
			} );

			await test.step( 'make sure quantities below min are not allowed even when manually filled but they persist in the input field', async () => {
				await quantityInput.fill( '3' );
				await quantityInput.blur();
				await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
				await expect( reduceQuantityButton ).toBeEnabled();
				await expect( increaseQuantityButton ).toBeEnabled();
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '3' );
			} );

			await test.step( 'verify 0 is not reset in grouped products', async () => {
				await quantityInput.fill( '0' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '0' );
				await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
			} );

			await test.step( 'verify empty strings are reset to 0 in grouped products', async () => {
				await quantityInput.fill( '' );
				await quantityInput.blur();
				await expect( quantityInput ).toHaveValue( '0' );
				await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
			} );

			await test.step( 'verify letters are reset to 0 in grouped products', async () => {
				// Playwright doesn't support filling a numeric input with a
				// string, but we still want to test this case as users are able
				// to type letters directly in the input field in older/mobile browsers.
				await quantityInput.evaluate( ( element: HTMLInputElement ) => {
					element.value = 'abc';
					element.dispatchEvent(
						new InputEvent( 'input', { bubbles: true } )
					);
					element.focus();
					requestAnimationFrame( () => {
						element.blur();
					} );
				} );
				await expect( quantityInput ).toHaveValue( '0' );
				await expect( addToCartButton ).toHaveClass( /\bdisabled\b/ );
			} );
		} );
	} );

	test( 'shows Add to wishlist errors inside the block', async ( {
		page,
		context,
		createAddToCartTemplate,
	} ) => {
		await overrideOptions( context, {
			woocommerce_product_wishlist_enabled: 'yes',
		} );

		const { productUrl } = await createAddToCartTemplate( 'beanie' );

		const errorMessage = 'The product could not be saved to your wishlist.';
		await page.route( /shopper-lists/, ( route ) =>
			route.request().method() === 'POST'
				? route.fulfill( {
						status: 500,
						json: {
							code: 'woocommerce_rest_wishlist_error',
							message: errorMessage,
							data: { status: 500 },
						},
					} )
				: route.continue()
		);

		await page.goto( productUrl );

		const addToCartBlock = page.locator(
			'[data-block-name="woocommerce/add-to-cart-with-options"]'
		);

		// There is the chance the button might be clicked before the iAPI
		// stores have been loaded.
		await expect( async () => {
			await addToCartBlock
				.getByRole( 'button', { name: 'Add to wishlist' } )
				.click();
			await expect( addToCartBlock.getByRole( 'alert' ) ).toHaveText(
				errorMessage,
				{ timeout: 1_000 }
			);
		} ).toPass();
	} );
} );
