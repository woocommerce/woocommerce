/**
 * External dependencies
 */
import {
	expect,
	guestFile,
	overrideOptions,
	test as base,
	wpCLI,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { locks } from '../../../fixtures/fixtures';
import { CheckoutPage } from '../checkout/checkout.page';
import {
	LOCAL_PICKUP_DISABLED,
	LOCAL_PICKUP_ENABLED,
} from '../checkout/constants';

/**
 * Shipping tests that change nothing other specs read, so they run in
 * `blocks-parallel`.
 * `cart-checkout-block-shipping.block_theme.spec.ts` has the other tests and the
 * table that explains the test numbers.
 */

const test = base.extend< {
	checkoutPageObject: CheckoutPage;
	createOtherZone: () => Promise< void >;
	goToCheckoutWithProduct: () => Promise< void >;
} >( {
	checkoutPageObject: async ( { page, requestUtils }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
			requestUtils,
		} );
		await use( pageObject );
	},
	// Adds a flat rate zone for Antarctica, because no other spec ships there.
	// A zone without a location matches every address, so transactions hide that
	// state from the other workers while the zone is created and deleted.
	createOtherZone: async ( { cleanup }, use ) => {
		await use( async () => {
			const { stdout } = await wpCLI(
				`eval 'global $wpdb; $wpdb->query( "START TRANSACTION" ); $zone = new WC_Shipping_Zone(); $zone->set_zone_name( "Antarctica" ); $zone->add_location( "AQ", "country" ); $zone->save(); $zone->add_shipping_method( "flat_rate" ); $wpdb->query( "COMMIT" ); echo "zone:" . $zone->get_id();'`
			);
			const zoneId = stdout.match( /zone:(\d+)/ )?.[ 1 ];
			if ( ! zoneId ) {
				throw new Error( `No shipping zone created: ${ stdout }` );
			}
			cleanup( () =>
				wpCLI(
					`eval 'global $wpdb; $wpdb->query( "START TRANSACTION" ); ( new WC_Shipping_Zone( ${ zoneId } ) )->delete(); $wpdb->query( "COMMIT" );'`
				)
			);
		} );
	},
	goToCheckoutWithProduct: async (
		{ page, frontendUtils, createHiddenProduct },
		use
	) => {
		await use( async () => {
			const { id } = await createHiddenProduct( {
				name: 'Shipping product',
				regular_price: '20',
			} );
			await page.goto( `/?add-to-cart=${ id }` );
			await frontendUtils.goToCheckout();
		} );
	},
} );

test.describe( 'Shopper → Shipping', { lock: locks.SHIPPING_ZONES }, () => {
	test.use( { storageState: guestFile } );

	test( '1. With shipping methods for the default location, shipping methods for _any_ location, and local pickup enabled, the shopper sees shipping rates and pickup options - rates are selected default', async ( {
		context,
		page,
		createOtherZone,
		goToCheckoutWithProduct,
	} ) => {
		await createOtherZone();
		await overrideOptions( context, {
			...LOCAL_PICKUP_ENABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'no',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByRole( 'radio', { name: 'Ship', exact: true } )
		).toBeChecked();
		await expect(
			page.getByRole( 'radio', { name: 'Flat rate shipping $' } )
		).toBeChecked();
	} );

	test( '2. With shipping methods for the default location, shipping methods for _any_ location, local pickup disabled, and shipping costs requires address disabled, the shopper sees shipping rates only', async ( {
		context,
		page,
		createOtherZone,
		goToCheckoutWithProduct,
	} ) => {
		await createOtherZone();
		await overrideOptions( context, {
			...LOCAL_PICKUP_DISABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'no',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByRole( 'radio', { name: 'Flat rate shipping $' } )
		).toBeChecked();
		await expect(
			page.getByRole( 'radio', { name: 'Ship', exact: true } )
		).toBeHidden();
	} );

	test( '4. With shipping methods for the default location, no shipping methods for _any_ other location, local pickup disabled, and shipping costs require address disabled, the shopper sees shipping rates only after entering an address', async ( {
		context,
		page,
		goToCheckoutWithProduct,
	} ) => {
		await overrideOptions( context, {
			...LOCAL_PICKUP_DISABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'no',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByRole( 'radio', { name: 'Flat rate shipping $' } )
		).toBeChecked();
		await expect(
			page.getByText(
				'Enter a shipping address to view shipping options'
			)
		).toBeHidden();
	} );

	test( '9. With shipping methods for the default location, shipping methods for _any_ other location, local pickup disabled and shipping requires address enabled, shopper sees shipping rates immediately.', async ( {
		context,
		page,
		checkoutPageObject,
		createOtherZone,
		goToCheckoutWithProduct,
	} ) => {
		await createOtherZone();
		await overrideOptions( context, {
			...LOCAL_PICKUP_DISABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'yes',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByText(
				'Enter a shipping address to view shipping options.'
			)
		).toBeVisible();

		await expect(
			page.getByRole( 'radio', { name: 'Ship', exact: true } )
		).toBeHidden();

		await expect(
			page.getByRole( 'heading', { name: 'Shipping options' } )
		).toBeVisible();

		await checkoutPageObject.fillInCheckoutWithTestData();

		await expect(
			page.getByRole( 'radio', { name: 'Flat rate shipping $' } )
		).toBeVisible();
	} );

	test( '10. With shipping methods for the default location, no shipping methods for _any_ other location, local pickup disabled, and shipping costs require address enabled, the shopper sees shipping rates only after entering an address', async ( {
		context,
		page,
		checkoutPageObject,
		goToCheckoutWithProduct,
	} ) => {
		await overrideOptions( context, {
			...LOCAL_PICKUP_DISABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'yes',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByText(
				'Enter a shipping address to view shipping options'
			)
		).toBeVisible();
		await checkoutPageObject.fillInCheckoutWithTestData();

		await expect(
			page.getByRole( 'radio', { name: 'Flat rate shipping $' } )
		).toBeVisible();
	} );

	test( 'Guest user does not see shipping rates until full address is entered', async ( {
		context,
		page,
		checkoutPageObject,
		createOtherZone,
		goToCheckoutWithProduct,
	} ) => {
		await createOtherZone();
		await overrideOptions( context, {
			...LOCAL_PICKUP_DISABLED,
			woocommerce_default_customer_address: '',
			woocommerce_shipping_cost_requires_address: 'yes',
		} );
		await goToCheckoutWithProduct();

		await expect(
			page.getByText(
				'Enter a shipping address to view shipping options.'
			)
		).toBeVisible();

		await checkoutPageObject.fillInCheckoutWithTestData();

		await expect(
			page.getByText(
				'Enter a shipping address to view shipping options.'
			)
		).toBeHidden();
	} );
} );
