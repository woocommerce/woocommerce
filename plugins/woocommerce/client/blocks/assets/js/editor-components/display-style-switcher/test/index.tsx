/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { DisplayStyleSwitcher, resetDisplayStyleBlock } from '../index';

type MockBlock = {
	clientId: string;
	name: string;
	attributes?: Record< string, unknown >;
	innerBlocks: MockBlock[];
};

type MockBlockType = {
	name: string;
	title: string;
	ancestor?: string[];
	usesContext?: string[];
	supports?: Record< string, unknown >;
};

let mockBlockTypes: MockBlockType[] = [];
let mockParentBlock: MockBlock | null = null;

const mockCreateBlock = jest.fn(
	( name: string, attributes: Record< string, unknown > = {} ) => ( {
		name,
		attributes,
	} )
);
const mockInsertBlock = jest.fn();
const mockReplaceBlock = jest.fn();

jest.mock( '@wordpress/blocks', () => ( {
	createBlock: ( name: string, attributes?: Record< string, unknown > ) =>
		mockCreateBlock( name, attributes ),
	getBlockTypes: () => mockBlockTypes,
	getBlockType: ( name: string ) =>
		mockBlockTypes.find( ( blockType ) => blockType.name === name ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	select: () => ( {
		getBlock: () => mockParentBlock,
	} ),
	useSelect: (
		mapSelect: (
			select: () => { getBlock: () => MockBlock | null }
		) => unknown
	) => mapSelect( () => ( { getBlock: () => mockParentBlock } ) ),
	useDispatch: () => ( {
		insertBlock: mockInsertBlock,
		replaceBlock: mockReplaceBlock,
	} ),
	dispatch: () => ( {
		insertBlock: mockInsertBlock,
		replaceBlock: mockReplaceBlock,
	} ),
} ) );

jest.mock( '@wordpress/components', () => {
	const element = jest.requireActual( '@wordpress/element' );
	return {
		__experimentalToggleGroupControl: ( {
			children,
			value: currentValue,
			onChange,
		}: {
			children: JSX.Element[];
			value?: string;
			onChange: ( value: string ) => void;
		} ) =>
			element.createElement(
				'div',
				{},
				element.Children.map( children, ( child: JSX.Element ) =>
					element.cloneElement( child, {
						onSelect: onChange,
						isPressed: child.props.value === currentValue,
					} )
				)
			),
		__experimentalToggleGroupControlOption: ( {
			label,
			value,
			onSelect,
			isPressed,
		}: {
			label: string;
			value: string;
			onSelect: ( value: string ) => void;
			isPressed: boolean;
		} ) =>
			element.createElement(
				'button',
				{
					type: 'button',
					'aria-pressed': isPressed,
					onClick: () => onSelect( value ),
				},
				label
			),
	};
} );

const makeBlockType = ( overrides: Partial< MockBlockType > ) => ( {
	name: 'woocommerce/product-filter-chips',
	title: 'Chips',
	ancestor: [ 'woocommerce/product-filter-attribute' ],
	usesContext: [ 'woocommerce/selectableItems' ],
	supports: {
		woocommerce: {
			innerBlockDisplayStyle: true,
		},
	},
	...overrides,
} );

describe( 'DisplayStyleSwitcher', () => {
	beforeEach( () => {
		mockBlockTypes = [];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			innerBlocks: [],
		};
		mockCreateBlock.mockClear();
		mockInsertBlock.mockClear();
		mockReplaceBlock.mockClear();
	} );

	it( 'lists the styles for each context key, in the order of the keys', () => {
		const parent = 'woocommerce/product-filter-price';
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: parent,
			innerBlocks: [],
		};
		mockBlockTypes = [
			makeBlockType( {
				name: 'test/list',
				title: 'List',
				ancestor: [ parent ],
				usesContext: [ 'woocommerce/selectableItems' ],
			} ),
			makeBlockType( {
				name: 'test/slider',
				title: 'Slider',
				ancestor: [ parent ],
				usesContext: [ 'woocommerce/rangeInput' ],
			} ),
			makeBlockType( {
				name: 'test/chips',
				title: 'Chips',
				ancestor: [ parent ],
				usesContext: [ 'woocommerce/removableItems' ],
			} ),
		];

		render(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				contextKey={ [
					'woocommerce/rangeInput',
					'woocommerce/selectableItems',
				] }
				onChange={ jest.fn() }
			/>
		);

		// Slider comes first because its key comes first. Chips uses neither key.
		expect(
			screen
				.getAllByRole( 'button' )
				.map( ( button ) => button.textContent )
		).toEqual( [ 'Slider', 'List' ] );
	} );

	it( 'selects the style block the parent holds, even inside a Group', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-checkbox-list',
				title: 'List',
			} ),
			makeBlockType( {
				name: 'woocommerce/dropdown',
				title: 'Dropdown',
			} ),
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			// The saved attribute says List, but the block holds a Dropdown.
			attributes: {
				displayStyle: 'woocommerce/product-filter-checkbox-list',
			},
			innerBlocks: [
				{
					clientId: 'group-client-id',
					name: 'core/group',
					innerBlocks: [
						{
							clientId: 'dropdown-client-id',
							name: 'woocommerce/dropdown',
							innerBlocks: [],
						},
					],
				},
			],
		};

		render( <DisplayStyleSwitcher clientId="parent-client-id" /> );

		expect(
			screen.getByRole( 'button', { name: 'Dropdown' } )
		).toHaveAttribute( 'aria-pressed', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'List' } )
		).toHaveAttribute( 'aria-pressed', 'false' );
	} );

	it( 'ignores style blocks that belong to a filter nested inside', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-checkbox-list',
				title: 'List',
			} ),
			makeBlockType( {
				name: 'woocommerce/dropdown',
				title: 'Dropdown',
			} ),
			{
				name: 'woocommerce/product-filter-taxonomy',
				title: 'Category Filter',
				usesContext: [ 'filterParams' ],
			},
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			innerBlocks: [
				{
					clientId: 'nested-filter-client-id',
					name: 'woocommerce/product-filter-taxonomy',
					innerBlocks: [
						{
							clientId: 'dropdown-client-id',
							name: 'woocommerce/dropdown',
							innerBlocks: [],
						},
					],
				},
			],
		};

		render( <DisplayStyleSwitcher clientId="parent-client-id" /> );

		expect(
			screen.getByRole( 'button', { name: 'Dropdown' } )
		).toHaveAttribute( 'aria-pressed', 'false' );
		expect(
			screen.getByRole( 'button', { name: 'List' } )
		).toHaveAttribute( 'aria-pressed', 'false' );
	} );

	it( 'includes only blocks with display style support, matching ancestor, and matching context', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-chips',
				title: 'Chips',
			} ),
			makeBlockType( {
				name: 'woocommerce/no-support',
				title: 'No support',
				supports: {},
			} ),
			makeBlockType( {
				name: 'woocommerce/wrong-ancestor',
				title: 'Wrong ancestor',
				ancestor: [ 'woocommerce/other-parent' ],
			} ),
			makeBlockType( {
				name: 'woocommerce/wrong-context',
				title: 'Wrong context',
				usesContext: [ 'woocommerce/removableItems' ],
			} ),
		];

		render(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getByRole( 'button', { name: 'Chips' } ) ).toBeVisible();
		expect(
			screen.queryByRole( 'button', { name: 'No support' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Wrong ancestor' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Wrong context' } )
		).not.toBeInTheDocument();
	} );

	it( 'replaces the actual display style block when the attribute is stale', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-chips',
				title: 'Chips',
			} ),
			makeBlockType( {
				name: 'woocommerce/product-filter-checkbox-list',
				title: 'List',
			} ),
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			innerBlocks: [
				{
					clientId: 'chips-client-id',
					name: 'woocommerce/product-filter-chips',
					attributes: { chipText: 'blue' },
					innerBlocks: [],
				},
			],
		};

		render(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				onChange={ jest.fn() }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'List' } ) );

		expect( mockReplaceBlock ).toHaveBeenCalledWith( 'chips-client-id', {
			name: 'woocommerce/product-filter-checkbox-list',
			attributes: {},
		} );
		expect( mockInsertBlock ).not.toHaveBeenCalled();
	} );

	it( 'restores attributes using the actual display style block name', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-chips',
				title: 'Chips',
			} ),
			makeBlockType( {
				name: 'woocommerce/product-filter-checkbox-list',
				title: 'List',
			} ),
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			innerBlocks: [
				{
					clientId: 'style-client-id',
					name: 'woocommerce/product-filter-chips',
					attributes: { chipText: 'blue' },
					innerBlocks: [],
				},
			],
		};

		const { rerender } = render(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				onChange={ jest.fn() }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'List' } ) );

		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/product-filter-attribute',
			innerBlocks: [
				{
					clientId: 'style-client-id',
					name: 'woocommerce/product-filter-checkbox-list',
					attributes: {},
					innerBlocks: [],
				},
			],
		};
		mockCreateBlock.mockClear();
		mockReplaceBlock.mockClear();

		rerender(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				onChange={ jest.fn() }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Chips' } ) );

		expect( mockCreateBlock ).toHaveBeenCalledWith(
			'woocommerce/product-filter-chips',
			{ chipText: 'blue' }
		);
	} );

	it( 'uses fallback placement when no display style block exists', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-chips',
				title: 'Chips',
				ancestor: [
					'woocommerce/add-to-cart-with-options-variation-selector-attribute',
				],
			} ),
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/add-to-cart-with-options-variation-selector-attribute',
			innerBlocks: [
				{
					clientId: 'group-client-id',
					name: 'core/group',
					innerBlocks: [],
				},
			],
		};

		render(
			<DisplayStyleSwitcher
				clientId="parent-client-id"
				getFallbackDisplayStyleInsertionPoint={ () => ( {
					rootClientId: 'group-client-id',
					index: 0,
				} ) }
				onChange={ jest.fn() }
			/>
		);

		fireEvent.click( screen.getByRole( 'button', { name: 'Chips' } ) );

		expect( mockInsertBlock ).toHaveBeenCalledWith(
			{
				name: 'woocommerce/product-filter-chips',
				attributes: {},
			},
			0,
			'group-client-id',
			false
		);
	} );

	it( 'uses fallback placement when resetting without a display style block', () => {
		mockBlockTypes = [
			makeBlockType( {
				name: 'woocommerce/product-filter-chips',
				title: 'Chips',
				ancestor: [
					'woocommerce/add-to-cart-with-options-variation-selector-attribute',
				],
			} ),
		];
		mockParentBlock = {
			clientId: 'parent-client-id',
			name: 'woocommerce/add-to-cart-with-options-variation-selector-attribute',
			innerBlocks: [],
		};

		resetDisplayStyleBlock(
			'parent-client-id',
			'woocommerce/product-filter-chips',
			() => ( {
				rootClientId: 'group-client-id',
				index: 0,
			} )
		);

		expect( mockInsertBlock ).toHaveBeenCalledWith(
			{
				name: 'woocommerce/product-filter-chips',
				attributes: {},
			},
			0,
			'group-client-id',
			false
		);
	} );
} );
