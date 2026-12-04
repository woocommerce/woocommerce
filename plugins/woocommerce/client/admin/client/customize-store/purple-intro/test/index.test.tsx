/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import PurpleIntro from '..';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
} ) );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock( '~/marketplace/utils/functions', () => ( {
	// Never resolves, so nothing changes after the first render.
	fetchSearchResults: () => new Promise( () => {} ),
} ) );
jest.mock( '@woocommerce/admin-layout', () => ( {
	WooHeaderNavigationItem: () => null,
	WooHeaderPageTitle: () => null,
} ) );

describe( 'PurpleIntro', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		jest.mocked( useSelect ).mockReturnValue( {
			name: { rendered: 'Storefront' },
			screenshot: '',
			is_block_theme: false,
		} );
	} );

	it( 'shows Purple first, then the Marketplace, then the current theme', () => {
		render( <PurpleIntro /> );

		expect(
			screen
				.getAllByRole( 'heading', { level: 2 } )
				.map( ( { textContent } ) => textContent )
		).toEqual( [
			'Built by WooCommerce, for your store',
			'Browse the Marketplace',
			'Keep Storefront',
		] );
	} );

	it( 'records one view when the screen opens', () => {
		const { rerender } = render( <PurpleIntro /> );
		rerender( <PurpleIntro /> );

		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'customize_your_store_intro_purple_view'
		);
	} );
} );
