type MockNamespaceStore = {
	state: Record< string, unknown >;
	actions: Record< string, unknown >;
	callbacks: Record< string, () => void >;
};

type MockCartLine = {
	id: number;
	name?: string;
	variation?: Record< string, string >[];
	item_data?: Record< string, string >[];
};

let mockStores: Record< string, MockNamespaceStore >;
let mockCartItems: MockCartLine[];
let mockWooContext: { cartItem: { id: number } };
let mockContext: Record< string, unknown >;
let mockRef: HTMLElement;

const mockStore = jest.fn( ( namespace: string, definition ) => {
	mockStores[ namespace ] ??= { state: {}, actions: {}, callbacks: {} };
	const namespaceStore = mockStores[ namespace ];
	if ( definition?.state ) {
		Object.defineProperties(
			namespaceStore.state,
			Object.getOwnPropertyDescriptors( definition.state )
		);
	}
	Object.assign( namespaceStore.actions, definition?.actions );
	Object.assign( namespaceStore.callbacks, definition?.callbacks );
	return namespaceStore;
} );

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: mockStore,
		getContext: jest.fn( ( namespace?: string ) =>
			namespace === 'woocommerce' ? mockWooContext : mockContext
		),
		getConfig: jest.fn( () => ( {
			removeFromCartLabel: 'Remove %s from cart',
		} ) ),
		getElement: jest.fn( () => ( { ref: mockRef } ) ),
		useLayoutEffect: jest.fn(),
		useRef: jest.fn( () => ( { current: null } ) ),
		withSyncEvent: ( action: unknown ) => action,
	} ),
	{ virtual: true }
);

jest.mock( '@woocommerce/stores/woocommerce', () => ( {} ) );
jest.mock( '@woocommerce/stores/store-notices', () => ( {} ) );
jest.mock( '@woocommerce/price-format/utils/currency', () => ( {
	formatPriceWithCurrency: jest.fn(),
	normalizeCurrencyResponse: jest.fn(),
} ) );
jest.mock( '../../../base/stores/woocommerce/cart/legacy-events', () => ( {
	translateJQueryEventToNative: jest.fn(),
} ) );

const callbacks = () =>
	mockStores[ 'woocommerce/mini-cart-products-table-block' ].callbacks;

describe( 'Mini-Cart product details callbacks', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockCartItems = [];
		mockStores = {
			woocommerce: {
				state: {
					cart: { items: mockCartItems, totals: {} },
					findItemInCart: ( { id }: { id: number } ) =>
						mockCartItems.find( ( item ) => item.id === id ),
				},
				actions: {},
				callbacks: {},
			},
		};
		mockWooContext = { cartItem: { id: 10 } };
		mockContext = {};
		mockRef = document.createElement( 'span' );

		jest.isolateModules( () => {
			jest.requireActual( '../frontend' );
		} );
	} );

	it( 'renders item data values as HTML', () => {
		mockCartItems.push( {
			id: 10,
			item_data: [
				{
					key: 'Engraving',
					value: 'Best Wishes',
					display: '<em>Best Wishes</em>',
				},
			],
		} );
		mockContext = { dataProperty: 'item_data' };

		callbacks().itemDataValueInnerHTML();

		expect( mockRef.querySelector( 'em' )?.textContent ).toBe(
			'Best Wishes'
		);
	} );

	it( 'renders the item data entry of the current iteration as HTML', () => {
		const second = {
			key: 'Engraving',
			value: 'Best Wishes',
			display: '<em>Best Wishes</em>',
		};
		mockCartItems.push( {
			id: 10,
			item_data: [
				{ key: 'Gift Message', value: 'Happy Birthday!' },
				second,
			],
		} );
		mockContext = { dataProperty: 'item_data', itemData: second };

		callbacks().itemDataNameInnerHTML();
		expect( mockRef.innerHTML ).toBe( 'Engraving:' );

		callbacks().itemDataValueInnerHTML();
		expect( mockRef.querySelector( 'em' )?.textContent ).toBe(
			'Best Wishes'
		);
	} );

	it( 'resolves variation entries for the text bindings', () => {
		mockCartItems.push( {
			id: 10,
			variation: [
				{
					attribute: 'Color',
					value: 'Blue',
					raw_attribute: 'attribute_color',
				},
			],
		} );
		mockContext = {
			dataProperty: 'variation',
			itemData: mockCartItems[ 0 ].variation?.[ 0 ],
		};

		const { cartItemDataAttr } = mockStores[
			'woocommerce/mini-cart-products-table-block'
		].state as { cartItemDataAttr: { name: string; value: string } };

		expect( cartItemDataAttr ).toMatchObject( {
			name: 'Color:',
			value: 'Blue',
		} );
	} );

	it.each( [ 'itemDataNameInnerHTML', 'itemDataValueInnerHTML' ] )(
		'%s does nothing outside of a product details list',
		( callback ) => {
			mockWooContext = undefined as unknown as typeof mockWooContext;
			mockContext = {};

			expect( () => callbacks()[ callback ]() ).not.toThrow();
			expect( mockRef.innerHTML ).toBe( '' );
		}
	);

	it.each( [
		[
			'itemDataNameInnerHTML',
			{ attribute: '<em>Color</em>', value: 'Blue' },
		],
		[
			'itemDataValueInnerHTML',
			{ attribute: 'Color', value: '<em>Blue</em>' },
		],
	] )(
		'%s does not render variation entries as HTML',
		( callback, entry ) => {
			mockCartItems.push( { id: 10, variation: [ entry ] } );

			// Outside of a wp-each iteration, and inside one.
			mockContext = { dataProperty: 'variation' };
			callbacks()[ callback ]();
			expect( mockRef.querySelector( 'em' ) ).toBeNull();

			mockContext = {
				dataProperty: 'variation',
				itemData: mockCartItems[ 0 ].variation?.[ 0 ],
			};
			callbacks()[ callback ]();
			expect( mockRef.querySelector( 'em' ) ).toBeNull();
		}
	);

	describe( 'product name', () => {
		const originalWc = window.wc;

		const renderName = () => {
			callbacks().itemNameInnerHTML();
			return mockRef;
		};

		const tableState = () =>
			mockStores[ 'woocommerce/mini-cart-products-table-block' ].state;

		afterEach( () => {
			window.wc = originalWc;
		} );

		it( 'renders HTML in the product name', () => {
			mockCartItems.push( {
				id: 10,
				name: 'Product with a <strong>strong</strong> title',
			} );

			expect( renderName().querySelector( 'strong' )?.textContent ).toBe(
				'strong'
			);
			expect( mockRef.textContent ).toBe( 'Product with a strong title' );
		} );

		it( 'leaves the tags out of the text used in labels and image alt text', () => {
			mockCartItems.push( {
				id: 10,
				name: 'Salt &#038; <strong>Pepper</strong>',
			} );

			expect( tableState().cartItemName ).toBe( 'Salt & Pepper' );
			expect( tableState().removeFromCartLabel ).toBe(
				'Remove Salt & Pepper from cart'
			);
		} );

		it( 'keeps entity-encoded tags as text', () => {
			mockCartItems.push( {
				id: 10,
				name: 'The &lt;strong&gt; tag',
			} );

			expect( renderName().childElementCount ).toBe( 0 );
			expect( mockRef.textContent ).toBe( 'The <strong> tag' );
			expect( tableState().cartItemName ).toBe( 'The <strong> tag' );
		} );

		it( 'renders the name returned by the itemName filter', () => {
			window.wc = {
				...originalWc,
				blocksCheckout: {
					applyCheckoutFilter: ( {
						filterName,
						defaultValue,
					}: {
						filterName: string;
						defaultValue: string;
					} ) =>
						filterName === 'itemName'
							? `${ defaultValue } <em>(gift)</em>`
							: defaultValue,
				},
			} as typeof window.wc;
			mockCartItems.push( { id: 10, name: 'Polo' } );

			expect( renderName().innerHTML ).toBe( 'Polo <em>(gift)</em>' );
			expect( tableState().cartItemName ).toBe( 'Polo (gift)' );
		} );

		it( 'renders nothing when the cart item is gone', () => {
			expect( renderName().innerHTML ).toBe( '' );
			expect( tableState().cartItemName ).toBe( '' );
		} );
	} );
} );
