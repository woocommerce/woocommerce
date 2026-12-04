/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { CurrentThemeCard } from '../cards/current-theme-card';
import { completeTaskThenNavigate } from '../task-completion';

jest.mock( '@wordpress/data', () => ( {
	...jest.requireActual( '@wordpress/data' ),
	useSelect: jest.fn(),
} ) );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock( '../task-completion', () => ( {
	completeTaskThenNavigate: jest.fn( ( event ) => event.preventDefault() ),
} ) );

const blockTheme = {
	name: { raw: 'Salt & Sea', rendered: 'Salt &amp; Sea' },
	screenshot: 'https://example.com/screenshot.png',
	is_block_theme: true,
};

const renderWithTheme = ( theme?: Partial< typeof blockTheme > ) => {
	jest.mocked( useSelect ).mockImplementation( ( mapSelect ) =>
		( mapSelect as CallableFunction )( () => ( {
			getCurrentTheme: () => theme,
		} ) )
	);
	return render( <CurrentThemeCard /> );
};

describe( 'CurrentThemeCard', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'shows the active theme name and screenshot', () => {
		const { container } = renderWithTheme( blockTheme );

		expect(
			screen.getByRole( 'heading', { name: 'Keep Salt & Sea' } )
		).toBeInTheDocument();
		expect( container.querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/screenshot.png'
		);
	} );

	it( 'waits for the active theme before enabling the button', () => {
		const { container } = renderWithTheme( undefined );

		expect(
			screen.getByRole( 'heading', { name: 'Keep your current theme' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Open Site Editor' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '.is-blank' ) ).toBeNull();
	} );

	it( 'shows the checkerboard when the theme has no screenshot', () => {
		const { container } = renderWithTheme( {
			...blockTheme,
			screenshot: '',
		} );

		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '.is-blank' ) ).not.toBeNull();
	} );

	it.each( [
		[ 'block', true, /site-editor\.php$/ ],
		[ 'classic', false, /customize\.php\?return=/ ],
	] )(
		'completes the task and opens the right editor for a %s theme',
		( themeType, isBlockTheme, url ) => {
			renderWithTheme( { ...blockTheme, is_block_theme: isBlockTheme } );

			fireEvent.click(
				screen.getByRole( 'link', { name: 'Open Site Editor' } )
			);

			expect( recordEvent ).toHaveBeenCalledWith(
				'customize_your_store_intro_customize_click',
				{ theme_type: themeType, screen: 'purple' }
			);
			expect( completeTaskThenNavigate ).toHaveBeenCalledWith(
				expect.anything(),
				expect.stringMatching( url )
			);
		}
	);
} );
