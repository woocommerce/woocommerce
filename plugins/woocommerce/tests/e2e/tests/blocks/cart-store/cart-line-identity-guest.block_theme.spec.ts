/**
 * External dependencies
 */
import { test, expect, guestFile } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { PRODUCT_X, readCartLineQuantities, seedMetaLine } from './utils';

/**
 * E2E flows for "Block add-to-cart action respects cart-line identity".
 *
 * Background: on a keyless add (every add-to-cart consumer), the iAPI cart
 * store now always issues `add-item` with the requested quantity delta and lets
 * WooCommerce core's `generate_cart_id` decide match-or-create, instead of
 * matching a line by product id on the client and converting the add into an
 * `update-item`. The flows below exercise that behaviour against a real cart
 * through the ProductButton and the Mini-Cart stepper. The flows that change
 * shared state are in `cart-line-identity.block_theme.spec.ts`.
 *
 * A "meta line" — a stand-in for a bundle child / booking / add-on / recipient
 * line — is simulated by the cart-line-identity helper plugin
 * (`woocommerce-blocks-test-cart-line-identity`), which attaches a unique
 * `cart_item_data` marker to a flagged add so core mints a distinct cart line
 * for the same product id. See `./utils.ts`.
 *
 * Notice-showing consumers (saved-for-later, wishlist) are gated behind the
 * `product_wishlist` feature flag and are not registered in this e2e
 * environment, so their blocks cannot be placed on a page here. The notice
 * outcomes those consumers depend on — no spurious "quantity changed" info
 * notice on a meta-only add and entry preservation on a genuine rejection —
 * are asserted authoritatively at the store/consumer unit level (the cart
 * store and saved-for-later / wishlist frontend unit tests). The cart-outcome
 * substrate those consumers rely on is still asserted end-to-end below: a
 * meta-only keyless add creates a new standalone line with no error notice.
 */

test.describe( 'Add to cart respects cart-line identity', () => {
	// Run as a guest so every test gets a brand-new browser context with no
	// session cookie, i.e. an isolated empty cart — cart-line-identity
	// outcomes are sensitive to leftover cart state, so no cross-test
	// cleanup is needed. The same guest session cookie is shared, within a
	// test, between the meta-line seeding navigation and the Store API add
	// path.
	test.use( { storageState: guestFile } );

	test.describe( 'with a meta-differentiated line present', () => {
		test( 'Meta line present, no standalone — add creates a new line, meta line unchanged, no error notice', async ( {
			page,
			frontendUtils,
		} ) => {
			// Seed: product X is in the cart only as a single meta line (qty 1).
			await seedMetaLine( page, PRODUCT_X.id );

			await frontendUtils.goToShop();

			// Keyless add of X through the ProductButton.
			await frontendUtils.addToCart( PRODUCT_X.name );

			// No error notice (in particular no "cannot update bundle
			// item" / store error) appears on the archive.
			await expect(
				page.locator( '.wc-block-components-notice-banner.is-error' )
			).toHaveCount( 0 );

			// Persisted cart: exactly two lines for X — the meta line still at
			// quantity 1 plus a new standalone line at quantity 1.
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1, 1 ] );
		} );

		test( 'Both a standalone and a meta line — only the standalone increments', async ( {
			page,
			frontendUtils,
		} ) => {
			// Seed: product X as a meta line (qty 1)...
			await seedMetaLine( page, PRODUCT_X.id );

			// ...and as a standalone line (qty 1) via a plain ProductButton add.
			await frontendUtils.goToShop();
			await frontendUtils.addToCart( PRODUCT_X.name );

			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1, 1 ] );

			// Add X again through the ProductButton.
			await frontendUtils.goToShop();
			await frontendUtils.addToCart( PRODUCT_X.name );

			await expect(
				page.locator( '.wc-block-components-notice-banner.is-error' )
			).toHaveCount( 0 );

			// The standalone line becomes quantity 2; the meta line stays at 1.
			// No new line is created (still two lines total).
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1, 2 ] );
		} );

		test( 'Saved-for-later / wishlist meta-only add (cart outcome) — keyless add creates a new standalone line with no error notice', async ( {
			page,
			frontendUtils,
		} ) => {
			// Saved-for-later "Move to cart" and wishlist "Add to cart" call the
			// same add-only `addCartItem` path this exercises (a `quantity` delta,
			// no key). Here we assert the cart outcome those consumers depend on —
			// a new standalone line beside the untouched meta line, no error
			// notice. The consumer-specific guarantees (list entry removed, no
			// spurious "quantity changed" info notice shown to the shopper) are
			// covered authoritatively by the store/consumer unit tests,
			// because the saved-for-later and wishlist blocks are gated behind
			// the `product_wishlist` feature flag and are not registered in
			// this e2e environment.
			await seedMetaLine( page, PRODUCT_X.id );

			await frontendUtils.goToShop();
			await frontendUtils.addToCart( PRODUCT_X.name );

			await expect(
				page.locator( '.wc-block-components-notice-banner.is-error' )
			).toHaveCount( 0 );

			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1, 1 ] );
		} );
	} );

	test.describe( 'without a meta-differentiated line', () => {
		test( 'Existing standalone line — add increments it', async ( {
			page,
			frontendUtils,
		} ) => {
			await frontendUtils.goToShop();

			// First add creates the standalone line at quantity 1.
			await frontendUtils.addToCart( PRODUCT_X.name );

			// Second add increments the same line.
			await frontendUtils.addToCart( PRODUCT_X.name );

			// One line, quantity 2 — not two lines.
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 2 ] );
		} );

		test( 'Not in cart — add creates a new line, no error notice', async ( {
			page,
			frontendUtils,
		} ) => {
			await frontendUtils.goToShop();

			await frontendUtils.addToCart( PRODUCT_X.name );

			await expect(
				page.locator( '.wc-block-components-notice-banner.is-error' )
			).toHaveCount( 0 );

			// A single new standalone line at quantity 1.
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1 ] );
		} );
	} );

	test.describe( 'known-line quantity change (Mini-Cart stepper)', () => {
		test( 'Stepper updates the exact line with no spurious notice and no extra line', async ( {
			page,
			frontendUtils,
			miniCartUtils,
		} ) => {
			await frontendUtils.goToShop();
			await frontendUtils.addToCart( PRODUCT_X.name );
			await miniCartUtils.openMiniCart();

			const quantity = page.getByLabel(
				`Quantity of ${ PRODUCT_X.name } in your cart.`
			);
			await expect( quantity ).toHaveValue( '1' );

			// Increment via the stepper (keyed update-item path).
			const batchIncrease = page.waitForResponse(
				'**/wp-json/wc/store/v1/batch**'
			);
			await page
				.getByRole( 'button', {
					name: `Increase quantity of ${ PRODUCT_X.name }`,
				} )
				.click();
			await batchIncrease;
			await expect( quantity ).toHaveValue( '2' );

			// Decrement back.
			const batchReduce = page.waitForResponse(
				'**/wp-json/wc/store/v1/batch**'
			);
			await page
				.getByRole( 'button', {
					name: `Reduce quantity of ${ PRODUCT_X.name }`,
				} )
				.click();
			await batchReduce;
			await expect( quantity ).toHaveValue( '1' );

			// No spurious notice from the stepper change itself.
			await expect(
				page.locator( '.wc-block-components-notice-banner' )
			).toHaveCount( 0 );

			// No extra line was created: exactly one line for the product.
			await frontendUtils.goToCart();
			expect(
				await readCartLineQuantities( page, PRODUCT_X.name )
			).toEqual( [ 1 ] );
		} );
	} );
} );
