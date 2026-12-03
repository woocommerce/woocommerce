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

// How `WC_Analytics_Tracking::write_session_cookie()` writes it.
const writeServerCookie = ( data: Record< string, unknown > ) => {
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
			breadcrumbs: [ 'Checkout', 'Order received' ],
		};
	} );

	afterEach( () => {
		new SessionManager().clearSession();
		delete window.wcAnalytics;
	} );

	it( 'starts the session on this page with the server’s id', () => {
		writeServerCookie( { session_id: SERVER_SESSION } );

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( SERVER_SESSION );
		expect( sessionManager.isNewSession ).toBe( true );
		expect( sessionManager.landingPage ).toBe(
			'["Checkout","Order received"]'
		);
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: SERVER_SESSION,
			landing_page: '["Checkout","Order received"]',
		} );
	} );

	it( 'continues it as an existing session on the page after', () => {
		writeServerCookie( { session_id: SERVER_SESSION } );
		startPageView();

		const next = startPageView();

		expect( next.sessionId ).toBe( SERVER_SESSION );
		expect( next.isNewSession ).toBe( false );
		expect( next.landingPage ).toBe( '["Checkout","Order received"]' );
	} );

	it( 'still loads a cookie the client wrote as an existing session', () => {
		writeServerCookie( {
			session_id: SERVER_SESSION,
			landing_page: '["Shop"]',
		} );

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( SERVER_SESSION );
		expect( sessionManager.isNewSession ).toBe( false );
		expect( sessionManager.landingPage ).toBe( '["Shop"]' );
	} );

	it( 'keeps a landing page of an empty breadcrumb trail, which a client session can have', () => {
		window.wcAnalytics!.breadcrumbs = undefined;
		startPageView();

		const next = startPageView();

		expect( next.isNewSession ).toBe( false );
	} );
} );
