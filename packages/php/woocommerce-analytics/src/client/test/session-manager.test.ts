/**
 * @jest-environment-options {"url": "https://shop.example.com/"}
 */

/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import SessionManager from '../session-manager';

const MINUTE = 60 * 1000;
const DAY = 24 * 60 * MINUTE;

// jsdom expires cookies on the real clock, so every faked time is tomorrow or later.
const TOMORROW = new Date( Date.now() + DAY ).toISOString().slice( 0, 10 );
const tomorrowAt = ( time: string ) => new Date( `${ TOMORROW }T${ time }Z` );

const startPageView = () => {
	const sessionManager = new SessionManager();
	sessionManager.init();
	return sessionManager;
};

const readCookie = () => new SessionManager().getSessionCookie();

// The cookie jar hides the expiry, so read the one the browser is told.
const lastWrittenExpiry = ( setCookie: jest.SpiedSetter< string > ) =>
	String( setCookie.mock.calls[ setCookie.mock.calls.length - 1 ]?.[ 0 ] ).match( /expires=([^;]+)/ )?.[ 1 ];

describe( 'SessionManager', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		new SessionManager().clearSession();
		delete window.wcAnalytics;
		jest.restoreAllMocks();
		jest.useRealTimers();
	} );

	it( 'keeps the session and moves its expiry 30 minutes past each page view', () => {
		window.wcAnalytics = {
			trackEndpoint: '',
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
			assets_url: '',
			breadcrumbs: [ 'Shop' ],
		};
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		const first = startPageView();
		first.setEngaged();

		jest.setSystemTime( tomorrowAt( '10:20:00' ) );
		const setCookie = jest.spyOn( Document.prototype, 'cookie', 'set' );
		window.wcAnalytics.breadcrumbs = [ 'Cart' ];
		const second = startPageView();

		const expected = tomorrowAt( '10:50:00' ).toUTCString();
		expect( second.isNewSession ).toBe( false );
		expect( lastWrittenExpiry( setCookie ) ).toBe( expected );
		expect( readCookie() ).toEqual( {
			session_id: first.sessionId,
			landing_page: '["Shop"]',
			is_engaged: true,
			expires: expected,
		} );
	} );

	it( 'writes the session cookie with no quotes a firewall could read as SQL', () => {
		window.wcAnalytics = {
			trackEndpoint: '',
			eventQueue: [],
			commonProps: {},
			features: {},
			pages: {},
			assets_url: '',
			breadcrumbs: [ 'Select Grade Coffee', 'Niño' ],
		};
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		const sessionManager = startPageView();

		expect( document.cookie ).toMatch( /woocommerceanalytics_session=[A-Za-z0-9_-]+(;|$)/ );
		expect( readCookie()?.landing_page ).toBe( '["Select Grade Coffee","Niño"]' );
		expect( startPageView().sessionId ).toBe( sessionManager.sessionId );
	} );

	it( 'keeps a session written by earlier versions as URI-encoded JSON', () => {
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		const legacy = { session_id: 'earlier-session', landing_page: '["Shop"]', expires: tomorrowAt( '10:30:00' ).toUTCString() };
		document.cookie = `woocommerceanalytics_session=${ encodeURIComponent( JSON.stringify( legacy ) ) }; path=/`;

		const sessionManager = startPageView();

		expect( sessionManager.sessionId ).toBe( 'earlier-session' );
		expect( sessionManager.landingPage ).toBe( '["Shop"]' );
	} );

	it( 'moves the expiry 30 minutes past the latest page view, not the first', () => {
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		startPageView();

		for ( let i = 0; i < 4; i++ ) {
			jest.advanceTimersByTime( 20 * MINUTE );
			startPageView();
			expect( readCookie()?.expires ).toBe( new Date( Date.now() + 30 * MINUTE ).toUTCString() );
		}
	} );

	it( 'does not cap the expiry at the next UTC midnight', () => {
		jest.setSystemTime( tomorrowAt( '23:20:00' ) );
		startPageView();

		jest.setSystemTime( tomorrowAt( '23:45:00' ) );
		startPageView();

		expect( readCookie()?.expires ).toBe( new Date( tomorrowAt( '00:15:00' ).getTime() + DAY ).toUTCString() );
	} );
} );
