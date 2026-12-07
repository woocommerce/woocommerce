/**
 * Rounding details for cart totals.
 *
 * A total that doesn't add up from the prices shown is a button (an info icon and the amount) that opens a
 * popover="auto" tooltip. The browser handles click or tap, Escape and clicking elsewhere. This script also opens it
 * on hover and keyboard focus, keeps it open after a click or tap, places it next to the button, and keeps
 * aria-expanded in sync. Only one tooltip is open at a time (popover="auto"), so opening another, including by
 * hovering another total, replaces one kept open by a click. Events are delegated, so totals added later (cart updates,
 * the blocks) work too.
 */
( function () {
	if ( window.wcRoundedTotalInfo || ! ( 'popover' in HTMLElement.prototype ) ) {
		return;
	}
	window.wcRoundedTotalInfo = true;

	var WRAPPER = '.wc-rounded-total-info';
	var BUTTON = '.wc-rounded-total-info__button';
	var TOOLTIP = '.wc-rounded-total-info__tooltip';
	var GAP = 6;
	var EDGE = 4;
	var CLOSE_DELAY = 150;
	// Each tooltip has its own pending close, so moving between totals can't cancel another tooltip's close.
	var closeTimers = new WeakMap();
	var canTransitionOut;

	// A button and its tooltip share a wrapper. Look them up through it rather than by ID: the classic Mini-Cart's AJAX
	// refresh copies the same HTML into every widget on the page (e.g. the header and a sidebar), so IDs can repeat.
	function inWrapper( element, selector ) {
		var wrapper = element.closest( WRAPPER );
		return wrapper ? wrapper.querySelector( selector ) : null;
	}

	function getTooltip( button ) {
		return inWrapper( button, TOOLTIP );
	}

	function getButton( tooltip ) {
		return inWrapper( tooltip, BUTTON );
	}

	// Event targets can be the document or a text node, which have no closest().
	function closest( element, selector ) {
		return element && element.closest ? element.closest( selector ) : null;
	}

	function isOpen( tooltip ) {
		return tooltip.matches( ':popover-open' );
	}

	// Whether a computed colour is fully opaque: "rgb(…)", or "rgba(…)"/"color(… / a)" with an alpha of 1.
	function isOpaque( colour ) {
		if ( ! colour || colour === 'transparent' ) {
			return false;
		}
		if ( colour.indexOf( 'rgba(' ) === 0 ) {
			return parseFloat( colour.slice( colour.lastIndexOf( ',' ) + 1 ) ) >= 1;
		}
		var slash = colour.lastIndexOf( '/' );
		return slash === -1 || parseFloat( colour.slice( slash + 1 ) ) >= 1;
	}

	// The first opaque background behind an element: a table cell, a drawer, or the page. Empty when a background image
	// or gradient is painted first (it paints over its element's colour too), because the tooltip can't copy that.
	function surfaceBehind( element ) {
		for ( var node = element; node && node.nodeType === 1; node = node.parentElement ) {
			var style = getComputedStyle( node );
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
	function place( button, tooltip ) {
		var anchor = button.getBoundingClientRect();
		var surface = surfaceBehind( button );
		tooltip.style.setProperty(
			'--wc-rounded-total-info-surface',
			surface || 'Canvas'
		);
		if ( surface ) {
			tooltip.style.removeProperty( '--wc-rounded-total-info-text' );
		} else {
			tooltip.style.setProperty( '--wc-rounded-total-info-text', 'CanvasText' );
		}
		tooltip.style.top = '0px';
		tooltip.style.left = '0px';
		var size = tooltip.getBoundingClientRect();
		var above = anchor.top - size.height - GAP;
		var left = anchor.left + anchor.width / 2 - size.width / 2;
		var fitsAbove = above >= EDGE;
		var top = fitsAbove ? above : anchor.bottom + GAP;
		if ( ! fitsAbove ) {
			// No room below either (a short landscape screen): keep it inside the viewport.
			top = Math.max(
				EDGE,
				Math.min( top, window.innerHeight - size.height - EDGE )
			);
		}
		tooltip.setAttribute( 'data-placement', fitsAbove ? 'above' : 'below' );
		tooltip.style.top = top + 'px';
		tooltip.style.left =
			Math.max(
				EDGE,
				Math.min( left, window.innerWidth - size.width - EDGE )
			) + 'px';
	}

	function cancelClose( tooltip ) {
		clearTimeout( closeTimers.get( tooltip ) );
		closeTimers.delete( tooltip );
	}

	// Opened from the keyboard, the tooltip shows and hides without motion (the stylesheet checks data-instant).
	function show( button, instant ) {
		var tooltip = getTooltip( button );
		if ( ! tooltip ) {
			return;
		}
		cancelClose( tooltip );
		if ( instant ) {
			tooltip.setAttribute( 'data-instant', '' );
		} else {
			tooltip.removeAttribute( 'data-instant' );
		}
		// Coming back while it fades out: keep it open.
		tooltip.removeAttribute( 'data-closing' );
		if ( ! isOpen( tooltip ) ) {
			tooltip.showPopover();
			place( button, tooltip );
		}
	}

	// Whether the browser keeps a closing popover in the top layer while it fades (transitions `overlay` and
	// `display`). Firefox parses allow-discrete without transitioning display, so test it on an element.
	function supportsTransitionOut() {
		if ( canTransitionOut === undefined ) {
			var probe = document.createElement( 'div' );
			probe.style.cssText =
				'transition: display 1s allow-discrete !important; display: block;';
			document.body.appendChild( probe );
			getComputedStyle( probe ).display;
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
	function hide( tooltip ) {
		if ( ! isOpen( tooltip ) ) {
			return;
		}
		if ( supportsTransitionOut() ) {
			tooltip.hidePopover();
			return;
		}
		tooltip.setAttribute( 'data-closing', '' );
		Promise.race( [
			Promise.allSettled(
				tooltip.getAnimations().map( function ( animation ) {
					return animation.finished;
				} )
			),
			new Promise( function ( resolve ) {
				setTimeout( resolve, 500 );
			} ),
		] ).then( function () {
			if ( tooltip.hasAttribute( 'data-closing' ) && isOpen( tooltip ) ) {
				tooltip.hidePopover();
			}
		} );
	}

	// A short delay lets the pointer move from the button onto the tooltip. A tooltip opened by a click or tap stays, and
	// so does one whose button still has focus or the pointer (e.g. the pointer leaves a button focused from the keyboard).
	function closeSoon( tooltip ) {
		if ( ! tooltip ) {
			return;
		}
		cancelClose( tooltip );
		if ( ! tooltip.hasAttribute( 'data-pinned' ) ) {
			closeTimers.set( tooltip, setTimeout( function () {
				closeTimers.delete( tooltip );
				var button = getButton( tooltip );
				if (
					button &&
					( button === document.activeElement ||
						button.matches( ':hover' ) ||
						tooltip.matches( ':hover' ) )
				) {
					return;
				}
				hide( tooltip );
			}, CLOSE_DELAY ) );
		}
	}

	// The tooltip for an element inside a button or tooltip, if any.
	function tooltipFor( element ) {
		var button = closest( element, BUTTON );
		return button ? getTooltip( button ) : closest( element, TOOLTIP );
	}

	document.addEventListener( 'mouseover', function ( event ) {
		var button = closest( event.target, BUTTON );
		var tooltip = ! button && tooltipFor( event.target );
		if ( button ) {
			show( button );
		} else if ( tooltip ) {
			// Onto the tooltip: keep it open, even if it had started to fade.
			cancelClose( tooltip );
			tooltip.removeAttribute( 'data-closing' );
		}
	} );

	document.addEventListener( 'mouseout', function ( event ) {
		var tooltip = tooltipFor( event.target );
		if ( tooltip && tooltipFor( event.relatedTarget ) !== tooltip ) {
			closeSoon( tooltip );
		}
	} );

	document.addEventListener( 'focusin', function ( event ) {
		var button = closest( event.target, BUTTON );
		if ( button ) {
			show( button, button.matches( ':focus-visible' ) );
		}
	} );

	document.addEventListener( 'focusout', function ( event ) {
		var button = closest( event.target, BUTTON );
		if ( button ) {
			closeSoon( getTooltip( button ) );
		}
	} );

	// event.detail is 0 for Enter and Space, so only a click or tap keeps the tooltip open. When the tooltip's ID
	// repeats, popovertarget opens the first copy, so open this button's own tooltip instead. (aria-describedby still
	// finds the first copy, but repeated IDs come from copied HTML, so it has the same text.)
	document.addEventListener( 'click', function ( event ) {
		var button = closest( event.target, BUTTON );
		var tooltip = button && getTooltip( button );
		if ( ! tooltip ) {
			return;
		}
		if ( document.getElementById( button.getAttribute( 'popovertarget' ) ) !== tooltip ) {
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
		function ( event ) {
			if ( event.key !== 'Escape' ) {
				return;
			}
			var open = Array.prototype.filter.call(
				document.querySelectorAll( TOOLTIP ),
				isOpen
			);
			if ( open.length ) {
				// Cancel the key too, so a native <dialog> around the tooltip doesn't also close.
				event.preventDefault();
				event.stopPropagation();
				open.forEach( function ( tooltip ) {
					tooltip.hidePopover();
				} );
			}
		},
		true
	);

	// `toggle` doesn't bubble, so listen in the capture phase. Escape, clicking elsewhere or another popover can close
	// the tooltip, so its state is the source of truth for aria-expanded.
	document.addEventListener(
		'toggle',
		function ( event ) {
			var tooltip = event.target;
			if ( ! tooltip.matches || ! tooltip.matches( TOOLTIP ) ) {
				return;
			}
			var button = getButton( tooltip );
			var open = event.newState === 'open';
			if ( button ) {
				button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			}
			if ( open && button ) {
				place( button, tooltip );
			} else {
				tooltip.removeAttribute( 'data-pinned' );
				tooltip.removeAttribute( 'data-closing' );
			}
		},
		true
	);

	function placeOpenTooltips() {
		document.querySelectorAll( TOOLTIP ).forEach( function ( tooltip ) {
			var button = isOpen( tooltip ) && getButton( tooltip );
			if ( button ) {
				place( button, tooltip );
			}
		} );
	}
	window.addEventListener( 'scroll', placeOpenTooltips, {
		passive: true,
		capture: true,
	} );
	window.addEventListener( 'resize', placeOpenTooltips );
} )();
