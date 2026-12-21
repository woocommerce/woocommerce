/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { speak } from '@wordpress/a11y';
import { createElement, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { SelectControl } from '../';
import type { SelectControlProps } from '../select-control';
import type { DefaultItemType } from '../types';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

const items = [ 'Apple', 'Pear', 'Orange' ].map( ( label ) => ( {
	label,
	value: label.toLowerCase(),
} ) );

type ControlledProps = Partial< SelectControlProps< DefaultItemType > > & {
	initial?: DefaultItemType | DefaultItemType[] | null;
};

const Controlled = ( { initial = null, ...props }: ControlledProps ) => {
	const [ selected, setSelected ] = useState( initial );
	return (
		<SelectControl< DefaultItemType >
			label="Fruit"
			items={ items }
			multiple={ Array.isArray( selected ) }
			selected={ selected }
			onSelect={ ( item ) =>
				setSelected(
					Array.isArray( selected ) ? [ ...selected, item ] : item
				)
			}
			onRemove={ ( item ) =>
				setSelected(
					Array.isArray( selected )
						? selected.filter( ( i ) => i !== item )
						: null
				)
			}
			{ ...props }
		/>
	);
};

describe( 'SelectControl', () => {
	it( 'should render the default suffix if none is specified', () => {
		const { container } = render(
			<SelectControl label="Select" items={ [] } selected={ null } />
		);

		// We can't really determine if the correct suffix icon is being used
		// without checking against the SVG path, which would be brittle;
		// so, we just check if any suffix icon has been rendered
		expect(
			container.querySelector(
				'.woocommerce-experimental-select-control__suffix-icon'
			)
		).toBeInTheDocument();
	} );

	it( 'should render a custom suffix if one is specified', () => {
		const { getByText } = render(
			<SelectControl
				label="Select"
				items={ [] }
				selected={ null }
				suffix={ <div>custom suffix</div> }
			/>
		);

		expect( getByText( 'custom suffix' ) ).toBeInTheDocument();
	} );

	it( 'should render no suffix if null is specified', () => {
		const { container } = render(
			<SelectControl
				label="Select"
				items={ [] }
				selected={ null }
				suffix={ null }
			/>
		);

		expect(
			container.querySelector(
				'.woocommerce-experimental-select-control__suffix'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should put the combobox role and name on the input', () => {
		render( <Controlled /> );

		const input = screen.getByRole( 'combobox', { name: 'Fruit' } );
		expect( input.tagName ).toBe( 'INPUT' );
		expect( input ).toHaveAttribute( 'aria-expanded', 'false' );
	} );

	it( 'should not toggle the menu when the input is clicked', () => {
		const stateReducer = jest.fn( ( state, { changes } ) => changes );
		render( <Controlled stateReducer={ stateReducer } /> );

		userEvent.click( screen.getByRole( 'combobox' ) );
		expect( screen.queryAllByRole( 'option' ) ).toHaveLength( 0 );
		expect( stateReducer ).not.toHaveBeenCalled();
	} );

	it( 'should keep the menu open when an opening focus is followed by a click', () => {
		render( <Controlled __experimentalOpenMenuOnFocus /> );

		userEvent.click( screen.getByRole( 'combobox' ) );
		expect( screen.getAllByRole( 'option' ) ).toHaveLength( 3 );
	} );

	it( 'should leave Enter alone without a highlighted item and reset the text on blur', () => {
		render( <Controlled initial={ items[ 1 ] } /> );

		const input = screen.getByRole( 'combobox' );
		userEvent.type( input, 'x' );
		expect( input ).toHaveValue( 'Pearx' );
		// `fireEvent` returns false when the default action is prevented.
		expect( fireEvent.keyDown( input, { key: 'Enter' } ) ).toBe( true );
		expect( input ).toHaveAttribute( 'aria-expanded', 'true' );
		userEvent.tab();
		expect( input ).toHaveValue( 'Pear' );
	} );

	it( 'should select the highlighted item with Enter', () => {
		render( <Controlled /> );

		const input = screen.getByRole( 'combobox' );
		userEvent.type( input, '{arrowdown}{arrowdown}{enter}' );
		expect( input ).toHaveValue( 'Pear' );
		expect( speak ).toHaveBeenCalledWith( 'Pear has been selected.' );
	} );

	it( 'should report input text that comes from the selected prop once', () => {
		const onInputChange = jest.fn();
		const props = { label: 'Fruit', items, onInputChange };
		const { rerender } = render(
			<SelectControl { ...props } selected={ items[ 1 ] } />
		);
		expect( onInputChange.mock.calls.map( ( [ v ] ) => v ) ).toEqual( [
			'Pear',
		] );

		rerender( <SelectControl { ...props } selected={ items[ 2 ] } /> );
		expect( onInputChange.mock.calls.map( ( [ v ] ) => v ) ).toEqual( [
			'Pear',
			'Orange',
		] );
	} );

	it( 'should clear the text when Alt+Up selects one of multiple items', () => {
		render( <Controlled initial={ [] } /> );

		const input = screen.getByRole( 'combobox' );
		userEvent.type( input, 'app{arrowdown}' );
		fireEvent.keyDown( input, { key: 'ArrowUp', altKey: true } );
		expect(
			screen.getByRole( 'button', { name: /Apple/ } )
		).toBeInTheDocument();
		expect( input ).toHaveValue( '' );
	} );

	it.each( [
		[
			'item and index',
			( item: DefaultItemType, index: number ) => ( { item, index } ),
		],
		[
			'index only',
			( _: DefaultItemType, index: number ) => ( { index } ),
		],
	] )(
		'should skip items that a custom menu disables by %s',
		( _, getOptions ) => {
			const onSelect = jest.fn();
			render(
				<Controlled onSelect={ onSelect }>
					{ ( {
						items: menuItems,
						getItemProps,
						getMenuProps,
						isOpen,
					} ) => (
						<ul { ...getMenuProps() }>
							{ isOpen &&
								menuItems.map( ( item, index ) => (
									<li
										key={ item.value }
										{ ...getItemProps( {
											...getOptions( item, index ),
											disabled: item.value === 'pear',
										} ) }
									>
										{ item.label }
									</li>
								) ) }
						</ul>
					) }
				</Controlled>
			);

			const input = screen.getByRole( 'combobox' );
			userEvent.type( input, '{arrowdown}' );
			fireEvent.click( screen.getByRole( 'option', { name: 'Pear' } ) );
			expect( onSelect ).not.toHaveBeenCalled();
			userEvent.type( input, '{arrowdown}{enter}' );
			expect( onSelect ).toHaveBeenCalledWith( items[ 2 ] );
		}
	);

	it( 'should focus the previous tag and announce when the last tag is removed', () => {
		render( <Controlled initial={ items } readOnlyWhenClosed={ false } /> );

		userEvent.click( screen.getByRole( 'button', { name: /Orange/ } ) );
		expect(
			screen
				.getByRole( 'button', { name: /Pear/ } )
				.closest(
					'.woocommerce-experimental-select-control__selected-item'
				)
		).toHaveFocus();
		expect( speak ).toHaveBeenCalledWith( 'Orange has been removed.' );
	} );

	it( 'should select once when a click directly follows a mouse move', () => {
		const onSelect = jest.fn();
		render(
			<Controlled
				initial={ [] }
				onSelect={ onSelect }
				stateReducer={ ( state, { changes } ) => ( {
					...changes,
					isOpen: true,
				} ) }
			/>
		);

		userEvent.type( screen.getByRole( 'combobox' ), '{arrowdown}' );
		const option = screen.getByRole( 'option', { name: 'Pear' } );
		// One `act` keeps the mouse move pending when the click arrives.
		act( () => {
			[ 'mousemove', 'click' ].forEach( ( type ) =>
				option.dispatchEvent(
					new MouseEvent( type, { bubbles: true } )
				)
			);
		} );
		expect( onSelect ).toHaveBeenCalledTimes( 1 );

		fireEvent.click( screen.getByRole( 'option', { name: 'Pear' } ) );
		expect( onSelect ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'should announce the number of results', () => {
		jest.useFakeTimers();
		render( <Controlled /> );

		const input = screen.getByRole( 'combobox' );
		userEvent.type( input, 'pea' );
		act( () => void jest.advanceTimersByTime( 200 ) );
		expect( speak ).toHaveBeenLastCalledWith(
			'1 result found, use up and down arrow keys to navigate.'
		);
		userEvent.type( input, 'x' );
		act( () => void jest.advanceTimersByTime( 200 ) );
		expect( speak ).toHaveBeenLastCalledWith( 'No results.' );

		// Selecting before the delay ends drops the pending result count.
		userEvent.clear( input );
		userEvent.type( input, 'pea{arrowdown}{enter}' );
		act( () => void jest.advanceTimersByTime( 200 ) );
		expect( speak ).toHaveBeenLastCalledWith( 'Pear has been selected.' );
		jest.useRealTimers();
	} );
} );
