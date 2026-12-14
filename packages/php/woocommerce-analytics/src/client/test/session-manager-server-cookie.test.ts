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
import SessionManager from '../session-manager';

const SERVER_SESSION = 'f27a5984-6585-5a86-aa2e-9e55462c9c77';

// The value `WC_Analytics_Tracking::write_session_cookie()` writes for SERVER_SESSION.
const SERVER_COOKIE_VALUE =
	'%7B%22session_id%22%3A%22f27a5984-6585-5a86-aa2e-9e55462c9c77%22%7D';

const writeServerCookie = () => {
	document.cookie = `woocommerceanalytics_session=${ SERVER_COOKIE_VALUE }; path=/`;
};

const writeClientCookie = ( data: Record< string, unknown > ) => {
	document.cookie = `woocommerceanalytics_session=${ encodeURIComponent( JSON.stringify( data ) ) }; path=/`;
};

const startPageView = () => {
	const sessionManager = new SessionManager();
	sessionManager.init();
	return sessionManager;
};

describe( 'SessionManager with a cookie the server wrote', () => {
	beforeEach( () => {
		window.wcAnalytics = {
			trackEndpoint: '',
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
			assets_url: '',
			page: 'post:12',
		};
	} );

	afterEach( () => {
		new SessionManager().clearSession();
		delete window.wcAnalytics;
	} );

	it( 'starts the session on this page with the server’s id', () => {
		writeServerCookie();

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( SERVER_SESSION );
		expect( sessionManager.isNewSession ).toBe( true );
		expect( sessionManager.landingPage ).toBe( 'post:12' );
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: SERVER_SESSION,
			landing_page: 'post:12',
		} );
	} );

	it( 'continues it as an existing session on the page after', () => {
		writeServerCookie();
		startPageView();

		const next = startPageView();

		expect( next.sessionId ).toBe( SERVER_SESSION );
		expect( next.isNewSession ).toBe( false );
		expect( next.landingPage ).toBe( 'post:12' );
	} );

	it( 'continues a session whose landing page is page titles, renewing it as other', () => {
		writeClientCookie( {
			session_id: SERVER_SESSION,
			landing_page: '["Shop","Collections"]',
		} );

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( SERVER_SESSION );
		expect( sessionManager.isNewSession ).toBe( false );
		expect( sessionManager.landingPage ).toBe( 'other' );
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: SERVER_SESSION,
			landing_page: 'other',
		} );
	} );

	it.each( [
		[ 'no page name', undefined ],
		[ 'an unknown page name', 'cart:1' ],
	] )(
		'lands on other with %s, so the next page continues the session',
		( _case, page ) => {
			window.wcAnalytics!.page = page;
			const first = startPageView();

			const next = startPageView();

			expect( first.landingPage ).toBe( 'other' );
			expect( next.isNewSession ).toBe( false );
		}
	);
} );
