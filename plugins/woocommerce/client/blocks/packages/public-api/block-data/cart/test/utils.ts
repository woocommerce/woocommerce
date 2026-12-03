/**
 * Internal dependencies
 */
import { setIsCustomerDataDirty } from '../utils';

const DIRTY_FLAG_KEY = 'WOOCOMMERCE_CHECKOUT_IS_CUSTOMER_DATA_DIRTY';

describe( 'setIsCustomerDataDirty', () => {
	beforeEach( () => {
		window.localStorage.clear();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'writes the flag right away', () => {
		setIsCustomerDataDirty( true );
		expect( window.localStorage.getItem( DIRTY_FLAG_KEY ) ).toBe( 'true' );

		setIsCustomerDataDirty( false );
		expect( window.localStorage.getItem( DIRTY_FLAG_KEY ) ).toBe(
			'false'
		);
	} );

	it( 'writes to localStorage only when the value changes', () => {
		const setItem = jest.spyOn( Storage.prototype, 'setItem' );

		setIsCustomerDataDirty( true );
		setIsCustomerDataDirty( true );
		setIsCustomerDataDirty( true );

		expect( setItem ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'writes again when the stored value was changed elsewhere', () => {
		setIsCustomerDataDirty( true );
		// For example a save in another tab, or the checkout removing the flag after placing the order.
		window.localStorage.setItem( DIRTY_FLAG_KEY, 'false' );

		setIsCustomerDataDirty( true );

		expect( window.localStorage.getItem( DIRTY_FLAG_KEY ) ).toBe( 'true' );
	} );
} );
