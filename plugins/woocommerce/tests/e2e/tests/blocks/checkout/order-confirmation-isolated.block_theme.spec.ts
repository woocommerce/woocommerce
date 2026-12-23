/**
 * External dependencies
 */
import { randomUUID } from 'crypto';
import {
	test as base,
	expect,
	guestFile,
	overrideOptions,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { CheckoutPage } from './checkout.page';
import {
	FREE_SHIPPING_NAME,
	FREE_SHIPPING_PRICE,
	LOCAL_PICKUP_DISABLED,
	LOCAL_PICKUP_ENABLED,
	TEST_ADDRESS,
} from './constants';

/**
 * Order confirmation tests that change no shared state, so they run in
 * `blocks-parallel`. The other tests are in
 * `order-confirmation.block_theme.spec.ts`.
 */

const test = base.extend< { checkoutPageObject: CheckoutPage } >( {
	checkoutPageObject: async ( { page, requestUtils }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
			requestUtils,
		} );
		await use( pageObject );
	},
} );

test.use( { storageState: guestFile } );

test.describe( 'Shopper (guest) → Order Confirmation → Create Account', () => {
	test( 'Delayed account creation flows', async ( {
		checkoutPageObject,
		cleanup,
		context,
		createHiddenProduct,
		frontendUtils,
		page,
		requestUtils,
	} ) => {
		const email = `delayed-account-${ randomUUID().slice(
			0,
			8
		) }@example.com`;
		const options = {
			...LOCAL_PICKUP_DISABLED,
			e2e_feature_flags: { 'experimental-blocks': true },
		};

		// If delayed account creation is off, no form is shown.
		await overrideOptions( context, {
			...options,
			woocommerce_enable_delayed_account_creation: 'no',
		} );

		const { id: productId } = await createHiddenProduct( {
			name: 'Delayed account product',
			regular_price: '20',
		} );
		await page.goto( `/?add-to-cart=${ productId }` );
		await frontendUtils.goToCheckout();
		expect(
			await checkoutPageObject.selectAndVerifyShippingOption(
				FREE_SHIPPING_NAME,
				FREE_SHIPPING_PRICE
			)
		).toBe( true );
		await checkoutPageObject.fillInCheckoutWithTestData( {
			...TEST_ADDRESS,
			email,
		} );
		await checkoutPageObject.placeOrder();
		await expect(
			page.getByText( 'Thank you. Your order has been received.' )
		).toBeVisible();
		await expect( page.getByText( 'Create an account with' ) ).toBeHidden();

		// Turn on delayed account creation.
		await overrideOptions( context, {
			...options,
			woocommerce_enable_delayed_account_creation: 'yes',
			woocommerce_registration_generate_password: 'yes',
		} );
		await page.reload();
		await expect(
			page.getByText( 'Create an account with' )
		).toBeVisible();

		// Configure so password field is visible.
		await overrideOptions( context, {
			...options,
			woocommerce_enable_delayed_account_creation: 'yes',
			woocommerce_registration_generate_password: 'no',
		} );
		await page.reload();

		// Check visible form elements.
		await expect(
			page.getByText( `Set a password for ${ email }` )
		).toBeVisible();

		cleanup( async () => {
			const customers = await requestUtils.rest< { id: number }[] >( {
				path: 'wc/v3/customers',
				params: { email },
			} );
			await Promise.all(
				customers.map( ( { id } ) =>
					requestUtils.rest( {
						method: 'DELETE',
						path: `wc/v3/customers/${ id }`,
						params: { force: true },
					} )
				)
			);
		} );

		// Fill out the form and test creation works.
		await page
			.getByLabel( 'Password', { exact: true } )
			.fill( 'V3ryStrongP@ssw0rd123!' );
		await page.getByRole( 'button', { name: 'Create account' } ).click();
		await page.waitForURL( /\/checkout\/order-received\// );

		// Verify the account was created.
		await expect(
			page.getByText( 'Your account has been successfully created' )
		).toBeVisible();

		// Verify the user was logged in.
		await page.goto( '/my-account' );
		await expect( page.getByText( 'Hello John Doe' ) ).toBeVisible();
	} );
} );

test.describe( 'Shopper → Order Confirmation → Local Pickup', () => {
	test( 'Confirm shipping address section is hidden, but billing is visible', async ( {
		checkoutPageObject,
		context,
		createHiddenProduct,
		frontendUtils,
		page,
	} ) => {
		await overrideOptions( context, LOCAL_PICKUP_ENABLED );
		const { id: productId } = await createHiddenProduct( {
			name: 'Local pickup product',
			regular_price: '20',
		} );
		await page.goto( `/?add-to-cart=${ productId }` );
		await frontendUtils.goToCheckout();
		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();
		await expect(
			page.getByRole( 'heading', { name: 'Billing address' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { name: 'Shipping address' } )
		).toBeHidden();
	} );
} );
