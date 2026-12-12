/**
 * External dependencies
 */
import React, { useCallback, useEffect, useId, useRef, useState } from 'react';
import { check, chevronDown, chevronUp, Icon } from '@wordpress/icons';
import clsx from 'clsx';
import { __ } from '@wordpress/i18n';
import { useSelect, UseSelectState } from 'downshift';

/**
 * Internal dependencies
 */
import './style.scss';

export interface ListItem {
	key: string;
	name: string;
	group?: string;
	context?: string;
	className?: string;
	items?: string[];
}

// Downshift skips its own handler for an event marked this way.
const preventDownshiftDefault = ( event: React.SyntheticEvent ) => {
	(
		event.nativeEvent as Event & { preventDownshiftDefault?: boolean }
	 ).preventDownshiftDefault = true;
};

export interface GroupedSelectControlProps< ItemType > {
	label: string;
	options: ItemType[];
	value?: ItemType | null;
	placeholder?: string;
	searchable?: boolean;
	name?: string;
	className?: string;
	onChange?: ( changes: Partial< UseSelectState< ItemType > > ) => void;
}

const GroupedSelectControl = < ItemType extends ListItem >( {
	name,
	className,
	label,
	options: listItems,
	onChange: onSelectedItemChange,
	value,
	placeholder,
	searchable,
}: GroupedSelectControlProps< ItemType > ): JSX.Element => {
	const searchRef = useRef< HTMLInputElement >( null );
	const toggleButtonRef = useRef< HTMLButtonElement >( null );
	const instanceId = useId();
	const previousStateRef = useRef< {
		visibleItems: Set< string >;
	} >();
	const groupKeys = listItems
		.filter( ( item ) => item.items?.length )
		.map( ( group ) => group.key );

	const [ openedGroups, setOpenedGroups ] = useState(
		new Set( [ groupKeys[ 0 ] ] )
	);

	const [ visibleItems, setVisibleItems ] = useState(
		new Set( [ ...groupKeys, ...( listItems[ 0 ]?.items || [] ) ] )
	);

	const [ searchText, setSearchText ] = useState( '' );

	const itemsToRender = listItems.filter( ( item ) =>
		visibleItems.has( item.key )
	);

	// Groups only toggle their items, which search has already expanded, so
	// search results show them as headings that can't be highlighted or picked.
	const isSearching = searchText !== '';
	const selectableItems = isSearching
		? itemsToRender.filter( ( item ) => ! item.items )
		: itemsToRender;
	const getGroupHeadingId = ( groupKey: string ) =>
		`${ instanceId }-group-${ groupKey }`;
	const labelId = `${ instanceId }-label`;
	const searchLabelId = `${ instanceId }-search-label`;
	const menuId = `${ instanceId }-menu`;
	const getItemId = useCallback(
		( index: number ) => `${ instanceId }-item-${ index }`,
		[ instanceId ]
	);

	const toggleGroup = ( item: ItemType ) => {
		const nextOpenedGroups = new Set( openedGroups );
		const nextVisibleItems = new Set( visibleItems );
		if ( nextOpenedGroups.has( item.key ) ) {
			nextOpenedGroups.delete( item.key );
			item.items?.forEach( ( key ) => nextVisibleItems.delete( key ) );
		} else {
			nextOpenedGroups.add( item.key );
			item.items?.forEach( ( key ) => nextVisibleItems.add( key ) );
		}
		setOpenedGroups( nextOpenedGroups );
		setVisibleItems( nextVisibleItems );
	};

	const {
		isOpen,
		selectedItem,
		getToggleButtonProps,
		getMenuProps,
		getLabelProps,
		highlightedIndex,
		inputValue,
		getItemProps,
		setHighlightedIndex,
		selectItem,
		closeMenu,
	} = useSelect( {
		items: selectableItems,
		labelId,
		menuId,
		getItemId,
		// Scroll the modal as well as the list when a result is below its visible edge.
		scrollIntoView: ( node ) =>
			node?.scrollIntoView( { block: 'nearest' } ),
		itemToString: ( item ) => item?.name || '',
		selectedItem: value ?? null,
		onSelectedItemChange,
		onIsOpenChange: ( { isOpen: willOpen, type } ) => {
			// A picked option unmounts the focused search field with the menu.
			if (
				! willOpen &&
				( type === useSelect.stateChangeTypes.ItemClick ||
					type === useSelect.stateChangeTypes.FunctionSelectItem )
			) {
				toggleButtonRef.current?.focus();
			}
		},
		stateReducer: ( state, { changes, type } ) => {
			// Groups toggle from their click and key handlers, never as a
			// selection. Leaving the field still closes the menu.
			if ( changes.selectedItem?.items ) {
				return type === useSelect.stateChangeTypes.ToggleButtonBlur
					? { ...changes, selectedItem: state.selectedItem }
					: state;
			}

			// Picking an option from the search field closes the menu in the
			// same update, so Downshift still reports the selection.
			if (
				type === useSelect.stateChangeTypes.FunctionSelectItem &&
				changes.selectedItem
			) {
				return { ...changes, isOpen: false };
			}

			return changes;
		},
	} );

	const handleSearch = ( {
		target,
	}: React.ChangeEvent< HTMLInputElement > ) => {
		if ( ! previousStateRef.current ) {
			previousStateRef.current = {
				visibleItems,
			};
		}

		if ( target.value === '' ) {
			setVisibleItems( previousStateRef.current.visibleItems );
			previousStateRef.current = undefined;
		} else {
			const filteredItems = listItems.filter(
				( item ) =>
					item?.group &&
					`${ item.name } ${ item.context || '' }`
						.toLowerCase()
						.includes( target.value.toLowerCase() )
			);
			const filteredGroups = filteredItems.map(
				( item ): string => item?.group || ''
			);
			const filteredVisibleItems = new Set( [
				...filteredItems.map( ( i ) => i.key ),
				...filteredGroups,
			] );
			setVisibleItems( filteredVisibleItems );
		}

		setSearchText( target.value );
		setHighlightedIndex( -1 );
	};

	// Downshift keeps focus on the toggle button, so a searchable menu moves it
	// to the search field and drives the list from there.
	useEffect( () => {
		if ( isOpen && searchable ) {
			searchRef.current?.focus();
		}
	}, [ isOpen, searchable ] );

	const handleSearchKeyDown = (
		event: React.KeyboardEvent< HTMLInputElement >
	) => {
		const lastIndex = selectableItems.length - 1;

		switch ( event.key ) {
			case 'ArrowDown':
				event.preventDefault();
				if ( lastIndex >= 0 ) {
					setHighlightedIndex(
						Math.min( highlightedIndex + 1, lastIndex )
					);
				}
				break;
			case 'ArrowUp':
				event.preventDefault();
				if ( lastIndex >= 0 ) {
					setHighlightedIndex( Math.max( highlightedIndex - 1, 0 ) );
				}
				break;
			case 'Enter': {
				event.preventDefault();
				const item = selectableItems[ highlightedIndex ];
				if ( item?.items ) {
					toggleGroup( item );
				} else if ( item ) {
					selectItem( item );
				}
				break;
			}
			case 'Escape':
				// Also keeps the onboarding modal open. Tab closes the menu the
				// same way, so focus returns to the field here, not on close.
				event.preventDefault();
				closeMenu();
				toggleButtonRef.current?.focus();
				break;
			case 'Tab':
				closeMenu();
				break;
		}
	};

	// Downshift's menu element holds the search field too, so clicks on it count
	// as inside the menu. The list below it is the listbox the field controls.
	const menuProps = getMenuProps( {
		className: 'components-grouped-select-control__list',
		'aria-hidden': ! isOpen,
		id: undefined,
		role: undefined,
		'aria-labelledby': undefined,
	} );

	let optionIndex = -1;
	const rows = itemsToRender.map( ( item ) => {
		const isGroup = !! item.items;
		const isHeading = isSearching && isGroup;
		const index = isHeading ? -1 : ++optionIndex;
		const rowClassName = clsx(
			'components-grouped-select-control__item',
			item.className,
			{
				'is-highlighted': ! isHeading && index === highlightedIndex,
				'is-group': isGroup,
				'is-item': ! isGroup,
			}
		);
		const rowProps = isHeading
			? {
					id: getGroupHeadingId( item.key ),
					role: 'presentation',
					className: rowClassName,
					// Keeps focus in the search field, as Downshift does for options.
					onMouseDown: ( event: React.MouseEvent ) =>
						event.preventDefault(),
				}
			: getItemProps( {
					item,
					index,
					// A group toggles here, once per click. Downshift's change
					// callbacks can run twice for one click, when React replays it
					// after a pending pointer move.
					onClick: isGroup
						? ( event: React.MouseEvent ) => {
								preventDownshiftDefault( event );
								toggleGroup( item );
							}
						: undefined,
					'aria-describedby':
						isSearching && item.group
							? getGroupHeadingId( item.group )
							: undefined,
					className: rowClassName,
				} );

		return (
			<li key={ item.key } { ...rowProps }>
				<div className="components-grouped-select-control__item-content">
					{ item.name }
				</div>
				{ item.key === selectedItem?.key && <Icon icon={ check } /> }
				{ isGroup && (
					<Icon
						icon={
							isHeading || openedGroups.has( item.key )
								? chevronUp
								: chevronDown
						}
						size={ 18 }
					/>
				) }
			</li>
		);
	} );

	return (
		<div
			className={ clsx(
				'woopayments components-grouped-select-control',
				className
			) }
		>
			{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control */ }
			<label
				{ ...getLabelProps( {
					className: 'components-grouped-select-control__label',
				} ) }
			>
				{ label }
			</label>
			{ searchable && (
				<span id={ searchLabelId } hidden>
					{ __( 'Search', 'woocommerce' ) }
				</span>
			) }
			<button
				{ ...getToggleButtonProps( {
					ref: toggleButtonRef,
					type: 'button',
					onKeyDown: ( event: React.KeyboardEvent ) => {
						const item = selectableItems[ highlightedIndex ];
						// Space is a typeahead character while a search word is typed.
						if (
							isOpen &&
							item?.items &&
							( event.key === 'Enter' ||
								( event.key === ' ' && ! inputValue ) )
						) {
							event.preventDefault();
							preventDownshiftDefault( event );
							toggleGroup( item );
						}
					},
					// Downshift closes the menu when the button loses focus, so
					// focus moving into the search field must not count. Without a
					// search field, focus leaving the window would match it too.
					onBlur: ( event: React.FocusEvent ) => {
						if (
							searchRef.current &&
							event.relatedTarget === searchRef.current
						) {
							preventDownshiftDefault( event );
						}
					},
					className: clsx(
						'components-text-control__input components-grouped-select-control__button',
						{ placeholder: ! selectedItem?.name }
					),
					name,
				} ) }
			>
				<span className="components-grouped-select-control__button-value">
					{ selectedItem?.name || placeholder }
				</span>
				<Icon
					icon={ chevronDown }
					className="components-grouped-select-control__button-icon"
				/>
			</button>
			<div { ...menuProps }>
				{ isOpen && searchable && (
					<input
						className="components-grouped-select-control__search"
						ref={ searchRef }
						type="text"
						role="combobox"
						// Focus moves here when the menu opens, so the field
						// names the question it answers, then its purpose.
						aria-labelledby={ `${ labelId } ${ searchLabelId }` }
						aria-controls={ menuId }
						aria-expanded="true"
						aria-autocomplete="list"
						aria-activedescendant={
							selectableItems[ highlightedIndex ]
								? getItemId( highlightedIndex )
								: undefined
						}
						value={ searchText }
						onChange={ handleSearch }
						onKeyDown={ handleSearchKeyDown }
						tabIndex={ -1 }
						placeholder={ __( 'Search…', 'woocommerce' ) }
					/>
				) }
				<ul
					id={ menuId }
					role="listbox"
					aria-labelledby={ labelId }
					className="components-grouped-select-control__list-container"
				>
					{ isOpen && rows }
				</ul>
			</div>
		</div>
	);
};

export default GroupedSelectControl;
