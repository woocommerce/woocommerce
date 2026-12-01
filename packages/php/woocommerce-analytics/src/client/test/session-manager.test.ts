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

const startPageView = () => {
	const sessionManager = new SessionManager();
	sessionManager.init();
	return sessionManager;
};

const readCookie = () => new SessionManager().getSessionCookie();

// jsdom expires cookies on the real clock, so check the expiry the browser is told instead.
const lastWrittenExpiry = ( setCookie: jest.SpiedSetter< string > ) =>
	String( setCookie.mock.calls.at( -1 )?.[ 0 ] ).match( /expires=([^;]+)/ )?.[ 1 ];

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
		jest.setSystemTime( new Date( '2030-06-01T10:00:00Z' ) );
		const first = startPageView();

		jest.setSystemTime( new Date( '2030-06-01T10:20:00Z' ) );
		const setCookie = jest.spyOn( Document.prototype, 'cookie', 'set' );
		const second = startPageView();

		const expected = new Date( '2030-06-01T10:50:00Z' ).toUTCString();
		expect( second.sessionId ).toBe( first.sessionId );
		expect( second.isNewSession ).toBe( false );
		expect( lastWrittenExpiry( setCookie ) ).toBe( expected );
		expect( readCookie()?.expires ).toBe( expected );
	} );

	it( 'stays alive across page views spread over more than 30 minutes', () => {
		jest.setSystemTime( new Date( '2030-06-01T10:00:00Z' ) );
		const first = startPageView();

		for ( let i = 0; i < 4; i++ ) {
			jest.advanceTimersByTime( 20 * MINUTE );
			expect( startPageView().sessionId ).toBe( first.sessionId );
			expect( readCookie()?.expires ).toBe( new Date( Date.now() + 30 * MINUTE ).toUTCString() );
		}
	} );

	it( 'never extends the session past the next UTC midnight', () => {
		jest.setSystemTime( new Date( '2030-06-01T23:20:00Z' ) );
		startPageView();

		jest.setSystemTime( new Date( '2030-06-01T23:45:00Z' ) );
		startPageView();

		expect( readCookie()?.expires ).toBe( new Date( '2030-06-02T00:00:00Z' ).toUTCString() );
	} );

	it( 'keeps the refreshed expiry when the session becomes engaged', () => {
		jest.setSystemTime( new Date( '2030-06-01T10:00:00Z' ) );
		startPageView();

		jest.setSystemTime( new Date( '2030-06-01T10:20:00Z' ) );
		startPageView().setEngaged();

		expect( readCookie()?.is_engaged ).toBe( true );
		expect( readCookie()?.expires ).toBe( new Date( '2030-06-01T10:50:00Z' ).toUTCString() );
	} );
} );
