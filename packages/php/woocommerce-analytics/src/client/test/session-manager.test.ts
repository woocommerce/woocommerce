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

	it( 'rewrites a live session cookie as Lax on the next page view, so a link from another site sends it', () => {
		document.cookie = `woocommerceanalytics_session=${ encodeURIComponent(
			JSON.stringify( { session_id: 'd58f2527-b6a6-47e3-a27e-95a574a616de' } )
		) }; path=/; secure; samesite=strict`;
		const setCookie = jest.spyOn( Document.prototype, 'cookie', 'set' );

		startPageView();

		expect( setCookie ).toHaveBeenLastCalledWith(
			expect.stringMatching( /^woocommerceanalytics_session=[^;]+; expires=[^;]+; path=\/; secure; samesite=lax$/ )
		);
		expect( readCookie()?.session_id ).toBe( 'd58f2527-b6a6-47e3-a27e-95a574a616de' );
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
