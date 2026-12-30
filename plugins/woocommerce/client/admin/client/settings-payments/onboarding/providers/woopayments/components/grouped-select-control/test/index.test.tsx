/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	fireEvent,
	render,
	RenderOptions,
	screen,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import GroupedSelectControl, { GroupedSelectControlProps } from '..';

const getToggle = () =>
	screen.getByRole( 'combobox', { name: 'Group select' } );

const getSearch = () =>
	screen.getByRole( 'combobox', { name: 'Group select Search' } );

describe( 'GroupedSelectControl', () => {
	const onChange = jest.fn();
	const scrollIntoView = jest.fn();
	const originalScrollIntoView = window.HTMLElement.prototype.scrollIntoView;

	beforeAll( () => {
		window.HTMLElement.prototype.scrollIntoView = scrollIntoView;
	} );

	afterAll( () => {
		window.HTMLElement.prototype.scrollIntoView = originalScrollIntoView;
	} );

	const options = [
		{ key: 'g1', name: 'Group 1', items: [ 'o1', 'o2' ] },
		{ key: 'o1', name: 'Option 1', group: 'g1' },
		{ key: 'o2', name: 'Option 2', group: 'g1' },
		{ key: 'g2', name: 'Group 2', items: [ 'o3', 'o4' ] },
		{ key: 'o3', name: 'Option 3', group: 'g2' },
		{ key: 'o4', name: 'Option 4', group: 'g2' },
		{ key: 'g3', name: 'Group 3', items: [ 'o5' ] },
		{ key: 'o5', name: 'Option 5', group: 'g3', context: 'z' },
	];

	const renderControl = (
		props?: Partial< GroupedSelectControlProps< ( typeof options )[ 1 ] > >,
		renderOptions?: RenderOptions
	) =>
		render(
			<GroupedSelectControl
				{ ...props }
				label="Group select"
				options={ options }
				onChange={ onChange }
			/>,
			renderOptions
		);

	const openMenu = async () => await userEvent.click( getToggle() );

	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'toggles a group once when the pointer reaches it with the click', async () => {
		renderControl();
		await openMenu();
		const group = screen.getByRole( 'option', { name: 'Group 2' } );

		// The pointer rests on the group as the menu opens, so the click's own
		// move highlights it. React renders the click first, then replays it.
		await act( async () => {
			group.dispatchEvent(
				new window.MouseEvent( 'mousemove', { bubbles: true } )
			);
			group.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
		} );

		expect( screen.getByText( 'Option 3' ) ).toBeInTheDocument();
	} );

	it( 'toggles a group when it is clicked while browsing', async () => {
		renderControl();
		await openMenu();

		expect( screen.getByText( 'Option 1' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).not.toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'option', { name: 'Group 2' } )
		);

		expect( screen.getByText( 'Option 3' ) ).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'option', { name: 'Group 2' } )
		);

		expect( screen.queryByText( 'Option 3' ) ).not.toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'expands a group on the first click when React replays renders', async () => {
		renderControl( { searchable: true }, { wrapper: React.StrictMode } );
		await openMenu();
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Group 2' } )
		);

		expect(
			screen.getByRole( 'option', { name: 'Option 3' } )
		).toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'keeps the selected industry when toggling a group from a non-searchable field', async () => {
		renderControl( { value: options[ 1 ] } );
		await openMenu();
		await userEvent.keyboard( '{ArrowDown}{ArrowDown}{Enter}' );

		expect(
			screen.getByRole( 'option', { name: 'Option 3' } )
		).toBeInTheDocument();
		expect( getToggle() ).toHaveTextContent( 'Option 1' );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'toggles a highlighted group with Space in a non-searchable field', async () => {
		renderControl();
		await openMenu();
		await userEvent.keyboard( '{ArrowDown} ' );

		expect( screen.queryByText( 'Option 1' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Group 2' } )
		).toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'does not toggle a group when Space is part of a typeahead search', async () => {
		renderControl();
		await openMenu();
		await userEvent.keyboard( 'Group ' );

		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'closes the menu without toggling a highlighted group when focus leaves the field', async () => {
		render(
			<>
				<GroupedSelectControl
					label="Group select"
					options={ options }
					onChange={ onChange }
				/>
				<button type="button">After</button>
			</>
		);
		await openMenu();
		await userEvent.keyboard( '{ArrowDown}' );
		await userEvent.tab();

		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
		expect( onChange ).not.toHaveBeenCalled();

		await openMenu();

		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toBeInTheDocument();
	} );

	it( 'closes a non-searchable menu when the window loses focus', async () => {
		renderControl();
		await openMenu();

		// Switching to another app blurs the field with no element receiving focus.
		act( () => getToggle().blur() );

		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
	} );

	it( 'moves focus to the search field when a searchable menu opens', async () => {
		renderControl( { searchable: true } );
		await openMenu();

		expect( getSearch() ).toHaveFocus();
	} );

	it( 'shows matching groups as headings instead of options while searching', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option 1' );

		expect( screen.getByText( 'Group 1' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'option', { name: 'Group 1' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toHaveAccessibleDescription( 'Group 1' );
		// Options must belong to the listbox, not to a nested list.
		expect( screen.queryByRole( 'list' ) ).not.toBeInTheDocument();
	} );

	it( 'skips group headings when navigating search results with the keyboard', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.keyboard( '{ArrowDown}{Enter}' );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { selectedItem: options[ 1 ] } )
		);
	} );

	it( 'keeps the highlight on the right option after crossing several group headings', async () => {
		renderControl( { searchable: true } );
		await openMenu();

		const search = getSearch();
		await userEvent.type( search, 'Option' );
		await userEvent.keyboard( '{ArrowDown}{ArrowDown}{ArrowDown}' );

		const highlighted = screen.getByRole( 'option', { name: 'Option 3' } );
		expect( highlighted ).toHaveClass( 'is-highlighted' );
		expect( search ).toHaveAttribute(
			'aria-activedescendant',
			highlighted.id
		);

		await userEvent.keyboard( '{Enter}' );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { selectedItem: options[ 4 ] } )
		);
	} );

	it( 'moves the highlight up with ArrowUp and stops at the first result', async () => {
		renderControl( { searchable: true } );
		await openMenu();

		const search = getSearch();
		await userEvent.type( search, 'Option' );
		await userEvent.keyboard(
			'{ArrowDown}{ArrowDown}{ArrowDown}{ArrowUp}'
		);

		expect( search ).toHaveAttribute(
			'aria-activedescendant',
			screen.getByRole( 'option', { name: 'Option 2' } ).id
		);

		await userEvent.keyboard( '{ArrowUp}{ArrowUp}' );

		expect( search ).toHaveAttribute(
			'aria-activedescendant',
			screen.getByRole( 'option', { name: 'Option 1' } ).id
		);
	} );

	it( 'starts navigation at the first result after changing the search', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.hover(
			screen.getByRole( 'option', { name: 'Group 3' } )
		);
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.keyboard( '{ArrowDown}{Enter}' );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { selectedItem: options[ 1 ] } )
		);
	} );

	it( 'opens a searchable menu with ArrowDown from the field', async () => {
		renderControl( { searchable: true } );
		await userEvent.tab();
		await userEvent.keyboard( '{ArrowDown}' );

		expect( getSearch() ).toHaveFocus();
		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toBeInTheDocument();
	} );

	it( 'scrolls the highlighted result into view within its scrollable ancestors', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.keyboard( '{ArrowDown}{ArrowDown}{ArrowDown}' );

		expect( scrollIntoView ).toHaveBeenLastCalledWith( {
			block: 'nearest',
		} );
		expect(
			scrollIntoView.mock.instances[
				scrollIntoView.mock.instances.length - 1
			]
		).toBe( screen.getByRole( 'option', { name: 'Option 3' } ) );
	} );

	it( 'returns focus to the field after picking an option with the mouse', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Option 3' } )
		);

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( { selectedItem: options[ 4 ] } )
		);
		expect( getToggle() ).toHaveFocus();
	} );

	it( 'returns focus to the field after picking an option with Enter', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.keyboard( '{ArrowDown}{Enter}' );

		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
		expect( getToggle() ).toHaveFocus();
	} );

	it( 'returns focus to the field when the menu is closed with Escape', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.keyboard( '{Escape}' );

		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
		expect( getToggle() ).toHaveFocus();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'closes the menu and lets focus move on when Tab is pressed in the search field', async () => {
		render(
			<>
				<GroupedSelectControl
					label="Group select"
					options={ options }
					onChange={ onChange }
					searchable
				/>
				<button type="button">After</button>
			</>
		);
		await openMenu();
		// Not `userEvent.tab()`: the field unmounts on keydown, and jsdom does
		// not remember its position the way browsers do. An unprevented event
		// means the browser moves focus.
		expect( fireEvent.keyDown( getSearch(), { key: 'Tab' } ) ).toBe( true );

		expect( screen.queryByRole( 'option' ) ).not.toBeInTheDocument();
		expect( getToggle() ).not.toHaveFocus();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'toggles a group from the keyboard while browsing and keeps the menu open', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.keyboard(
			'{ArrowDown}{ArrowDown}{ArrowDown}{ArrowDown}{Enter}'
		);

		expect( screen.getByText( 'Option 3' ) ).toBeInTheDocument();
		expect( getSearch() ).toHaveFocus();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'ignores clicks on group headings while searching and keeps focus in the search field', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.type( getSearch(), 'Option' );
		await userEvent.click( screen.getByText( 'Group 1' ) );

		expect( onChange ).not.toHaveBeenCalled();
		expect( getSearch() ).toHaveFocus();
		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Option 2' } )
		).toBeInTheDocument();
	} );

	it( 'exposes the search field as a combobox that controls the list, outside of it', async () => {
		renderControl( { searchable: true } );
		await openMenu();

		const search = getSearch();
		const listbox = screen.getByRole( 'listbox' );
		expect( search ).toHaveAttribute( 'aria-controls', listbox.id );
		expect( search ).toHaveAttribute( 'aria-expanded', 'true' );
		expect( getToggle() ).toHaveAttribute( 'aria-controls', listbox.id );
		expect( listbox ).not.toContainElement( search );
		expect( listbox ).toHaveAccessibleName( 'Group select' );
	} );

	it( 'restores the browsing groups after clearing the search', async () => {
		renderControl( { searchable: true } );
		await openMenu();
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Group 2' } )
		);

		const search = getSearch();
		await userEvent.type( search, 'Option 5' );
		expect( screen.queryByText( 'Option 1' ) ).not.toBeInTheDocument();

		await userEvent.clear( search );

		expect( screen.getByText( 'Option 1' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Option 3' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 5' ) ).not.toBeInTheDocument();
	} );
} );
