/**
 * Rounding details for cart totals.
 *
 * A total that doesn't add up from the prices shown is a button (an info icon and the amount) that opens a
 * popover="auto" tooltip. The browser handles click or tap, Escape and clicking elsewhere. This module also opens it
 * on hover and keyboard focus, keeps it open after a click or tap, places it next to the button, and keeps
 * aria-expanded in sync. Only one tooltip is open at a time (popover="auto"), so opening another, including by
 * hovering another total, replaces one kept open by a click. Events are delegated, so totals rendered later work too.
 *
 * The Cart and Checkout blocks and the Mini-Cart block each bundle this module, so it only starts once per page.
 */
const WRAPPER = '.wc-rounded-total-info';
const BUTTON = '.wc-rounded-total-info__button';
const TOOLTIP = '.wc-rounded-total-info__tooltip';
const GAP = 6;
const EDGE = 4;
const CLOSE_DELAY = 150;

function start(): void {
	// Each tooltip has its own pending close, so moving between totals can't cancel another tooltip's close.
	const closeTimers = new WeakMap< HTMLElement, number >();
	let canTransitionOut: boolean | undefined;

	// A button and its tooltip share a wrapper. Look them up through it rather than by ID: the Mini-Cart block's IDs
	// come from the cart item key, so they repeat when a page has more than one Mini-Cart.
	function inWrapper( element: Element, selector: string ) {
		return (
			element
				.closest( WRAPPER )
				?.querySelector< HTMLElement >( selector ) ?? null
		);
	}

	const getTooltip = ( button: Element ) => inWrapper( button, TOOLTIP );
	const getButton = ( tooltip: Element ) => inWrapper( tooltip, BUTTON );

	// Event targets can be the document or a text node, which have no closest().
	function closest(
		target: EventTarget | null,
		selector: string
	): HTMLElement | null {
		return target instanceof Element
			? target.closest< HTMLElement >( selector )
			: null;
	}

	const isOpen = ( tooltip: Element ) => tooltip.matches( ':popover-open' );

	// Whether a computed colour is fully opaque: "rgb(…)", or "rgba(…)"/"color(… / a)" with an alpha of 1.
	function isOpaque( colour: string ): boolean {
		if ( ! colour || colour === 'transparent' ) {
			return false;
		}
		if ( colour.startsWith( 'rgba(' ) ) {
			return (
				parseFloat( colour.slice( colour.lastIndexOf( ',' ) + 1 ) ) >= 1
			);
		}
		const slash = colour.lastIndexOf( '/' );
		return slash === -1 || parseFloat( colour.slice( slash + 1 ) ) >= 1;
	}

	// The first opaque background behind an element: a table cell, a drawer, or the page. Empty when a background image
	// or gradient is painted first (it paints over its element's colour too), because the tooltip can't copy that.
	function surfaceBehind( element: Element ): string {
		for (
			let node: Element | null = element;
			node;
			node = node.parentElement
		) {
			const style = getComputedStyle( node );
			if ( style.backgroundImage && style.backgroundImage !== 'none' ) {
				return '';
			}
			if ( isOpaque( style.backgroundColor ) ) {
				return style.backgroundColor;
			}
		}
		return '';
	}

	// Above the button, or below it when there's no room, and inside the viewport. Measure from the top-left corner:
	// left where it sits in the page, the tooltip only gets the width to the screen's edge (e.g. in a narrow drawer).
	// The tooltip paints the surface behind the button, so it matches light, dark and coloured themes. When it can't,
	// it uses the system colours Canvas and CanvasText, which always contrast.
	function place( button: HTMLElement, tooltip: HTMLElement ): void {
		const anchor = button.getBoundingClientRect();
		const surface = surfaceBehind( button );
		tooltip.style.setProperty(
			'--wc-rounded-total-info-surface',
			surface || 'Canvas'
		);
		if ( surface ) {
			tooltip.style.removeProperty( '--wc-rounded-total-info-text' );
		} else {
			tooltip.style.setProperty(
				'--wc-rounded-total-info-text',
				'CanvasText'
			);
		}
		tooltip.style.top = '0px';
		tooltip.style.left = '0px';
		const size = tooltip.getBoundingClientRect();
		const above = anchor.top - size.height - GAP;
		const left = anchor.left + anchor.width / 2 - size.width / 2;
		const fitsAbove = above >= EDGE;
		let top = fitsAbove ? above : anchor.bottom + GAP;
		if ( ! fitsAbove ) {
			// No room below either (a short landscape screen): keep it inside the viewport.
			top = Math.max(
				EDGE,
				Math.min( top, window.innerHeight - size.height - EDGE )
			);
		}
		tooltip.setAttribute( 'data-placement', fitsAbove ? 'above' : 'below' );
		tooltip.style.top = `${ top }px`;
		tooltip.style.left = `${ Math.max(
			EDGE,
			Math.min( left, window.innerWidth - size.width - EDGE )
		) }px`;
	}

	function cancelClose( tooltip: HTMLElement ): void {
		clearTimeout( closeTimers.get( tooltip ) );
		closeTimers.delete( tooltip );
	}

	// Opened from the keyboard, the tooltip shows and hides without motion (the stylesheet checks data-instant).
	function show( button: HTMLElement, instant = false ): void {
		const tooltip = getTooltip( button );
		if ( ! tooltip ) {
			return;
		}
		cancelClose( tooltip );
		tooltip.toggleAttribute( 'data-instant', instant );
		// Coming back while it fades out: keep it open.
		tooltip.removeAttribute( 'data-closing' );
		if ( ! isOpen( tooltip ) ) {
			tooltip.showPopover();
			place( button, tooltip );
		}
	}

	// Whether the browser keeps a closing popover in the top layer while it fades (transitions `overlay` and
	// `display`). Firefox parses allow-discrete without transitioning display, so test it on an element.
	function supportsTransitionOut(): boolean {
		if ( canTransitionOut === undefined ) {
			const probe = document.createElement( 'div' );
			probe.style.cssText =
				'transition: display 1s allow-discrete !important; display: block;';
			document.body.appendChild( probe );
			// Read the style so the browser applies it before display changes.
			getComputedStyle( probe ).getPropertyValue( 'display' );
			probe.style.display = 'none';
			canTransitionOut =
				CSS.supports( 'overlay', 'auto' ) &&
				getComputedStyle( probe ).display === 'block';
			probe.remove();
		}
		return canTransitionOut;
	}

	// Close with the fade. Where the browser can't keep a closing popover in the top layer, fade it first (the
	// stylesheet treats data-closing as closed), then hide it. Escape and clicking elsewhere close it at once there.
	function hide( tooltip: HTMLElement ): void {
		if ( ! isOpen( tooltip ) ) {
			return;
		}
		if ( supportsTransitionOut() ) {
			tooltip.hidePopover();
			return;
		}
		tooltip.setAttribute( 'data-closing', '' );
		void Promise.race( [
			Promise.allSettled(
				tooltip
					.getAnimations()
					.map( ( animation ) => animation.finished )
			),
			new Promise( ( resolve ) => setTimeout( resolve, 500 ) ),
		] ).then( () => {
			if ( tooltip.hasAttribute( 'data-closing' ) && isOpen( tooltip ) ) {
				tooltip.hidePopover();
			}
		} );
	}

	// A short delay lets the pointer move from the button onto the tooltip. A tooltip opened by a click or tap stays, and
	// so does one whose button still has focus or the pointer (e.g. the pointer leaves a button focused from the keyboard).
	function closeSoon( tooltip: HTMLElement | null ): void {
		if ( ! tooltip ) {
			return;
		}
		cancelClose( tooltip );
		if ( tooltip.hasAttribute( 'data-pinned' ) ) {
			return;
		}
		closeTimers.set(
			tooltip,
			window.setTimeout( () => {
				closeTimers.delete( tooltip );
				const button = getButton( tooltip );
				if (
					button &&
					( button === document.activeElement ||
						button.matches( ':hover' ) ||
						tooltip.matches( ':hover' ) )
				) {
					return;
				}
				hide( tooltip );
			}, CLOSE_DELAY )
		);
	}

	// The tooltip for an element inside a button or tooltip, if any.
	function tooltipFor( target: EventTarget | null ): HTMLElement | null {
		const button = closest( target, BUTTON );
		return button ? getTooltip( button ) : closest( target, TOOLTIP );
	}

	function placeOpenTooltips(): void {
		document
			.querySelectorAll< HTMLElement >( TOOLTIP )
			.forEach( ( tooltip ) => {
				const button = isOpen( tooltip ) && getButton( tooltip );
				if ( button ) {
					place( button, tooltip );
				}
			} );
	}

	// Follow scrolling and resizing only while a tooltip is open.
	function trackOpenTooltips( track: boolean ): void {
		const method = track ? 'addEventListener' : 'removeEventListener';
		window[ method ]( 'scroll', placeOpenTooltips, {
			passive: true,
			capture: true,
		} );
		window[ method ]( 'resize', placeOpenTooltips );
	}

	document.addEventListener( 'mouseover', ( event ) => {
		const button = closest( event.target, BUTTON );
		if ( button ) {
			show( button );
			return;
		}
		// Onto the tooltip: keep it open, even if it had started to fade.
		const tooltip = closest( event.target, TOOLTIP );
		if ( tooltip ) {
			cancelClose( tooltip );
			tooltip.removeAttribute( 'data-closing' );
		}
	} );

	document.addEventListener( 'mouseout', ( event ) => {
		const tooltip = tooltipFor( event.target );
		if ( tooltip && tooltipFor( event.relatedTarget ) !== tooltip ) {
			closeSoon( tooltip );
		}
	} );

	document.addEventListener( 'focusin', ( event ) => {
		const button = closest( event.target, BUTTON );
		if ( button ) {
			show( button, button.matches( ':focus-visible' ) );
		}
	} );

	document.addEventListener( 'focusout', ( event ) => {
		const button = closest( event.target, BUTTON );
		if ( button ) {
			closeSoon( getTooltip( button ) );
		}
	} );

	// event.detail is 0 for Enter and Space, so only a click or tap keeps the tooltip open. When the tooltip's ID
	// repeats, popovertarget opens the first copy, so open this button's own tooltip instead. (aria-describedby still
	// finds the first copy, but repeated IDs come from the same cart item, so it has the same text.)
	document.addEventListener( 'click', ( event ) => {
		const button = closest( event.target, BUTTON );
		const tooltip = button && getTooltip( button );
		if ( ! button || ! tooltip ) {
			return;
		}
		if (
			document.getElementById(
				button.getAttribute( 'popovertarget' ) ?? ''
			) !== tooltip
		) {
			event.preventDefault();
			show( button );
		}
		if ( event.detail > 0 ) {
			tooltip.setAttribute( 'data-pinned', '' );
		}
	} );

	// Escape closes an open tooltip only, not a drawer or dialog around it (such as the Mini-Cart), so stop the key
	// before their handlers see it. Listening on window in the capture phase runs first.
	window.addEventListener(
		'keydown',
		( event ) => {
			if ( event.key !== 'Escape' ) {
				return;
			}
			const open = Array.from(
				document.querySelectorAll< HTMLElement >( TOOLTIP )
			).filter( isOpen );
			if ( open.length ) {
				// Cancel the key too, so a native <dialog> around the tooltip doesn't also close.
				event.preventDefault();
				event.stopPropagation();
				open.forEach( ( tooltip ) => tooltip.hidePopover() );
			}
		},
		true
	);

	// `toggle` doesn't bubble, so listen in the capture phase. Escape, clicking elsewhere or another popover can close
	// the tooltip, so its state is the source of truth for aria-expanded.
	document.addEventListener(
		'toggle',
		( event ) => {
			const tooltip = event.target;
			if (
				! ( tooltip instanceof HTMLElement ) ||
				! tooltip.matches( TOOLTIP )
			) {
				return;
			}
			const button = getButton( tooltip );
			const open = ( event as ToggleEvent ).newState === 'open';
			button?.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			trackOpenTooltips( open );
			if ( open && button ) {
				place( button, tooltip );
			} else {
				tooltip.removeAttribute( 'data-pinned' );
				tooltip.removeAttribute( 'data-closing' );
			}
		},
		true
	);
}

const flag = window as typeof window & { wcRoundedTotalInfo?: boolean };

if ( ! flag.wcRoundedTotalInfo && 'popover' in HTMLElement.prototype ) {
	flag.wcRoundedTotalInfo = true;
	start();
}
