/**
 * External dependencies
 */
import { test as base, expect, guestFile, wpCLI } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import AddToCartWithOptionsPage from '../add-to-cart-with-options/add-to-cart-with-options.page';
import {
	PRODUCT_X,
	cartLineRows,
	productButton,
	readCartLineQuantities,
} from './utils';

/**
 * Cart-line identity flows that change shared state, so they run in
 * `blocks-serial`. The other flows are in
 * `cart-line-identity-guest.block_theme.spec.ts`.
 */

const test = base.extend< {
	addToCartWithOptionsPage: AddToCartWithOptionsPage;
} >( {
	addToCartWithOptionsPage: async ( { page, admin, editor }, use ) => {
		await use( new AddToCartWithOptionsPage( { page, admin, editor } ) );
	},
} );

test.describe( 'Add to cart respects cart-line identity', () => {
	test.describe( 'without a meta-differentiated line', () => {
		// A guest context, so the test starts with an empty cart.
		test.use( { storageState: guestFile } );

		test( 'Genuine rejection (cart outcome) — leaves the cart unchanged and surfaces the error', async ( {
			page,
			frontendUtils,
		} ) => {
			// Saved-for-later / wishlist preserve the list entry when the add is
			// genuinely rejected (entry preservation is asserted at unit level
			// since those blocks are not placeable here). The
			// cart-outcome substrate that decision relies on is asserted
			// end-to-end: a server-rejected add leaves the cart unchanged and
			// the server error surfaces. A sold-individually product already in
			// the cart is rejected by the Store API (HTTP 400), and that
			// rejection surfaces via the cart store's error-notice path, which
			// is not suppressed by `showCartUpdatesNotices: false`. A
			// sold-individually line renders without a quantity input, so cart
			// presence is asserted by counting cart rows rather than reading the
			// (absent) quantity stepper.
			await wpCLI(
				`wc product update ${ PRODUCT_X.id } --sold_individually=true --user=1`
			);

			await frontendUtils.goToShop();

			// First add succeeds: a single line for the product.
			await frontendUtils.addToCart( PRODUCT_X.name );
			await frontendUtils.goToCart();
			await expect( cartLineRows( page, PRODUCT_X.name ) ).toHaveCount(
				1
			);

			// Second add is rejected by the server.
			await frontendUtils.goToShop();
			await productButton( page, PRODUCT_X.id ).click();

			// The server error surfaces as an error notice.
			await expect(
				page
					.locator( '.wc-block-components-notice-banner.is-error' )
					.first()
			).toBeVisible();

			// The cart is unchanged: still a single line for the product.
			await frontendUtils.goToCart();
			await expect( cartLineRows( page, PRODUCT_X.name ) ).toHaveCount(
				1
			);
		} );
	} );

	test.describe( 'variation handling (Add to Cart with Options)', () => {
		test( 'Re-adding a variation increments its line; adding a different variation creates a new line', async ( {
			page,
			editor,
			frontendUtils,
			addToCartWithOptionsPage,
		} ) => {
			// Swap the single-product template's legacy Add to Cart form for the
			// Add to Cart with Options block, then visit the variable product.
			await addToCartWithOptionsPage.updateSingleProductTemplate();
			await editor.saveSiteEditorEntities( {
				isOnlyCurrentEntityDirty: true,
			} );

			await page.goto( '/product/v-neck-t-shirt/' );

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
			// Scope to the Add to Cart + Options block (so we don't pick the
			// Related Products block's button) and target the submit button by
			// its stable class: its accessible name changes from "Add to cart"
			// to "N in cart" as the selected variation's cart quantity changes,
			// so a name-based locator would stop matching after the first add.
			const addToCartButton = addToCartBlock.locator(
				'.single_add_to_cart_button'
			);
			// The button text updates optimistically before the Store API
			// request settles, so wait for the server response before relying
			// on the cart contents (e.g. navigating to the Cart page).
			const addToCartAndWaitForResponse = async () => {
				const batchResponse = page.waitForResponse(
					'**/wp-json/wc/store/v1/batch**'
				);
				await addToCartButton.click();
				await batchResponse;
			};

			// Select variation V (Blue, Large) and add it: creates V's line.
			await colorBlueOption.click();
			await sizeLargeOption.click();
			await expect( addToCartButton ).not.toHaveClass( /\bdisabled\b/ );
			await addToCartAndWaitForResponse();
			await expect( addToCartButton ).toHaveText( '1 in cart' );

			// Add V again: increments V's existing line (no second V line).
			await addToCartAndWaitForResponse();
			await expect( addToCartButton ).toHaveText( '2 in cart' );

			// Select a different variation W (Red, Large), not in the cart: the
			// button resets to "Add to cart" because W has no line yet.
			await colorRedOption.click();
			await expect( addToCartButton ).toHaveText( 'Add to cart' );

			// Add W: creates a new, separate line for W.
			await addToCartAndWaitForResponse();
			await expect( addToCartButton ).toHaveText( '1 in cart' );

			// Persisted cart: V incremented to 2 and W added as a distinct line,
			// so two lines for the product at quantities 1 and 2.
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, 'V-Neck T-Shirt' )
			).toEqual( [ 1, 2 ] );
		} );
	} );
} );
