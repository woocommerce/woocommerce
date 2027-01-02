/**
 * Rounding details for cart totals: a button (an info icon and the amount) that toggles a popover="auto" note.
 *
 * The browser closes the note on Escape or a click elsewhere. This module opens and closes it from its button, places
 * it next to the button in the theme's colours, keeps aria-expanded in sync, and stops Escape from also closing a
 * drawer around it (the Mini-Cart). The Cart and Checkout blocks and the Mini-Cart block each bundle this module, so
 * it only starts once per page.
 */
const WRAPPER = '.wc-rounded-total-info';
const BUTTON = '.wc-rounded-total-info__button';
const TOOLTIP = '.wc-rounded-total-info__tooltip';
const GAP = 6;
const EDGE = 4;

let openButton: HTMLElement | null = null;
let openTooltip: HTMLElement | null = null;

// The first opaque background behind an element: a table cell, a drawer, or the page. Computed colours are rgb() when
// opaque, and rgba() or have a "/ alpha" when not. Empty when an image or gradient is painted first, as the note can't
// copy that; it then uses the system colours Canvas and CanvasText (see style.scss).
function surfaceBehind( element: Element | null ): string {
	for ( ; element; element = element.parentElement ) {
		const { backgroundImage, backgroundColor } =
			getComputedStyle( element );
		if ( backgroundImage !== 'none' ) {
			return '';
		}
		if (
			! backgroundColor.startsWith( 'rgba(' ) &&
			! backgroundColor.includes( '/' )
		) {
			return backgroundColor;
		}
	}
	return '';
}

// Above the button, or below it when there's no room, and inside the viewport.
function place( button: HTMLElement, tooltip: HTMLElement ): void {
	const anchor = button.getBoundingClientRect();
	const { width, height } = tooltip.getBoundingClientRect();
	const above = anchor.top - height - GAP >= EDGE;
	const top = above
		? anchor.top - height - GAP
		: Math.min( anchor.bottom + GAP, window.innerHeight - height - EDGE );
	const left = anchor.left + ( anchor.width - width ) / 2;

	tooltip.dataset.placement = above ? 'above' : 'below';
	tooltip.style.top = `${ Math.max( EDGE, top ) }px`;
	tooltip.style.left = `${ Math.max(
		EDGE,
		Math.min( left, window.innerWidth - width - EDGE )
	) }px`;
}

function follow(): void {
	if ( openButton && openTooltip ) {
		place( openButton, openTooltip );
	}
}

function start(): void {
	// The button opens and closes the note itself, so it can place the note before the browser paints it. Its
	// popovertarget stays: it tells the browser that a click on the button isn't a click outside the note.
	document.addEventListener( 'click', ( event ) => {
		const button =
			event.target instanceof Element &&
			event.target.closest< HTMLElement >( BUTTON );
		const tooltip =
			button &&
			button.closest( WRAPPER )?.querySelector< HTMLElement >( TOOLTIP );
		if ( ! button || ! tooltip ) {
			return;
		}
		event.preventDefault();
		// Keyboard changes apply immediately: Enter and Space give a detail of 0, and data-instant turns off the motion.
		tooltip.toggleAttribute( 'data-instant', event.detail === 0 );
		if ( tooltip.matches( ':popover-open' ) ) {
			tooltip.hidePopover();
			return;
		}
		const surface = surfaceBehind( button );
		tooltip.style.setProperty(
			'--wc-rounded-total-info-surface',
			surface || 'Canvas'
		);
		tooltip.style.setProperty(
			'--wc-rounded-total-info-text',
			surface ? 'currentcolor' : 'CanvasText'
		);
		tooltip.showPopover();
		place( button, tooltip );
	} );

	// Escape closes the note only, not a drawer or dialog around it, so stop the key before their handlers see it.
	// Listening on window in the capture phase runs first.
	window.addEventListener(
		'keydown',
		( event ) => {
			if ( event.key === 'Escape' && openTooltip ) {
				event.preventDefault();
				event.stopPropagation();
				openTooltip.toggleAttribute( 'data-instant', true );
				openTooltip.hidePopover();
			}
		},
		true
	);

	// The note's state is the source of truth for aria-expanded, as a click elsewhere also closes it. `toggle` doesn't
	// bubble, so listen in the capture phase.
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
			const isOpen = ( event as ToggleEvent ).newState === 'open';
			const button =
				tooltip
					.closest( WRAPPER )
					?.querySelector< HTMLElement >( BUTTON ) ?? null;
			button?.setAttribute( 'aria-expanded', String( isOpen ) );

			if ( isOpen ) {
				openButton = button;
				openTooltip = tooltip;
			} else if ( tooltip === openTooltip ) {
				openButton = openTooltip = null;
			}

			// Follow scrolling and resizing only while a note is open.
			const method = openTooltip
				? 'addEventListener'
				: 'removeEventListener';
			window[ method ]( 'scroll', follow, {
				passive: true,
				capture: true,
			} );
			window[ method ]( 'resize', follow );
		},
		true
	);
}

const page = window as typeof window & { wcRoundedTotalInfo?: boolean };

if ( ! page.wcRoundedTotalInfo && 'popover' in HTMLElement.prototype ) {
	page.wcRoundedTotalInfo = true;
	start();
}
