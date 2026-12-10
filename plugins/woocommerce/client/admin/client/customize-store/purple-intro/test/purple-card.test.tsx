/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { PurpleCard } from '../cards/purple-card';

jest.mock( '@wordpress/api-fetch' );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );

// jsdom can't follow links.
const stopNavigation = ( event: Event ) => event.preventDefault();

describe( 'PurpleCard', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		document.addEventListener( 'click', stopNavigation );
	} );

	afterEach( () => {
		document.removeEventListener( 'click', stopNavigation );
	} );

	it( 'shows the badge, title and three benefits', () => {
		render( <PurpleCard /> );

		expect( screen.getByText( 'Free theme' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', {
				level: 2,
				name: 'Built by WooCommerce, for your store',
			} )
		).toBeInTheDocument();
		expect( screen.getAllByRole( 'listitem' ) ).toHaveLength( 3 );
	} );

	it( 'only records the click when Install Purple is clicked', () => {
		render( <PurpleCard /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Install Purple' } )
		);

		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'customize_your_store_intro_install_purple_click'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'opens the theme preview without completing the task', () => {
		render( <PurpleCard /> );
		const link = screen.getByRole( 'link', { name: 'Preview demo' } );

		expect( link ).toHaveAttribute(
			'href',
			expect.stringMatching( /theme-install\.php\?theme=purple$/ )
		);

		fireEvent.click( link );

		expect( recordEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordEvent ).toHaveBeenCalledWith(
			'customize_your_store_intro_preview_purple_click'
		);
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'removes the Purple image if it fails to load', () => {
		render( <PurpleCard /> );

		fireEvent.error( screen.getByRole( 'img' ) );

		expect( screen.queryByRole( 'img' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Install Purple' } )
		).toBeInTheDocument();
	} );
} );
