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
import { LAX_MARKER_KEY, maybeSetAnonId } from '../anon-id';

const EXPIRED = 'path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';

const anonIdCookies = () =>
	document.cookie
		.split( '; ' )
		.filter( ( cookie ) => cookie.startsWith( 'tk_ai=' ) );

describe( 'maybeSetAnonId', () => {
	let setCookie: jest.SpiedSetter< string >;

	beforeEach( () => {
		setCookie = jest.spyOn( Document.prototype, 'cookie', 'set' );
	} );

	afterEach( () => {
		setCookie.mockRestore();
		jest.restoreAllMocks();
		document.cookie = `tk_ai=; ${ EXPIRED }`;
		document.cookie = `tk_ai=; domain=.example.com; ${ EXPIRED }`;
		window.localStorage.clear();
	} );

	it( 'writes a new visitor ID as Lax, so links from other sites send it', () => {
		maybeSetAnonId();

		expect( anonIdCookies() ).toHaveLength( 1 );
		expect( setCookie ).toHaveBeenCalledWith(
			expect.stringMatching(
				/^tk_ai=[^;]+; path=\/; secure; samesite=lax; expires=/
			)
		);
		expect( window.localStorage.getItem( LAX_MARKER_KEY ) ).not.toBeNull();
	} );

	it( 'rewrites an existing visitor ID as Lax once, with the same value', () => {
		document.cookie = 'tk_ai=existing; path=/; secure; samesite=strict';
		setCookie.mockClear();

		maybeSetAnonId();
		maybeSetAnonId();

		expect( setCookie ).toHaveBeenCalledTimes( 1 );
		expect( setCookie ).toHaveBeenCalledWith(
			expect.stringMatching(
				/^tk_ai=existing; path=\/; secure; samesite=lax; expires=/
			)
		);
		expect( anonIdCookies() ).toEqual( [ 'tk_ai=existing' ] );
	} );

	it( 'leaves a visitor ID s.js wrote on the parent domain as the only one', () => {
		document.cookie = 'tk_ai=from-s-js; domain=.example.com; path=/';

		maybeSetAnonId();

		expect( anonIdCookies() ).toEqual( [ 'tk_ai=from-s-js' ] );
		document.cookie = `tk_ai=; domain=.example.com; ${ EXPIRED }`;
		expect( anonIdCookies() ).toEqual( [] );
	} );

	it( 'does not rewrite an existing visitor ID on every page when storage is full', () => {
		document.cookie = 'tk_ai=existing; path=/';
		jest.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'QuotaExceededError' );
		} );
		setCookie.mockClear();

		maybeSetAnonId();
		maybeSetAnonId();

		expect( setCookie ).not.toHaveBeenCalled();
		expect( anonIdCookies() ).toEqual( [ 'tk_ai=existing' ] );
	} );

	it( 'does not rewrite an existing visitor ID when storage cannot remember the rewrite', () => {
		document.cookie = 'tk_ai=existing; path=/';
		jest.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		setCookie.mockClear();

		maybeSetAnonId();

		expect( setCookie ).not.toHaveBeenCalled();
		expect( anonIdCookies() ).toEqual( [ 'tk_ai=existing' ] );
	} );
} );
