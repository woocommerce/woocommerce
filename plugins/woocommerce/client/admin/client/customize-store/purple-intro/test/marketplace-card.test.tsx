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

// Each search returns the theme it asks for, plus another theme.
const mockThemeSearch = (
	images: Record< string, string | Error > = {
		'organic-goodness': 'https://example.com/organic-goodness.png',
		heim: 'https://example.com/heim.png',
		luminate: 'https://example.com/luminate.png',
		'astra-pro': 'https://example.com/astra-pro.png',
	}
) =>
	( fetchSearchResults as jest.Mock ).mockImplementation(
		( params: URLSearchParams ) => {
			const slug = ( params.get( 'term' ) ?? '' ).replace( / /g, '-' );
			const image = images[ slug ];
			if ( image instanceof Error ) {
				return Promise.reject( image );
			}
			return Promise.resolve( {
				products: [
					{
						id: 1,
						slug: 'other-theme',
						image: 'https://example.com/other.png',
					},
					{ id: 2, slug, image },
				],
				totalPages: 1,
				totalProducts: 2,
			} );
		}
	);

const imageSources = (
	container: ReturnType< typeof render >[ 'container' ]
) =>
	Array.from( container.querySelectorAll( 'img' ) ).map( ( { src } ) => src );

describe( 'MarketplaceCard', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'shows the four picked themes, in order', async () => {
		mockThemeSearch();
		const { container } = render( <MarketplaceCard /> );

		await waitFor( () =>
			expect( container.querySelectorAll( 'img' ) ).toHaveLength( 4 )
		);

		expect( imageSources( container ) ).toEqual( [
			'https://example.com/organic-goodness.png',
			'https://example.com/heim.png',
			'https://example.com/luminate.png',
			'https://example.com/astra-pro.png',
		] );
		expect(
			Array.from( container.querySelectorAll( 'img' ) ).every(
				( { alt } ) => alt === ''
			)
		).toBe( true );
		const params = ( fetchSearchResults as jest.Mock ).mock.calls.map(
			( [ searchParams ] ) => searchParams.get( 'category' )
		);
		expect( params ).toEqual( [ 'themes', 'themes', 'themes', 'themes' ] );
	} );

	it( "leaves a gray tile where a theme isn't found", async () => {
		mockThemeSearch( {
			'organic-goodness': 'https://example.com/organic-goodness.png',
			heim: new Error( 'Request failed' ),
			luminate: '',
			'astra-pro': 'https://example.com/astra-pro.png',
		} );
		const { container } = render( <MarketplaceCard /> );

		await waitFor( () =>
			expect( container.querySelectorAll( 'img' ) ).toHaveLength( 2 )
		);

		const tiles = container.querySelectorAll(
			'.woocommerce-purple-intro-card__thumbnail'
		);
		expect( tiles ).toHaveLength( 4 );
		expect( tiles[ 1 ].querySelector( 'img' ) ).toBeNull();
		expect( tiles[ 2 ].querySelector( 'img' ) ).toBeNull();
		expect( tiles[ 3 ].querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/astra-pro.png'
		);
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
		mockThemeSearch();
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
