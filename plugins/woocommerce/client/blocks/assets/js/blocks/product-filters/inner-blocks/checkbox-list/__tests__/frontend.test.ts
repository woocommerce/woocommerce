/**
 * Internal dependencies
 */
import type { CheckboxListStore } from '../frontend';

const mockGetContext = jest.fn();
const mockParentToggle = jest.fn();

let mockRegisteredStore: CheckboxListStore | null = null;

const mockParentStore = {
	state: {
		selectableItems: [
			{
				id: 'attribute-blue',
				label: 'Blue',
				value: 'blue',
				selected: false,
				count: 4,
			},
			{
				id: 'attribute-red',
				label: 'Red',
				value: 'red',
				selected: true,
				count: 7,
			},
		],
	},
	actions: {
		toggle: mockParentToggle,
	},
};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		getContext: mockGetContext,
		store: jest.fn( ( _name, definition ) => {
			if ( definition ) {
				mockRegisteredStore = definition;
				return mockRegisteredStore;
			}
			return mockParentStore;
		} ),
	} ),
	{ virtual: true }
);

describe( 'product filter checkbox list interactivity store', () => {
	beforeEach( () => {
		jest.resetModules();
		mockGetContext.mockReset();
		mockParentToggle.mockReset();
		mockRegisteredStore = null;

		jest.isolateModules( () => {
			require( '../frontend' );
		} );
	} );

	it( 'mirrors parent selectable items with child-owned index metadata', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
		} );

		expect( mockRegisteredStore.state.items ).toEqual( [
			{
				id: 'attribute-blue',
				label: 'Blue',
				value: 'blue',
				selected: false,
				count: 4,
				index: 0,
				hidden: false,
			},
			{
				id: 'attribute-red',
				label: 'Red',
				value: 'red',
				selected: true,
				count: 7,
				index: 1,
				hidden: false,
			},
		] );
	} );

	it( 'uses the default display limit when context limit is invalid', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
			displayLimit: -1,
			isExpanded: false,
		} );

		expect( mockRegisteredStore.state.items[ 0 ].hidden ).toBe( false );
	} );

	it( 'forwards toggle to parent store with current item', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		const item = {
			id: 'attribute-blue',
			label: 'Blue',
			value: 'blue',
			selected: false,
			index: 0,
		};

		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
			item,
		} );

		mockRegisteredStore.actions.toggle();

		expect( mockParentToggle ).toHaveBeenCalledWith( item );
	} );

	it( 'unselects the selected option when the shopper selects All', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
		} );

		expect( mockRegisteredStore.state.hasNoSelection ).toBe( false );

		mockRegisteredStore.actions.clearSelection();

		expect( mockParentToggle ).toHaveBeenCalledTimes( 1 );
		expect( mockParentToggle ).toHaveBeenCalledWith(
			expect.objectContaining( { value: 'red' } )
		);
	} );

	it( "uses the parent's selected items, even a value with no option", () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		const green = {
			id: 'attribute-green',
			label: 'Green',
			value: 'green',
			selected: true,
		};
		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
		} );
		Object.assign( mockParentStore.state, { selectedItems: [ green ] } );

		try {
			expect( mockRegisteredStore.state.hasNoSelection ).toBe( false );

			mockRegisteredStore.actions.clearSelection();

			expect( mockParentToggle ).toHaveBeenCalledTimes( 1 );
			expect( mockParentToggle ).toHaveBeenCalledWith( green );
		} finally {
			Reflect.deleteProperty( mockParentStore.state, 'selectedItems' );
		}
	} );

	it( 'returns empty items when parent store data is missing', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		mockGetContext.mockReturnValue( {} );

		expect( mockRegisteredStore.state.items ).toEqual( [] );
	} );

	it( 'does not forward toggle without current item', () => {
		if ( ! mockRegisteredStore ) {
			throw new Error( 'Checkbox list store was not registered.' );
		}

		mockGetContext.mockReturnValue( {
			storeNamespace: 'woocommerce/product-filters',
		} );

		mockRegisteredStore.actions.toggle();

		expect( mockParentToggle ).not.toHaveBeenCalled();
	} );
} );
