/**
 * External dependencies
 */
import { useCollectionData } from '@woocommerce/base-context/hooks';
import { BlockAttributes } from '@wordpress/blocks';
import '@testing-library/jest-dom';
import { act, fireEvent, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	initializeEditor,
	selectBlock,
} from '../../../../../../../tests/integration/helpers/integration-test-editor';
import '../';
import '../../checkbox-list';
import '../../chips';
import '../../status-filter';
import '../../../../dropdown';

// Mock getSetting to return the taxonomy data we need
jest.mock( '@woocommerce/settings', () => {
	const originalModule = jest.requireActual( '@woocommerce/settings' );
	return {
		...originalModule,
		getSetting: jest.fn( ( key, defaultValue ) => {
			if ( key === 'filterableProductTaxonomies' ) {
				return [
					{
						name: 'product_cat',
						label: 'Category',
					},
					{
						name: 'product_tag',
						label: 'Tag',
					},
				];
			}
			if ( key === 'sortableTaxonomies' ) {
				// Only product_cat supports custom ordering by default
				return [ 'product_cat' ];
			}
			// Use the original getSetting for other keys
			return originalModule.getSetting( key, defaultValue );
		} ),
		getSettingWithCoercion: jest.fn(
			( key: string, defaultValue: unknown ) => {
				return defaultValue;
			}
		),
	};
} );

// Mock WooCommerce schema selectors to prevent namespace errors
jest.mock( '@woocommerce/block-data/schema/selectors', () => ( {
	getRoute: jest.fn( () => null ),
	getRoutes: jest.fn( () => ( {
		'/wc/store/v1': {},
	} ) ),
} ) );

// Mock usePreviewMode to true so preview data is loaded in test environment
jest.mock( '@woocommerce/base-hooks', () => ( {
	...jest.requireActual( '@woocommerce/base-hooks' ),
	usePreviewMode: jest.fn( () => true ),
} ) );

jest.mock( '@woocommerce/base-context/hooks', () => {
	const originalModule = jest.requireActual(
		'@woocommerce/base-context/hooks'
	);
	return {
		...originalModule,
		useCollectionData: jest.fn( originalModule.useCollectionData ),
	};
} );

async function setup( attributes: BlockAttributes ) {
	const testBlock = [
		{
			name: 'woocommerce/product-filter-taxonomy',
			attributes: {
				...attributes,
			},
		},
	];
	return initializeEditor( testBlock );
}

/**
 * Helper function to enable a control via the dropdown menu
 */
function enableControl( controlName: string ) {
	const optionsButton = screen.getByRole( 'button', {
		name: /Display Settings options/i,
	} );
	fireEvent.click( optionsButton );

	const controlToggle = screen.getByRole( 'menuitemcheckbox', {
		name: new RegExp( controlName, 'i' ),
	} );
	fireEvent.click( controlToggle );

	fireEvent.click( optionsButton ); // Close menu
}

describe( 'Taxonomy Filter block', () => {
	describe( 'Initial display', () => {
		test( 'should show notice when no taxonomy is selected', async () => {
			await setup( { taxonomy: '' } );
			await selectBlock( /Block: Taxonomy Filter/i );

			const block = within(
				screen.getByLabelText( /Block: Taxonomy Filter/i )
			);

			expect(
				block.getByText(
					/Please select a taxonomy to use this filter!/i
				)
			).toBeInTheDocument();

			// wp-6.8: upstream @wordpress/* deprecation warnings that we cannot
			// opt out of without changing the visual output.
			expect( console ).toHaveWarned();
		} );

		test( 'should display taxonomy filter when taxonomy is selected', async () => {
			jest.mocked( useCollectionData ).mockClear();
			await setup( { taxonomy: 'product_cat' } );
			await selectBlock( /Block: Category Filter/i );

			const blockElement = screen.getByLabelText(
				/Block: Category Filter/i
			);
			const block = within( blockElement );

			// Should display the taxonomy label as heading
			expect( block.getByText( /Category/i ) ).toBeInTheDocument();
			expect( block.getByText( 'Sample Item 1' ) ).toBeInTheDocument();
			expect(
				blockElement.querySelector(
					'.wc-block-product-filter-checkbox-list'
				)
			).not.toHaveClass( 'is-loading' );
			expect( useCollectionData ).toHaveBeenCalledWith(
				expect.objectContaining( {
					queryTaxonomy: undefined,
				} )
			);
		} );
	} );

	describe( 'Inspector controls', () => {
		beforeEach( async () => {
			await setup( { taxonomy: 'product_cat' } );
			await selectBlock( /Block: Category Filter/i );
		} );

		test( 'should show product counts toggle', () => {
			const productCountsToggle = screen.getByRole( 'checkbox', {
				name: /Product counts/i,
			} );

			expect( productCountsToggle ).toBeInTheDocument();
			expect( productCountsToggle ).not.toBeChecked();
		} );

		test( 'should allow toggling product counts', async () => {
			await selectBlock( /Block: Category Filter/i );

			const block = within(
				screen.getByLabelText( /Block: Category Filter/i )
			);

			// expect the list doesn't have count indicators initially
			expect( block.queryAllByText( /\(\d+\)/ ) ).toHaveLength( 0 );

			const productCountsToggle = screen.getByRole( 'checkbox', {
				name: /Product counts/i,
			} );

			await act( async () => {
				fireEvent.click( productCountsToggle );
			} );

			expect( productCountsToggle ).toBeChecked();

			// expect the list has count indicators after toggling
			expect( block.queryAllByText( /\(\d+\)/ ).length ).toBeGreaterThan(
				0
			);
		} );
	} );

	describe( 'Advanced controls', () => {
		beforeEach( async () => {
			await setup( { taxonomy: 'product_cat' } );
			await selectBlock( /Block: Category Filter/i );
		} );

		test( 'should show sort order control when enabled', () => {
			enableControl( 'Sort Order' );

			const sortOrderSelect = screen.getByRole( 'combobox', {
				name: /Sort Order/i,
			} );

			expect( sortOrderSelect ).toBeInTheDocument();
			expect( sortOrderSelect ).toHaveValue( 'count-desc' );

			// wp-6.8: upstream @wordpress/* deprecation warnings that we cannot
			// opt out of without changing the visual output.
			expect( console ).toHaveWarned();
		} );

		test( 'should allow changing sort order when enabled', () => {
			enableControl( 'Sort Order' );

			const sortOrderSelect = screen.getByRole( 'combobox', {
				name: /Sort Order/i,
			} );

			fireEvent.change( sortOrderSelect, {
				target: { value: 'name-asc' },
			} );

			expect( sortOrderSelect ).toHaveValue( 'name-asc' );
		} );

		test( 'should show hide empty items toggle when enabled', () => {
			enableControl( 'Hide items with no products' );

			const hideEmptyToggle = screen.getByRole( 'checkbox', {
				name: /Hide items with no products/i,
			} );

			expect( hideEmptyToggle ).toBeInTheDocument();
			expect( hideEmptyToggle ).toBeChecked(); // Default is true
		} );

		test( 'should allow toggling hide empty items when enabled', () => {
			enableControl( 'Hide items with no products' );

			const hideEmptyToggle = screen.getByRole( 'checkbox', {
				name: /Hide items with no products/i,
			} );

			fireEvent.click( hideEmptyToggle );

			expect( hideEmptyToggle ).not.toBeChecked();
		} );
	} );

	describe( 'Attribute combinations', () => {
		test( 'should handle all attributes set correctly', async () => {
			await setup( {
				taxonomy: 'product_cat',
				showCounts: true,
				displayStyle: 'woocommerce/product-filter-chips',
				sortOrder: 'name-asc',
				hideEmpty: false,
			} );
			await selectBlock( /Block: Category Filter/i );

			const block = within(
				screen.getByLabelText( /Block: Category Filter/i )
			);

			// Should display the heading
			expect( block.getByText( /Category/i ) ).toBeInTheDocument();

			// Check that all controls reflect the set attributes
			expect(
				screen.getByRole( 'checkbox', { name: /Product counts/i } )
			).toBeChecked();

			// Since we set attributes, these controls should already be visible
			expect(
				screen.getByRole( 'combobox', { name: /Sort Order/i } )
			).toHaveValue( 'name-asc' );
			expect(
				screen.getByRole( 'checkbox', {
					name: /Hide items with no products/i,
				} )
			).not.toBeChecked();
		} );

		test( 'should handle product tags taxonomy', async () => {
			await setup( {
				taxonomy: 'product_tag',
				showCounts: true,
			} );
			await selectBlock( /Block: Tag Filter/i );

			const block = within(
				screen.getByLabelText( /Block: Tag Filter/i )
			);

			// Should display the taxonomy label as heading
			expect( block.getByText( /Tag/i ) ).toBeInTheDocument();

			// Should show count indicators since showCounts is true
			expect( block.queryAllByText( /\(\d+\)/ ).length ).toBeGreaterThan(
				0
			);
		} );
	} );

	describe( 'Display style', () => {
		async function setupWithInnerBlocks( innerBlocks: unknown[] ) {
			await initializeEditor(
				{
					name: 'woocommerce/product-filter-taxonomy',
					attributes: { taxonomy: 'product_cat' },
					innerBlocks,
				},
				{},
				// The style switcher reads the editor's main block store.
				{ useSubRegistry: false }
			);
			await selectBlock( /Block: Category Filter/i );
		}

		test( 'selects the style of the block inside, even inside a Group', async () => {
			await setupWithInnerBlocks( [
				[ 'core/group', {}, [ [ 'woocommerce/dropdown' ] ] ],
			] );

			expect(
				screen.getByRole( 'radio', { name: 'Dropdown' } )
			).toBeChecked();
			expect(
				screen.getByRole( 'radio', { name: 'List' } )
			).not.toBeChecked();
		} );

		test( 'ignores the style of a filter nested inside', async () => {
			await setupWithInnerBlocks( [
				[
					'woocommerce/product-filter-status',
					{},
					[ [ 'woocommerce/dropdown' ] ],
				],
			] );

			expect(
				screen.getByRole( 'radio', { name: 'Dropdown' } )
			).not.toBeChecked();
			expect(
				screen.getByRole( 'radio', { name: 'List' } )
			).not.toBeChecked();
		} );
	} );

	describe( 'Menu order option visibility', () => {
		test( 'should show Menu order option for sortable taxonomies (product_cat)', async () => {
			await setup( { taxonomy: 'product_cat' } );
			await selectBlock( /Block: Category Filter/i );

			enableControl( 'Sort Order' );

			const sortOrderSelect = screen.getByRole( 'combobox', {
				name: /Sort Order/i,
			} );

			// Menu order option should be available for product_cat
			const options = within( sortOrderSelect ).getAllByRole( 'option' );
			const optionValues = options.map( ( opt ) => opt.textContent );

			expect( optionValues ).toContain( 'Menu order' );
		} );

		test( 'should not show Menu order option for non-sortable taxonomies (product_tag)', async () => {
			await setup( { taxonomy: 'product_tag' } );
			await selectBlock( /Block: Tag Filter/i );

			enableControl( 'Sort Order' );

			const sortOrderSelect = screen.getByRole( 'combobox', {
				name: /Sort Order/i,
			} );

			// Menu order option should NOT be available for product_tag
			const options = within( sortOrderSelect ).getAllByRole( 'option' );
			const optionValues = options.map( ( opt ) => opt.textContent );

			expect( optionValues ).not.toContain( 'Menu order' );
		} );

		test( 'should allow selecting Menu order for sortable taxonomies', async () => {
			await setup( { taxonomy: 'product_cat' } );
			await selectBlock( /Block: Category Filter/i );

			enableControl( 'Sort Order' );

			const sortOrderSelect = screen.getByRole( 'combobox', {
				name: /Sort Order/i,
			} );

			fireEvent.change( sortOrderSelect, {
				target: { value: 'menu_order-asc' },
			} );

			expect( sortOrderSelect ).toHaveValue( 'menu_order-asc' );
		} );
	} );
} );
