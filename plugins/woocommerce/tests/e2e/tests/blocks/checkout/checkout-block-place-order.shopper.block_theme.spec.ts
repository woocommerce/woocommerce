/**
 * External dependencies
 */
import { randomUUID } from 'crypto';
import {
	expect,
	test as base,
	enableTestPlugin,
	guestFile,
	overrideOptions,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import {
	FREE_SHIPPING_NAME,
	FREE_SHIPPING_PRICE,
	FLAT_RATE_SHIPPING_NAME,
	FLAT_RATE_SHIPPING_PRICE,
	LOCAL_PICKUP_DISABLED,
	LOCAL_PICKUP_ENABLED,
	TEST_ADDRESS,
} from './constants';
import { CheckoutPage } from './checkout.page';

declare global {
	interface Window {
		wcSettings: {
			storePages: {
				terms: { permalink: string };
				privacy: { permalink: string };
			};
		};
	}
}
const test = base.extend< {
	checkoutPageObject: CheckoutPage;
	logInAsNewCustomer: () => Promise< void >;
} >( {
	checkoutPageObject: async ( { page, requestUtils }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
			requestUtils,
		} );
		await use( pageObject );
	},
	// All workers share the cart of the seeded customer, because
	// `blocks-parallel` does not reset the database.
	logInAsNewCustomer: async ( { page, requestUtils, cleanup }, use ) => {
		await use( async () => {
			const username = `place-order-${ randomUUID().slice( 0, 8 ) }`;
			const password = 'password';
			const { id } = await requestUtils.rest< { id: number } >( {
				method: 'POST',
				path: 'wc/v3/customers',
				data: {
					username,
					password,
					email: `${ username }@example.com`,
				},
			} );
			cleanup( () =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `wc/v3/customers/${ id }`,
					params: { force: true },
				} )
			);

			const login = await page.request.post( 'wp-login.php', {
				form: { log: username, pwd: password },
			} );
			// A failed login shows the form again instead of redirecting.
			expect( login.url() ).not.toContain( 'wp-login.php' );
		} );
	},
} );

test.describe( 'Shopper → Shipping (customer user)', () => {
	test.use( { storageState: guestFile } );

	test.beforeEach( async ( { logInAsNewCustomer } ) => {
		await logInAsNewCustomer();
	} );

	test( 'Shopper can choose free shipping, flat rate shipping, and can have different billing and shipping addresses', async ( {
		checkoutPageObject,
		frontendUtils,
		page,
		createHiddenProduct,
	} ) => {
		const { id: productId } = await createHiddenProduct( {
			name: 'Place order product',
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
		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();
		await checkoutPageObject.verifyAddressDetails( 'billing' );
		await checkoutPageObject.verifyAddressDetails( 'shipping' );
		await expect( page.getByText( FREE_SHIPPING_NAME ) ).toBeVisible();

		await page.goto( `/?add-to-cart=${ productId }` );
		await frontendUtils.goToCheckout();
		expect(
			await checkoutPageObject.selectAndVerifyShippingOption(
				FLAT_RATE_SHIPPING_NAME,
				FLAT_RATE_SHIPPING_PRICE
			)
		).toBe( true );

		await checkoutPageObject.syncBillingWithShipping();
		await checkoutPageObject.fillInCheckoutWithTestData( {
			phone: '0987654322',
		} );
		await checkoutPageObject.unsyncBillingWithShipping();
		const shippingForm = page.getByRole( 'group', {
			name: 'Shipping address',
		} );
		const billingForm = page.getByRole( 'group', {
			name: 'Billing address',
		} );

		await expect( billingForm.getByLabel( 'Phone' ) ).toHaveValue(
			await shippingForm.getByLabel( 'Phone' ).inputValue()
		);

		await checkoutPageObject.fillInCheckoutWithTestData();
		const overrideBillingDetails = {
			firstname: 'Juan',
			lastname: 'Perez',
			addressfirstline: '123 Test Street',
			addresssecondline: 'Apartment 6',
			countryKey: 'ES',
			city: 'Madrid',
			postcode: '08830',
			state: 'M',
			phone: '0987654321',
			email: 'juan.perez@test.com',
		};
		await checkoutPageObject.fillBillingDetails( overrideBillingDetails );
		await checkoutPageObject.placeOrder();
		await checkoutPageObject.verifyAddressDetails(
			'billing',
			overrideBillingDetails
		);
		await checkoutPageObject.verifyAddressDetails( 'shipping' );
	} );
} );

test.describe( 'Shopper → Place Guest Order', () => {
	test.use( { storageState: guestFile } );

	test( 'Guest user can place order', async ( {
		checkoutPageObject,
		frontendUtils,
		page,
		createHiddenProduct,
	} ) => {
		const { id: productId } = await createHiddenProduct( {
			name: 'Place order product',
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
		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();
		await expect(
			page.getByText( 'Your order has been received.' )
		).toBeVisible();
	} );
} );

test.describe( 'Shopper → Terms and Conditions and Privacy Policy', () => {
	test.use( { storageState: guestFile } );

	test( 'Shopper can see T&S and Privacy Policy links without checkbox', async ( {
		checkoutPageObject,
		createHiddenProduct,
		frontendUtils,
		page,
	} ) => {
		const { id: productId } = await createHiddenProduct( {
			name: 'Terms product',
			regular_price: '20',
		} );
		await page.goto( `/?add-to-cart=${ productId }` );
		await frontendUtils.goToCheckout();
		await expect(
			page.getByText(
				'By proceeding with your purchase you agree to our Terms and Conditions and Privacy Policy'
			)
		).toBeVisible();

		const { termsPageUrl, privacyPageUrl } = await page.evaluate( () => {
			const { terms, privacy } = window.wcSettings.storePages;

			return {
				termsPageUrl: terms.permalink,
				privacyPageUrl: privacy.permalink,
			};
		} );
		await expect(
			page.getByRole( 'link' ).getByText( 'Terms and Conditions' ).first()
		).toHaveAttribute( 'href', termsPageUrl );
		await expect(
			page.getByRole( 'link' ).getByText( 'Privacy Policy' ).first()
		).toHaveAttribute( 'href', privacyPageUrl );

		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();
		await expect(
			page.getByText( 'Thank you. Your order has been received.' )
		).toBeVisible();
	} );
} );

test.describe( 'Shopper (logged-in) → Order Confirmation', () => {
	test.use( { storageState: guestFile } );

	const downloadableProduct = {
		name: 'Downloadable order product',
		regular_price: '15',
		virtual: true,
		downloadable: true,
		downloads: [
			{
				name: 'Download',
				file: 'https://woocommerce.com/wp-content/uploads/2018/12/hoodie.jpg',
			},
		],
	};

	test.beforeEach( async ( { logInAsNewCustomer } ) => {
		await logInAsNewCustomer();
	} );

	test( 'Place order', async ( {
		checkoutPageObject,
		context,
		createHiddenProduct,
		frontendUtils,
		page,
		requestUtils,
	} ) => {
		const physicalProduct = {
			name: 'Physical order product',
			regular_price: '20',
		};
		const productNames = [ physicalProduct.name, downloadableProduct.name ];
		for ( const product of [ physicalProduct, downloadableProduct ] ) {
			const { id } = await createHiddenProduct( product );
			await page.goto( `/?add-to-cart=${ id }` );
		}
		await frontendUtils.goToCheckout();
		expect(
			await checkoutPageObject.selectAndVerifyShippingOption(
				FREE_SHIPPING_NAME,
				FREE_SHIPPING_PRICE
			)
		).toBe( true );
		await checkoutPageObject.fillInCheckoutWithTestData( TEST_ADDRESS );
		await checkoutPageObject.placeOrder();

		await checkoutPageObject.verifyOrderConfirmationDetails(
			true,
			productNames
		);

		const orderReceivedURL = page.url();

		await requestUtils.rest( {
			method: 'PUT',
			path: `wc/v3/orders/${ checkoutPageObject.getOrderId() }`,
			data: { status: 'processing' },
		} );
		await page.goto( orderReceivedURL );
		await expect(
			page.locator(
				'[data-block-name="woocommerce/order-confirmation-downloads"]'
			)
		).toBeVisible();

		// Without the order key, the page shows the default message and no order
		// details.
		const urlObj = new URL( orderReceivedURL );
		urlObj.searchParams.delete( 'key' );
		await page.goto( urlObj.toString() );
		await expect(
			page.getByText(
				'A confirmation will be sent to your email address. Have an account with us?'
			)
		).toBeVisible();
		await checkoutPageObject.verifyOrderConfirmationDetails( false );

		// The same without the order ID and key.
		await page.goto( '/checkout/order-received' );
		await expect(
			page.getByText(
				"If you've just placed an order, give your email a quick check for the confirmation. Have an account with us?"
			)
		).toBeVisible();
		await checkoutPageObject.verifyOrderConfirmationDetails( false );

		await test.step( 'Logout the user and revisit the order received page to verify that details are displayed when woocommerce_order_received_verify_known_shoppers is disabled', async () => {
			await enableTestPlugin( context, 'order-confirmation-filters' );
			await page.goto( '/my-account' );
			await page
				.locator(
					'li.woocommerce-MyAccount-navigation-link--customer-logout a'
				)
				.click();
			await expect(
				page.getByRole( 'button', { name: 'Log in' } )
			).toBeVisible();
			await page.goto( orderReceivedURL );
			await checkoutPageObject.verifyOrderConfirmationDetails(
				true,
				productNames
			);
		} );
	} );

	test.describe( 'Downloadable Products', () => {
		test.beforeEach(
			async ( {
				checkoutPageObject,
				createHiddenProduct,
				frontendUtils,
				page,
			} ) => {
				const { id } = await createHiddenProduct( downloadableProduct );
				await page.goto( `/?add-to-cart=${ id }` );
				await frontendUtils.goToCheckout();
				await checkoutPageObject.fillInCheckoutWithTestData();
				await checkoutPageObject.placeOrder();
			}
		);

		test( 'Confirm shipping address section is hidden, but billing is visible', async ( {
			page,
		} ) => {
			await expect(
				page.getByRole( 'heading', { name: 'Shipping address' } )
			).toBeHidden();
			await expect(
				page.getByRole( 'heading', { name: 'Billing address' } )
			).toBeVisible();
		} );

		test( 'Confirm order downloads are visible', async ( {
			checkoutPageObject,
			page,
			requestUtils,
		} ) => {
			const downloads = page.getByRole( 'heading', {
				name: 'Downloads',
			} );
			// While order is pending the downloads are hidden.
			await expect( downloads ).toBeHidden();

			await requestUtils.rest( {
				method: 'PUT',
				path: `wc/v3/orders/${ checkoutPageObject.getOrderId() }`,
				data: { status: 'completed' },
			} );

			await page.reload();
			await expect( downloads ).toBeVisible();
		} );
	} );
} );

test.describe( 'Shopper → Local pickup', () => {
	test.use( { storageState: guestFile } );

	test.beforeEach(
		async ( { context, page, frontendUtils, createHiddenProduct } ) => {
			await overrideOptions( context, LOCAL_PICKUP_ENABLED );
			const { id: productId } = await createHiddenProduct( {
				name: 'Local pickup product',
				regular_price: '20',
			} );
			await page.goto( `/?add-to-cart=${ productId }` );
			await frontendUtils.goToCheckout();
		}
	);

	test( 'The shopper can choose a local pickup option', async ( {
		page,
		checkoutPageObject,
	} ) => {
		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await expect( page.getByLabel( 'Testing' ).last() ).toBeVisible();
		await page.getByLabel( 'Testing' ).last().check();

		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder();

		await expect(
			page.getByText( 'Thank you. Your order has been received.' )
		).toBeVisible();

		await expect(
			// The regex pattern matches "Collection from Testing" followed by any characters (.*)
			page.getByRole( 'cell', { name: /Collection from Testing.*/ } )
		).toBeVisible();
		await checkoutPageObject.verifyBillingDetails();
	} );

	test( 'Switching between local pickup and shipping does not affect the address and is used for the order', async ( {
		page,
		checkoutPageObject,
	} ) => {
		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await page
			.getByLabel( 'Email address' )
			.fill( 'thisShouldRemainHere@mail.com' );
		await expect( page.getByLabel( 'Email address' ) ).toHaveValue(
			'thisShouldRemainHere@mail.com'
		);

		await checkoutPageObject.selectDeliveryOption( 'Ship' );
		await expect( page.getByLabel( 'Email address' ) ).toHaveValue(
			'thisShouldRemainHere@mail.com'
		);

		await checkoutPageObject.fillInCheckoutWithTestData();

		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await expect( page.getByLabel( 'Email address' ) ).toHaveValue(
			'john.doe@test.com'
		);

		await checkoutPageObject.selectDeliveryOption( 'Ship' );
		await expect( page.getByLabel( 'Email address' ) ).toHaveValue(
			'john.doe@test.com'
		);

		await checkoutPageObject.selectDeliveryOption( 'Pickup' );
		await expect( page.getByText( 'Pickup (Testing)' ) ).toBeVisible();

		await checkoutPageObject.placeOrder();

		await expect(
			page.getByText( 'Thank you. Your order has been received.' )
		).toBeVisible();

		await expect(
			// The regex pattern matches "Collection from Testing" followed by any characters (.*)
			page.getByRole( 'cell', { name: /Collection from Testing.*/ } )
		).toBeVisible();
		await checkoutPageObject.verifyBillingDetails();
	} );
} );

test.describe( 'Shopper → Place Virtual Order', () => {
	test.use( { storageState: guestFile } );

	for ( const { title, options, product } of [
		{
			title: 'Does not see shipping options for digital orders when shipping is enabled',
			options: {
				woocommerce_ship_to_countries: 'all',
				...LOCAL_PICKUP_ENABLED,
			},
			product: { virtual: true },
		},
		{
			title: 'can place a digital order when shipping is disabled',
			options: {
				woocommerce_ship_to_countries: 'disabled',
				...LOCAL_PICKUP_DISABLED,
			},
			product: { virtual: false },
		},
		{
			title: 'can place a digital order when shipping is disabled, but Local Pickup is still enabled',
			options: {
				woocommerce_ship_to_countries: 'disabled',
				...LOCAL_PICKUP_ENABLED,
			},
			product: { virtual: true },
		},
	] ) {
		test(
			title,
			async ( {
				checkoutPageObject,
				context,
				frontendUtils,
				page,
				createHiddenProduct,
			} ) => {
				await overrideOptions( context, options );
				const { id: productId } = await createHiddenProduct( {
					name: 'Place order product',
					regular_price: '20',
					...product,
				} );
				await page.goto( `/?add-to-cart=${ productId }` );
				await frontendUtils.goToCart();

				await expect(
					page.locator( '.wp-block-woocommerce-cart-totals-block' )
				).toBeVisible();
				await expect(
					page.getByText( 'Delivery', { exact: true } )
				).toBeHidden();

				await frontendUtils.goToCheckout();

				await expect(
					page.getByRole( 'group', { name: 'Billing address' } )
				).toBeVisible();
				// Delivery total in the sidebar.
				await expect(
					page.getByText( 'Delivery', { exact: true } )
				).toBeHidden();
				// Ship/Pickup method selector.
				await expect(
					page.getByText( 'Ship', { exact: true } )
				).toBeHidden();
				await expect(
					page.getByText( 'Pickup', { exact: true } )
				).toBeHidden();

				await checkoutPageObject.fillInCheckoutWithTestData();
				await checkoutPageObject.placeOrder();

				await expect(
					page.getByText( 'Thank you. Your order has been received.' )
				).toBeVisible();
			}
		);
	}
} );
