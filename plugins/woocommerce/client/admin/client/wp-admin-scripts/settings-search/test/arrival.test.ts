/**
 * External dependencies
 */
import { fireEvent, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { handleArrival } from '../arrival';
import { config, SettingsSearchConfig } from '../config';

const defaultConfig: SettingsSearchConfig = { ...config };

const ARRIVAL_URL =
	'/wp-admin/admin.php?page=wc-settings&tab=general&wc_settings_highlight=woocommerce_calc_taxes&wc_settings_search=tax';

const SETTINGS_SCREEN = `
	<div class="wrap woocommerce">
		<nav class="nav-tab-wrapper"><a class="nav-tab">Tax</a></nav>
		<form id="mainform">
			<h1 class="screen-reader-text">General</h1>
			<h2>Tax options</h2>
			<p>Choose how taxes are calculated.</p>
			<table class="form-table">
				<tr>
					<th><label for="woocommerce_calc_taxes">Enable taxes</label></th>
					<td><input type="checkbox" id="woocommerce_calc_taxes" /> Calculate syntax-free taxes</td>
				</tr>
			</table>
		</form>
	</div>`;

/**
 * Stand-in for the CSS Custom Highlight API, which the test environment doesn't have.
 */
class FakeHighlight {
	ranges: Range[];

	constructor( ...ranges: Range[] ) {
		this.ranges = ranges;
	}
}

const highlights = { set: jest.fn(), delete: jest.fn() };

const getMarkedTexts = () => {
	const calls = highlights.set.mock.calls;
	const highlight = calls[ calls.length - 1 ][ 1 ] as FakeHighlight;
	return highlight.ranges.map( ( range ) => range.toString() );
};

const getNotice = () =>
	document.querySelector( '.wc-settings-search-return' ) as HTMLElement;

describe( 'handleArrival', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		highlights.set.mockClear();
		highlights.delete.mockClear();
		Object.defineProperty( window.CSS, 'highlights', {
			value: highlights,
			configurable: true,
		} );
		( globalThis as unknown as { Highlight: unknown } ).Highlight =
			FakeHighlight;
		Element.prototype.scrollIntoView = jest.fn();
		window.history.replaceState( null, '', ARRIVAL_URL );
		document.body.innerHTML = SETTINGS_SCREEN;
		Object.assign( config, defaultConfig, {
			settingsUrl: 'admin.php?page=wc-settings',
			query: 'tax',
			highlight: 'woocommerce_calc_taxes',
			highlightEnabled: true,
		} );
	} );

	afterEach( () => {
		jest.useRealTimers();
		document.body.innerHTML = '';
	} );

	it( 'outlines the row of the setting, brings it into view and moves the focus to its control', () => {
		handleArrival();

		const control = document.getElementById( 'woocommerce_calc_taxes' );
		expect( control?.closest( 'tr' ) ).toHaveClass(
			'wc-settings-search-target'
		);
		expect( control ).toHaveFocus();
		expect( Element.prototype.scrollIntoView ).toHaveBeenCalled();
	} );

	it( 'shows a notice that links back to the results, below the tabs', () => {
		handleArrival();

		const notice = getNotice();
		expect( notice ).toHaveTextContent(
			'You came here from a search for “tax”.'
		);
		expect(
			screen.getByRole( 'link', { name: 'Back to search results' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&wc_settings_search=tax'
		);
		expect( notice.previousElementSibling ).toHaveClass(
			'screen-reader-text'
		);
	} );

	it( 'marks the searched terms where they start a word, but not in the tabs', () => {
		handleArrival();

		// The heading and "taxes" three times; not the "tax" inside "syntax", nor the tab.
		expect( getMarkedTexts() ).toEqual( [ 'Tax', 'tax', 'tax', 'tax' ] );
	} );

	it( 'locates a setting of the new settings UI by the attribute that holds its id', () => {
		document.querySelector( 'table' )?.remove();
		document
			.getElementById( 'mainform' )
			?.insertAdjacentHTML(
				'beforeend',
				'<div data-setting-id="woocommerce_calc_taxes"><label>Enable taxes <input type="checkbox" /></label></div>'
			);

		handleArrival();

		const field = document.querySelector(
			'[data-setting-id="woocommerce_calc_taxes"]'
		);
		expect( field?.querySelector( 'input' ) ).toHaveFocus();
		// Screens drawn with React redraw their elements, so a frame is drawn over the field instead of giving it a class.
		expect(
			document.querySelector( '.wc-settings-search-target-frame' )
		).toBeInTheDocument();
	} );

	it( 'locates a group by the text of its heading, and lets the heading take the focus', () => {
		Object.assign( config, {
			highlight: 'tax_options',
			highlightTitle: 'Tax options',
		} );

		handleArrival();

		const heading = screen.getByRole( 'heading', { name: 'Tax options' } );
		expect( heading ).toHaveFocus();
		expect( heading ).toHaveAttribute( 'tabindex', '-1' );
		expect( heading.nextElementSibling ).toHaveClass(
			'wc-settings-search-target-part'
		);
	} );

	it( 'locates a group of the new settings UI by its id before its title', () => {
		document
			.getElementById( 'mainform' )
			?.insertAdjacentHTML(
				'beforeend',
				'<div data-settings-group-id="tax_calculations">Tax calculations</div><div data-settings-group-id="tax">Tax</div>'
			);
		Object.assign( config, { highlight: 'tax', highlightTitle: 'Tax' } );

		handleArrival();

		expect(
			document.querySelector( '[data-settings-group-id="tax"]' )
		).toHaveFocus();
	} );

	it( 'skips the hidden field of a setting with several values', () => {
		document.querySelector( 'table' )?.remove();
		document
			.getElementById( 'mainform' )
			?.insertAdjacentHTML(
				'beforeend',
				'<input type="hidden" name="woocommerce_calc_taxes[]" /><div data-setting-id="woocommerce_calc_taxes"><select multiple></select></div>'
			);

		handleArrival();

		expect( document.querySelector( 'select' ) ).toHaveFocus();
	} );

	it( 'lets a heading that has the id of a group take the focus', () => {
		document
			.getElementById( 'mainform' )
			?.insertAdjacentHTML(
				'beforeend',
				'<h3 id="woocommerce_bacs_account_details">Account details</h3>'
			);
		Object.assign( config, {
			highlight: 'woocommerce_bacs_account_details',
		} );

		handleArrival();

		const heading = screen.getByRole( 'heading', {
			name: 'Account details',
		} );
		expect( heading ).toHaveAttribute( 'tabindex', '-1' );
		expect( heading ).toHaveFocus();
	} );

	it( 'locates the item of a search provider by its selector first', () => {
		document
			.getElementById( 'mainform' )
			?.insertAdjacentHTML(
				'beforeend',
				'<div class="other-payment-gateways"><button>More payment options</button></div>'
			);
		config.highlightSelector = '.other-payment-gateways';

		handleArrival();

		expect(
			screen.getByRole( 'button', { name: 'More payment options' } )
		).toHaveFocus();
	} );

	it( 'turns the screen back into a regular settings screen when the notice is dismissed', () => {
		handleArrival();
		const dismiss = screen.getByRole( 'button', {
			name: 'Dismiss this notice and remove the search highlighting.',
		} );
		dismiss.focus();

		fireEvent.click( dismiss );

		const control = document.getElementById( 'woocommerce_calc_taxes' );
		expect( getNotice() ).toBeNull();
		expect( highlights.delete ).toHaveBeenCalledWith(
			'wc-settings-search-term'
		);
		expect( control?.closest( 'tr' ) ).not.toHaveClass(
			'wc-settings-search-target'
		);
		// The focus was on the button that is gone, so it goes back to the setting.
		expect( control ).toHaveFocus();
		expect( window.location.search ).toBe(
			'?page=wc-settings&tab=general'
		);
	} );

	it( 'removes the temporary focusability of a group heading when the notice is dismissed', () => {
		Object.assign( config, {
			highlight: 'tax_options',
			highlightTitle: 'Tax options',
		} );
		handleArrival();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Dismiss this notice and remove the search highlighting.',
			} )
		);

		expect(
			screen.getByRole( 'heading', { name: 'Tax options' } )
		).not.toHaveAttribute( 'tabindex' );
		expect(
			document.querySelector( '.wc-settings-search-target-frame' )
		).toBeNull();
	} );

	it( 'outlines a setting that shows up late, without taking the focus from a user who did something meanwhile', () => {
		const row = document.querySelector( 'tr' ) as HTMLElement;
		row.remove();

		handleArrival();
		fireEvent.keyDown( document.body, { key: 'a' } );
		document.querySelector( 'table' )?.append( row );
		jest.advanceTimersByTime( 250 );

		expect( row ).toHaveClass( 'wc-settings-search-target' );
		expect(
			document.getElementById( 'woocommerce_calc_taxes' )
		).not.toHaveFocus();
		expect( Element.prototype.scrollIntoView ).not.toHaveBeenCalled();
	} );

	it( 'brings a setting that shows up late into view and moves the focus to it when the user did nothing meanwhile', () => {
		const row = document.querySelector( 'tr' ) as HTMLElement;
		row.remove();

		handleArrival();
		document.querySelector( 'table' )?.append( row );
		jest.advanceTimersByTime( 250 );

		expect( row ).toHaveClass( 'wc-settings-search-target' );
		expect(
			document.getElementById( 'woocommerce_calc_taxes' )
		).toHaveFocus();
		expect( Element.prototype.scrollIntoView ).toHaveBeenCalled();
	} );

	it( 'only brings the setting into view when the highlighting is turned off', () => {
		config.highlightEnabled = false;

		handleArrival();

		const row = document.querySelector( 'tr' );
		expect( Element.prototype.scrollIntoView ).toHaveBeenCalled();
		expect( row ).not.toHaveClass( 'wc-settings-search-target' );
		expect( getNotice() ).toBeNull();
		expect( highlights.set ).not.toHaveBeenCalled();
	} );

	it( 'does nothing in the search results screen', () => {
		config.isResults = true;

		handleArrival();

		expect( getNotice() ).toBeNull();
		expect( highlights.set ).not.toHaveBeenCalled();
		expect(
			document.getElementById( 'woocommerce_calc_taxes' )
		).not.toHaveFocus();
	} );
} );
