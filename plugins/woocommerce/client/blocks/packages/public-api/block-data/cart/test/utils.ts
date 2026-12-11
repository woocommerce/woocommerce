/**
 * Internal dependencies
 */
import { getIsCustomerDataDirty, setIsCustomerDataDirty } from '../utils';

const DIRTY_FLAG_KEY = 'WOOCOMMERCE_CHECKOUT_IS_CUSTOMER_DATA_DIRTY';

describe( 'setIsCustomerDataDirty', () => {
	beforeEach( () => {
		window.localStorage.clear();
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		// Clears a value kept in memory after a failed write.
		setIsCustomerDataDirty( false );
	} );

	it( 'writes the flag right away', () => {
		setIsCustomerDataDirty( true );
		expect( window.localStorage.getItem( DIRTY_FLAG_KEY ) ).toBe( 'true' );

		setIsCustomerDataDirty( false );
		expect( window.localStorage.getItem( DIRTY_FLAG_KEY ) ).toBe( 'false' );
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

	it( 'keeps the value for getIsCustomerDataDirty when localStorage rejects the write', () => {
		jest.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new DOMException( 'Quota exceeded', 'QuotaExceededError' );
		} );

		expect( () => setIsCustomerDataDirty( true ) ).not.toThrow();
		expect( getIsCustomerDataDirty() ).toBe( true );

		setIsCustomerDataDirty( false );
		expect( getIsCustomerDataDirty() ).toBe( false );
	} );

	it( 'keeps the value for getIsCustomerDataDirty when localStorage cannot be read', () => {
		jest.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new DOMException( 'Access denied', 'SecurityError' );
		} );

		expect( () => setIsCustomerDataDirty( true ) ).not.toThrow();
		expect( getIsCustomerDataDirty() ).toBe( true );
	} );
} );
