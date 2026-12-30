/**
 * External dependencies
 */
import clsx from 'clsx';
import {
	useCombobox,
	UseComboboxState,
	UseComboboxStateChangeOptions,
	useMultipleSelection,
	GetInputPropsOptions,
} from 'downshift';
import { speak } from '@wordpress/a11y';
import { useDebounce, useInstanceId } from '@wordpress/compose';
import {
	useState,
	useEffect,
	createElement,
	Fragment,
	useRef,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chevronDown } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import {
	ChildrenType,
	DefaultItemType,
	getItemLabelType,
	getItemPropsType,
	getItemValueType,
} from './types';
import { SelectedItems } from './selected-items';
import { ComboBox } from './combo-box';
import { Menu } from './menu';
import { MenuItem } from './menu-item';
import { SuffixIcon } from './suffix-icon';
import {
	defaultGetItemLabel,
	defaultGetItemValue,
	defaultGetFilteredItems,
} from './utils';

export type SelectControlProps< ItemType > = {
	children?: ChildrenType< ItemType >;
	items: ItemType[];
	label: string | JSX.Element;
	getItemLabel?: getItemLabelType< ItemType >;
	getItemValue?: getItemValueType< ItemType >;
	getFilteredItems?: (
		allItems: ItemType[],
		inputValue: string,
		selectedItems: ItemType[],
		getItemLabel: getItemLabelType< ItemType >
	) => ItemType[];
	hasExternalTags?: boolean;
	multiple?: boolean;
	onInputChange?: (
		value: string | undefined,
		changes: Partial< Omit< UseComboboxState< ItemType >, 'inputValue' > >
	) => void;
	onRemove?: ( item: ItemType ) => void;
	onSelect?: ( selected: ItemType ) => void;
	onKeyDown?: ( e: KeyboardEvent ) => void;
	onFocus?: ( data: { inputValue: string } ) => void;
	onBlur?: ( data: { inputValue: string } ) => void;
	stateReducer?: (
		state: UseComboboxState< ItemType | null >,
		actionAndChanges: UseComboboxStateChangeOptions< ItemType | null >
	) => Partial< UseComboboxState< ItemType | null > >;
	placeholder?: string;
	selected: ItemType | ItemType[] | null;
	className?: string;
	disabled?: boolean;
	inputProps?: GetInputPropsOptions;
	suffix?: JSX.Element | null;
	showToggleButton?: boolean;
	readOnlyWhenClosed?: boolean;

	/**
	 * Opens the menu when the input receives focus, which Downshift does not do.
	 *
	 * @default false
	 */
	__experimentalOpenMenuOnFocus?: boolean;
};

export const selectControlStateChangeTypes = useCombobox.stateChangeTypes;

function SelectControl< ItemType = DefaultItemType >( {
	getItemLabel = defaultGetItemLabel,
	getItemValue = defaultGetItemValue,
	hasExternalTags = false,
	children = ( {
		items: renderItems,
		highlightedIndex,
		getItemProps,
		getMenuProps,
		isOpen,
	} ) => {
		return (
			<Menu getMenuProps={ getMenuProps } isOpen={ isOpen }>
				{ renderItems.map( ( item, index: number ) => (
					<MenuItem
						key={ `${ getItemValue( item ) }${ index }` }
						index={ index }
						isActive={ highlightedIndex === index }
						item={ item }
						getItemProps={ getItemProps }
					>
						{ getItemLabel( item ) }
					</MenuItem>
				) ) }
			</Menu>
		);
	},
	multiple = false,
	items,
	label,
	getFilteredItems = defaultGetFilteredItems,
	onInputChange = () => null,
	onRemove = () => null,
	onSelect = () => null,
	onFocus = () => null,
	onBlur = () => null,
	onKeyDown = () => null,
	stateReducer = ( state, actionAndChanges ) => actionAndChanges.changes,
	placeholder,
	selected,
	className,
	disabled,
	inputProps = {},
	suffix = <SuffixIcon icon={ chevronDown } />,
	showToggleButton = false,
	readOnlyWhenClosed = true,
	__experimentalOpenMenuOnFocus = false,
}: SelectControlProps< ItemType > ) {
	const [ isFocused, setIsFocused ] = useState( false );
	const [ inputValue, setInputValue ] = useState( '' );
	const instanceId = useInstanceId(
		SelectControl,
		'woocommerce-experimental-select-control'
	) as string;

	const innerInputClassName =
		'woocommerce-experimental-select-control__input';

	const selectControlWrapperRef = useRef< HTMLDivElement >( null );

	let selectedItems = selected === null ? [] : selected;
	selectedItems = Array.isArray( selectedItems )
		? selectedItems
		: [ selectedItems ].filter( Boolean );
	const singleSelectedItem =
		! multiple && selectedItems.length ? selectedItems[ 0 ] : null;
	const filteredItems = getFilteredItems(
		items,
		inputValue,
		selectedItems,
		getItemLabel
	);
	const { getSelectedItemProps, getDropdownProps, setActiveIndex } =
		useMultipleSelection( { selectedItems } );

	const disabledItems = useRef( new Set< ItemType | null >() );
	const isEnabled = ( item: ItemType ) => ! disabledItems.current.has( item );
	const blurredItem = useRef< ItemType >();
	// React can replay a selection when another update was pending, and Downshift
	// then applies it again. Every user action resets this to select only once.
	const isSelectionReported = useRef( false );

	const {
		isOpen,
		getLabelProps,
		getMenuProps,
		getToggleButtonProps,
		getInputProps,
		highlightedIndex,
		getItemProps: getDownshiftItemProps,
		selectItem,
		openMenu,
		closeMenu,
		setHighlightedIndex,
		setInputValue: setDownshiftInputValue,
	} = useCombobox< ItemType | null >( {
		id: instanceId,
		initialSelectedItem: singleSelectedItem,
		inputValue,
		items: filteredItems,
		isItemDisabled: ( item ) => disabledItems.current.has( item ),
		selectedItem: multiple ? null : singleSelectedItem,
		itemToString: getItemLabel,
		onSelectedItemChange: ( { selectedItem, highlightedIndex: index } ) => {
			isSelectionReported.current = true;
			if ( selectedItem ) {
				onSelect( selectedItem );
				if ( ! multiple ) {
					// Downshift only notices that `selected` did not follow the selection on
					// its next update, so trigger one to restore the text.
					setHighlightedIndex( index as number );
				}
			} else if ( singleSelectedItem ) {
				onRemove( singleSelectedItem );
			}
		},
		onInputValueChange: ( { inputValue: value, ...changes } ) => {
			if ( value !== undefined ) {
				setInputValue( value );
				onInputChange( value, changes );
			}
		},
		stateReducer: ( state, actionAndChanges ) => {
			const { type } = actionAndChanges;
			let { changes } = actionAndChanges;
			let newChanges;
			switch ( type ) {
				case selectControlStateChangeTypes.InputClick:
					// Clicking the input must not toggle the menu.
					return state;
				case selectControlStateChangeTypes.InputBlur:
					if ( actionAndChanges.selectItem && blurredItem.current ) {
						// `onBlur` may have changed the items that Downshift selects from.
						changes = {
							...changes,
							selectedItem: blurredItem.current,
							inputValue: getItemLabel( blurredItem.current ),
						};
					}
					// Set input back to selected item if there is a selected item, blank otherwise.
					newChanges = {
						...changes,
						selectedItem:
							! changes.inputValue?.length && ! multiple
								? null
								: changes.selectedItem,
						inputValue:
							changes.selectedItem === state.selectedItem &&
							changes.inputValue?.length &&
							! multiple
								? getItemLabel( singleSelectedItem )
								: '',
					};
					break;
				case selectControlStateChangeTypes.ControlledPropUpdatedSelectedItem:
					if ( multiple ) {
						// The text is a new search, not the label of the selected item.
						changes = { ...changes, inputValue: state.inputValue };
					}
					break;
				case selectControlStateChangeTypes.InputKeyDownArrowDown:
				case selectControlStateChangeTypes.InputKeyDownArrowUp:
					if (
						! actionAndChanges.altKey &&
						changes.highlightedIndex === -1
					) {
						// Downshift highlights nothing when the selected item is not listed.
						changes = {
							...changes,
							highlightedIndex:
								type ===
								selectControlStateChangeTypes.InputKeyDownArrowDown
									? filteredItems.findIndex( isEnabled )
									: filteredItems.findLastIndex( isEnabled ),
						};
					}
				// falls through because Alt+Up selects.
				case selectControlStateChangeTypes.InputKeyDownEnter:
				case selectControlStateChangeTypes.FunctionSelectItem:
				case selectControlStateChangeTypes.ItemClick:
					if ( changes.selectedItem && multiple ) {
						newChanges = {
							...changes,
							inputValue: '',
						};
					}
					break;
				default:
					break;
			}
			const nextState = stateReducer( state, {
				...actionAndChanges,
				changes: newChanges ?? changes,
			} );
			const isReplay =
				isSelectionReported.current &&
				'selectedItem' in nextState &&
				nextState.selectedItem !== state.selectedItem;
			return isReplay
				? {
						...nextState,
						selectedItem: state.selectedItem,
						inputValue: state.inputValue,
					}
				: nextState;
		},
	} );

	useEffect( () => {
		if ( ! multiple ) {
			setDownshiftInputValue( getItemLabel( singleSelectedItem ) );
		}
	}, [ getItemLabel, multiple, setDownshiftInputValue, singleSelectedItem ] );

	if ( ! isOpen ) {
		disabledItems.current.clear();
	}

	// Downshift only takes disabled items through `isItemDisabled`, but custom
	// menus mark them with the `disabled` option of `getItemProps`.
	const getItemProps: getItemPropsType< ItemType > = ( {
		disabled: isDisabled,
		...options
	} ) => {
		const item = options.item ?? filteredItems[ options.index as number ];
		if ( isDisabled ) {
			disabledItems.current.add( item );
		} else {
			disabledItems.current.delete( item );
		}
		return {
			...getDownshiftItemProps( {
				...options,
				onClick: ( event ) => {
					isSelectionReported.current = false;
					options.onClick?.( event );
				},
			} ),
			disabled: isDisabled,
		};
	};

	// Only a rendered menu tells which items are disabled, so opening it can highlight one.
	useEffect( () => {
		if ( disabledItems.current.has( filteredItems[ highlightedIndex ] ) ) {
			setHighlightedIndex( filteredItems.findIndex( isEnabled ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ highlightedIndex, isOpen ] );

	// Downshift leaves announcements to its users.
	const debouncedSpeak = useDebounce( speak, 200 );
	const resultCount = filteredItems.length;
	const previousResultCount = useRef( resultCount );
	useEffect( () => {
		if ( ! isOpen ) {
			debouncedSpeak.cancel();
		} else if ( ! resultCount ) {
			debouncedSpeak( __( 'No results.', 'woocommerce' ) );
		} else if ( resultCount !== previousResultCount.current ) {
			debouncedSpeak(
				sprintf(
					// translators: %d: number of results.
					_n(
						'%d result found, use up and down arrow keys to navigate.',
						'%d results found, use up and down arrow keys to navigate.',
						resultCount,
						'woocommerce'
					),
					resultCount
				)
			);
		}
		previousResultCount.current = resultCount;
	}, [ debouncedSpeak, isOpen, resultCount ] );

	const previousSelectedItems = useRef( selectedItems );
	useEffect( () => {
		const removedItem = previousSelectedItems.current.find(
			( item ) => ! selectedItems.includes( item )
		);
		if (
			removedItem &&
			selectedItems.length < previousSelectedItems.current.length
		) {
			speak(
				sprintf(
					// translators: %s: name of the removed item.
					__( '%s has been removed.', 'woocommerce' ),
					getItemLabel( removedItem )
				)
			);
		} else if (
			singleSelectedItem &&
			getItemLabel( singleSelectedItem ) !==
				getItemLabel( previousSelectedItems.current[ 0 ] ?? null )
		) {
			speak(
				sprintf(
					// translators: %s: name of the selected item.
					__( '%s has been selected.', 'woocommerce' ),
					getItemLabel( singleSelectedItem )
				)
			);
		}
		previousSelectedItems.current = selectedItems;
	} );

	const isEventOutside = ( event: React.FocusEvent ) => {
		const selectControlWrapperElement = selectControlWrapperRef.current;
		const menuElement = document.getElementById( `${ instanceId }-menu` );
		const parentPopoverMenuElement = menuElement?.closest(
			'.woocommerce-experimental-select-control__popover-menu'
		);

		return (
			! selectControlWrapperElement?.contains( event.relatedTarget ) &&
			! parentPopoverMenuElement?.contains( event.relatedTarget )
		);
	};

	const onRemoveItem = ( item: ItemType ) => {
		selectItem( null );
		if ( selectedItems.indexOf( item ) === selectedItems.length - 1 ) {
			setActiveIndex( selectedItems.length - 2 );
		}
		onRemove( item );
	};

	const isReadOnly = readOnlyWhenClosed && ! isOpen && ! isFocused;

	const selectedItemTags = multiple ? (
		<SelectedItems
			items={ selectedItems }
			isReadOnly={ isReadOnly }
			getItemLabel={ getItemLabel }
			getItemValue={ getItemValue }
			getSelectedItemProps={ getSelectedItemProps }
			onRemove={ onRemoveItem }
		/>
	) : null;

	return (
		<div
			id={ instanceId }
			ref={ selectControlWrapperRef }
			className={ clsx(
				'woocommerce-experimental-select-control',
				className,
				{
					'is-read-only': isReadOnly,
					'is-focused': isFocused,
					'is-multiple': multiple,
					'has-selected-items': selectedItems.length,
				}
			) }
		>
			{ /* Downshift's getLabelProps handles the necessary label attributes. */ }
			{ /* eslint-disable jsx-a11y/label-has-associated-control */ }
			{ label && (
				<label
					{ ...getLabelProps() }
					className="woocommerce-experimental-select-control__label"
				>
					{ label }
				</label>
			) }
			{ /* eslint-enable jsx-a11y/label-has-associated-control */ }
			<ComboBox
				comboBoxProps={ {} }
				getToggleButtonProps={ getToggleButtonProps }
				inputProps={ getInputProps( {
					...getDropdownProps( {
						preventKeyAction: isOpen,
					} ),
					className: innerInputClassName,
					onFocus: () => {
						setIsFocused( true );
						onFocus( { inputValue } );
						if ( __experimentalOpenMenuOnFocus ) {
							openMenu();
						}
					},
					onBlur: ( event: React.FocusEvent ) => {
						isSelectionReported.current = false;
						blurredItem.current = filteredItems[ highlightedIndex ];
						if ( isEventOutside( event ) ) {
							setIsFocused( false );
							onBlur( { inputValue } );
						}
					},
					onChange: () => {
						isSelectionReported.current = false;
					},
					placeholder,
					disabled,
					...inputProps,
					onKeyDown: ( event: React.KeyboardEvent ) => {
						isSelectionReported.current = false;
						if ( event.key === 'Enter' && highlightedIndex < 0 ) {
							// Without a highlighted item, Enter must not close the menu or block form submission.
							Object.assign( event.nativeEvent, {
								preventDownshiftDefault: true,
							} );
						}
						( inputProps.onKeyDown ?? onKeyDown )(
							event as React.KeyboardEvent< HTMLInputElement > &
								KeyboardEvent
						);
					},
				} ) }
				suffix={ suffix }
				showToggleButton={ showToggleButton }
			>
				<>
					{ children( {
						items: filteredItems,
						highlightedIndex,
						getItemProps,
						getMenuProps,
						isOpen,
						getItemLabel,
						getItemValue,
						selectItem: ( item ) => {
							isSelectionReported.current = false;
							selectItem( item );
						},
						setInputValue,
						openMenu,
						closeMenu,
					} ) }
					{ ! hasExternalTags && selectedItemTags }
				</>
			</ComboBox>

			{ hasExternalTags && selectedItemTags }
		</div>
	);
}

export { SelectControl };
