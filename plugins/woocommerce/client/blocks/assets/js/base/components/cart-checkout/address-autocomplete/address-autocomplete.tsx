/**
 * External dependencies
 */
import {
	ValidatedTextInput,
	type ValidatedTextInputHandle,
} from '@woocommerce/blocks-components';
import type { ValidatedTextInputProps } from '@woocommerce/blocks-components/text-input/types';
import type {
	AddressAutocompleteResult,
	ServerAddressAutocompleteProvider,
} from '@woocommerce/types';
import { cartStore, checkoutStore } from '@woocommerce/block-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useState, useRef } from '@wordpress/element';
import { AddressFormType, getSettingWithCoercion } from '@woocommerce/settings';
import { useCheckoutAddress } from '@woocommerce/base-context';
import { usePresence } from '@woocommerce/base-hooks';

/**
 * Internal dependencies
 */
import './style.scss';
import { Suggestions } from './suggestions';
import { useUpdatePreferredAutocompleteProvider } from '../../../hooks/use-update-preferred-autocomplete-provider';

// Maximum gap (ms) between a keydown event and the resulting React onChange.
// After this window, userIsTypingRef resets to false so that programmatic
// value changes (e.g. late-arriving autofill) are not mistaken for typing.
const TYPING_RESET_MS = 200;

/**
 * Check whether an element is currently in the browser's autofill state.
 * Safari Contacts applies :-webkit-autofill during/after its fill.
 * Firefox does not support this selector and throws, so we catch that.
 */
function isAutofilled( el: HTMLInputElement ): boolean {
	try {
		return el.matches( ':-webkit-autofill' );
	} catch {
		return false;
	}
}

/**
 * Address Autocomplete component.
 *
 * @param props             - Props for the component.
 * @param props.addressType - Type of address ('billing' or 'shipping').
 * @param props.id          - ID for the input field.
 * @return Address Autocomplete component.
 */
export const AddressAutocomplete = ( {
	addressType,
	id,
	...props
}: { addressType: AddressFormType; id: string } & ValidatedTextInputProps ) => {
	// This hook will monitor for changes in country and update the provider accordingly.
	useUpdatePreferredAutocompleteProvider( addressType );

	const { useShippingAsBilling, useBillingAsShipping } = useCheckoutAddress();
	const inputRef = useRef< ValidatedTextInputHandle >( null );
	const observerRef = useRef< MutationObserver | null >( null );
	const serverProviders = getSettingWithCoercion<
		ServerAddressAutocompleteProvider[]
	>(
		'addressAutocompleteProviders',
		[],
		( type: unknown ): type is ServerAddressAutocompleteProvider[] => {
			if ( ! Array.isArray( type ) ) {
				return false;
			}

			return type.every( ( item ) => {
				return (
					typeof item.name === 'string' &&
					typeof item.id === 'string' &&
					typeof item.branding_html === 'string'
				);
			} );
		}
	);

	const { country, registeredProviders } = useSelect(
		( select ) => {
			const cartSelectors = select( cartStore );
			const checkoutSelectors = select( checkoutStore );
			const key =
				addressType === 'shipping'
					? 'shippingAddress'
					: 'billingAddress';
			const cartData = cartSelectors.getCartData();
			return {
				country: cartData?.[ key ]?.country || '',
				registeredProviders:
					checkoutSelectors.getRegisteredAutocompleteProviders() ||
					[],
			};
		},
		[ addressType ]
	);

	const { setActiveAddressAutocompleteProvider } =
		useDispatch( checkoutStore );
	const { setBillingAddress, setShippingAddress } = useDispatch( cartStore );
	const [ activeProviderBranding, setActiveProviderBranding ] =
		useState< string >( '' );

	const activeProvider = useSelect(
		( select ) => {
			return select( checkoutStore ).getActiveAutocompleteProvider(
				addressType
			);
		},
		[ addressType ]
	);

	// Used to set active provider on mount and when country changes.
	useEffect( () => {
		if ( ! window?.wc?.addressAutocomplete?.providers ) {
			return;
		}

		const activeProviderBrandingHtml =
			serverProviders.find( ( p ) => p.id === activeProvider )
				?.branding_html || '';
		setActiveProviderBranding( activeProviderBrandingHtml );
	}, [
		country,
		registeredProviders,
		setActiveAddressAutocompleteProvider,
		addressType,
		serverProviders,
		activeProvider,
	] );

	const [ suggestions, setSuggestions ] = useState<
		AddressAutocompleteResult[]
	>( [] );

	const [ searchValue, setSearchValue ] = useState( '' );
	const [ isSettingAddress, setIsSettingAddress ] = useState( false );
	const suppressSearchTimeoutRef = useRef< NodeJS.Timeout | null >( null );

	// Tracks whether the current value change originated from the user typing
	// (as opposed to browser autofill). Browser autofill fires onChange but
	// does NOT fire keydown events, and its native input event has
	// inputType "insertReplacementText" rather than "insertText".
	const userIsTypingRef = useRef( false );
	const typingTimeoutRef = useRef< NodeJS.Timeout | null >( null );
	const autofillDetectedRef = useRef( false );
	const searchGenerationRef = useRef( 0 );

	// Trigger search when searchValue changes
	useEffect( () => {
		if (
			isSettingAddress ||
			searchValue.length < 3 ||
			suppressSearchTimeoutRef.current
		) {
			setSuggestions( [] );
			return;
		}

		// Do autocomplete search.
		const provider =
			window?.wc?.addressAutocomplete?.activeProvider?.[
				addressType as 'shipping' | 'billing'
			];

		if ( provider ) {
			const generation = ++searchGenerationRef.current;
			provider
				.search( searchValue, country )
				.then( ( results ) => {
					// Discard stale results from a superseded search.
					if ( generation !== searchGenerationRef.current ) {
						return;
					}

					// Discard results if the field entered browser autofill
					// state while the search was in-flight (Safari Contacts).
					const el = inputRef.current?.inputRef?.current;
					if ( el && isAutofilled( el ) ) {
						setSuggestions( [] );
						return;
					}

					if ( results && results.length ) {
						setSuggestions( results );
					} else {
						setSuggestions( [] );
					}
				} )
				.catch( () => {
					setSuggestions( [] );
				} );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- we only want to run this when searchValue changes, debouncedSearch is stable.
	}, [ searchValue ] );

	// Cleanup timeouts on unmount
	useEffect( () => {
		return () => {
			if ( suppressSearchTimeoutRef.current ) {
				clearTimeout( suppressSearchTimeoutRef.current );
			}
			if ( typingTimeoutRef.current ) {
				clearTimeout( typingTimeoutRef.current );
			}
		};
	}, [] );

	// Disable browser autocomplete when searching
	useEffect( () => {
		// Get the actual input element from the ref
		const inputElement = inputRef.current?.inputRef?.current;
		if ( ! inputElement ) {
			return;
		}

		// Create MutationObserver to enforce autocomplete="none"
		observerRef.current = new MutationObserver( () => {
			const disableAutofill =
				inputElement.getAttribute( 'data-disable-autocomplete' ) ===
				'on';

			// To prevent 1Password and browser autocomplete clashes, we disable 1Password on the address search field.
			// This is achieved by setting the data-1p-ignore attribute and refocusing on the field so that the new attribute takes effect.
			if ( disableAutofill ) {
				inputElement.setAttribute( 'data-1p-ignore', 'true' );
				inputElement.setAttribute( 'autocomplete', 'none' );
			} else {
				inputElement.removeAttribute( 'data-1p-ignore' );
				// An empty value is not valid autofill grammar; browsers
				// guess as if the attribute were absent.
				if ( props.autoComplete ) {
					inputElement.setAttribute(
						'autocomplete',
						props.autoComplete
					);
				} else {
					inputElement.removeAttribute( 'autocomplete' );
				}
			}

			const parentElement = inputElement.parentElement;
			if ( parentElement ) {
				// Store current focus state and cursor position
				const hasFocus =
					inputElement.ownerDocument.activeElement === inputElement;
				const selectionStart = inputElement.selectionStart;
				const selectionEnd = inputElement.selectionEnd;

				// Remove and re-add the element
				parentElement.appendChild(
					parentElement.removeChild( inputElement )
				);

				// Restore focus and cursor position if it had focus
				if ( hasFocus ) {
					inputElement.focus();
					if ( selectionStart !== null && selectionEnd !== null ) {
						inputElement.setSelectionRange(
							selectionStart,
							selectionEnd
						);
					}
				}
			}
		} );

		observerRef.current.observe( inputElement, {
			attributes: true,
			attributeFilter: [ 'data-disable-autocomplete' ],
		} );

		// Cleanup on unmount or when isSearching changes
		return () => {
			if ( observerRef.current ) {
				observerRef.current.disconnect();
				observerRef.current = null;
			}
		};
	}, [ props.autoComplete ] );

	// Detect browser autofill vs user typing via the native input event's
	// inputType property. Browser autofill produces "insertReplacementText"
	// while user typing produces "insertText" (or "insertCompositionText"
	// for CJK/IME input). This listener sets flags that addressChangeHandler
	// checks before triggering a provider search.
	useEffect( () => {
		const inputElement = inputRef.current?.inputRef?.current;
		if ( ! inputElement ) {
			return;
		}

		const handleNativeInput = ( event: Event ) => {
			const inputEvent = event as InputEvent;
			const { inputType } = inputEvent;

			if ( inputType === 'insertReplacementText' ) {
				// Browser autofill (Chrome/Firefox). Flag it so
				// addressChangeHandler suppresses the search.
				autofillDetectedRef.current = true;
			} else if ( inputType ) {
				// Any other known inputType is user-initiated (typing,
				// paste, drag-drop, IME, undo/redo, etc.).
				userIsTypingRef.current = true;
				if ( typingTimeoutRef.current ) {
					clearTimeout( typingTimeoutRef.current );
				}
				typingTimeoutRef.current = setTimeout( () => {
					userIsTypingRef.current = false;
				}, TYPING_RESET_MS );
			}
		};

		inputElement.addEventListener( 'input', handleNativeInput );
		return () => {
			inputElement.removeEventListener( 'input', handleNativeInput );
		};
	}, [] );

	// Keyboard changes apply immediately, so a list that a key closes does not animate out. Typing sets this back,
	// because a list that typing opens can close with a click or a blur.
	const [ isClosedByKey, setIsClosedByKey ] = useState( false );

	const addressChangeHandler = ( value: string ) => {
		props.onChange( value );

		// Don't trigger search when we're programmatically setting the address
		// or when search is temporarily suppressed after address selection.
		if ( isSettingAddress || suppressSearchTimeoutRef.current ) {
			return;
		}

		// Suppress search when browser autofill was detected via inputType
		// (Chrome/Firefox fire "insertReplacementText" for autofill).
		if ( autofillDetectedRef.current ) {
			autofillDetectedRef.current = false;
			setSearchValue( '' );
			setSuggestions( [] );
			return;
		}

		// Only trigger search when keyboard or IME activity preceded the
		// change. This is the fallback for browsers that don't support
		// inputType or :-webkit-autofill.
		if ( userIsTypingRef.current ) {
			setSearchValue( value );
			setIsClosedByKey( false );
		}
	};

	const [ selectedSuggestion, setSelectedSuggestion ] =
		useState< number >( -1 );

	const handleKeyDown = (
		event: React.KeyboardEvent< HTMLInputElement >
	) => {
		if ( suggestions.length === 0 ) {
			return;
		}

		if ( event.key === 'ArrowDown' ) {
			event.preventDefault();
			setSelectedSuggestion( ( prevIndex ) =>
				prevIndex < suggestions.length - 1 ? prevIndex + 1 : 0
			);
		} else if ( event.key === 'ArrowUp' ) {
			event.preventDefault();
			setSelectedSuggestion( ( prevIndex ) =>
				prevIndex > 0 ? prevIndex - 1 : suggestions.length - 1
			);
		} else if ( event.key === 'Enter' ) {
			event.preventDefault();
			if (
				selectedSuggestion >= 0 &&
				selectedSuggestion < suggestions.length
			) {
				const selected = suggestions[ selectedSuggestion ];
				const provider =
					window?.wc?.addressAutocomplete?.activeProvider?.[
						addressType
					];
				if ( provider ) {
					setIsClosedByKey( true );
					setIsSettingAddress( true );
					// Immediately suppress search to prevent any change events from triggering search
					suppressSearchTimeoutRef.current = setTimeout( () => {
						suppressSearchTimeoutRef.current = null;
					}, 1000 );
					void provider
						.select( selected.id, country )
						.then( ( address ) => {
							if ( addressType === 'shipping' ) {
								setShippingAddress( address );
								if ( useShippingAsBilling ) {
									setBillingAddress( address );
								}
							} else {
								setBillingAddress( address );
								if ( useBillingAsShipping ) {
									setShippingAddress( address );
								}
							}
						} )
						.finally( () => {
							// Clear suggestions.
							setIsSettingAddress( false );
							setSuggestions( [] );
							setSelectedSuggestion( -1 );
						} );
				}
			}
		} else if ( event.key === 'Escape' ) {
			setIsClosedByKey( true );
			setSuggestions( [] );
			setSelectedSuggestion( -1 );
		} else if ( event.key === 'Tab' ) {
			// Tab moves focus away, and the blur closes the list.
			setIsClosedByKey( true );
		}
	};

	const handleSuggestionClick = async ( suggestionId: string ) => {
		const provider =
			window?.wc?.addressAutocomplete?.activeProvider?.[ addressType ];
		if ( provider ) {
			setIsSettingAddress( true );
			// Immediately suppress search to prevent any change events from triggering search
			suppressSearchTimeoutRef.current = setTimeout( () => {
				suppressSearchTimeoutRef.current = null;
			}, 1000 );
			try {
				const address = await provider.select( suggestionId, country );
				if ( addressType === 'shipping' ) {
					setShippingAddress( address );
					if ( useShippingAsBilling ) {
						setBillingAddress( address );
					}
				} else {
					setBillingAddress( address );
					if ( useBillingAsShipping ) {
						setShippingAddress( address );
					}
				}
			} finally {
				// Clear suggestions.
				setIsSettingAddress( false );
				setSuggestions( [] );
				setSelectedSuggestion( -1 );
			}
		}
	};

	const handleBlur = () => {
		// Use a small delay to allow clicks on suggestions to register
		setTimeout( () => {
			// The field blurs and focuses again when the observer above re-adds it, which happens when the first
			// results arrive. Keep the list open if the field has focus again.
			const inputElement = inputRef.current?.inputRef?.current;
			if (
				inputElement &&
				inputElement.ownerDocument.activeElement === inputElement
			) {
				return;
			}
			setSuggestions( [] );
			setSelectedSuggestion( -1 );
		}, 200 );
	};

	const listId = `address-suggestions-${ addressType }-list`;
	const activeDescendantId =
		selectedSuggestion >= 0
			? `suggestion-item-${ addressType }-${ selectedSuggestion }`
			: undefined;

	// The list stays mounted while it slides back to the field.
	const presence = usePresence(
		searchValue.length >= 3 && suggestions.length > 0 ? suggestions : null,
		{ animate: ! isClosedByKey }
	);

	return (
		<div className="wc-block-components-address-autocomplete-container">
			<ValidatedTextInput
				{ ...props }
				id={ id }
				ref={ inputRef }
				onChange={ addressChangeHandler }
				onKeyDown={ handleKeyDown }
				onBlurCapture={ ( event ) => {
					props.onBlurCapture?.( event );
					handleBlur();
				} }
				aria-expanded={ suggestions.length > 0 }
				aria-owns={ suggestions.length > 0 ? listId : undefined }
				aria-activedescendant={ activeDescendantId }
				aria-autocomplete="list"
				role="combobox"
				data-disable-autocomplete={
					searchValue.length >= 3 ? 'on' : 'off'
				}
				icon={
					serverProviders.length > 0 ? (
						<div
							className="wc-block-components-address-autocomplete-icon"
							aria-hidden="true"
						></div>
					) : null
				}
			/>
			{ presence.value ? (
				<Suggestions
					selectedSuggestion={ selectedSuggestion }
					suggestions={ presence.value }
					branding={ activeProviderBranding }
					addressType={ addressType }
					onSuggestionClick={ handleSuggestionClick }
					isExiting={ presence.isExiting }
					containerRef={ presence.ref }
				/>
			) : null }
		</div>
	);
};
