/**
 * External dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	createPortal,
	Fragment,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import type {
	FocusEvent,
	FormEvent,
	KeyboardEvent as ReactKeyboardEvent,
} from 'react';

/**
 * Internal dependencies
 */
import { config, SearchResult, withSearch } from './config';
import { goTo } from './navigation';

type SearchResponse = { results: SearchResult[]; total: number };

const MIN_QUERY_LENGTH = 2;
const DEBOUNCE_MS = 200;
// Longer than the search delay, so that typing is not talked over.
const ANNOUNCE_DELAY_MS = 500;
const LISTBOX_ID = 'wc-settings-search-listbox';
const SCOPE_HINT_ID = 'wc-settings-search-scope-hint';
// How many responses to remember, so that going back to an earlier text doesn't ask the server again.
const MAX_REMEMBERED_RESPONSES = 50;

const getUnavailableMessage = () =>
	__( 'The search is not available right now.', 'woocommerce' );

const Highlighted = ( {
	text,
	ranges = [],
}: {
	text: string;
	ranges?: Array< [ number, number ] >;
} ) => {
	const pieces = [];
	let position = 0;
	( config.markResults ? ranges : [] ).forEach(
		( [ start, length ], index ) => {
			pieces.push( text.slice( position, start ) );
			pieces.push(
				<mark key={ index }>
					{ text.slice( start, start + length ) }
				</mark>
			);
			position = start + length;
		}
	);
	pieces.push( text.slice( position ) );
	return <>{ pieces }</>;
};

export const SearchBox = () => {
	const [ value, setValue ] = useState( config.query );
	const [ scope, setScope ] = useState( config.scope );
	const [ response, setResponse ] = useState< SearchResponse | null >( null );
	// The search that the shown results are for: while the next ones are on their way it's not the text in the box.
	const [ shownSearch, setShownSearch ] = useState( { query: '', scope } );
	const [ hasFailed, setHasFailed ] = useState( false );
	const [ isOpen, setIsOpen ] = useState( false );
	const [ activeIndex, setActiveIndex ] = useState( -1 );
	const [ position, setPosition ] = useState( { top: 0, right: 0 } );
	const hasTyped = useRef( false );
	const isScopeSetWithKeyboard = useRef( false );
	const isDropdownPressed = useRef( false );
	// Whether the user closed the dropdown or left the search box: results that arrive later don't open it again.
	const isDismissed = useRef( false );
	const announceTimer = useRef< ReturnType< typeof setTimeout > >();
	const lastAnnouncement = useRef( '' );
	const isHintAnnounced = useRef( false );
	const wrapperRef = useRef< HTMLFormElement >( null );
	const inputRef = useRef< HTMLInputElement >( null );
	const dropdownRef = useRef< HTMLDivElement >( null );
	const responses = useRef( new Map< string, SearchResponse >() );

	const query = value.trim();
	const results = response?.results ?? [];
	// The last option of the list is the link to the full results screen.
	const optionsCount = results.length ? results.length + 1 : 0;

	// Tell screen reader users what was found, once they stop typing and only once for each search: the same
	// count for another text is still news.
	const announce = useCallback(
		( message: string, withHint: boolean, search: string ) => {
			clearTimeout( announceTimer.current );
			announceTimer.current = setTimeout( () => {
				const announcement = `${ search }\n${ message }`;
				if ( announcement === lastAnnouncement.current ) {
					return;
				}
				lastAnnouncement.current = announcement;
				if ( withHint && ! isHintAnnounced.current ) {
					isHintAnnounced.current = true;
					speak(
						message +
							' ' +
							__(
								'Use the up and down arrow keys to navigate.',
								'woocommerce'
							)
					);
					return;
				}
				speak( message );
			}, ANNOUNCE_DELAY_MS );
		},
		[]
	);

	useEffect( () => {
		// The count of a search that is no longer the current one is not news.
		clearTimeout( announceTimer.current );
		if (
			! config.previewEnabled ||
			! hasTyped.current ||
			query.length < MIN_QUERY_LENGTH
		) {
			setResponse( null );
			setHasFailed( false );
			// Typing the same search again announces it again.
			lastAnnouncement.current = '';
			return;
		}

		// The settings don't change while the page is open, so a response can be shown again as it is.
		const key = `${ scope }\n${ query }`;

		const show = ( found: SearchResponse ) => {
			setResponse( found );
			setShownSearch( { query, scope } );
			setHasFailed( false );
			setActiveIndex( -1 );
			if ( ! isDismissed.current ) {
				setIsOpen( true );
			}
			announce(
				found.total
					? sprintf(
							/* translators: %d: number of results. */
							_n(
								'%d result found.',
								'%d results found.',
								found.total,
								'woocommerce'
							),
							found.total
						)
					: __( 'No settings found.', 'woocommerce' ),
				found.total > 0,
				key
			);
		};

		const remembered = responses.current.get( key );
		if ( remembered ) {
			show( remembered );
			return;
		}

		const controller = new AbortController();
		const timer = setTimeout( () => {
			apiFetch< SearchResponse >( {
				path: addQueryArgs( config.restPath, {
					search: query,
					scope,
					per_page: config.dropdownLength,
				} ),
				signal: controller.signal,
			} )
				.then( ( found ) => {
					responses.current.set( key, found );
					if ( responses.current.size > MAX_REMEMBERED_RESPONSES ) {
						responses.current.delete(
							responses.current.keys().next().value as string
						);
					}
					show( found );
				} )
				.catch( ( error ) => {
					if ( error?.name === 'AbortError' ) {
						return;
					}
					// The results of an earlier search would be for another text.
					setResponse( null );
					setHasFailed( true );
					if ( ! isDismissed.current ) {
						setIsOpen( true );
					}
					announce( getUnavailableMessage(), false, key );
				} );
		}, DEBOUNCE_MS );

		return () => {
			clearTimeout( timer );
			controller.abort();
		};
	}, [ query, scope, announce ] );

	useEffect( () => () => clearTimeout( announceTimer.current ), [] );

	// The header can clip its content, so the dropdown is rendered in the body, below the search box.
	// Its position is relative to the page, so that it scrolls with the search box.
	const updatePosition = useCallback( () => {
		const rect = wrapperRef.current?.getBoundingClientRect();
		if ( rect ) {
			const pageWidth = document.documentElement.clientWidth;
			setPosition( {
				top: rect.bottom + window.scrollY + 4,
				right: Math.max( 8, pageWidth - rect.right - window.scrollX ),
			} );
		}
	}, [] );

	useEffect( () => {
		if ( ! isOpen ) {
			return;
		}
		updatePosition();

		const closeOnOutsideClick = ( event: MouseEvent ) => {
			const target = event.target as Node;
			isDropdownPressed.current =
				!! dropdownRef.current?.contains( target );
			if (
				! wrapperRef.current?.contains( target ) &&
				! isDropdownPressed.current
			) {
				isDismissed.current = true;
				setIsOpen( false );
			}
		};
		const releaseDropdown = () => {
			isDropdownPressed.current = false;
		};
		window.addEventListener( 'resize', updatePosition );
		document.addEventListener( 'mousedown', closeOnOutsideClick );
		document.addEventListener( 'mouseup', releaseDropdown );
		return () => {
			window.removeEventListener( 'resize', updatePosition );
			document.removeEventListener( 'mousedown', closeOnOutsideClick );
			document.removeEventListener( 'mouseup', releaseDropdown );
		};
	}, [ isOpen, updatePosition ] );

	// "/" focuses the search box, unless the user is typing somewhere else.
	useEffect( () => {
		if ( ! config.shortcutEnabled ) {
			return;
		}
		const focusOnSlash = ( event: KeyboardEvent ) => {
			const target = event.target as HTMLElement;
			const isTyping =
				target.isContentEditable ||
				[ 'INPUT', 'TEXTAREA', 'SELECT' ].includes( target.tagName );
			if (
				event.key === '/' &&
				! isTyping &&
				! event.ctrlKey &&
				! event.metaKey &&
				! event.altKey
			) {
				event.preventDefault();
				inputRef.current?.focus();
				inputRef.current?.select();
			}
		};
		document.addEventListener( 'keydown', focusOnSlash );
		return () => document.removeEventListener( 'keydown', focusOnSlash );
	}, [] );

	const getResultsUrl = ( inScope = scope ) =>
		withSearch( config.settingsUrl, query, inScope );

	const getOptionUrl = ( index: number ) =>
		index < results.length
			? withSearch(
					results[ index ].url,
					shownSearch.query,
					shownSearch.scope
				)
			: getResultsUrl();

	const onKeyDown = ( event: ReactKeyboardEvent< HTMLInputElement > ) => {
		// The keys belong to the input method while it composes a character.
		if ( event.nativeEvent.isComposing || event.keyCode === 229 ) {
			return;
		}
		if ( event.key === 'Escape' ) {
			isDismissed.current = true;
			setIsOpen( false );
			return;
		}
		if ( ! optionsCount ) {
			return;
		}
		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			const step = event.key === 'ArrowDown' ? 1 : -1;
			isDismissed.current = false;
			setIsOpen( true );
			// Position -1 is the text field itself: Enter there opens the full results screen.
			setActiveIndex(
				( ( activeIndex + 1 + step + optionsCount + 1 ) %
					( optionsCount + 1 ) ) -
					1
			);
		}
	};

	const onSubmit = ( event: FormEvent ) => {
		event.preventDefault();
		if ( query === '' ) {
			return;
		}
		goTo(
			isOpen && activeIndex >= 0
				? getOptionUrl( activeIndex )
				: getResultsUrl()
		);
	};

	// Choosing where to search runs the search again: the results screen is reloaded, the dropdown is refreshed.
	// With the keyboard the results screen is only reloaded on Enter, since in some browsers each press of an
	// arrow key chooses the next option, and reloading then would keep the others out of reach.
	const onScopeChange = ( newScope: string ) => {
		setScope( newScope );
		if ( query === '' ) {
			return;
		}
		if ( config.isResults ) {
			if ( ! isScopeSetWithKeyboard.current ) {
				goTo( getResultsUrl( newScope ) );
			}
			return;
		}
		hasTyped.current = true;
		// The option that was chosen is of the results of the previous place.
		setActiveIndex( -1 );
		isDismissed.current = false;
		setIsOpen( true );
	};

	const onScopeKeyDown = (
		event: ReactKeyboardEvent< HTMLSelectElement >
	) => {
		isScopeSetWithKeyboard.current = true;
		if ( event.key !== 'Enter' || ! config.isResults || query === '' ) {
			return;
		}
		// An open list of options takes the key to choose one, and that has to happen first.
		const select = event.currentTarget;
		setTimeout( () => {
			goTo( getResultsUrl( select.value ) );
		} );
	};

	// Close the dropdown when the focus leaves the search box. Clicking in the dropdown also takes the focus
	// away, in some browsers to nowhere, and closing it then would lose the click.
	const onBlur = ( event: FocusEvent< HTMLFormElement > ) => {
		const next = event.relatedTarget as Node | null;
		if (
			isDropdownPressed.current ||
			( next &&
				( wrapperRef.current?.contains( next ) ||
					dropdownRef.current?.contains( next ) ) )
		) {
			return;
		}
		isDismissed.current = true;
		setIsOpen( false );
	};

	const isDropdownShown =
		isOpen &&
		( response !== null || hasFailed ) &&
		query.length >= MIN_QUERY_LENGTH;
	const hasListbox = isDropdownShown && results.length > 0;

	return (
		<form
			className="wc-settings-search-box wc-settings-prevent-change-event"
			role="search"
			ref={ wrapperRef }
			onSubmit={ onSubmit }
			onBlur={ onBlur }
		>
			<label htmlFor="wc-settings-search-input">
				{ __( 'Search Settings', 'woocommerce' ) }
			</label>
			<input
				id="wc-settings-search-input"
				ref={ inputRef }
				type="search"
				autoComplete="off"
				{ ...( config.previewEnabled && {
					role: 'combobox',
					'aria-autocomplete': 'list' as const,
					'aria-expanded': hasListbox,
					'aria-controls': LISTBOX_ID,
				} ) }
				aria-keyshortcuts={ config.shortcutEnabled ? '/' : undefined }
				aria-activedescendant={
					hasListbox && activeIndex >= 0
						? `wc-settings-search-option-${ activeIndex }`
						: undefined
				}
				value={ value }
				onChange={ ( event ) => {
					hasTyped.current = true;
					isDismissed.current = false;
					// The option that was chosen is of the results of the previous text: until the new ones
					// arrive, Enter opens the full results screen.
					setActiveIndex( -1 );
					setValue( event.target.value );
				} }
				onFocus={ () => {
					isHintAnnounced.current = false;
					isDismissed.current = false;
					setIsOpen( true );
				} }
				onKeyDown={ onKeyDown }
			/>
			{ config.isResults && (
				<span id={ SCOPE_HINT_ID } className="screen-reader-text">
					{ __(
						'Press Enter to search again in the chosen place.',
						'woocommerce'
					) }
				</span>
			) }
			<select
				aria-label={ __( 'Search in', 'woocommerce' ) }
				aria-describedby={
					config.isResults ? SCOPE_HINT_ID : undefined
				}
				value={ scope }
				onChange={ ( event ) => onScopeChange( event.target.value ) }
				onKeyDown={ onScopeKeyDown }
				onPointerDown={ () => {
					isScopeSetWithKeyboard.current = false;
				} }
			>
				{ Object.entries( config.scopeLabels ).map(
					( [ id, label ] ) => (
						<option key={ id } value={ id }>
							{ label }
						</option>
					)
				) }
			</select>
			{ isDropdownShown &&
				createPortal(
					<div
						className="wc-settings-search-dropdown"
						ref={ dropdownRef }
						style={ position }
					>
						{ results.length === 0 && (
							<p className="wc-settings-search-dropdown__empty">
								{ hasFailed
									? getUnavailableMessage()
									: __(
											'No settings found.',
											'woocommerce'
										) }
							</p>
						) }
						{ results.length > 0 && (
							<ul
								role="listbox"
								id={ LISTBOX_ID }
								aria-label={ __(
									'Settings found',
									'woocommerce'
								) }
							>
								{ results.map( ( result, index ) => (
									<li
										key={ `${ result.kind }-${ result.url }-${ index }` }
										id={ `wc-settings-search-option-${ index }` }
										role="option"
										aria-selected={ index === activeIndex }
										className={
											index === activeIndex
												? 'is-active'
												: undefined
										}
									>
										<a
											href={ getOptionUrl( index ) }
											tabIndex={ -1 }
										>
											<span className="wc-settings-search-dropdown__location">
												{ result.breadcrumb.length > 1
													? result.breadcrumb
															.slice( 0, -1 )
															.map(
																(
																	crumb,
																	at
																) => (
																	<Fragment
																		key={
																			at
																		}
																	>
																		{ at >
																			0 && (
																			<>
																				{ ' ' }
																				<span aria-hidden="true">
																					›
																				</span>{ ' ' }
																			</>
																		) }
																		{
																			crumb.label
																		}
																	</Fragment>
																)
															)
													: __(
															'Settings',
															'woocommerce'
														) }
											</span>{ ' ' }
											<span className="wc-settings-search-dropdown__title">
												<Highlighted
													text={ result.title }
													ranges={
														result.highlights.title
													}
												/>
												{ config.showBadges && (
													<>
														{ ' ' }
														<span className="wc-settings-search-badge">
															{
																config
																	.kindLabels[
																	result.kind
																]
															}
														</span>
													</>
												) }
												{ config.showSourceBadges &&
													result.source_name && (
														<>
															{ ' ' }
															<span className="wc-settings-search-badge wc-settings-search-badge--source">
																{
																	result.source_name
																}
															</span>
														</>
													) }
											</span>
											{ result.description && ' ' }
											{ result.description && (
												<span className="wc-settings-search-dropdown__description">
													<Highlighted
														text={
															result.description
														}
														ranges={
															result.highlights
																.description
														}
													/>
												</span>
											) }
										</a>
									</li>
								) ) }
								<li
									id={ `wc-settings-search-option-${ results.length }` }
									role="option"
									aria-selected={
										activeIndex === results.length
									}
									className={
										'wc-settings-search-dropdown__all' +
										( activeIndex === results.length
											? ' is-active'
											: '' )
									}
								>
									<a href={ getResultsUrl() } tabIndex={ -1 }>
										{ sprintf(
											/* translators: %d: number of results. */
											_n(
												'See the %d result',
												'See all %d results',
												response?.total ?? 0,
												'woocommerce'
											),
											response?.total ?? 0
										) }
									</a>
								</li>
							</ul>
						) }
					</div>,
					document.body
				) }
		</form>
	);
};
