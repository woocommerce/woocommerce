/**
 * External dependencies
 */
import { act, fireEvent, render, screen, within } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { config, SettingsSearchConfig } from '../config';
import { goTo } from '../navigation';
import { SearchBox } from '../search-box';

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '../navigation', () => ( { goTo: jest.fn() } ) );

const mockApiFetch = apiFetch as unknown as jest.Mock;
const mockGoTo = goTo as jest.Mock;
const mockSpeak = speak as jest.Mock;

const defaultConfig: SettingsSearchConfig = { ...config };

const createResponse = ( titles: string[] ) => ( {
	total: titles.length,
	results: titles.map( ( title ) => ( {
		kind: 'setting',
		id: title.toLowerCase().replace( / /g, '_' ),
		title,
		description: '',
		url: `admin.php?page=wc-settings&tab=general&wc_settings_highlight=${ title }`,
		breadcrumb: [
			{ label: 'General', url: 'admin.php?page=wc-settings' },
			{ label: title, url: '' },
		],
		highlights: {},
	} ) ),
} );

const getInput = () => screen.getByLabelText( 'Search Settings' );

/**
 * Type in the search box and let the debounced request run and its response arrive.
 */
const type = async ( text: string ) => {
	fireEvent.change( getInput(), { target: { value: text } } );
	await act( async () => {
		jest.advanceTimersByTime( 250 );
	} );
	await act( async () => {
		await Promise.resolve();
	} );
};

const getSearchedTexts = () =>
	mockApiFetch.mock.calls.map( ( [ { path } ] ) =>
		new URL( path, 'http://example.org' ).searchParams.get( 'search' )
	);

describe( 'SearchBox', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		jest.useFakeTimers();
		Object.assign( config, defaultConfig, {
			scopeLabels: { all: 'Everything', tab: 'Tab names' },
			settingsUrl: 'admin.php?page=wc-settings',
		} );
		mockApiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path.includes( 'search=tax' )
					? createResponse( [ 'Enable taxes', 'Tax options' ] )
					: createResponse( [ 'Shipping zones' ] )
			)
		);
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows the results below the box while typing, as a listbox the box controls', async () => {
		render( <SearchBox /> );

		await type( 'tax' );

		const input = screen.getByRole( 'combobox', {
			name: 'Search Settings',
		} );
		const listbox = screen.getByRole( 'listbox', {
			name: 'Settings found',
		} );
		expect( input ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( input ).toHaveAttribute( 'aria-controls', listbox.id );
		expect(
			within( listbox )
				.getAllByRole( 'option' )
				.map( ( option ) => option.textContent )
		).toEqual( [
			expect.stringContaining( 'Enable taxes' ),
			expect.stringContaining( 'Tax options' ),
			'See all 2 results',
		] );
	} );

	it.each( [
		[ 'marks', true, 'MARK' ],
		[ 'does not mark', false, 'SPAN' ],
	] )(
		'%s the searched text in the results when the marks option is %s',
		async ( _name, markResults, tagName ) => {
			config.markResults = markResults;
			const response = createResponse( [ 'Tax options' ] );
			mockApiFetch.mockResolvedValue( {
				...response,
				results: [
					{
						...response.results[ 0 ],
						highlights: { title: [ [ 0, 3 ] ] },
					},
				],
			} );
			render( <SearchBox /> );

			await type( 'tax' );

			const option = within( screen.getByRole( 'listbox' ) ).getAllByRole(
				'option'
			)[ 0 ];
			expect( option ).toHaveTextContent( 'Tax options' );
			expect( within( option ).getByText( /^Tax/ ).tagName ).toBe(
				tagName
			);
		}
	);

	it( 'places the results relative to the page, so that they scroll with the box', async () => {
		const getRect = jest
			.spyOn( window.Element.prototype, 'getBoundingClientRect' )
			.mockReturnValue( {
				bottom: 50,
				right: 900,
			} as ReturnType< typeof document.body.getBoundingClientRect > );
		const scrollY = jest.replaceProperty( window, 'scrollY', 300 );
		const pageWidth = jest
			.spyOn( document.documentElement, 'clientWidth', 'get' )
			.mockReturnValue( 1000 );
		render( <SearchBox /> );

		await type( 'tax' );

		const dropdown = screen.getByRole( 'listbox' ).parentElement;
		expect( dropdown ).toHaveStyle( { top: '354px', right: '100px' } );

		getRect.mockRestore();
		scrollY.restore();
		pageWidth.mockRestore();
	} );

	it( 'waits for two characters and for a pause in typing before asking the server', async () => {
		render( <SearchBox /> );

		await type( 't' );
		fireEvent.change( getInput(), { target: { value: 'ta' } } );
		fireEvent.change( getInput(), { target: { value: 'tax' } } );
		await act( async () => {
			jest.advanceTimersByTime( 250 );
		} );

		expect( getSearchedTexts() ).toEqual( [ 'tax' ] );
	} );

	it( 'shows a remembered response again without asking the server', async () => {
		render( <SearchBox /> );

		await type( 'tax' );
		await type( 'shipping' );
		await type( 'tax' );

		expect( getSearchedTexts() ).toEqual( [ 'tax', 'shipping' ] );
		expect( screen.getByRole( 'listbox' ) ).toHaveTextContent(
			'Enable taxes'
		);
	} );

	it( 'says that the search is not available when the request fails, and tries again next time', async () => {
		mockApiFetch.mockRejectedValue( new Error( 'Server error' ) );
		render( <SearchBox /> );

		await type( 'tax' );
		expect(
			screen.getByText( 'The search is not available right now.' )
		).toBeInTheDocument();

		await type( 'ta' );
		await type( 'tax' );
		expect( getSearchedTexts() ).toEqual( [ 'tax', 'ta', 'tax' ] );
	} );

	it( 'is a plain search field that never asks the server while typing when live results are off', async () => {
		config.previewEnabled = false;
		render( <SearchBox /> );

		await type( 'tax' );

		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect( getInput() ).not.toHaveAttribute( 'role' );
		expect( getInput() ).not.toHaveAttribute( 'aria-expanded' );
	} );

	it( 'opens the results screen when Enter is pressed in the box', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		await userEvent.type( getInput(), '{enter}' );

		expect( mockGoTo ).toHaveBeenCalledWith(
			'admin.php?page=wc-settings&wc_settings_search=tax'
		);
	} );

	it( 'opens the result chosen with the arrow keys when Enter is pressed', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		await userEvent.type( getInput(), '{arrowdown}{arrowdown}{enter}' );

		expect( mockGoTo ).toHaveBeenCalledTimes( 1 );
		expect( mockGoTo.mock.calls[ 0 ][ 0 ] ).toContain(
			'wc_settings_highlight=Tax%20options'
		);
		expect( mockGoTo.mock.calls[ 0 ][ 0 ] ).toContain(
			'wc_settings_search=tax'
		);
	} );

	it( 'gives each result a name where the parts of its location and its title are separate words', async () => {
		mockApiFetch.mockResolvedValue( {
			total: 1,
			results: [
				{
					kind: 'setting',
					id: 'bacs',
					title: 'Direct bank transfer',
					description: 'Take payments in person.',
					url: 'admin.php?page=wc-settings&tab=checkout',
					breadcrumb: [
						{ label: 'Payments', url: '' },
						{ label: 'Offline payment methods', url: '' },
						{ label: 'Direct bank transfer', url: '' },
					],
					highlights: {},
				},
			],
		} );
		config.kindLabels = { setting: 'Setting' };
		render( <SearchBox /> );

		await type( 'bank' );

		expect(
			within( screen.getByRole( 'listbox' ) ).getAllByRole(
				'option'
			)[ 0 ]
		).toHaveAccessibleName(
			'Payments Offline payment methods Direct bank transfer Setting Take payments in person.'
		);
	} );

	it( 'announces how many results were found once for each search, even when the count repeats', async () => {
		render( <SearchBox /> );

		await type( 'tax' );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );
		await type( 'taxes' );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );
		await type( 't' );
		await type( 'taxes' );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );

		expect( mockSpeak ).toHaveBeenCalledTimes( 3 );
		expect( mockSpeak.mock.calls[ 1 ][ 0 ] ).toBe( '2 results found.' );
	} );

	it( 'opens the results screen on Enter when the text changed after choosing a result', async () => {
		render( <SearchBox /> );
		await type( 'tax' );
		await userEvent.type( getInput(), '{arrowdown}' );

		// The results for the new text have not arrived yet.
		fireEvent.change( getInput(), { target: { value: 'shipping' } } );
		await userEvent.type( getInput(), '{enter}' );

		expect( mockGoTo ).toHaveBeenCalledWith(
			'admin.php?page=wc-settings&wc_settings_search=shipping'
		);
	} );

	it( 'opens a result that is still listed with the search it was found with, not with the new text', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		// The results for the new text have not arrived yet.
		fireEvent.change( getInput(), { target: { value: 'shipping' } } );
		await userEvent.type( getInput(), '{arrowdown}{enter}' );

		expect( mockGoTo ).toHaveBeenCalledTimes( 1 );
		expect( mockGoTo.mock.calls[ 0 ][ 0 ] ).toContain(
			'wc_settings_highlight=Enable%20taxes'
		);
		expect( mockGoTo.mock.calls[ 0 ][ 0 ] ).toContain(
			'wc_settings_search=tax'
		);
	} );

	it( 'does not announce the results of a search after the text changed', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		mockApiFetch.mockReturnValue( new Promise( () => {} ) );
		await type( 'shipping' );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );

		expect( mockSpeak ).not.toHaveBeenCalled();
	} );

	it( 'does not announce the results of a search that was cleared', async () => {
		render( <SearchBox /> );

		await type( 'tax' );
		await type( '' );
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );

		expect( mockSpeak ).not.toHaveBeenCalled();
	} );

	it( 'keeps the results closed when they arrive after Escape, until the user types again', async () => {
		render( <SearchBox /> );

		fireEvent.change( getInput(), { target: { value: 'tax' } } );
		fireEvent.keyDown( getInput(), { key: 'Escape' } );
		await act( async () => {
			jest.advanceTimersByTime( 250 );
		} );
		await act( async () => {
			await Promise.resolve();
		} );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();

		await type( 'taxes' );

		expect( screen.getByRole( 'listbox' ) ).toBeInTheDocument();
	} );

	it( 'closes the results on Escape', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		fireEvent.keyDown( getInput(), { key: 'Escape' } );

		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
	} );

	it( 'closes the results when the focus leaves the search box', async () => {
		render(
			<>
				<SearchBox />
				<button>Somewhere else</button>
			</>
		);
		await type( 'tax' );

		fireEvent.focusOut( getInput(), {
			relatedTarget: screen.getByRole( 'button', {
				name: 'Somewhere else',
			} ),
		} );

		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
	} );

	it( 'keeps the results open when the focus moves to the scope selector', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		fireEvent.focusOut( getInput(), {
			relatedTarget: screen.getByRole( 'combobox', {
				name: 'Search in',
			} ),
		} );

		expect( screen.getByRole( 'listbox' ) ).toBeInTheDocument();
	} );

	it( 'moves to the search box when "/" is pressed outside a field, unless the shortcut is off', () => {
		const { unmount } = render( <SearchBox /> );

		fireEvent.keyDown( document.body, { key: '/' } );
		expect( getInput() ).toHaveFocus();
		expect( getInput() ).toHaveAttribute( 'aria-keyshortcuts', '/' );
		act( () => getInput().blur() );
		unmount();

		config.shortcutEnabled = false;
		render( <SearchBox /> );
		fireEvent.keyDown( document.body, { key: '/' } );
		expect( getInput() ).not.toHaveFocus();
		expect( getInput() ).not.toHaveAttribute( 'aria-keyshortcuts' );
	} );

	it( 'leaves keys alone while an input method is composing a character', async () => {
		render( <SearchBox /> );
		await type( 'tax' );

		fireEvent.keyDown( getInput(), { key: 'Escape', keyCode: 229 } );

		expect( screen.getByRole( 'listbox' ) ).toBeInTheDocument();
	} );

	describe( 'in the results screen', () => {
		beforeEach( () => {
			Object.assign( config, { isResults: true, query: 'tax' } );
		} );

		const getScope = () =>
			screen.getByRole( 'combobox', { name: 'Search in' } );

		it( 'tells that a scope chosen with the keyboard applies on Enter', () => {
			render( <SearchBox /> );

			expect( getScope() ).toHaveAccessibleDescription(
				'Press Enter to search again in the chosen place.'
			);
		} );

		it( 'searches again at once when the scope is chosen with the mouse', () => {
			render( <SearchBox /> );

			fireEvent.pointerDown( getScope() );
			fireEvent.change( getScope(), { target: { value: 'tab' } } );

			expect( mockGoTo ).toHaveBeenCalledWith(
				'admin.php?page=wc-settings&wc_settings_search=tax&wc_settings_search_scope=tab'
			);
		} );

		it( 'waits for Enter when the scope is chosen with the keyboard', async () => {
			render( <SearchBox /> );

			fireEvent.keyDown( getScope(), { key: 'ArrowDown' } );
			fireEvent.change( getScope(), { target: { value: 'tab' } } );
			expect( mockGoTo ).not.toHaveBeenCalled();

			fireEvent.keyDown( getScope(), { key: 'Enter' } );
			await act( async () => {
				jest.runOnlyPendingTimers();
			} );
			expect( mockGoTo ).toHaveBeenCalledWith(
				'admin.php?page=wc-settings&wc_settings_search=tax&wc_settings_search_scope=tab'
			);
		} );
	} );
} );
