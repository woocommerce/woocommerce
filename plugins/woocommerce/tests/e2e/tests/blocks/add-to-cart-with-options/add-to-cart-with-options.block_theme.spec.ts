/**
 * External dependencies
 */
import { test as base, expect, wpCLI } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import AddToCartWithOptionsPage from './add-to-cart-with-options.page';

const test = base.extend< {
	pageObject: AddToCartWithOptionsPage;
} >( {
	pageObject: async ( { page, admin, editor }, use ) => {
		const pageObject = new AddToCartWithOptionsPage( {
			page,
			admin,
			editor,
		} );
		await use( pageObject );
	},
} );

test.describe( 'Add to Cart + Options Block', () => {
	test( 'allows adding variable products with custom attribute slugs', async ( {
		page,
		pageObject,
		editor,
	} ) => {
		// Create a global attribute where the slug intentionally differs from the name.
		const attrOutput = await wpCLI(
			`wc product_attribute create --name="Taille" --slug="custom-waist" --user=1`
		);
		const attrId = attrOutput.stdout.match(
			/product_attribute\s+(\d+)/
		)?.[ 1 ];

		// Create terms with custom slugs that also differ from the names.
		await wpCLI(
			`wc product_attribute_term create ${ attrId } --name="Petit" --slug="s-m" --user=1`
		);
		await wpCLI(
			`wc product_attribute_term create ${ attrId } --name="Grand" --slug="m-l" --user=1`
		);

		// Create a variable product using the global attribute.
		const prodOutput = await wpCLI(
			`wc product create --user=1 --slug="custom-slug-variable" --name="Custom Slug Variable" --type="variable" --attributes='${ JSON.stringify(
				[
					{
						id: Number( attrId ),
						visible: true,
						variation: true,
						options: [ 'Petit', 'Grand' ],
					},
				]
			) }'`
		);
		const productId = prodOutput.stdout.match( /product\s+(\d+)/ )?.[ 1 ];

		// Create a single "Any" variation (empty attributes = matches all terms).
		await wpCLI(
			`wc product_variation create "${ productId }" --user=1 --regular_price="19.99" --attributes='[]'`
		);

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		await test.step( 'when in chips mode', async () => {
			await page.goto( '/product/custom-slug-variable/' );

			// Verify the chips show term names (not slugs).
			const addToCartBlock = page.locator(
				'.wp-block-add-to-cart-with-options'
			);
			const petitOption = addToCartBlock
				.getByRole( 'radiogroup', { name: 'Taille' } )
				.getByRole( 'radio', { name: 'Petit', exact: true } );
			const grandOption = addToCartBlock
				.getByRole( 'radiogroup', { name: 'Taille' } )
				.getByRole( 'radio', { name: 'Grand', exact: true } );
			const addToCartButton = page.getByRole( 'button', {
				name: 'Add to cart',
				exact: true,
			} );

			await expect( petitOption ).toBeEnabled();
			await expect( grandOption ).toBeEnabled();

			await petitOption.click();
			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );
			await addToCartButton.click();
			await expect( page.getByText( '1 in cart' ) ).toBeVisible();
		} );

		await test.step( 'when in dropdown mode', async () => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.setVariationSelectorAttributes( {
				optionStyle: 'dropdown',
			} );
			await editor.saveSiteEditorEntities();

			await page.goto( '/product/custom-slug-variable/' );

			const select = page.getByRole( 'combobox', {
				name: 'Taille',
				exact: true,
			} );
			const petitOption = page.getByRole( 'option', {
				name: 'Petit',
				exact: true,
			} );
			const grandOption = page.getByRole( 'option', {
				name: 'Grand',
				exact: true,
			} );
			const addToCartButton = page.getByRole( 'button', {
				name: '1 in cart',
				exact: true,
			} );

			await expect( petitOption ).toBeEnabled();
			await expect( grandOption ).toBeEnabled();
			await select.selectOption( { label: 'Petit' } );

			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );
			await addToCartButton.click();
			await expect( page.getByText( '2 in cart' ) ).toBeVisible();
		} );
	} );

	test( "doesn't allow selecting invalid variations in dropdown mode", async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await pageObject.updateSingleProductTemplate();
		await pageObject.setVariationSelectorAttributes( {
			optionStyle: 'dropdown',
		} );
		await editor.saveSiteEditorEntities();

		await page.goto( '/product/hoodie/' );

		let colorGreenOption = page.getByRole( 'option', {
			name: 'Green',
			exact: true,
		} );

		// Workaround for the template not being updated on the first load.
		if ( ! ( await colorGreenOption.isVisible() ) ) {
			await page.reload();
			colorGreenOption = page.getByRole( 'option', {
				name: 'Green',
				exact: true,
			} );
		}

		await expect( colorGreenOption ).toBeEnabled();

		await page.getByLabel( 'Logo', { exact: true } ).selectOption( 'Yes' );

		await expect( colorGreenOption ).toBeDisabled();
	} );

	test( "allows adding products to cart when the 'Enable AJAX add to cart buttons' setting is disabled", async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await wpCLI( `option set woocommerce_enable_ajax_add_to_cart no` );

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		await page.goto( '/product/t-shirt' );

		const addToCartButton = page.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect( addToCartButton ).toHaveText( '1 in cart' );
	} );

	test( "allows adding simple products to cart when the 'Redirect to cart after successful addition' setting is enabled", async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await wpCLI( `option set woocommerce_cart_redirect_after_add yes` );

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		await page.goto( '/product/t-shirt' );

		const addToCartButton = page.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect(
			page.getByLabel( 'Quantity of T-Shirt in your cart.' )
		).toHaveValue( '1' );
	} );

	test( "allows adding variable products to cart when the 'Redirect to cart after successful addition' setting is enabled", async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await wpCLI( `option set woocommerce_cart_redirect_after_add yes` );

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		// We intentionally test the V-Neck T-Shirt because it has variations
		// using 'any' as a variation attribute.
		await page.goto( '/product/v-neck-t-shirt/' );

		const addToCartBlock = page.locator(
			'.wp-block-add-to-cart-with-options'
		);
		const colorBlueOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Color' } )
			.getByRole( 'radio', { name: 'Blue', exact: true } );
		const sizeLargeOption = addToCartBlock
			.getByRole( 'radiogroup', { name: 'Size' } )
			.getByRole( 'radio', { name: 'Large', exact: true } );

		await colorBlueOption.click();
		await sizeLargeOption.click();

		const addToCartButton = page.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect(
			page.getByLabel( 'Quantity of V-Neck T-Shirt in your cart.' )
		).toHaveValue( '1' );
	} );

	test( "allows adding grouped products to cart when the 'Redirect to cart after successful addition' setting is enabled", async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await wpCLI( `option set woocommerce_cart_redirect_after_add yes` );

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		await page.goto( '/product/logo-collection' );

		const increaseQuantityButton = page.getByLabel(
			'Increase quantity of T-Shirt'
		);
		await increaseQuantityButton.click();

		const addToCartButton = page.getByRole( 'button', {
			name: 'Add to cart',
		} );

		await addToCartButton.click();

		await expect(
			page.getByLabel( 'Quantity of T-Shirt in your cart.' )
		).toHaveValue( '1' );
	} );

	test( 'shows Add to wishlist errors inside the block', async ( {
		page,
		pageObject,
		editor,
	} ) => {
		await wpCLI( 'option set woocommerce_product_wishlist_enabled yes' );

		await pageObject.updateSingleProductTemplate();

		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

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

		await page.goto( '/product/beanie/' );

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

	test.describe( 'autoselect behavior', () => {
		const productSlug = 'autoselect-t-shirt';
		const productName = 'Autoselect T-shirt';
		const productPermalink = '/product/' + productSlug;
		const productPrice = '13.99';
		const productAttributes: {
			name: string;
			options: string[];
			variation: boolean;
			visible: boolean;
		}[] = [
			{
				name: 'Type',
				options: [ 'T-shirt' ],
				variation: true,
				visible: true,
			},
			{
				name: 'Color',
				options: [ 'Red', 'Blue', 'Green' ],
				variation: true,
				visible: true,
			},
			{
				name: 'Size',
				options: [ 'S', 'L', 'XL' ],
				variation: true,
				visible: true,
			},
		];
		const productVariations: {
			attributes: {
				name: string;
				option: string;
			}[];
		}[] = [
			{
				attributes: [
					{
						name: 'Type',
						option: 'T-shirt',
					},
					{
						name: 'Color',
						option: 'Green',
					},
					{
						name: 'Size',
						option: 'S',
					},
				],
			},
			{
				attributes: [
					{
						name: 'Type',
						option: 'T-shirt',
					},
					{
						name: 'Color',
						option: 'Red',
					},
					{
						name: 'Size',
						option: 'L',
					},
				],
			},
			{
				attributes: [
					{
						name: 'Type',
						option: 'T-shirt',
					},
					{
						name: 'Color',
						option: 'Red',
					},
					{
						name: 'Size',
						option: 'XL',
					},
				],
			},
			{
				attributes: [
					{
						name: 'Type',
						option: 'T-shirt',
					},
					{
						name: 'Color',
						option: 'Blue',
					},
					{
						name: 'Size',
						option: 'XL',
					},
				],
			},
		];

		test.beforeEach( async () => {
			const cliOutput = await wpCLI(
				`wc product create --user=1 --slug="${ productSlug }" --name="${ productName }" --type="variable" --attributes='${ JSON.stringify(
					productAttributes
				) }'`
			);
			const match: RegExpMatchArray | null = cliOutput.stdout.match(
				/Success:\s+Created\s+product\s+(\d+)\.\n?$/
			);
			const productId: string | null = match ? match[ 1 ] : null;
			if ( ! productId ) {
				throw new Error(
					`No productId found, cliOutput: ${ JSON.stringify(
						cliOutput,
						null,
						2
					) }`
				);
			}

			for ( const productVariation of productVariations ) {
				await wpCLI(
					`wc product_variation create --user=1 "${ productId }" --regular_price="${ productPrice }" --attributes='${ JSON.stringify(
						productVariation.attributes
					) }'`
				);
			}
		} );

		for ( const optionStyle of [ 'chips', 'dropdown' ] as (
			'chips' | 'dropdown'
		)[] ) {
			// eslint-disable-next-line playwright/expect-expect
			test( `${ optionStyle }: Test the autoselect block attribute`, async ( {
				page,
				pageObject,
				editor,
			} ) => {
				await pageObject.updateSingleProductTemplate();

				if ( optionStyle === 'chips' ) {
					await editor.saveSiteEditorEntities( {
						isOnlyCurrentEntityDirty: true,
					} );
				} else {
					await pageObject.setVariationSelectorAttributes( {
						optionStyle,
					} );
					await editor.saveSiteEditorEntities();
				}

				await test.step( `${ optionStyle }: Expect NOTHING to be auto-selected (on page load)`, async () => {
					await page.goto( productPermalink );

					await pageObject.expectVariationSelectorOptions(
						productAttributes,
						{ Type: '', Color: '', Size: '' },
						optionStyle
					);
				} );

				await test.step( `${ optionStyle }: Expect attributes to NOT auto-select when user selects something`, async () => {
					await page.goto( productPermalink );

					await pageObject.selectVariationSelectorOptions(
						'Color',
						'Blue',
						optionStyle
					);

					// Expect nothing to be auto-selected
					await pageObject.expectVariationSelectorOptions(
						productAttributes,
						{ Type: '', Color: 'Blue', Size: '' },
						optionStyle
					);
				} );

				await test.step( `${ optionStyle }: Set the autoselect setting to true`, async () => {
					await pageObject.updateSingleProductTemplate();
					await pageObject.setVariationSelectorAttributes( {
						optionStyle,
						autoselect: true,
					} );
					await editor.saveSiteEditorEntities();
				} );

				await test.step( `${ optionStyle }: Expect only the Type attribute to be auto-selected (on page load)`, async () => {
					await page.goto( productPermalink );

					// Expect the Type attribute to be auto-selected (on page load) to "T-shirt", the rest of the attributes should not be selected.
					await pageObject.expectVariationSelectorOptions(
						productAttributes,
						{ Type: 'T-shirt', Color: '', Size: '' },
						optionStyle
					);
				} );

				await test.step( `${ optionStyle }: Expect attributes to auto-select when user selects something`, async () => {
					await page.goto( productPermalink );

					// By setting the Color to "Blue", we expect the Type attribute to be auto-selected to "T-shirt", and the Size to "XL".
					await pageObject.selectVariationSelectorOptions(
						'Color',
						'Blue',
						optionStyle
					);

					await pageObject.expectVariationSelectorOptions(
						productAttributes,
						{ Type: 'T-shirt', Color: 'Blue', Size: 'XL' },
						optionStyle
					);
				} );
			} );

			test( `${ optionStyle }: Test the disabledAttributesAction block attribute`, async ( {
				page,
				pageObject,
				editor,
			} ) => {
				await test.step( `${ optionStyle }: Set the disabledAttributesAction block attribute to "disable"`, async () => {
					await pageObject.updateSingleProductTemplate();

					if ( optionStyle === 'chips' ) {
						await editor.saveSiteEditorEntities( {
							isOnlyCurrentEntityDirty: true,
						} );
					} else {
						await pageObject.setVariationSelectorAttributes( {
							optionStyle,
						} );
						await editor.saveSiteEditorEntities();
					}
				} );
				await test.step( `${ optionStyle }: Expect invalid options to be disabled (by prop) and visible`, async () => {
					await page.goto( productPermalink );

					// By setting the Color to "Blue", the only possible Size remaining is "XL".
					await pageObject.selectVariationSelectorOptions(
						'Color',
						'Blue',
						optionStyle
					);

					if ( optionStyle === 'chips' ) {
						const sizeLChip = page
							.getByRole( 'radiogroup', { name: 'Size' } )
							.getByRole( 'radio', {
								name: 'L',
								exact: true,
							} );
						await expect( sizeLChip ).toBeDisabled();
						await expect( sizeLChip ).not.toHaveAttribute(
							'hidden'
						);
					} else {
						const sizeSelect = page
							.locator( '.wp-block-add-to-cart-with-options' )
							.getByLabel( 'Size', { exact: true } );
						const sizeLOption = sizeSelect.getByRole( 'option', {
							name: 'L',
							exact: true,
						} );
						await expect( sizeLOption ).toBeDisabled();
						await expect( sizeLOption ).not.toHaveAttribute(
							'hidden'
						);
					}
				} );

				await test.step( `${ optionStyle }: Set the disabledAttributesAction block attribute to "hide"`, async () => {
					await pageObject.updateSingleProductTemplate();
					await pageObject.setVariationSelectorAttributes( {
						optionStyle,
						disabledAttributesAction: 'hide',
					} );
					await editor.saveSiteEditorEntities();
				} );
				await test.step( `${ optionStyle }: Expect invalid options to be disabled (by prop) and hidden`, async () => {
					await page.goto( productPermalink );

					// By setting the Color to "Blue", the only possible Size remaining is "XL".
					await pageObject.selectVariationSelectorOptions(
						'Color',
						'Blue',
						optionStyle
					);

					if ( optionStyle === 'chips' ) {
						const sizeLChip = page
							.getByRole( 'radiogroup', { name: 'Size' } )
							.getByRole( 'radio', {
								name: 'L',
								exact: true,
							} );
						await expect( sizeLChip ).toBeHidden();
					} else {
						const sizeSelect = page
							.locator( '.wp-block-add-to-cart-with-options' )
							.getByLabel( 'Size', { exact: true } );
						const sizeLOption = sizeSelect.getByRole( 'option', {
							name: 'L',
							exact: true,
						} );
						await expect( sizeLOption ).toBeHidden();
					}
				} );
			} );

			// eslint-disable-next-line playwright/expect-expect
			test( `${ optionStyle }: Combining autoselect and disabledAttributesAction block attributes should work`, async ( {
				page,
				pageObject,
				editor,
			} ) => {
				for ( const disabledAttributesAction of [
					'disable',
					'hide',
				] as ( 'disable' | 'hide' )[] ) {
					await pageObject.updateSingleProductTemplate();

					await test.step( `${ optionStyle }: Set the disabledAttributesAction block attribute to "${ disabledAttributesAction }"`, async () => {
						await pageObject.setVariationSelectorAttributes( {
							autoselect: true,
							optionStyle,
							disabledAttributesAction,
						} );
						await editor.saveSiteEditorEntities();
					} );
					await test.step( `disabledAttributesAction === ${ disabledAttributesAction }: Expect options to be properly auto-selected`, async () => {
						await page.goto( productPermalink );

						// By selecting the Color to "Blue", the only possible Size remaining is "XL".
						await pageObject.selectVariationSelectorOptions(
							'Color',
							'Blue',
							optionStyle
						);
						// Now, we deselect the Color.
						await pageObject.selectVariationSelectorOptions(
							'Color',
							'',
							optionStyle
						);
						// Now, the attributes should look like this:
						// Type: T-shirt
						// Color: ''
						// Size: XL
						// Because the Size is XL, the only Colors possible are Red and Blue.
						// Now if we select Size: S, the Color should auto-select to Green.
						await pageObject.selectVariationSelectorOptions(
							'Size',
							'S',
							optionStyle
						);
						// Now, the options should look like this:
						// Type: T-shirt
						// Color: Green
						// Size: S

						await pageObject.expectVariationSelectorOptions(
							productAttributes,
							{ Type: 'T-shirt', Color: 'Green', Size: 'S' },
							optionStyle
						);
					} );
				}
			} );
		}

		test( `chips: "X in cart" text displays correctly after auto-selection`, async ( {
			page,
			pageObject,
			editor,
		} ) => {
			await pageObject.updateSingleProductTemplate();
			await pageObject.setVariationSelectorAttributes( {
				optionStyle: 'chips',
				autoselect: true,
			} );
			await editor.saveSiteEditorEntities();

			await test.step( 'Add the Blue/XL variation to cart', async () => {
				await page.goto( productPermalink );

				// Select Blue and XL to match the T-shirt, Blue, XL variation
				await pageObject.selectVariationSelectorOptions(
					'Color',
					'Blue',
					'chips'
				);

				// Type and Size should auto-select to T-shirt and XL
				await pageObject.expectVariationSelectorOptions(
					productAttributes,
					{ Type: 'T-shirt', Color: 'Blue', Size: 'XL' },
					'chips'
				);

				// Add to cart
				const addToCartButton = page
					.locator( '.wp-block-add-to-cart-with-options' )
					.getByRole( 'button', { name: 'Add to cart' } );
				await addToCartButton.click();

				// Wait for the item to be added
				await expect( page.getByText( '1 in cart' ) ).toBeVisible();
			} );

			await test.step( 'Verify "X in cart" displays after auto-selection on fresh page load', async () => {
				// Reload the page to start fresh
				await page.goto( productPermalink );

				// Initially, only Type should be auto-selected (it's the only single option)
				// The "1 in cart" text should NOT be visible yet because we haven't
				// selected the Blue/XL variation
				await expect( page.getByText( '1 in cart' ) ).toBeHidden();

				// Now select Blue - this should auto-select Size to XL
				// (since Blue only has one valid size: XL)
				await pageObject.selectVariationSelectorOptions(
					'Color',
					'Blue',
					'chips'
				);

				// After auto-selection completes, the button should show "1 in cart"
				// because we now have the same variation (T-shirt, Blue, XL) selected
				await expect( page.getByText( '1 in cart' ) ).toBeVisible();
			} );
		} );
	} );
} );
