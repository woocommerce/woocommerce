/**
 * External dependencies
 */
import { render, screen, waitFor, act, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { previewCart } from '@woocommerce/resource-previews';
import { dispatch, select } from '@wordpress/data';
import {
	cartStore,
	checkoutStore,
	validationStore,
} from '@woocommerce/block-data';
import { allSettings } from '@woocommerce/settings';
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { server, http, HttpResponse } from '@woocommerce/test-utils/msw';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { defaultCartState } from '@woocommerce/block-data/cart/default-state';
import Fields from '../inner-blocks/checkout-fields-block/frontend';
import ExpressPayment from '../inner-blocks/checkout-express-payment-block/block';
import ContactInformation from '../inner-blocks/checkout-contact-information-block/frontend';
import ShippingMethod from '../inner-blocks/checkout-shipping-method-block/frontend';
import PickupOptions from '../inner-blocks/checkout-pickup-options-block/frontend';
import ShippingAddress from '../inner-blocks/checkout-shipping-address-block/frontend';
import BillingAddress from '../inner-blocks/checkout-billing-address-block/frontend';
import ShippingMethods from '../inner-blocks/checkout-shipping-methods-block/frontend';
import Payment from '../inner-blocks/checkout-payment-block/frontend';
import AdditionalInformation from '../inner-blocks/checkout-additional-information-block/frontend';
import OrderNote from '../inner-blocks/checkout-order-note-block/block';
import Terms from '../inner-blocks/checkout-terms-block/frontend';
import { termsCheckboxDefaultText } from '../inner-blocks/checkout-terms-block/constants';
import Actions from '../inner-blocks/checkout-actions-block/frontend';
import type { BlockAttributes as ActionsAttributes } from '../inner-blocks/checkout-actions-block/block';
import Totals from '../inner-blocks/checkout-totals-block/frontend';
import OrderSummary from '../inner-blocks/checkout-order-summary-block/frontend';
import CartItems from '../inner-blocks/checkout-order-summary-cart-items/frontend';
import CouponForm from '../inner-blocks/checkout-order-summary-coupon-form/block';
import Subtotal from '../inner-blocks/checkout-order-summary-subtotal/frontend';
import Fee from '../inner-blocks/checkout-order-summary-fee/frontend';
import Discount from '../inner-blocks/checkout-order-summary-discount/frontend';
import Shipping from '../inner-blocks/checkout-order-summary-shipping/frontend';
import Taxes from '../inner-blocks/checkout-order-summary-taxes/frontend';
import Checkout from '../block';

jest.mock( '@wordpress/data', () =>
	require( '@woocommerce/blocks-test-utils/mock-editor-store' ).mockWordPressDataWithEditorStore()
);

jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useResizeObserver: jest.fn().mockReturnValue( [ null, { width: 0 } ] ),
} ) );

global.ResizeObserver = jest.fn().mockImplementation( () => ( {
	observe: jest.fn(),
	unobserve: jest.fn(),
	disconnect: jest.fn(),
} ) );

global.IntersectionObserver = jest.fn().mockImplementation( () => ( {
	observe: jest.fn(),
	unobserve: jest.fn(),
	disconnect: jest.fn(),
} ) );

jest.mock( '@wordpress/element', () => {
	return {
		...jest.requireActual( '@wordpress/element' ),
		useId: () => {
			return 'mock-id';
		},
	};
} );

jest.mock( '../context', () => {
	return {
		...jest.requireActual( '../context' ),
		useCheckoutBlockContext: jest.fn().mockReturnValue( {
			showFormStepNumbers: false,
			cartPageId: 0,
			requireCompanyField: false,
			requirePhoneField: false,
			showApartmentField: false,
			showCompanyField: false,
			showOrderNotes: false,
			showPhoneField: false,
			showPolicyLinks: false,
			showRateAfterTaxName: false,
			showReturnToCart: false,
		} ),
	};
} );

/** @type {jest.Mock} */
const useCheckoutBlockContext =
	jest.requireMock( '../context' ).useCheckoutBlockContext;

const CheckoutBlock = ( {
	actionAttributes = {},
}: {
	actionAttributes?: Partial< ActionsAttributes >;
} ) => {
	return (
		<Checkout attributes={ {} }>
			<Fields>
				<ExpressPayment />
				<ContactInformation />
				<ShippingMethod />
				<PickupOptions />
				<ShippingAddress />
				<BillingAddress />
				<ShippingMethods />
				<AdditionalInformation />
				<Payment />
				<OrderNote />
				<Terms
					checkbox={ true }
					showSeparator={ false }
					text={ termsCheckboxDefaultText }
				/>
				<Actions { ...actionAttributes } />
			</Fields>
			<Totals>
				<OrderSummary>
					<CartItems />
					<CouponForm />
					<Subtotal />
					<Fee />
					<Discount />
					<Shipping />
					<Taxes />
				</OrderSummary>
			</Totals>
		</Checkout>
	);
};

describe( 'Testing Checkout', () => {
	beforeEach( () => {
		// Store API batch responses call these; stub so success mocks do not
		// trip @wordpress/jest-console's console.error assertion.
		// @ts-expect-error setNonce exists but is not typed
		apiFetch.setNonce = jest.fn();
		// @ts-expect-error setCartHash exists but is not typed
		apiFetch.setCartHash = jest.fn();

		// Set up MSW handlers for cart API
		server.use(
			http.get( '/wc/store/v1/cart', () => {
				return HttpResponse.json( previewCart );
			} )
		);
		act( () => {
			// need to clear the store resolution state between tests.
			dispatch( cartStore ).invalidateResolutionForStore();
			dispatch( cartStore ).receiveCart( defaultCartState.cartData );
			dispatch( checkoutStore ).__internalSetIdle();
			dispatch( checkoutStore ).__internalSetHasError( false );
			dispatch( validationStore ).clearValidationErrors();
		} );

		act( () => {
			const PaymentMethodContent = () => <div>A payment method</div>;
			registerPaymentMethod( {
				name: 'test-payment-method',
				label: 'Payment method with cards',
				content: <PaymentMethodContent />,
				edit: <PaymentMethodContent />,
				icons: null,
				canMakePayment: () => true,
				supports: {
					showSavedCards: true,
					showSaveOption: true,
					features: [ 'products' ],
				},
				ariaLabel: 'Test Payment Method',
			} );
		} );
	} );

	afterEach( () => {
		// MSW handlers are reset automatically in the global setup
	} );

	it( 'Renders checkout if there are items in the cart', async () => {
		render( <CheckoutBlock /> );

		await waitFor( () =>
			expect( screen.getByText( /Place Order/i ) ).toBeVisible()
		);
	} );

	it( 'applies and clears Place Order button overrides without styling the terms', async () => {
		const { rerender } = render(
			<CheckoutBlock
				actionAttributes={ {
					textColor: 'contrast',
					style: JSON.stringify( {
						color: { background: '#123456' },
						border: { radius: '12px' },
						spacing: { padding: { top: '20px' } },
						typography: { fontSize: '24px', textAlign: 'right' },
						shadow: '4px 4px 8px #123456',
					} ),
				} }
			/>
		);
		const button = await screen.findByRole( 'button', {
			name: /Place Order/i,
		} );

		expect( button ).toHaveClass( 'has-contrast-color' );
		expect( button ).toHaveStyle( {
			backgroundColor: '#123456',
			borderRadius: '12px',
			paddingTop: '20px',
			fontSize: '24px',
			textAlign: 'right',
			boxShadow: '4px 4px 8px #123456',
		} );
		expect(
			button.closest( '.wc-block-checkout__actions' )
		).not.toHaveAttribute( 'style' );
		expect( screen.getByText( /You must accept our/i ) ).not.toHaveClass(
			'has-contrast-color'
		);

		rerender( <CheckoutBlock /> );

		expect( button.style.boxShadow ).toBe( '' );
		expect( button ).not.toHaveClass( 'has-contrast-color' );
		expect( button ).not.toHaveStyle( { backgroundColor: '#123456' } );
	} );

	it( 'Allows saving payment method if the customer is creating an account or has already logged in', async () => {
		const { rerender } = render( <CheckoutBlock /> );

		expect(
			await screen.findByText( /Payment method with cards/i )
		).toBeVisible();

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Save payment information to my account for future purchases.',
			} )
		).toBeVisible();

		act( () => {
			dispatch( checkoutStore ).__internalSetCustomerId( 0 );
		} );

		rerender( <CheckoutBlock /> );

		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Save payment information to my account for future purchases.',
			} )
		).not.toBeInTheDocument();

		act( () => {
			allSettings.checkoutAllowsGuest = true;
			allSettings.checkoutAllowsSignup = true;
			dispatch( checkoutStore ).__internalSetCustomerId( 0 );
			dispatch( checkoutStore ).__internalSetShouldCreateAccount( true );
		} );

		rerender( <CheckoutBlock /> );

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Save payment information to my account for future purchases.',
			} )
		).toBeInTheDocument();

		act( () => {
			dispatch( checkoutStore ).__internalSetShouldCreateAccount( false );
		} );

		rerender( <CheckoutBlock /> );

		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Save payment information to my account for future purchases.',
			} )
		).not.toBeInTheDocument();

		act( () => {
			allSettings.checkoutAllowsGuest = false;
			allSettings.checkoutAllowsSignup = true;
		} );

		rerender( <CheckoutBlock /> );

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Save payment information to my account for future purchases.',
			} )
		).toBeVisible();

		// cleanup
		act( () => {
			allSettings.checkoutAllowsGuest = undefined;
			allSettings.checkoutAllowsSignup = undefined;
			dispatch( checkoutStore ).__internalSetCustomerId( 1 );
		} );
	} );

	it( 'Renders the shipping address card if the address is filled and the cart contains a shippable product', async () => {
		act( () => {
			const cartWithAddress = {
				...previewCart,
				shipping_address: {
					first_name: 'First Name',
					last_name: 'Last Name',
					company: '',
					address_1: 'Address 1',
					address_2: '',
					city: 'Toronto',
					state: 'ON',
					postcode: 'M4W 1A6',
					country: 'CA',
					phone: '',
				},
				billing_address: {
					first_name: 'First Name',
					last_name: 'Last Name',
					company: '',
					address_1: 'Address 1',
					address_2: '',
					city: 'Toronto',
					state: 'ON',
					postcode: 'M4W 1A6',
					country: 'CA',
					phone: '',
					email: '',
				},
			};
			// Override the MSW handler with cart that has address
			server.use(
				http.get( '/wc/store/v1/cart', () => {
					return HttpResponse.json( cartWithAddress );
				} )
			);
		} );

		const { rerender } = render( <CheckoutBlock /> );

		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Edit shipping address' } )
			).toBeVisible()
		);

		expect( screen.getByText( /Toronto ON M4W 1A6/ ) ).toBeVisible();

		// Async is needed here despite the IDE warnings. Testing Library gives a warning if not awaited.
		await act( () =>
			dispatch( cartStore ).setShippingAddress( {
				first_name: 'First Name JP',
				last_name: 'Last Name JP',
				company: '',
				address_1: 'Address 1 JP',
				address_2: '',
				city: 'Kobe',
				state: 'JP28',
				postcode: '650-0000',
				country: 'JP',
				phone: '',
			} )
		);
		rerender( <CheckoutBlock /> );

		expect(
			screen.getByText( /Hyogo Kobe Address 1 JP/ )
		).toBeInTheDocument();

		// Testing the default address format
		await act( () =>
			dispatch( cartStore ).setShippingAddress( {
				first_name: 'First Name GB',
				last_name: 'Last Name GB',
				company: '',
				address_1: 'Address 1 GB',
				address_2: '',
				city: 'Liverpool',
				state: 'Merseyside',
				postcode: 'L1 0BP',
				country: 'GB',
				phone: '',
			} )
		);
		rerender( <CheckoutBlock /> );

		expect( screen.getByText( /Liverpool/ ) ).toBeInTheDocument();
		expect( screen.getByText( /Merseyside/ ) ).toBeInTheDocument();
		expect( screen.getByText( /L1 0BP/ ) ).toBeInTheDocument();
	} );

	it( 'Renders the billing address card if the address is filled and the cart contains a virtual product', async () => {
		act( () => {
			const cartWithVirtualProduct = {
				...previewCart,
				needs_shipping: false,
			};
			// Override the MSW handler with virtual product cart
			server.use(
				http.get( '/wc/store/v1/cart', () => {
					return HttpResponse.json( cartWithVirtualProduct );
				} )
			);
		} );
		render( <CheckoutBlock /> );

		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Edit billing address' } )
			).toBeVisible()
		);
	} );

	it( 'Ensures checkbox labels have unique IDs', async () => {
		await act( async () => {
			// Set required settings
			allSettings.checkoutAllowsGuest = true;
			allSettings.checkoutAllowsSignup = true;
			dispatch( checkoutStore ).__internalSetCustomerId( 0 );
		} );

		// Render the CheckoutBlock
		render( <CheckoutBlock /> );

		// Query for all checkboxes
		const checkboxes = screen.getAllByRole( 'checkbox' );

		// Extract IDs from checkboxes
		const ids = checkboxes.map( ( checkbox ) => checkbox.id );

		// Ensure all IDs are unique
		const uniqueIds = new Set( ids );
		expect( uniqueIds.size ).toBe( ids.length );

		await act( async () => {
			// Restore initial settings
			allSettings.checkoutAllowsGuest = undefined;
			allSettings.checkoutAllowsSignup = undefined;
			dispatch( checkoutStore ).__internalSetCustomerId( 1 );
		} );
	} );

	it( 'Ensures correct classes are applied to FormStep when step numbers are shown/hidden', async () => {
		const mockReturnValue = {
			showFormStepNumbers: false,
			cartPageId: 0,
			requireCompanyField: false,
			requirePhoneField: false,
			showApartmentField: false,
			showCompanyField: false,
			showOrderNotes: false,
			showPhoneField: false,
			showPolicyLinks: false,
			showRateAfterTaxName: false,
			showReturnToCart: false,
		};
		useCheckoutBlockContext.mockReturnValue( mockReturnValue );
		// Render the CheckoutBlock
		const { container, rerender } = render( <CheckoutBlock /> );

		let formStepsWithNumber = container.querySelectorAll(
			'.wc-block-components-checkout-step--with-step-number'
		);

		expect( formStepsWithNumber ).toHaveLength( 0 );

		useCheckoutBlockContext.mockReturnValue( {
			...mockReturnValue,
			showFormStepNumbers: true,
		} );

		rerender( <CheckoutBlock /> );

		formStepsWithNumber = container.querySelectorAll(
			'.wc-block-components-checkout-step--with-step-number'
		);

		expect( formStepsWithNumber.length ).not.toBe( 0 );
	} );

	it( 'Shows guest checkout text', async () => {
		act( () => {
			allSettings.checkoutAllowsGuest = true;
			allSettings.checkoutAllowsSignup = true;
			dispatch( checkoutStore ).__internalSetCustomerId( 0 );
		} );

		// Render the CheckoutBlock
		const { rerender, queryByText } = render( <CheckoutBlock /> );

		// Wait for the component to fully load
		await waitFor( () =>
			expect(
				screen.getByText(
					/You are currently checking out as a guest./i
				)
			).toBeVisible()
		);

		act( () => {
			allSettings.checkoutAllowsGuest = true;
			allSettings.checkoutAllowsSignup = true;
			dispatch( checkoutStore ).__internalSetCustomerId( 1 );
		} );

		rerender( <CheckoutBlock /> );

		expect(
			queryByText( /You are currently checking out as a guest./i )
		).not.toBeInTheDocument();

		act( () => {
			// Restore initial settings
			allSettings.checkoutAllowsGuest = undefined;
			allSettings.checkoutAllowsSignup = undefined;
			dispatch( checkoutStore ).__internalSetCustomerId( 1 );
		} );
	} );

	it( "Ensures hidden postcode fields don't block Checkout", async () => {
		const user = userEvent.setup();
		render( <CheckoutBlock /> );

		await waitFor( () =>
			expect( screen.getByText( /Place Order/i ) ).toBeVisible()
		);

		const shippingForm = screen.getByRole( 'group', {
			name: /shipping address/i,
		} );
		const countrySelect =
			within( shippingForm ).getByLabelText( /Country\/Region/i );

		await act( async () => {
			await user.selectOptions( countrySelect, 'Austria' );
		} );

		expect(
			await within( shippingForm ).findByLabelText( /Postal code/i )
		).toBeInTheDocument();

		await act( async () => {
			await user.selectOptions( countrySelect, 'Spain' );
		} );

		expect(
			within( shippingForm ).queryByLabelText( /Postal code/i )
		).not.toBeInTheDocument();

		// Currently visible fields
		const fields = {
			email: screen.getByLabelText(
				/Email address/i
			) as HTMLInputElement,
			firstName: within( shippingForm ).getByLabelText(
				/First name/i
			) as HTMLInputElement,
			lastName: within( shippingForm ).getByLabelText(
				/Last name/i
			) as HTMLInputElement,
			address1: within( shippingForm ).getByLabelText(
				'Address'
			) as HTMLInputElement,
			city: within( shippingForm ).getByLabelText(
				/City/i
			) as HTMLInputElement,
			state: within( shippingForm ).getByLabelText(
				/Province/i
			) as HTMLSelectElement,
			terms: screen.getByRole( 'checkbox', {
				name: /terms and conditions/i,
			} ) as HTMLInputElement,
		};

		const fieldValues: Record< keyof typeof fields, string | boolean > = {
			email: 'test@test.com',
			firstName: 'John',
			lastName: 'Doe',
			address1: '123 Main St',
			city: 'BCN',
			state: 'Barcelona',
			terms: true,
		};

		// Fill the fields
		await act( async () => {
			for ( const [ key, value ] of Object.entries( fieldValues ) ) {
				switch ( key ) {
					case 'terms':
						if ( fields.terms.checked !== value ) {
							await user.click( fields.terms );
						}
						break;
					case 'state':
						await user.selectOptions(
							fields.state,
							value as string
						);
						break;
					default:
						await user.type(
							fields[ key as keyof typeof fields ],
							value as string
						);
				}
			}
		} );

		// Wait for the form to be ready. Changing the country recalculates the cart, which
		// disables the button until the push settles, so allow for the 1.5s push debounce.
		await waitFor(
			() =>
				expect(
					screen.getByRole( 'button', { name: /Place order/i } )
				).toBeEnabled(),
			{ timeout: 5000 }
		);

		// Submit the form
		await act( async () => {
			await user.click(
				screen.getByRole( 'button', { name: /Place order/i } )
			);
		} );

		// Given we're checking for invisible errors here, reaching to the data store is a good option.
		expect( select( validationStore ).hasValidationErrors() ).toBe( false );
	}, 10000 );

	it( 'Places the order after a coupon fails to apply', async () => {
		const user = userEvent.setup();
		const couponError =
			'Coupon code "5fixedcheckout" has already been applied.';
		let checkoutRequests = 0;

		// Reject apply-coupon only. Other batch calls (update-customer after
		// address edits) must succeed, or Place Order stays disabled while
		// checkout isCalculating.
		server.use(
			http.post(
				'/wc/store/v1/batch',
				async ( { request }: { request: Request } ) => {
					const rawBody = await request.text();
					const body = JSON.parse( rawBody ) as {
						requests?: unknown[];
					};
					const requests = body.requests ?? [];

					if ( rawBody.includes( 'apply-coupon' ) ) {
						return HttpResponse.json(
							{
								code: 'woocommerce_rest_cart_coupon_error',
								message: couponError,
								data: {
									status: 400,
									details: { cart: couponError },
								},
							},
							{ status: 400 }
						);
					}

					return HttpResponse.json( {
						responses: requests.map( () => ( {
							status: 200,
							body: previewCart,
							headers: {},
						} ) ),
					} );
				}
			),
			http.post( '/wc/store/v1/checkout', () => {
				checkoutRequests++;
				return HttpResponse.json(
					{
						code: 'woocommerce_rest_checkout_test_stop',
						message: 'Stop here.',
						data: { status: 400 },
					},
					{ status: 400 }
				);
			} )
		);

		render( <CheckoutBlock /> );

		await waitFor( () =>
			expect( screen.getByText( /Place Order/i ) ).toBeVisible()
		);

		// Apply a coupon the server rejects.
		await act( async () => {
			await user.click( screen.getByText( 'Add coupons' ) );
		} );
		await act( async () => {
			await user.type(
				screen.getByLabelText( 'Enter code' ),
				'5fixedcheckout'
			);
		} );
		await act( async () => {
			await user.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		} );
		expect( await screen.findByText( couponError ) ).toBeVisible();

		// Fill the rest of the form.
		const shippingForm = screen.getByRole( 'group', {
			name: /shipping address/i,
		} );
		await act( async () => {
			await user.selectOptions(
				within( shippingForm ).getByLabelText( /Country\/Region/i ),
				'Spain'
			);
		} );
		await act( async () => {
			await user.type(
				screen.getByLabelText( /Email address/i ),
				'test@test.com'
			);
			await user.type(
				within( shippingForm ).getByLabelText( /First name/i ),
				'John'
			);
			await user.type(
				within( shippingForm ).getByLabelText( /Last name/i ),
				'Doe'
			);
			await user.type(
				within( shippingForm ).getByLabelText( 'Address' ),
				'123 Main St'
			);
			await user.type(
				within( shippingForm ).getByLabelText( /City/i ),
				'BCN'
			);
			await user.selectOptions(
				within( shippingForm ).getByLabelText( /Province/i ),
				'Barcelona'
			);
			await user.click(
				screen.getByRole( 'checkbox', {
					name: /terms and conditions/i,
				} )
			);
		} );

		// Address edits debounce a Store API update (~1.5s). Wait until Place
		// Order is clickable so slower CI runners do not race isCalculating.
		const placeOrderButton = screen.getByRole( 'button', {
			name: /Place order/i,
		} );
		await waitFor( () => expect( placeOrderButton ).toBeEnabled(), {
			timeout: 5000,
		} );

		await act( async () => {
			await user.click( placeOrderButton );
		} );

		// The coupon failure must not stop the order from being sent.
		await waitFor( () => expect( checkoutRequests ).toBe( 1 ), {
			timeout: 3000,
		} );
		expect( select( validationStore ).hasValidationErrors() ).toBe( false );
		// Placing the order drops the stale coupon message.
		expect( screen.queryByText( couponError ) ).not.toBeInTheDocument();
	}, 15000 );
} );
