/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';
import { useSelect } from '@wordpress/data';
import { getSetting } from '@woocommerce/settings';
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
jest.mock( '@woocommerce/settings', () => ( {
	...jest.requireActual( '@woocommerce/settings' ),
	getSetting: jest.fn(),
} ) );
jest.mock( '@woocommerce/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock( '../task-completion', () => ( {
	completeTaskThenNavigate: jest.fn( ( event ) => event.preventDefault() ),
} ) );

const activeTheme = {
	name: { raw: 'Salt & Sea', rendered: 'Salt &amp; Sea' },
	screenshot: 'https://example.com/screenshot.png',
};

const renderWithTheme = ( theme?: typeof activeTheme ) => {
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
		const { container } = renderWithTheme( activeTheme );

		expect(
			screen.getByRole( 'heading', { name: 'Keep Salt & Sea' } )
		).toBeInTheDocument();
		expect( container.querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/screenshot.png'
		);
	} );

	it( 'shows no name or image until the active theme loads', () => {
		const { container } = renderWithTheme( undefined );

		expect(
			screen.getByRole( 'heading', { name: 'Keep your current theme' } )
		).toBeInTheDocument();
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '.is-blank' ) ).toBeNull();
	} );

	it( 'shows the checkerboard when the theme has no screenshot', () => {
		const { container } = renderWithTheme( {
			...activeTheme,
			screenshot: '',
		} );

		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '.is-blank' ) ).not.toBeNull();
	} );

	it( 'shows the checkerboard when the screenshot fails to load', () => {
		const { container } = renderWithTheme( activeTheme );

		const image = container.querySelector( 'img' );
		fireEvent.error( image as NonNullable< typeof image > );

		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( container.querySelector( '.is-blank' ) ).not.toBeNull();
	} );

	it.each( [
		[
			'block',
			true,
			'Edit your current design in the Site Editor.',
			'Open Site Editor',
			/site-editor\.php$/,
		],
		[
			'classic',
			false,
			'Edit your current design in the Customizer.',
			'Open Customizer',
			/customize\.php\?return=/,
		],
	] )(
		'names and opens the right editor for a %s theme, even if its details never load',
		( themeType, isBlockTheme, description, buttonLabel, url ) => {
			jest.mocked( getSetting ).mockImplementation(
				( name ) => name === 'currentThemeIsFSETheme' && isBlockTheme
			);
			renderWithTheme( undefined );

			expect( screen.getByText( description ) ).toBeInTheDocument();
			fireEvent.click(
				screen.getByRole( 'link', { name: buttonLabel } )
			);

			expect( recordEvent ).toHaveBeenCalledWith(
				'customize_your_store_intro_customize_click',
				{ theme_type: themeType, screen: 'task_page' }
			);
			expect( completeTaskThenNavigate ).toHaveBeenCalledWith(
				expect.anything(),
				expect.stringMatching( url )
			);
		}
	);
} );
