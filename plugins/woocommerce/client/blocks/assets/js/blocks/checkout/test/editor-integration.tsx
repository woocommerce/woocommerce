/**
 * External dependencies
 */
import {
	act,
	screen,
	waitFor,
	getByLabelText,
	getByRole,
} from '@testing-library/react';
import { registerCheckoutFilters } from '@woocommerce/blocks-checkout';
import { type BlockAttributes } from '@wordpress/blocks';
import { userEvent } from '@testing-library/user-event';
import { select } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

jest.mock( '@wordpress/data', () =>
	// eslint-disable-next-line @typescript-eslint/no-require-imports -- Must use require due to Jest mock hoisting
	require( '@woocommerce/blocks-test-utils/mock-editor-store' ).mockWordPressDataWithEditorStore()
);

/**
 * Internal dependencies
 */
import {
	initializeEditor,
	selectBlock,
} from '../../../../../tests/integration/helpers/integration-test-editor';
import '../index';
import '../inner-blocks/index';

async function setup(
	attributes: BlockAttributes,
	options: { useSubRegistry?: boolean } = {}
) {
	const testBlock = [ { name: 'woocommerce/checkout', attributes } ];
	return initializeEditor( testBlock, {}, options );
}

describe( 'Checkout block editor integration', () => {
	beforeAll( async () => {
		// Register a checkout filter to allow `core/table` block in all Checkout inner blocks,
		// add `core/audio` into the woocommerce/checkout-totals-block specifically
		registerCheckoutFilters( 'woo-test-namespace', {
			// @ts-expect-error - The types for the checkout filters are not defined.
			additionalCartCheckoutInnerBlockTypes: (
				value: string[],
				extensions,
				{ block }: { block: string }
			) => {
				value.push( 'core/table' );
				if ( block === 'woocommerce/checkout-totals-block' ) {
					value.push( 'core/audio' );
				}
				return value;
			},
		} );
	} );

	it( 'inner blocks can be added/removed by filters', async () => {
		await setup( {} );
		await selectBlock( /^Block: Checkout$/i );

		// Verify Checkout block is properly initialized in the editor.
		expect( screen.getByLabelText( /^Block: Checkout$/i ) ).toBeVisible();

		await waitFor( () => {
			expect(
				screen.getByLabelText( /^Block: Order Summary$/i )
			).toBeVisible();
		} );

		const orderSummaryBlock = screen.getByLabelText(
			/^Block: Order Summary$/i
		);

		// Block appender
		if ( ! orderSummaryBlock.parentElement ) {
			throw new Error( 'Order Summary block parent element not found.' );
		}

		const orderSummaryAppendButton = getByLabelText(
			orderSummaryBlock.parentElement,
			'Add block'
		);

		// Open the block inserter for Checkout Totals.
		await act( async () => {
			await userEvent.click( orderSummaryAppendButton );
		} );

		const options = screen.getAllByRole( 'option' );
		const tableOption = options.find(
			( element ) => element.textContent === 'Table'
		);
		const audioOption = options.find(
			( element ) => element.textContent === 'Audio'
		);

		await waitFor( () => {
			// Verify Table option is available (should be available on all blocks).
			expect( tableOption ).toBeInTheDocument();

			// Verify Audio option is available (added only for checkout totals block).
			expect( audioOption ).toBeInTheDocument();
		} );

		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'option', { name: /Table/i } )
			);
			await userEvent.click( orderSummaryBlock );
		} );

		await selectBlock( 'Block: Contact Information' );
		const contactInfoBlock = screen.getByLabelText(
			/^Block: Contact Information$/i
		);
		// Find and click the first "Add block" button within the Order Summary context.
		const contactInfoAddButton = getByRole( contactInfoBlock, 'button', {
			name: /^Add block$/i,
		} );

		// Open the block inserter for Order Summary.
		await act( async () => {
			await userEvent.click( contactInfoAddButton );
		} );

		// Verify Table option is still available (general filter applies to all checkout blocks).
		const contactInformationTableOption = screen.getByRole( 'option', {
			name: /Table/i,
		} );
		await waitFor( () => {
			expect( contactInformationTableOption ).toBeVisible();
		} );

		// Verify Audio option is NOT available (block-specific filter only applies to Checkout Totals).
		const ContactInformationAudioOption = screen.queryByRole( 'option', {
			name: /Audio/i,
		} );
		expect( ContactInformationAudioOption ).not.toBeInTheDocument();
	} );

	it( 'uses native block locking to keep locked inner blocks in place', async () => {
		await setup( {}, { useSubRegistry: false } );

		const editor = select( blockEditorStore );
		await waitFor( () => {
			expect(
				editor.getBlocksByName( 'woocommerce/checkout-fields-block' )
			).toHaveLength( 1 );
		} );

		const [ checkoutClientId ] = editor.getBlocksByName(
			'woocommerce/checkout'
		);
		const [ fieldsClientId ] = editor.getBlocksByName(
			'woocommerce/checkout-fields-block'
		);

		expect( editor.canRemoveBlock( checkoutClientId ) ).toBe( true );
		expect( editor.canRemoveBlock( fieldsClientId ) ).toBe( false );
		expect( editor.canMoveBlock( fieldsClientId ) ).toBe( false );
	} );
} );
