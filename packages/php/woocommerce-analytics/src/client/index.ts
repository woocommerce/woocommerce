/* global jQuery */

/**
 * Internal dependencies
 */
import './public-path';
import { consentManager } from './consent';
import { forgetRecentPages } from './page-name';
import { clearTrackingCookies } from './tracking-cookies';
import { activateTrackingScript } from './tracking-script';

/**
 * Start tracking. Safe to call again. Without proxy tracking, s.js sends the events analytics queues in `window._wca` whenever it arrives.
 */
function startTracking() {
	activateTrackingScript();
	import( './init' );
}

jQuery( () => {
	if ( ! window.wcAnalytics ) {
		return;
	}

	// Waiting for consent can start tracking only after a theme has swapped in another page and its URL.
	window.wcAnalytics.loadedUrl = window.location.href;

	// Consent given on the page counts without the consent type, so this does not wait for it.
	consentManager.addConsentChangeListener( ( hasConsent: boolean ) => {
		if ( hasConsent ) {
			startTracking();
		} else {
			clearTrackingCookies();
			forgetRecentPages( window.wcAnalytics?.cookiePath );
			// Until s.js loads, events wait in this array, and s.js sends them when it arrives.
			if ( Array.isArray( window._wca ) ) {
				window._wca.length = 0;
			}
		}
	} );

	// A delay-JS plugin can hold the WP Consent API script back indefinitely, so clear a stored denial's cookies now.
	if ( consentManager.getStoredStatisticsChoice() === 'deny' ) {
		clearTrackingCookies();
		forgetRecentPages( window.wcAnalytics.cookiePath );
	}

	consentManager.waitForConsentApi( () =>
		consentManager.waitForConsentType( () => {
			if ( consentManager.hasAnalyticsConsent() ) {
				startTracking();
			} else {
				// Consent may have been withdrawn on a page without analytics, after an earlier visit set these.
				clearTrackingCookies();
				forgetRecentPages( window.wcAnalytics?.cookiePath );
			}
		} )
	);
} );
