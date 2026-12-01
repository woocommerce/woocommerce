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
		jest.restoreAllMocks();
		jest.useRealTimers();
	} );

	it( 'keeps the session and moves its expiry 30 minutes past each page view', () => {
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		const first = startPageView();

		jest.setSystemTime( tomorrowAt( '10:20:00' ) );
		const setCookie = jest.spyOn( Document.prototype, 'cookie', 'set' );
		const second = startPageView();

		const expected = tomorrowAt( '10:50:00' ).toUTCString();
		expect( second.sessionId ).toBe( first.sessionId );
		expect( second.isNewSession ).toBe( false );
		expect( lastWrittenExpiry( setCookie ) ).toBe( expected );
		expect( readCookie()?.expires ).toBe( expected );
	} );

	it( 'stays alive across page views spread over more than 30 minutes', () => {
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		const first = startPageView();

		for ( let i = 0; i < 4; i++ ) {
			jest.advanceTimersByTime( 20 * MINUTE );
			expect( startPageView().sessionId ).toBe( first.sessionId );
			expect( readCookie()?.expires ).toBe( new Date( Date.now() + 30 * MINUTE ).toUTCString() );
		}
	} );

	it( 'never extends the session past the next UTC midnight', () => {
		jest.setSystemTime( tomorrowAt( '23:20:00' ) );
		startPageView();

		jest.setSystemTime( tomorrowAt( '23:45:00' ) );
		startPageView();

		expect( readCookie()?.expires ).toBe( new Date( tomorrowAt( '00:00:00' ).getTime() + DAY ).toUTCString() );
	} );

	it( 'keeps the refreshed expiry when the session becomes engaged', () => {
		jest.setSystemTime( tomorrowAt( '10:00:00' ) );
		startPageView();

		jest.setSystemTime( tomorrowAt( '10:20:00' ) );
		startPageView().setEngaged();

		expect( readCookie()?.is_engaged ).toBe( true );
		expect( readCookie()?.expires ).toBe( tomorrowAt( '10:50:00' ).toUTCString() );
	} );
} );
