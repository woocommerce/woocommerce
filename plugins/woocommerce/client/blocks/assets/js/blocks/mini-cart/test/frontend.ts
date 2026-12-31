const mockStates: Record< string, Record< string, unknown > > = {};

const mockGetConfig = jest.fn();

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getConfig: mockGetConfig,
		// Each namespace gets one state object, and every `store()` call for it
		// merges its `state` descriptors onto that object, so getters stay lazy
		// the way the Interactivity API keeps them.
		store: ( namespace: string, definition?: { state?: object } ) => {
			mockStates[ namespace ] ??= {};
			if ( definition?.state ) {
				Object.defineProperties(
					mockStates[ namespace ],
					Object.getOwnPropertyDescriptors( definition.state )
				);
			}
			return { state: mockStates[ namespace ] };
		},
		withSyncEvent: ( callback: unknown ) => callback,
	} ),
	{ virtual: true }
);

// Imported for their side effects only; their own store registrations are not
// part of what this suite exercises.
jest.mock( '@woocommerce/stores/woocommerce', () => ( {} ) );
jest.mock( '@woocommerce/stores/store-notices', () => ( {} ) );

const ITEMS_IN_CART_TEXT_TEMPLATE = '%d items in your cart';

const serverCart = () => ( {
	items: [ { quantity: 1 }, { quantity: 2 } ],
	// Deliberately different from the sum of the quantities above: this is what
	// a `woocommerce_cart_contents_count` filter on the server produces.
	items_count: 999,
	totals: {
		total_items: '1000',
		total_items_tax: '0',
	},
} );

const loadFrontend = ( nonOptimisticProperties: string[] ) => {
	// The `woocommerce` store is server-hydrated before the Mini Cart module
	// runs, so seed it first.
	mockStates.woocommerce = { cart: serverCart() };

	mockGetConfig.mockImplementation( ( namespace: string ) => {
		switch ( namespace ) {
			case 'woocommerce':
				return { nonOptimisticProperties };
			case 'woocommerce/mini-cart-title-items-counter-block':
				return {
					itemsInCartTextTemplate: ITEMS_IN_CART_TEXT_TEMPLATE,
				};
			default:
				return {};
		}
	} );

	jest.requireActual( '../frontend' );

	return {
		miniCart: mockStates[ 'woocommerce/mini-cart' ],
		titleCounter:
			mockStates[ 'woocommerce/mini-cart-title-items-counter-block' ],
	};
};

describe( 'Mini Cart title item count', () => {
	beforeEach( () => {
		jest.resetModules();
		Object.keys( mockStates ).forEach( ( namespace ) => {
			delete mockStates[ namespace ];
		} );
	} );

	it( 'uses the server item count when cart.items_count is non-optimistic', () => {
		const { miniCart, titleCounter } = loadFrontend( [
			'cart.items_count',
		] );

		expect( miniCart.totalItemsInCart ).toBe( 999 );
		expect( titleCounter.itemsInCartText ).toBe( '999 items in your cart' );
	} );

	it( 'ignores cart.items_count and sums the cart item quantities when the property is optimistic', () => {
		const { miniCart, titleCounter } = loadFrontend( [] );

		expect( miniCart.totalItemsInCart ).toBe( 3 );
		expect( titleCounter.itemsInCartText ).toBe( '3 items in your cart' );
	} );

	it( 'sums the cart item quantities when only unrelated properties are non-optimistic', () => {
		const { miniCart, titleCounter } = loadFrontend( [
			'cart.totals.total_items',
		] );

		expect( miniCart.totalItemsInCart ).toBe( 3 );
		expect( titleCounter.itemsInCartText ).toBe( '3 items in your cart' );
	} );
} );
