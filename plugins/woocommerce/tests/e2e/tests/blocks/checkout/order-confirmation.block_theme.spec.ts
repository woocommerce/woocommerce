/**
 * External dependencies
 */
import { test as base, expect, guestFile } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { CheckoutPage } from './checkout.page';
import {
	FREE_SHIPPING_NAME,
	FREE_SHIPPING_PRICE,
	SIMPLE_PHYSICAL_PRODUCT_NAME,
	TEST_ADDRESS,
} from './constants';

const test = base.extend< { checkoutPageObject: CheckoutPage } >( {
	checkoutPageObject: async ( { page, requestUtils }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
			requestUtils,
		} );
		await use( pageObject );
	},
} );

test.describe( 'Shopper (guest) → Order Confirmation → Create Account', () => {
	test.use( { storageState: guestFile } );

	test.beforeEach(
		async ( { frontendUtils, checkoutPageObject, requestUtils } ) => {
			await requestUtils.setFeatureFlag( 'experimental-blocks', true );
			await frontendUtils.goToShop();
			await frontendUtils.addToCart( SIMPLE_PHYSICAL_PRODUCT_NAME );
			await frontendUtils.goToCheckout();
			expect(
				await checkoutPageObject.selectAndVerifyShippingOption(
					FREE_SHIPPING_NAME,
					FREE_SHIPPING_PRICE
				)
			).toBe( true );
			await checkoutPageObject.fillInCheckoutWithTestData( TEST_ADDRESS );
			await checkoutPageObject.placeOrder();
		}
	);

	test( 'Delayed account creation flows', async ( {
		page,
		requestUtils,
	} ) => {
		// If delayed account creation is off, no form is shown.
		await requestUtils.rest( {
			method: 'PUT',
			path: 'wc/v3/settings/account/woocommerce_enable_delayed_account_creation',
			data: { value: 'no' },
		} );
		await page.reload();
		await expect( page.getByText( 'Create an account with' ) ).toBeHidden();

		// Turn on delayed account creation.
		await requestUtils.rest( {
			method: 'PUT',
			path: 'wc/v3/settings/account/woocommerce_enable_delayed_account_creation',
			data: { value: 'yes' },
		} );
		await page.reload();
		await expect(
			page.getByText( 'Create an account with' )
		).toBeVisible();

		// Configure so password field is visible.
		await requestUtils.rest( {
			method: 'PUT',
			path: 'wc/v3/settings/account/woocommerce_registration_generate_password',
			data: { value: 'no' },
		} );
		await page.reload();

		// Check visible form elements.
		await expect(
			page.getByText( 'Set a password for john.doe@test.com' )
		).toBeVisible();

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
		frontendUtils,
		admin,
	} ) => {
		await admin.visitAdminPage(
			'admin.php',
			'page=wc-settings&tab=shipping&section=pickup_location'
		);
		await admin.page.getByLabel( 'Enable local pickup' ).uncheck();
		await admin.page.getByLabel( 'Enable local pickup' ).check();
		await admin.page
			.getByRole( 'button', { name: 'Add pickup location' } )
			.click();
		await admin.page.getByLabel( 'Location name' ).fill( 'Testing' );
		await admin.page.getByPlaceholder( 'Address' ).fill( 'Test Address' );
		await admin.page.getByPlaceholder( 'City' ).fill( 'Test City' );
		await admin.page.getByPlaceholder( 'Postcode / ZIP' ).fill( '90210' );
		await admin.page
			.getByLabel( 'Pickup details' )
			.fill( 'Pickup method.' );
		await admin.page.getByRole( 'button', { name: 'Done' } ).click();
		await admin.page
			.getByRole( 'button', { name: 'Save changes' } )
			.click();
		await admin.page
			.getByRole( 'button', { name: 'Dismiss this notice' } )
			.click();
		await frontendUtils.emptyCart();
		await frontendUtils.goToShop();
		await frontendUtils.addToCart( SIMPLE_PHYSICAL_PRODUCT_NAME );
		await frontendUtils.goToCheckout();
		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();
		await expect(
			checkoutPageObject.page.getByRole( 'heading', {
				name: 'Shipping address',
			} )
		).toBeHidden();
		await expect(
			checkoutPageObject.page.getByRole( 'heading', {
				name: 'Billing address',
			} )
		).toBeVisible();
	} );
} );
