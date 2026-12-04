( function () {
	'use strict';

	const params = window.wc_order_attribution.params;

	// Consent enables tracking only if the site's `wc_order_attribution_allow_tracking` filter allows it.
	const setOrderTracking = ( hasConsent ) => {
		window.wc_order_attribution.setOrderTracking( params.siteAllowsTracking !== false && hasConsent );
	};

	// Set order attribution from the visitor's consent.
	const applyConsent = () => {
		// wp-consent-api.js may be delayed, e.g. by a JS optimization plugin.
		if ( typeof window.wp_has_consent !== 'function' ) {
			return;
		}
		// Read the stored choice first: with no consent type known yet, wp_has_consent() grants every category.
		const storedChoice = window.consent_api
			? window.consent_api_get_cookie( `${ window.consent_api.cookie_prefix }_${ params.consentCategory }` )
			: '';
		setOrderTracking( storedChoice ? storedChoice === 'allow' : window.wp_has_consent( params.consentCategory ) );
	};

	// Set order attribution on consent change.
	document.addEventListener( 'wp_listen_for_consent_change', ( e ) => {
		const changedConsentCategory = e.detail;
		for ( const key in changedConsentCategory ) {
			if ( changedConsentCategory.hasOwnProperty( key ) && key === params.consentCategory ) {
				setOrderTracking( changedConsentCategory[ key ] === 'allow' );
			}
		}
	} );

	// Set order attribution as soon as consent type is defined.
	document.addEventListener( 'wp_consent_type_defined', applyConsent );

	// Check consent now, unless the consent plugin will define the consent type later.
	if ( window.wp_consent_type || ! window.waitfor_consent_hook ) {
		applyConsent();
	}
}() );
