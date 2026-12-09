/**
 * What happens when a settings screen is opened from a search result: the setting is located and outlined,
 * the searched terms are marked in the whole screen, and a notice links back to the results.
 * Dismissing the notice turns the screen back into a regular settings screen.
 */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { removeQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { config, withSearch } from './config';

const TARGET_CLASS = 'wc-settings-search-target';
const HIGHLIGHT_NAME = 'wc-settings-search-term';
const NOTICE_CLASS = 'wc-settings-search-return';
const TOAST_CLASS = 'wc-settings-search-return-toast';
// Height of what stays fixed at the top of the window, which can cover the notice.
const FIXED_HEADER_PX = 100;
const PART_CLASS = 'wc-settings-search-target-part';
const FRAME_CLASS = 'wc-settings-search-target-frame';
const FRAME_MARGIN_PX = 8;
// Screens drawn with React show their content some time after the page loads.
const LOCATE_ATTEMPTS = 20;
const LOCATE_INTERVAL_MS = 250;
const REMARK_DELAY_MS = 300;
const EXPAND_DELAY_MS = 300;

/**
 * Lower-case a text and remove its diacritics without changing its length, so offsets stay valid in the original.
 */
const normalize = ( text: string ) => {
	let out = '';
	for ( const char of text ) {
		const base = char
			.normalize( 'NFD' )
			.replace( /[̀-ͯ]/g, '' )
			.toLowerCase();
		out +=
			base.length === char.length
				? base
				: ( base[ 0 ] || ' ' ).padEnd( char.length, ' ' );
	}
	return out;
};

const isWordChar = ( char: string | undefined ) =>
	!! char && /[\p{L}\p{N}_]/u.test( char );

/**
 * Split the searched text into terms, in the same way as the server does.
 */
const getTerms = ( query: string ) => {
	const terms: string[] = [];
	const matcher = /"([^"]+)"|(\S+)/g;
	let match;
	while ( ( match = matcher.exec( query ) ) ) {
		const term = normalize( match[ 1 ] || match[ 2 ] )
			.trim()
			.replace( /^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, '' );
		if ( term ) {
			terms.push( term );
		}
	}
	return terms;
};

/**
 * Mark the terms in the text of the screen where they start a word, using the CSS Custom Highlight API:
 * it paints text ranges without changing the document, so it's safe on screens drawn with React.
 * The tabs and the section links are navigation, not settings, so they are left alone as in the prototype.
 */
const markTerms = ( root: Element, terms: string[] ) => {
	if ( ! window.CSS?.highlights || typeof Highlight === 'undefined' ) {
		return;
	}

	const ranges: Range[] = [];
	const walker = document.createTreeWalker( root, NodeFilter.SHOW_TEXT, {
		acceptNode: ( node ) =>
			node.parentElement?.closest(
				`script, style, textarea, select, .nav-tab-wrapper, .subsubsub, .${ NOTICE_CLASS }`
			)
				? NodeFilter.FILTER_REJECT
				: NodeFilter.FILTER_ACCEPT,
	} );

	let node = walker.nextNode();
	while ( node ) {
		const text = normalize( node.nodeValue ?? '' );
		for ( const term of terms ) {
			let from = 0;
			let at = text.indexOf( term, from );
			while ( at !== -1 ) {
				if ( ! isWordChar( text[ at - 1 ] ) ) {
					const range = document.createRange();
					range.setStart( node, at );
					range.setEnd( node, at + term.length );
					ranges.push( range );
				}
				from = at + term.length;
				at = text.indexOf( term, from );
			}
		}
		node = walker.nextNode();
	}

	window.CSS.highlights.set( HIGHLIGHT_NAME, new Highlight( ...ranges ) );
};

/**
 * Find the elements to outline for the setting or group that the search result points to.
 */
const findTarget = ( root: Element ): HTMLElement[] => {
	// Items of search providers can tell where they are in the screen.
	if ( config.highlightSelector ) {
		let place: HTMLElement | null = null;
		try {
			place = root.querySelector< HTMLElement >(
				config.highlightSelector
			);
		} catch {
			// Not a valid selector: the other ways of finding the target are tried.
		}
		if ( place ) {
			return [ place ];
		}
	}

	const id = config.highlight;
	const escapedId = window.CSS.escape( id );
	const control = root.querySelector< HTMLElement >(
		`#${ escapedId }, [name="${ escapedId }"]:not([type="hidden"]), [name="${ escapedId }[]"]:not([type="hidden"])`
	);
	if ( control ) {
		return [ control.closest< HTMLElement >( 'tr' ) ?? control ];
	}

	// The new settings UI draws its fields without the ids of the classic one, and puts the id of
	// each setting on the element that holds it instead.
	const marked = root.querySelector< HTMLElement >(
		`[data-setting-id="${ escapedId }"]`
	);
	if ( marked ) {
		return [ marked ];
	}

	// Groups of settings have no id in the page: they are located by the text of their heading.
	if ( config.highlightTitle ) {
		// In the new settings UI a group is one element, marked with its id, that starts with its title.
		// The id goes first: the title of a group can be the start of the title of another.
		const groups = Array.from(
			root.querySelectorAll< HTMLElement >( '[data-settings-group-id]' )
		);
		const group =
			groups.find(
				( candidate ) =>
					candidate.dataset.settingsGroupId === config.highlight
			) ??
			groups.find( ( candidate ) =>
				candidate.textContent
					?.trim()
					.startsWith( config.highlightTitle )
			);
		if ( group ) {
			return [ group ];
		}

		const heading = Array.from(
			root.querySelectorAll< HTMLElement >( 'h2, h3' )
		).find(
			( candidate ) =>
				candidate.textContent?.trim() === config.highlightTitle
		);
		if ( heading ) {
			const elements = [ heading ];
			let next = heading.nextElementSibling as HTMLElement | null;
			while ( next && ! [ 'H2', 'H3' ].includes( next.tagName ) ) {
				elements.push( next );
				if ( next.tagName === 'TABLE' ) {
					break;
				}
				next = next.nextElementSibling as HTMLElement | null;
			}
			return elements;
		}
	}

	return [];
};

/**
 * Outline several elements as one: a frame is drawn over them, since they have no common parent of their own.
 * Returns the function that removes it.
 */
const frameElements = ( root: HTMLElement, elements: HTMLElement[] ) => {
	const frame = document.createElement( 'div' );
	frame.className = FRAME_CLASS;
	frame.setAttribute( 'aria-hidden', 'true' );
	root.classList.add( `${ FRAME_CLASS }-container` );
	root.append( frame );

	const place = () => {
		const rects = elements
			.map( ( element ) => element.getBoundingClientRect() )
			.filter( ( rect ) => rect.width > 0 || rect.height > 0 );
		frame.hidden = rects.length === 0;
		if ( frame.hidden ) {
			return;
		}
		const origin = root.getBoundingClientRect();
		const top = Math.min( ...rects.map( ( rect ) => rect.top ) );
		const bottom = Math.max( ...rects.map( ( rect ) => rect.bottom ) );
		const left = Math.min( ...rects.map( ( rect ) => rect.left ) );
		const right = Math.max( ...rects.map( ( rect ) => rect.right ) );
		frame.style.top = `${ top - origin.top - FRAME_MARGIN_PX }px`;
		frame.style.left = `${ left - origin.left - FRAME_MARGIN_PX }px`;
		frame.style.width = `${ right - left + 2 * FRAME_MARGIN_PX }px`;
		frame.style.height = `${ bottom - top + 2 * FRAME_MARGIN_PX }px`;
	};

	// Settings can appear, disappear or change size, for example when ticking a box shows more of them.
	const resizeObserver = new ResizeObserver( place );
	[ root, ...elements ].forEach( ( element ) =>
		resizeObserver.observe( element )
	);
	window.addEventListener( 'resize', place );
	place();

	return () => {
		resizeObserver.disconnect();
		window.removeEventListener( 'resize', place );
		root.classList.remove( `${ FRAME_CLASS }-container` );
		frame.remove();
	};
};

/**
 * Make a link back to the results. The arrow is decoration, so it's kept from being read aloud.
 */
const createBackLink = ( text: string ) => {
	const link = document.createElement( 'a' );
	link.href = withSearch( config.settingsUrl, config.query, config.scope );
	const arrow = document.createElement( 'span' );
	arrow.setAttribute( 'aria-hidden', 'true' );
	arrow.textContent = '← ';
	link.append( arrow, text );
	return link;
};

type ShownTarget = {
	// Where the focus was moved, or would have been.
	focusable: HTMLElement;
	hide: () => void;
};

/**
 * Outline the target and, unless the user is already doing something else, bring it into view and move the
 * focus to it.
 */
const showTarget = (
	root: HTMLElement,
	elements: HTMLElement[],
	isInterrupting: boolean
): ShownTarget => {
	// Only the rows of settings tables get a class to be outlined: a frame is drawn over anything else, since
	// a screen drawn with React would remove the class when it redraws the element.
	const isGroup = elements.length > 1;
	const isFramed = isGroup || elements[ 0 ].tagName !== 'TR';
	// With the highlighting turned off the target is only scrolled to, and the class is there for its scroll margin.
	const isOutlined = config.highlightEnabled;
	const className = isFramed || ! isOutlined ? PART_CLASS : TARGET_CLASS;
	elements.forEach( ( element ) => element.classList.add( className ) );
	const removeFrame =
		isFramed && isOutlined ? frameElements( root, elements ) : undefined;

	const first = elements[ 0 ];

	// What was searched can be inside a collapsed part of the screen.
	const expander = first.querySelector< HTMLElement >(
		':scope > button[aria-expanded="false"]'
	);
	expander?.click();

	// A row can be hidden until another setting is ticked: then its table is the closest thing to show.
	const visible =
		first.offsetParent === null
			? ( first.closest< HTMLElement >( 'table' ) ?? first )
			: first;
	const scroll = () =>
		visible.scrollIntoView( { block: isFramed ? 'start' : 'center' } );

	// The outline is not announced to assistive technology, moving the focus is. A heading or a block of text
	// can't take the focus on its own, so it's made able to for as long as it's the target.
	// The element with the id of the setting can be a heading, as the titles of the groups of a payment gateway.
	const controls = 'input:not([type="hidden"]), select, textarea, button';
	const control =
		first.id === config.highlight && first.matches( controls )
			? first
			: first.querySelector< HTMLElement >( controls );
	const focusable = control ?? first;
	const hasTemporaryTabIndex =
		! control && ! first.hasAttribute( 'tabindex' );
	if ( hasTemporaryTabIndex ) {
		first.setAttribute( 'tabindex', '-1' );
	}

	if ( ! isInterrupting ) {
		scroll();
		if ( expander ) {
			// The page gets longer once the part is expanded, so there's more room to scroll.
			setTimeout( scroll, EXPAND_DELAY_MS );
		}
		focusable.focus( { preventScroll: true } );
	}

	return {
		focusable,
		hide: () => {
			elements.forEach( ( element ) =>
				element.classList.remove( className )
			);
			if ( hasTemporaryTabIndex ) {
				first.removeAttribute( 'tabindex' );
			}
			removeFrame?.();
		},
	};
};

type Toast = { element: HTMLElement; remove: () => void };

/**
 * Show a small floating copy of the notice at the bottom of the window while the notice is scrolled out of view,
 * which is the usual case when the setting is far down the screen.
 */
const showToastWhileHidden = (
	notice: HTMLElement,
	onDismiss: () => void
): Toast | undefined => {
	if ( typeof IntersectionObserver === 'undefined' ) {
		return undefined;
	}

	const toast = document.createElement( 'div' );
	toast.className = TOAST_CLASS;
	toast.hidden = true;

	const link = createBackLink(
		sprintf(
			/* translators: %s: the searched text. */
			__( 'Back to search results for “%s”', 'woocommerce' ),
			config.query
		)
	);

	const dismiss = document.createElement( 'button' );
	dismiss.type = 'button';
	dismiss.className = `${ TOAST_CLASS }__dismiss`;
	dismiss.setAttribute(
		'aria-label',
		__(
			'Dismiss this notice and remove the search highlighting.',
			'woocommerce'
		)
	);
	dismiss.textContent = '×';
	dismiss.addEventListener( 'click', onDismiss );

	toast.append( link, dismiss );
	document.body.append( toast );

	const visibility = new IntersectionObserver(
		( [ entry ] ) => {
			toast.hidden = entry.isIntersecting;
		},
		{ rootMargin: `-${ FIXED_HEADER_PX }px 0px 0px 0px` }
	);
	visibility.observe( notice );

	return {
		element: toast,
		remove: () => {
			visibility.disconnect();
			toast.remove();
		},
	};
};

export const handleArrival = () => {
	const root = document.querySelector< HTMLElement >( '.wrap.woocommerce' );
	if (
		! root ||
		config.isResults ||
		( ! config.highlight && ! config.query )
	) {
		return;
	}

	const terms = config.highlightEnabled ? getTerms( config.query ) : [];
	let remarkTimer: ReturnType< typeof setTimeout >;
	let locateTimer: ReturnType< typeof setInterval > | undefined;
	let shown: ShownTarget | undefined;

	// On screens drawn with React the target can show up seconds after the page loads. By then the user can be
	// typing or clicking somewhere else, and is left alone.
	let hasUserActed = false;
	const noteUserAction = () => {
		hasUserActed = true;
	};
	const stopNotingUserActions = () => {
		document.removeEventListener( 'keydown', noteUserAction, true );
		document.removeEventListener( 'pointerdown', noteUserAction, true );
	};
	document.addEventListener( 'keydown', noteUserAction, true );
	document.addEventListener( 'pointerdown', noteUserAction, true );

	// The content of some screens changes after loading, so the marks are refreshed when that happens.
	const observer = new MutationObserver( () => {
		clearTimeout( remarkTimer );
		remarkTimer = setTimeout(
			() => markTerms( root, terms ),
			REMARK_DELAY_MS
		);
	} );
	if ( terms.length ) {
		markTerms( root, terms );
		observer.observe( root, {
			childList: true,
			subtree: true,
			characterData: true,
		} );
	}

	if ( ! config.highlight ) {
		stopNotingUserActions();
	} else {
		let attempts = 0;
		const locate = () => {
			const target = findTarget( root );
			if ( target.length ) {
				shown = showTarget( root, target, hasUserActed );
			}
			const isDone = target.length > 0 || ++attempts >= LOCATE_ATTEMPTS;
			if ( isDone ) {
				stopNotingUserActions();
			}
			return isDone;
		};
		if ( ! locate() ) {
			locateTimer = setInterval( () => {
				if ( locate() ) {
					clearInterval( locateTimer );
				}
			}, LOCATE_INTERVAL_MS );
		}
	}

	// The notice is there to go back and to remove the highlighting: without highlighting the screen is left as it is.
	if ( ! config.highlightEnabled ) {
		return;
	}

	const notice = document.createElement( 'div' );
	// The "inline" class keeps WordPress from moving the notice below the page title.
	notice.className = `notice notice-info inline ${ NOTICE_CLASS }`;

	const paragraph = document.createElement( 'p' );
	if ( config.query ) {
		const link = createBackLink(
			__( 'Back to search results', 'woocommerce' )
		);
		paragraph.append(
			sprintf(
				/* translators: %s: the searched text. */
				__( 'You came here from a search for “%s”.', 'woocommerce' ),
				config.query
			),
			' ',
			link
		);
	} else {
		paragraph.textContent = __(
			'The setting you were looking for is outlined below.',
			'woocommerce'
		);
	}

	const dismiss = document.createElement( 'button' );
	dismiss.type = 'button';
	dismiss.className = 'notice-dismiss';
	const dismissLabel = document.createElement( 'span' );
	dismissLabel.className = 'screen-reader-text';
	dismissLabel.textContent = __(
		'Dismiss this notice and remove the search highlighting.',
		'woocommerce'
	);
	dismiss.append( dismissLabel );
	let toast: Toast | undefined;
	const leave = () => {
		// The button that was pressed is about to be removed, and the focus would be lost with it.
		const active = root.ownerDocument.activeElement;
		const hadFocus =
			notice.contains( active ) || !! toast?.element.contains( active );
		const nextFocus = shown?.focusable.isConnected ? shown.focusable : root;

		toast?.remove();
		observer.disconnect();
		clearTimeout( remarkTimer );
		clearInterval( locateTimer );
		stopNotingUserActions();
		window.CSS?.highlights?.delete( HIGHLIGHT_NAME );
		notice.remove();

		if ( hadFocus ) {
			// Done before removing the outline, which takes away what lets a heading have the focus.
			if ( nextFocus === root && ! root.hasAttribute( 'tabindex' ) ) {
				root.setAttribute( 'tabindex', '-1' );
			}
			nextFocus.focus( { preventScroll: true } );
		}
		shown?.hide();
		// Without the search arguments, reloading or saving shows a regular settings screen.
		window.history.replaceState(
			null,
			'',
			removeQueryArgs(
				window.location.href,
				config.searchArg,
				config.highlightArg,
				config.scopeArg
			)
		);
	};
	dismiss.addEventListener( 'click', leave );

	notice.append( paragraph, dismiss );
	notice.classList.add( 'is-dismissible' );

	// The notice goes where the settings screen shows its own notices: below the tabs and the section links.
	const anchor =
		root.querySelector( '#mainform > .subsubsub + br.clear' ) ??
		root.querySelector( '#mainform > h1.screen-reader-text' ) ??
		root.querySelector( '.nav-tab-wrapper' );
	if ( anchor ) {
		anchor.after( notice );
	} else {
		root.prepend( notice );
	}

	if ( config.query ) {
		toast = showToastWhileHidden( notice, leave );
	}
};
