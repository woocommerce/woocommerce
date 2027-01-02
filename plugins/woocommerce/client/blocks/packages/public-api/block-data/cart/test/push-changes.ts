/**
 * External dependencies
 */
import * as wpDataFunctions from '@wordpress/data';
import { cartStore, validationStore } from '@woocommerce/block-data';

/**
 * Internal dependencies
 */
import { flushChanges, pushChanges } from '../push-changes';

let updateCustomerDataMock = jest.fn();
const getValidationErrorMock = jest.fn().mockReturnValue( undefined );
let getCustomerDataMock = jest.fn().mockReturnValue( {
	billingAddress: {
		first_name: 'John',
		last_name: 'Doe',
		address_1: '123 Main St',
		address_2: '',
		city: 'New York',
		state: 'NY',
		postcode: '10001',
		country: 'US',
		email: 'john.doe@mail.com',
		phone: '555-555-5555',
	},
	shippingAddress: {
		first_name: 'John',
		last_name: 'Doe',
		address_1: '123 Main St',
		address_2: '',
		city: 'New York',
		state: 'NY',
		postcode: '10001',
		country: 'US',
		phone: '555-555-5555',
	},
} );

// Mocking select and dispatch here so we can control the actions/selectors used in pushChanges.
jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	__esModule: true,
	select: jest.fn(),
	dispatch: jest.fn(),
} ) );

jest.mock( '@woocommerce/utils', () => ( {
	isSiteEditorPage: jest.fn().mockReturnValue( true ),
} ) );

// US has a state list to pick from. GB does not, so its state is typed into a text input.
jest.mock( '@woocommerce/block-settings', () => ( {
	...jest.requireActual( '@woocommerce/block-settings' ),
	__esModule: true,
	STATES: {
		US: { NY: 'New York', TX: 'Texas' },
		GB: {},
	},
} ) );

// Mocking processErrorResponse because we don't actually care about processing the error response, we just don't want
// pushChanges to throw an error.
jest.mock( '../../utils', () => ( {
	...jest.requireActual( '../../utils' ),
	__esModule: true,
	processErrorResponse: jest.fn(),
} ) );

// Mocking updatePaymentMethods because this uses the mocked debounce earlier, and causes an error. Moreover, we don't
// need to update payment methods, they are not relevant to the tests in this file.
jest.mock( '../update-payment-methods', () => ( {
	debouncedUpdatePaymentMethods: jest.fn(),
	updatePaymentMethods: jest.fn(),
} ) );

async function resetToInitialAddressMock() {
	pushChanges( false );
	updateCustomerDataMock.mockReset();
	updateCustomerDataMock.mockResolvedValue( jest.fn() );

	getCustomerDataMock = jest.fn().mockReturnValue( {
		billingAddress: {
			first_name: 'John',
			last_name: 'Doe',
			address_1: '123 Main St',
			address_2: '',
			city: 'New York',
			state: 'NY',
			postcode: '10001',
			country: 'US',
			email: 'john.doe@mail.com',
			phone: '555-555-5555',
		},
		shippingAddress: {
			first_name: 'John',
			last_name: 'Doe',
			address_1: '123 Main St',
			address_2: '',
			city: 'New York',
			state: 'NY',
			postcode: '10001',
			country: 'US',
			phone: '555-555-5555',
		},
	} );
	pushChanges( false );
}

// The address every test starts from, matching what resetToInitialAddressMock restores.
// Always spread these rather than passing them straight through: updateDirtyProps mutates the
// address it is given, so a shared reference would leak changes into later tests.
const initialBillingAddress = {
	first_name: 'John',
	last_name: 'Doe',
	address_1: '123 Main St',
	address_2: '',
	city: 'New York',
	state: 'NY',
	postcode: '10001',
	country: 'US',
	email: 'john.doe@mail.com',
	phone: '555-555-5555',
};

const initialShippingAddress = {
	first_name: 'John',
	last_name: 'Doe',
	address_1: '123 Main St',
	address_2: '',
	city: 'New York',
	state: 'NY',
	postcode: '10001',
	country: 'US',
	phone: '555-555-5555',
};

describe( 'pushChanges', () => {
	beforeAll( () => {
		wpDataFunctions.select.mockImplementation(
			( storeNameOrDescriptor: unknown ) => {
				if ( storeNameOrDescriptor === cartStore ) {
					return {
						...jest
							.requireActual( '@wordpress/data' )
							.select( storeNameOrDescriptor ),
						hasFinishedResolution: () => true,
						getCustomerData: getCustomerDataMock,
					};
				}
				if (
					storeNameOrDescriptor === validationStore ||
					storeNameOrDescriptor === validationStore.name
				) {
					return {
						...jest
							.requireActual( '@wordpress/data' )
							.select( storeNameOrDescriptor ),
						getValidationError: getValidationErrorMock,
					};
				}
				return jest
					.requireActual( '@wordpress/data' )
					.select( storeNameOrDescriptor );
			}
		);
		wpDataFunctions.dispatch.mockImplementation(
			( storeNameOrDescriptor: unknown ) => {
				if ( storeNameOrDescriptor === cartStore ) {
					return {
						...jest
							.requireActual( '@wordpress/data' )
							.dispatch( storeNameOrDescriptor ),
						updateCustomerData: updateCustomerDataMock,
					};
				}
				return jest
					.requireActual( '@wordpress/data' )
					.dispatch( storeNameOrDescriptor );
			}
		);
	} );
	beforeEach( async () => {
		getValidationErrorMock.mockReset();
		getValidationErrorMock.mockReturnValue( undefined );
		await resetToInitialAddressMock();
	} );

	it( 'Keeps props dirty if data did not persist due to an error', async () => {
		// When first updating the customer data, we want to simulate a rejected update.
		updateCustomerDataMock = jest.fn().mockRejectedValue( 'error' );

		// Run this without changing anything because the first run does not push data (the first run is populating what was received on page load).
		pushChanges( false );

		// Mock the returned value of `getCustomerData` to simulate a change in the shipping address.
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'Houston',
				state: 'TX',
				postcode: 'ABCDEF',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		// Push these changes to the server, the `updateCustomerData` mock is set to reject (in the original mock at the top of the file), to simulate a server error.
		pushChanges( false );

		// Check that the mock was called with full address data.
		await expect( updateCustomerDataMock ).toHaveBeenCalledWith(
			{
				shipping_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'Houston',
					state: 'TX',
					postcode: 'ABCDEF',
					country: 'US',
					phone: '555-555-5555',
				},
			},
			true,
			true // because the shipping rate impacting field was changed
		);

		// This assertion is required to ensure the async `catch` block in `pushChanges` is done executing and all side effects finish.
		await expect( updateCustomerDataMock ).toHaveReturned();

		// Reset the mock so that it no longer rejects.
		updateCustomerDataMock.mockReset();
		updateCustomerDataMock.mockResolvedValue( jest.fn() );

		// Simulate the user updating the postcode only.
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'Houston',
				state: 'TX',
				postcode: '77058',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		// Although only one property was updated between calls, we should expect City, State, and Postcode to be pushed
		// to the server because the previous push failed when they were originally changed.
		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				shipping_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'Houston',
					state: 'TX',
					postcode: '77058',
					country: 'US',
					phone: '555-555-5555',
				},
			},
			true,
			true // because the shipping rate impacting field was changed
		);
	} );

	it( 'Does not push the shipping address if the billing address is changed', async () => {
		// Simulate the user updating the billing postcode only.
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10002',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				billing_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'New York',
					state: 'NY',
					postcode: '10002',
					country: 'US',
					email: 'john.doe@mail.com',
					phone: '555-555-5555',
				},
			},
			true,
			false // because no shipping rates impacting fields are changed
		);
	} );

	it( 'Does not push the billing address if the shipping address is changed', async () => {
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			// simulate the user updating the shipping postcode only
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10002',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				shipping_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'New York',
					state: 'NY',
					postcode: '10002',
					country: 'US',
					phone: '555-555-5555',
				},
			},
			true,
			true // because the shipping rate impacting field was changed
		);
	} );

	it( 'Pushes both the billing & shipping address if both are changed', async () => {
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10002',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			// simulate the user updating the shipping postcode only
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10002',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				billing_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'New York',
					state: 'NY',
					postcode: '10002',
					country: 'US',
					email: 'john.doe@mail.com',
					phone: '555-555-5555',
				},
				shipping_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'New York',
					state: 'NY',
					postcode: '10002',
					country: 'US',
					phone: '555-555-5555',
				},
			},
			true,
			true // because a shipping rate impacting field was changed
		);
	} );

	it( 'Pushes the data when non-shipping impacting rates are changed without flagging haveAddressFieldsForShippingRatesChanged', async () => {
		// Simulate the user updating all non-shipping impacting fields
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John - changed',
				last_name: 'Doe - changed',
				address_1: '123 Main St - changed',
				address_2: ' - changed',
				city: 'New York - changed',
				state: 'NY - changed',
				postcode: '10001 - changed',
				country: 'US - changed',
				email: 'john.doe@mail.com - changed',
				phone: '555-555-5555 - changed',
			},
			// simulate the user updating the shipping postcode only
			shippingAddress: {
				first_name: 'John - changed',
				last_name: 'Doe - changed',
				address_1: '123 Main St - changed',
				address_2: ' - changed',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				phone: '555-555-5555 - changed',
			},
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				billing_address: {
					first_name: 'John - changed',
					last_name: 'Doe - changed',
					address_1: '123 Main St - changed',
					address_2: ' - changed',
					city: 'New York - changed',
					state: 'NY - changed',
					postcode: '10001 - changed',
					country: 'US - changed',
					email: 'john.doe@mail.com - changed',
					phone: '555-555-5555 - changed',
				},
				shipping_address: {
					first_name: 'John - changed',
					last_name: 'Doe - changed',
					address_1: '123 Main St - changed',
					address_2: ' - changed',
					city: 'New York',
					state: 'NY',
					postcode: '10001',
					country: 'US',
					phone: '555-555-5555 - changed',
				},
			},
			true,
			false // because no shipping rate impacting fields are changed
		);
	} );

	it( 'Pushes the address when the country changes, even though the reset state and postcode are invalid', async () => {
		getValidationErrorMock.mockImplementation( ( key: string ) =>
			[ 'shipping_state', 'shipping_postcode' ].includes( key )
				? { message: 'Please enter a valid postcode', hidden: true }
				: undefined
		);

		// Changing the country resets the state and postcode, like the address form does.
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: '',
				postcode: '',
				country: 'GB',
				phone: '555-555-5555',
			},
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{
				shipping_address: {
					first_name: 'John',
					last_name: 'Doe',
					address_1: '123 Main St',
					address_2: '',
					city: 'New York',
					state: '',
					postcode: '',
					country: 'GB',
					phone: '555-555-5555',
				},
			},
			true,
			true // because the shipping rate impacting field was changed
		);
	} );

	it( 'Does not push the address if the postcode entered after a country change is invalid', async () => {
		updateCustomerDataMock.mockClear();
		getValidationErrorMock.mockImplementation( ( key: string ) =>
			key === 'shipping_postcode'
				? { message: 'Please enter a valid postcode', hidden: true }
				: undefined
		);

		const billingAddress = {
			first_name: 'John',
			last_name: 'Doe',
			address_1: '123 Main St',
			address_2: '',
			city: 'New York',
			state: 'NY',
			postcode: '10001',
			country: 'US',
			email: 'john.doe@mail.com',
			phone: '555-555-5555',
		};
		const shippingAddress = {
			first_name: 'John',
			last_name: 'Doe',
			address_1: '123 Main St',
			address_2: '',
			city: 'New York',
			state: '',
			country: 'GB',
			phone: '555-555-5555',
		};

		getCustomerDataMock.mockReturnValue( {
			billingAddress,
			shippingAddress: { ...shippingAddress, postcode: 'INVALID' },
		} );

		pushChanges( false );

		expect( updateCustomerDataMock ).not.toHaveBeenCalled();

		// Correcting the postcode unblocks the push, proving nothing else was holding it back.
		getValidationErrorMock.mockReturnValue( undefined );
		getCustomerDataMock.mockReturnValue( {
			billingAddress,
			shippingAddress: { ...shippingAddress, postcode: 'SW1A 2AA' },
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{ shipping_address: { ...shippingAddress, postcode: 'SW1A 2AA' } },
			true,
			true // because the shipping rate impacting field was changed
		);
	} );

	it( 'Pushes a country change straight away instead of waiting out the debounce', () => {
		updateCustomerDataMock.mockClear();
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: '',
				postcode: '',
				country: 'GB',
				phone: '555-555-5555',
			},
		} );

		// Debounced, but the shipping rates on screen are stale as soon as the country changes.
		pushChanges();

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'Waits for the debounce when a field other than the country or state changes', () => {
		jest.useFakeTimers();
		updateCustomerDataMock.mockClear();
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'Houston',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		pushChanges();

		expect( updateCustomerDataMock ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 1500 );

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		jest.useRealTimers();
	} );

	it( 'Pushes a state change straight away instead of waiting out the debounce', () => {
		updateCustomerDataMock.mockClear();
		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'New York',
				state: 'NY',
				postcode: '10001',
				country: 'US',
				email: 'john.doe@mail.com',
				phone: '555-555-5555',
			},
			shippingAddress: {
				first_name: 'John',
				last_name: 'Doe',
				address_1: '123 Main St',
				address_2: '',
				city: 'Houston',
				state: 'TX',
				postcode: '10001',
				country: 'US',
				phone: '555-555-5555',
			},
		} );

		// Picking a state from the list is not typing, so the shopper should not wait for the debounce.
		pushChanges();

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'Waits for the debounce when the state is typed rather than picked from a list', async () => {
		jest.useFakeTimers();
		const shippingAddress = {
			...initialShippingAddress,
			city: 'London',
			state: '',
			postcode: 'SW1A 2AA',
			country: 'GB',
		};
		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress,
		} );

		// The country change is pushed straight away.
		pushChanges();
		await Promise.resolve();
		updateCustomerDataMock.mockClear();

		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress: { ...shippingAddress, state: 'Greater Lon' },
		} );

		pushChanges();

		// Pushing every keystroke would send each partial county to the server.
		expect( updateCustomerDataMock ).not.toHaveBeenCalled();

		jest.advanceTimersByTime( 1500 );

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		jest.useRealTimers();
	} );

	it( 'Pushes the address when the billing country changes, even though the reset state and postcode are invalid', async () => {
		updateCustomerDataMock.mockClear();
		getValidationErrorMock.mockImplementation( ( key: string ) =>
			[ 'billing_state', 'billing_postcode' ].includes( key )
				? { message: 'Please enter a valid postcode', hidden: true }
				: undefined
		);

		// Changing the country resets the state and postcode, like the address form does.
		const billingAddress = {
			...initialBillingAddress,
			state: '',
			postcode: '',
			country: 'GB',
		};

		getCustomerDataMock.mockReturnValue( {
			billingAddress,
			shippingAddress: { ...initialShippingAddress },
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{ billing_address: billingAddress },
			true,
			false // because no shipping rate impacting fields are changed
		);
	} );

	it( 'Still waits for a valid postcode when it was emptied without the country changing', async () => {
		updateCustomerDataMock.mockClear();
		getValidationErrorMock.mockImplementation( ( key: string ) =>
			key === 'shipping_postcode'
				? { message: 'Please enter a valid postcode', hidden: true }
				: undefined
		);

		// Same country throughout: the customer cleared the postcode themselves.
		const shippingAddress = { ...initialShippingAddress, city: 'Boston' };

		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress: { ...shippingAddress, postcode: '' },
		} );

		pushChanges( false );

		// The country did not change, so an empty postcode is the customer's own doing and is
		// still validated. Only a country change earns the exemption.
		expect( updateCustomerDataMock ).not.toHaveBeenCalled();

		// Filling it in unblocks the push, proving nothing else was holding it back.
		getValidationErrorMock.mockReturnValue( undefined );
		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress: { ...shippingAddress, postcode: '02101' },
		} );

		pushChanges( false );

		await expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{ shipping_address: { ...shippingAddress, postcode: '02101' } },
			true,
			true // because the shipping rate impacting field was changed
		);
	} );
	it( 'Does not lose a country change made while a push is already running', async () => {
		jest.useFakeTimers();
		updateCustomerDataMock.mockClear();

		// Keep the first push running so the country changes while it is still in flight.
		let resolveFirstPush: () => void = () => undefined;
		updateCustomerDataMock.mockReturnValueOnce(
			new Promise< void >( ( resolve ) => {
				resolveFirstPush = resolve;
			} )
		);

		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress: { ...initialShippingAddress, city: 'Houston' },
		} );

		pushChanges( false );

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		const countryChangedAddress = {
			...initialShippingAddress,
			city: 'Houston',
			country: 'GB',
			state: '',
			postcode: '',
		};

		getCustomerDataMock.mockReturnValue( {
			billingAddress: { ...initialBillingAddress },
			shippingAddress: { ...countryChangedAddress },
		} );

		pushChanges();

		// Pushes do not overlap, so the country change waits for the running one.
		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		// It is sent as soon as the running push finishes, without waiting out the debounce.
		resolveFirstPush();
		await Promise.resolve();

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 2 );
		expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{ shipping_address: { ...countryChangedAddress } },
			true,
			true // because the shipping rate impacting field was changed
		);

		// The scheduled run finds nothing left to send, so the change is not sent twice.
		jest.advanceTimersByTime( 1500 );
		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 2 );

		jest.useRealTimers();
	} );
	it( 'Sends a field blurred while a push is running as soon as that push finishes', async () => {
		jest.useFakeTimers();
		updateCustomerDataMock.mockClear();

		// Keep the first push running so the next change is made while it is in flight.
		let resolveFirstPush: () => void = () => undefined;
		updateCustomerDataMock.mockReturnValueOnce(
			new Promise< void >( ( resolve ) => {
				resolveFirstPush = resolve;
			} )
		);

		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				...initialBillingAddress,
				email: 'jane.doe@mail.com',
			},
			shippingAddress: { ...initialShippingAddress },
		} );

		pushChanges( false );

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		const typedAddress = {
			...initialShippingAddress,
			city: 'Houston',
			state: 'TX',
			postcode: '77058',
		};

		getCustomerDataMock.mockReturnValue( {
			billingAddress: {
				...initialBillingAddress,
				email: 'jane.doe@mail.com',
			},
			shippingAddress: { ...typedAddress },
		} );

		pushChanges();

		// Blurring the field flushes; pushes do not overlap, so it waits for the running one.
		flushChanges();

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );

		resolveFirstPush();
		await Promise.resolve();

		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 2 );
		expect( updateCustomerDataMock ).toHaveBeenLastCalledWith(
			{ shipping_address: { ...typedAddress } },
			true,
			true // because the shipping rate impacting field was changed
		);

		jest.advanceTimersByTime( 1500 );
		expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 2 );

		jest.useRealTimers();
	} );

	describe( 'queued shipping rates updates', () => {
		const isShippingRatesUpdateQueued = () =>
			wpDataFunctions.select( cartStore ).getCartMeta()
				.isShippingRatesUpdateQueued;

		beforeEach( () => {
			jest.useFakeTimers();
			updateCustomerDataMock.mockClear();
			wpDataFunctions
				.dispatch( cartStore )
				.__internalSetShippingRatesUpdateQueued( false );
		} );

		afterEach( () => {
			jest.useRealTimers();
		} );

		it( 'Queues a shipping rates update when a rate field changes, until the debounced push sends it', () => {
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...initialShippingAddress, city: 'Albany' },
			} );

			pushChanges();

			expect( updateCustomerDataMock ).not.toHaveBeenCalled();
			expect( isShippingRatesUpdateQueued() ).toBe( true );

			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		it( 'Does not queue an update for fields that do not affect the shipping rates', () => {
			getCustomerDataMock.mockReturnValue( {
				billingAddress: {
					...initialBillingAddress,
					city: 'Albany',
					email: 'jane.doe@mail.com',
				},
				shippingAddress: {
					...initialShippingAddress,
					address_1: '456 Side St',
				},
			} );

			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		it( 'Clears the queued update when the changed address fails validation and is not sent', () => {
			getValidationErrorMock.mockImplementation( ( key: string ) =>
				key === 'shipping_postcode'
					? { message: 'Please enter a valid postcode', hidden: true }
					: undefined
			);
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: {
					...initialShippingAddress,
					postcode: 'INVALID',
				},
			} );

			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( true );

			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).not.toHaveBeenCalled();
			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		it( 'Clears the queued update when the address is changed back before the push runs', () => {
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...initialShippingAddress, city: 'Albany' },
			} );

			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( true );

			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...initialShippingAddress },
			} );

			pushChanges();
			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).not.toHaveBeenCalled();
			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		const invalidFields = ( ...keys: string[] ) =>
			getValidationErrorMock.mockImplementation( ( key: string ) =>
				keys.includes( key )
					? { message: 'Please fill in this field', hidden: true }
					: undefined
			);

		it( 'Queues an update when fixing another field unblocks a rate field that failed to send', () => {
			// The postcode changes while the street is empty, so nothing can be sent yet.
			invalidFields( 'shipping_address_1' );
			const shippingAddress = {
				...initialShippingAddress,
				address_1: '',
				postcode: '10002',
			};
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges();
			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).not.toHaveBeenCalled();
			expect( isShippingRatesUpdateQueued() ).toBe( false );

			getValidationErrorMock.mockReturnValue( undefined );
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: {
					...shippingAddress,
					address_1: '456 Side St',
				},
			} );
			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( true );

			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		it( 'Queues an update when fixing the email unblocks a rate field that failed to send', () => {
			invalidFields( 'billing_email' );
			const shippingAddress = {
				...initialShippingAddress,
				postcode: '10002',
			};
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress, email: 'jane@' },
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges();
			jest.advanceTimersByTime( 1500 );

			getValidationErrorMock.mockReturnValue( undefined );
			getCustomerDataMock.mockReturnValue( {
				billingAddress: {
					...initialBillingAddress,
					email: 'jane.doe@mail.com',
				},
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( true );

			jest.advanceTimersByTime( 1500 );

			expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Does not queue an update while a waiting rate field is still blocked by an invalid field', () => {
			invalidFields( 'shipping_postcode' );
			const shippingAddress = {
				...initialShippingAddress,
				postcode: 'INVALID',
			};
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges();
			jest.advanceTimersByTime( 1500 );

			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: {
					...shippingAddress,
					address_1: '456 Side St',
				},
			} );
			pushChanges();

			// Disabling Place order here would swallow the click that shows the postcode error.
			expect( isShippingRatesUpdateQueued() ).toBe( false );
		} );

		it( 'Does not queue an update again for rate fields that are already being sent', async () => {
			let resolvePush: () => void = () => undefined;
			updateCustomerDataMock.mockReturnValueOnce(
				new Promise< void >( ( resolve ) => {
					resolvePush = resolve;
				} )
			);
			const shippingAddress = {
				...initialShippingAddress,
				postcode: '10002',
			};
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges( false );

			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: {
					...shippingAddress,
					address_1: '456 Side St',
				},
			} );
			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( false );

			resolvePush();
			await Promise.resolve();
			jest.advanceTimersByTime( 1500 );
		} );

		it( 'Does not queue an update when the latest change blocks a waiting rate field', async () => {
			updateCustomerDataMock.mockRejectedValueOnce( 'error' );
			const shippingAddress = {
				...initialShippingAddress,
				postcode: '10002',
			};
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress },
				shippingAddress: { ...shippingAddress },
			} );
			// The request fails, so the postcode stays waiting.
			pushChanges( false );
			await Promise.resolve();
			await Promise.resolve();

			invalidFields( 'billing_email' );
			getCustomerDataMock.mockReturnValue( {
				billingAddress: { ...initialBillingAddress, email: 'jane@' },
				shippingAddress: { ...shippingAddress },
			} );
			pushChanges();

			expect( isShippingRatesUpdateQueued() ).toBe( false );

			jest.advanceTimersByTime( 1500 );
			expect( updateCustomerDataMock ).toHaveBeenCalledTimes( 1 );
			getValidationErrorMock.mockReturnValue( undefined );
		} );
	} );
} );
