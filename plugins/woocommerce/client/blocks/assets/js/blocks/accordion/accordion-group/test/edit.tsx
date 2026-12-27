/**
 * External dependencies
 */
import { screen } from '@testing-library/react';
import { getBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { initializeEditor } from '../../../../../../tests/integration/helpers/integration-test-editor';
import '../index';
import '../../inner-blocks/accordion-item';
import '../../inner-blocks/accordion-header';
import '../../inner-blocks/accordion-panel';

describe( 'Accordion Group block', () => {
	it( 'is hidden from the inserter', () => {
		expect(
			getBlockType( 'woocommerce/accordion-group' )?.supports?.inserter
		).toBe( false );
	} );

	it( 'shows the upgrade notice in the editor', async () => {
		await initializeEditor( {
			name: 'woocommerce/accordion-group',
			attributes: {},
		} );

		expect(
			await screen.findByText(
				'This version of the Accordion block is outdated. Upgrade to continue using.'
			)
		).toBeVisible();
		expect(
			screen.getByRole( 'button', { name: 'Upgrade Block' } )
		).toBeVisible();
	} );
} );
