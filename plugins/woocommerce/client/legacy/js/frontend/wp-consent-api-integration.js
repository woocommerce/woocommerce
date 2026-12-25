( function () {
	'use strict';

	// Set order attribution on consent change.
	document.addEventListener( 'wp_listen_for_consent_change', ( e ) => {
		const changedConsentCategory = e.detail;
		for ( const key in changedConsentCategory ) {
			if ( changedConsentCategory.hasOwnProperty( key ) && key === window.wc_order_attribution.params.consentCategory ) {
				window.wc_order_attribution.setOrderTracking( changedConsentCategory[ key ] === 'allow' );
		}
		}
	} );

	// Set order attribution as soon as consent type is defined.
	document.addEventListener( 'wp_consent_type_defined', () => {
		window.wc_order_attribution.setOrderTracking( wp_has_consent( window.wc_order_attribution.params.consentCategory ) );
	} );

	// Recheck consent in case it was withdrawn in another tab.
	const recheckConsent = () => {
		if ( 'function' !== typeof wp_has_consent ) {
			return;
		}

		const allowed = wp_has_consent(
			window.wc_order_attribution.params.consentCategory
		);

		if ( allowed !== window.wc_order_attribution.params.allowTracking ) {
			window.wc_order_attribution.setOrderTracking( allowed );
		}
	};

	document.addEventListener( 'visibilitychange', () => {
		if ( 'visible' === document.visibilityState ) {
			recheckConsent();
		}
	} );
	window.addEventListener( 'focus', recheckConsent );
	document.addEventListener( 'submit', recheckConsent, true );

	// Blocks checkout has no form submit; recheck in the capture phase
	// of the Place order click, before the Store API request is built,
	// so withdrawn consent clears the extension data in time.
	document.addEventListener(
		'click',
		( event ) => {
			if (
				event.target.closest(
					'.wc-block-components-checkout-place-order-button'
				)
			) {
				recheckConsent();
			}
		},
		true
	);
}() );

