/**
 * External dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	createPortal,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import type { FormEvent, KeyboardEvent as ReactKeyboardEvent } from 'react';

/**
 * Internal dependencies
 */
import { config, SearchResult, withSearch } from './config';

type SearchResponse = { results: SearchResult[]; total: number };

const MIN_QUERY_LENGTH = 2;
const DEBOUNCE_MS = 200;

const Highlighted = ( {
	text,
	ranges = [],
}: {
	text: string;
	ranges?: Array< [ number, number ] >;
} ) => {
	const pieces = [];
	let position = 0;
	ranges.forEach( ( [ start, length ], index ) => {
		pieces.push( text.slice( position, start ) );
		pieces.push(
			<mark key={ index }>{ text.slice( start, start + length ) }</mark>
		);
		position = start + length;
	} );
	pieces.push( text.slice( position ) );
	return <>{ pieces }</>;
};

export const SearchBox = () => {
	const [ value, setValue ] = useState( config.query );
	const [ scope, setScope ] = useState( config.scope );
	const [ response, setResponse ] = useState< SearchResponse | null >( null );
	const [ isOpen, setIsOpen ] = useState( false );
	const [ activeIndex, setActiveIndex ] = useState( -1 );
	const [ position, setPosition ] = useState( { top: 0, right: 0 } );
	const hasTyped = useRef( false );
	const wrapperRef = useRef< HTMLFormElement >( null );
	const inputRef = useRef< HTMLInputElement >( null );
	const dropdownRef = useRef< HTMLDivElement >( null );

	const query = value.trim();
	const results = response?.results ?? [];
	// The last option of the list is the link to the full results screen.
	const optionsCount = results.length ? results.length + 1 : 0;

	useEffect( () => {
		if ( ! hasTyped.current || query.length < MIN_QUERY_LENGTH ) {
			setResponse( null );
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
					setResponse( found );
					setActiveIndex( -1 );
					setIsOpen( true );
					speak(
						found.total
							? sprintf(
									/* translators: %d: number of results. */
									_n(
										'%d result found. Use the up and down arrow keys to navigate.',
										'%d results found. Use the up and down arrow keys to navigate.',
										found.total,
										'woocommerce'
									),
									found.total
								)
							: __( 'No settings found.', 'woocommerce' )
					);
				} )
				.catch( () => {} );
		}, DEBOUNCE_MS );

		return () => {
			clearTimeout( timer );
			controller.abort();
		};
	}, [ query, scope ] );

	// The header can clip its content, so the dropdown is rendered in the body, below the search box.
	const updatePosition = useCallback( () => {
		const rect = wrapperRef.current?.getBoundingClientRect();
		if ( rect ) {
			setPosition( {
				top: rect.bottom + 4,
				right: Math.max( 8, window.innerWidth - rect.right ),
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
			if (
				! wrapperRef.current?.contains( target ) &&
				! dropdownRef.current?.contains( target )
			) {
				setIsOpen( false );
			}
		};
		window.addEventListener( 'resize', updatePosition );
		document.addEventListener( 'mousedown', closeOnOutsideClick );
		return () => {
			window.removeEventListener( 'resize', updatePosition );
			document.removeEventListener( 'mousedown', closeOnOutsideClick );
		};
	}, [ isOpen, updatePosition ] );

	// "/" focuses the search box, unless the user is typing somewhere else.
	useEffect( () => {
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
			? withSearch( results[ index ].url, query, scope )
			: getResultsUrl();

	const onKeyDown = ( event: ReactKeyboardEvent< HTMLInputElement > ) => {
		if ( event.key === 'Escape' ) {
			setIsOpen( false );
			return;
		}
		if ( ! optionsCount ) {
			return;
		}
		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			const step = event.key === 'ArrowDown' ? 1 : -1;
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
		window.location.href =
			isOpen && activeIndex >= 0
				? getOptionUrl( activeIndex )
				: getResultsUrl();
	};

	// Choosing where to search runs the search again: the results screen is reloaded, the dropdown is refreshed.
	const onScopeChange = ( newScope: string ) => {
		setScope( newScope );
		if ( query === '' ) {
			return;
		}
		if ( config.isResults ) {
			window.location.href = getResultsUrl( newScope );
			return;
		}
		hasTyped.current = true;
		setIsOpen( true );
	};

	const isDropdownShown =
		isOpen && response !== null && query.length >= MIN_QUERY_LENGTH;

	return (
		<form
			className="wc-settings-search-box wc-settings-prevent-change-event"
			role="search"
			ref={ wrapperRef }
			onSubmit={ onSubmit }
		>
			<label htmlFor="wc-settings-search-input">
				{ __( 'Search Settings', 'woocommerce' ) }
			</label>
			<input
				id="wc-settings-search-input"
				ref={ inputRef }
				type="search"
				role="combobox"
				autoComplete="off"
				aria-autocomplete="list"
				aria-expanded={ isDropdownShown }
				aria-controls="wc-settings-search-dropdown"
				aria-activedescendant={
					isDropdownShown && activeIndex >= 0
						? `wc-settings-search-option-${ activeIndex }`
						: undefined
				}
				value={ value }
				onChange={ ( event ) => {
					hasTyped.current = true;
					setValue( event.target.value );
				} }
				onFocus={ () => setIsOpen( true ) }
				onKeyDown={ onKeyDown }
			/>
			<select
				aria-label={ __( 'Search in', 'woocommerce' ) }
				value={ scope }
				onChange={ ( event ) => onScopeChange( event.target.value ) }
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
						id="wc-settings-search-dropdown"
						ref={ dropdownRef }
						style={ position }
					>
						{ results.length === 0 && (
							<p className="wc-settings-search-dropdown__empty">
								{ __( 'No settings found.', 'woocommerce' ) }
							</p>
						) }
						{ results.length > 0 && (
							<ul role="listbox">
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
												{ result.breadcrumb
													.slice( 0, -1 )
													.map(
														( crumb ) => crumb.label
													)
													.join( ' › ' ) ||
													__(
														'Settings',
														'woocommerce'
													) }
											</span>
											<span className="wc-settings-search-dropdown__title">
												<Highlighted
													text={ result.title }
													ranges={
														result.highlights.title
													}
												/>
												{ config.showBadges && (
													<span className="wc-settings-search-badge">
														{
															config.kindLabels[
																result.kind
															]
														}
													</span>
												) }
											</span>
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
