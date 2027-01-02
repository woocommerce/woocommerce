/**
 * External dependencies
 */
import { useState, useEffect, useRef } from 'react';
import { createElement } from '@wordpress/element';
import { Popover } from '@wordpress/components';

/**
 * Internal dependencies
 */
import {
	getPaymentMethodLogos,
	type PaymentMethodLogo,
} from './payment-methods';

// Logos are decorative: the surrounding copy and the "+N" affordance convey
// the meaning, so they carry no accessible name (matching the prior inline SVGs).
const renderLogo = ( pm: PaymentMethodLogo ) => (
	<img
		key={ pm.name }
		src={ pm.src }
		alt=""
		width={ pm.background ? 40 : 38 }
		height={ pm.background ? 26 : 24 }
		className={ pm.background ? 'has-background' : undefined }
		style={ pm.background ? { background: pm.background } : undefined }
		loading="lazy"
	/>
);

export const WooPaymentsMethodsLogos = ( {
	/**
	 * The selected business country code. Without one, only the logos that apply everywhere are shown.
	 */
	country,
	/**
	 * The WooPayments recommended payment methods for the business country, when available.
	 * They take precedence over the bundled per-country availability.
	 */
	recommendedPaymentMethods,
	/**
	 * Maximum number of logos to be displayed (on a desktop screen).
	 */
	maxElements = 10,
	/**
	 * Breakpoint at which the number of logos to display changes to the tablet layout.
	 */
	tabletWidthBreakpoint = 768,
	/**
	 * Maximum number of logos to be displayed on a tablet screen.
	 */
	maxElementsTablet = 7,
	/**
	 * Breakpoint at which the number of logos to display changes to the mobile layout.
	 */
	mobileWidthBreakpoint = 480,
	/**
	 * Maximum number of logos to be displayed on a mobile screen.
	 */
	maxElementsMobile = 5,
}: {
	country: string | null;
	recommendedPaymentMethods?: { id: string }[];
	maxElements?: number;
	tabletWidthBreakpoint?: number;
	maxElementsTablet?: number;
	mobileWidthBreakpoint?: number;
	maxElementsMobile?: number;
} ) => {
	const [ maxShownElements, setMaxShownElements ] = useState( maxElements );
	const [ isPopoverVisible, setPopoverVisible ] = useState( false );
	const buttonRef = useRef< HTMLDivElement >( null );

	const handleClick = ( event: React.MouseEvent | React.KeyboardEvent ) => {
		const clickedElement = event.target as HTMLElement;
		const parentDiv = clickedElement.closest(
			'.woocommerce-woopayments-payment-methods-logos-count'
		);

		if ( buttonRef.current && parentDiv !== buttonRef.current ) {
			return;
		}

		setPopoverVisible( ( prev ) => ! prev );
	};

	const handleFocusOutside = () => {
		setPopoverVisible( false );
	};

	const handleKeyDown = ( event: React.KeyboardEvent ) => {
		if ( event.key === 'Escape' && isPopoverVisible ) {
			event.stopPropagation();
			setPopoverVisible( false );
			buttonRef.current?.focus();
		} else if ( event.key === 'Enter' || event.key === ' ' ) {
			event.preventDefault();
			handleClick( event );
		}
	};

	// Handle Escape key globally when popover is open (for portal focus)
	useEffect( () => {
		if ( ! isPopoverVisible ) {
			return;
		}

		const handleGlobalKeyDown = ( event: KeyboardEvent ) => {
			if ( event.key === 'Escape' ) {
				event.stopPropagation();
				setPopoverVisible( false );
				buttonRef.current?.focus();
			}
		};

		document.addEventListener( 'keydown', handleGlobalKeyDown );
		return () => {
			document.removeEventListener( 'keydown', handleGlobalKeyDown );
		};
	}, [ isPopoverVisible ] );

	useEffect( () => {
		const updateMaxElements = () => {
			if ( window.innerWidth <= mobileWidthBreakpoint ) {
				setMaxShownElements( maxElementsMobile );
			} else if ( window.innerWidth <= tabletWidthBreakpoint ) {
				setMaxShownElements( maxElementsTablet );
			} else {
				setMaxShownElements( maxElements );
			}
		};

		updateMaxElements();

		// Update the number of logos to display when the window is resized.
		window.addEventListener( 'resize', updateMaxElements );

		// Cleanup on unmount.
		return () => {
			window.removeEventListener( 'resize', updateMaxElements );
		};
	}, [
		maxElements,
		maxElementsMobile,
		maxElementsTablet,
		tabletWidthBreakpoint,
		mobileWidthBreakpoint,
	] );

	const logos = getPaymentMethodLogos( country, recommendedPaymentMethods );
	const visibleLogos = logos.slice( 0, maxShownElements );
	const hiddenLogos = logos.slice( maxShownElements );

	return (
		<div className="woocommerce-woopayments-payment-methods-logos">
			{ visibleLogos.map( renderLogo ) }
			{ hiddenLogos.length > 0 && (
				<div
					className="woocommerce-woopayments-payment-methods-logos-count"
					role="button"
					tabIndex={ 0 }
					ref={ buttonRef }
					onClick={ handleClick }
					onKeyDown={ handleKeyDown }
				>
					+ { hiddenLogos.length }
					{ isPopoverVisible && (
						<Popover
							className="woocommerce-woopayments-payment-methods-logos-popover"
							placement="top-start"
							offset={ 4 }
							variant="unstyled"
							focusOnMount={ true }
							noArrow={ true }
							shift={ true }
							onFocusOutside={ handleFocusOutside }
							onKeyDown={ handleKeyDown }
						>
							<div className="woocommerce-woopayments-payment-methods-logos">
								{ hiddenLogos.map( renderLogo ) }
							</div>
						</Popover>
					) }
				</div>
			) }
		</div>
	);
};
