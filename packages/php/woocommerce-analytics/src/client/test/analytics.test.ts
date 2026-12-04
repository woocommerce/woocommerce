/**
 * @jest-environment-options {"url": "https://shop.example.com/"}
 */

/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it } from '@jest/globals';

/**
 * Internal dependencies
 */
import { Analytics } from '../analytics';
import { COOKIE_NAME } from '../constants';
import { FOUND_FROM_COOKIE } from '../found-from';
import SessionManager from '../session-manager';

const expire = ( name: string ) => {
	document.cookie = `${ name }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
};

const changeConsent = ( value: 'allow' | 'deny' ) =>
	document.dispatchEvent(
		new CustomEvent( 'wp_listen_for_consent_change', { detail: { statistics: value } } )
	);

describe( 'Analytics consent changes', () => {
	let hasConsent: boolean;

	beforeEach( () => {
		hasConsent = true;
		window.wp_has_consent = () => hasConsent;
	} );

	afterEach( () => {
		delete window.wp_has_consent;
		delete window.wcAnalytics;
		expire( 'tk_ai' );
		expire( COOKIE_NAME );
		expire( FOUND_FROM_COOKIE );
	} );

	it( 'sets tk_ai again when statistics consent is granted again on the same page', () => {
		new Analytics( new SessionManager(), {
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
		} ).init();
		hasConsent = false;
		changeConsent( 'deny' );
		// The entry point expires the Tracks cookies on withdrawal.
		expire( 'tk_ai' );

		hasConsent = true;
		changeConsent( 'allow' );

		expect( document.cookie ).toContain( 'tk_ai=' );
		expect( document.cookie ).not.toContain( `${ COOKIE_NAME }=` );
	} );

	it( 'remembers the found-from page on a product page only with consent, and again when consent returns', () => {
		window.wcAnalytics = {
			productIds: [ 12 ],
			privatePages: { segments: [], prefixes: [] },
		} as typeof window.wcAnalytics;
		Object.defineProperty( document, 'referrer', {
			value: 'https://shop.example.com/shop/',
			configurable: true,
		} );
		hasConsent = false;
		const analytics = new Analytics( new SessionManager(), {
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
		} );

		analytics.init();
		expect( document.cookie ).not.toContain( `${ FOUND_FROM_COOKIE }=` );

		hasConsent = true;
		changeConsent( 'allow' );
		expect( document.cookie ).toContain( `${ FOUND_FROM_COOKIE }=` );
	} );
} );
