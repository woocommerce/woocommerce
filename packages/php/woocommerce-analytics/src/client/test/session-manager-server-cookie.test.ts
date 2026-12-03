/**
 * @jest-environment-options {"url": "https://shop.example.com/"}
 */

/**
 * External dependencies
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';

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
			breadcrumbs: [ 'Checkout', 'Order received' ],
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
		expect( sessionManager.landingPage ).toBe(
			'["Checkout","Order received"]'
		);
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: SERVER_SESSION,
			landing_page: '["Checkout","Order received"]',
		} );
	} );

	it( 'continues it as an existing session on the page after', () => {
		writeServerCookie();
		startPageView();

		const next = startPageView();

		expect( next.sessionId ).toBe( SERVER_SESSION );
		expect( next.isNewSession ).toBe( false );
		expect( next.landingPage ).toBe( '["Checkout","Order received"]' );
	} );

	it( 'still loads a cookie the client wrote as an existing session', () => {
		writeClientCookie( {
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

describe( 'SessionManager when the full cookie is too big for the browser', () => {
	const cookieProperty = Object.getOwnPropertyDescriptor(
		window.Document.prototype,
		'cookie'
	) as PropertyDescriptor;

	beforeEach( () => {
		window.wcAnalytics = {
			trackEndpoint: '',
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
			assets_url: '',
			// Long titles in a non-Latin script, which encode to several bytes a character.
			breadcrumbs: [
				'Shop',
				'商'.repeat( 200 ),
				'商'.repeat( 200 ),
				'商'.repeat( 200 ),
			],
		};
		// Like Chromium, drop a cookie whose name and value exceed 4096 bytes. jsdom has no limit.
		jest.spyOn( document, 'cookie', 'set' ).mockImplementation(
			( value: string ) => {
				if ( value.split( ';' )[ 0 ].length <= 4096 ) {
					cookieProperty.set!.call( document, value );
				}
			}
		);
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		new SessionManager().clearSession();
		delete window.wcAnalytics;
	} );

	it( 'still starts the server’s session, without the landing page', () => {
		writeServerCookie();

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( SERVER_SESSION );
		expect( sessionManager.isNewSession ).toBe( true );
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: SERVER_SESSION,
			landing_page: '[]',
		} );
		expect( startPageView().isNewSession ).toBe( false );
	} );

	it( 'still starts a new session, without the landing page', () => {
		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toMatch( /^[0-9a-f-]{36}$/ );
		expect( sessionManager.getSessionCookie() ).toMatchObject( {
			session_id: sessionManager.sessionId,
			landing_page: '[]',
		} );
	} );
} );
