/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { useCheckoutAddress, useCustomerData } from '@woocommerce/base-context';
import { previewCart } from '@woocommerce/resource-previews';
import type {
	FormFields,
	ShippingAddress,
	BillingAddress,
} from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import Block from '../block';

jest.mock( '@woocommerce/base-context', () => ( {
	useCheckoutAddress: jest.fn(),
	useCustomerData: jest.fn(),
	useEditorContext: jest.fn( () => ( { isEditor: false } ) ),
	noticeContexts: {
		BILLING_ADDRESS: 'wc/checkout/billing-address',
		SHIPPING_ADDRESS: 'wc/checkout/shipping-address',
	},
} ) );

jest.mock( '@woocommerce/blocks-components', () => ( {
	StoreNoticesContainer: jest.fn( () => null ),
} ) );

jest.mock( '../customer-address', () => jest.fn( () => null ) );

const mockUseCheckoutAddress = useCheckoutAddress as jest.MockedFunction<
	typeof useCheckoutAddress
>;

const mockUseCustomerData = useCustomerData as jest.MockedFunction<
	typeof useCustomerData
>;

const billingAddress = {
	...previewCart.billing_address,
	email: 'jane@example.com',
	postcode: '94103',
} as BillingAddress;

const mockCustomerData = ( isInitialized: boolean ) =>
	mockUseCustomerData.mockReturnValue( {
		isInitialized,
		setBillingAddress: jest.fn(),
		setShippingAddress: jest.fn(),
		billingAddress,
		shippingAddress: previewCart.shipping_address as ShippingAddress,
	} );

describe( 'Checkout billing address block', () => {
	const setShippingAddress = jest.fn();

	const mockCheckoutAddress = ( {
		forcedBillingAddress,
		useBillingAsShipping,
	}: {
		forcedBillingAddress: boolean;
		useBillingAsShipping: boolean;
	} ) =>
		mockUseCheckoutAddress.mockReturnValue( {
			defaultFields: {} as FormFields,
			billingAddress,
			setShippingAddress,
			forcedBillingAddress,
			useBillingAsShipping,
		} as unknown as ReturnType< typeof useCheckoutAddress > );

	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'copies the billing address to shipping each time the cart has loaded when shipping is forced to the billing address', () => {
		mockCheckoutAddress( {
			forcedBillingAddress: true,
			useBillingAsShipping: true,
		} );
		mockCustomerData( false );

		const { rerender } = render( <Block /> );

		expect( setShippingAddress ).not.toHaveBeenCalled();

		mockCustomerData( true );
		rerender( <Block /> );

		const { email, ...expectedAddress } = billingAddress;
		expect( setShippingAddress ).toHaveBeenCalledTimes( 1 );
		expect( setShippingAddress ).toHaveBeenCalledWith( expectedAddress );

		rerender( <Block /> );

		expect( setShippingAddress ).toHaveBeenCalledTimes( 1 );

		// The cart is fetched again, for example after a back/forward navigation, and returns the saved shipping address.
		mockCustomerData( false );
		rerender( <Block /> );
		mockCustomerData( true );
		rerender( <Block /> );

		expect( setShippingAddress ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'does not change the saved shipping address when billing is only used as shipping for local pickup', () => {
		mockCheckoutAddress( {
			forcedBillingAddress: false,
			useBillingAsShipping: true,
		} );
		mockCustomerData( true );

		render( <Block /> );

		expect( setShippingAddress ).not.toHaveBeenCalled();
	} );
} );
