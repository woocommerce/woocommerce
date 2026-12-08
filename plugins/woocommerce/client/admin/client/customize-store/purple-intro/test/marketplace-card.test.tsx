/**
 * External dependencies
 */
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { fetchSearchResults } from '~/marketplace/utils/functions';
import { MarketplaceCard } from '../cards/marketplace-card';
import { completeTaskThenNavigate } from '../task-completion';

jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock( '~/marketplace/utils/functions', () => ( {
	fetchSearchResults: jest.fn(),
} ) );
jest.mock( '../task-completion', () => ( {
	completeTaskThenNavigate: jest.fn( ( event ) => event.preventDefault() ),
} ) );

const mockThemeImages = ( images: string[] ) =>
	( fetchSearchResults as jest.Mock ).mockResolvedValue( {
		products: images.map( ( image, id ) => ( { id, image } ) ),
		totalPages: 1,
		totalProducts: images.length,
	} );

describe( 'MarketplaceCard', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'shows the first four themes that have an image', async () => {
		mockThemeImages( [
			'',
			'https://example.com/2.png',
			'https://example.com/3.png',
			'https://example.com/4.png',
			'https://example.com/5.png',
			'https://example.com/6.png',
		] );
		const { container } = render( <MarketplaceCard /> );

		await waitFor( () =>
			expect( container.querySelectorAll( 'img' ) ).toHaveLength( 4 )
		);

		const images = Array.from( container.querySelectorAll( 'img' ) );
		expect( images.map( ( { src } ) => src ) ).toEqual( [
			'https://example.com/2.png',
			'https://example.com/3.png',
			'https://example.com/4.png',
			'https://example.com/5.png',
		] );
		expect( images.every( ( { alt } ) => alt === '' ) ).toBe( true );
		const [ params ] = ( fetchSearchResults as jest.Mock ).mock.calls[ 0 ];
		expect( params.get( 'category' ) ).toBe( 'themes' );
	} );

	it( 'shows four gray tiles while the images load', () => {
		( fetchSearchResults as jest.Mock ).mockReturnValue(
			new Promise( () => {} )
		);
		const { container } = render( <MarketplaceCard /> );

		expect(
			container.querySelectorAll(
				'.woocommerce-purple-intro-card__thumbnail'
			)
		).toHaveLength( 4 );
		expect( container.querySelector( 'img' ) ).toBeNull();
	} );

	it( 'keeps the tiles and the button when the Marketplace request fails', async () => {
		// The Marketplace request rejects without an error.
		const request = Promise.reject();
		( fetchSearchResults as jest.Mock ).mockReturnValue( request );
		const { container } = render( <MarketplaceCard /> );

		await expect( request ).rejects.toBeUndefined();

		expect( container.querySelector( 'img' ) ).toBeNull();
		expect(
			container.querySelectorAll(
				'.woocommerce-purple-intro-card__thumbnail'
			)
		).toHaveLength( 4 );
		expect(
			screen.getByRole( 'link', { name: 'Browse themes' } )
		).toBeInTheDocument();
	} );

	it( 'completes the task and opens the Marketplace', async () => {
		mockThemeImages( [ 'https://example.com/1.png' ] );
		const { container } = render( <MarketplaceCard /> );
		await waitFor( () =>
			expect( container.querySelector( 'img' ) ).not.toBeNull()
		);

		fireEvent.click(
			screen.getByRole( 'link', { name: 'Browse themes' } )
		);

		expect( recordEvent ).toHaveBeenCalledWith(
			'customize_your_store_intro_browse_all_themes_click',
			{ screen: 'task_page' }
		);
		expect( completeTaskThenNavigate ).toHaveBeenCalledWith(
			expect.anything(),
			expect.stringContaining( 'tab=themes&path=%2Fextensions' )
		);
	} );
} );
