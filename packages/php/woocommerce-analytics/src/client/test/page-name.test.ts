/**
 * @jest-environment-options {"url": "https://shop.example.com/"}
 */

/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import {
	forgetRecentPages,
	onUrlChange,
	getPageBefore,
	RECENT_PAGES_KEY,
	rememberPage,
} from '../page-name';

const SITE = 'https://shop.example.com/';

const { pushState, replaceState } = window.history;

const setReferrer = ( referrer: string ) => {
	Object.defineProperty( document, 'referrer', {
		value: referrer,
		configurable: true,
	} );
};

const visit = ( url: string, page: string ) => {
	window.history.pushState( {}, '', url );
	rememberPage( page, SITE );
};

describe( 'page names', () => {
	afterEach( () => {
		window.localStorage.clear();
		setReferrer( '' );
		window.history.pushState( {}, '', '/' );
		jest.restoreAllMocks();
		window.history.pushState = pushState;
		window.history.replaceState = replaceState;
	} );

	it( 'finds the name of the store page the shopper came from', () => {
		visit( '/product-category/shoes/?orderby=price', 'term:45' );
		visit( '/product/boot/', 'product:12' );

		setReferrer(
			'https://shop.example.com/product-category/shoes/?orderby=price'
		);

		expect( getPageBefore( SITE ) ).toBe( 'term:45' );
	} );

	it( 'matches a page visited with a fragment, which the referrer never has', () => {
		visit( '/shop/#main', 'shop' );

		setReferrer( 'https://shop.example.com/shop/' );

		expect( getPageBefore( SITE ) ).toBe( 'shop' );
	} );

	it.each( [
		[ 'no referrer', '' ],
		[ 'another site', 'https://search.example/?q=boots' ],
		[
			'a store page not visited with analytics',
			'https://shop.example.com/sale/',
		],
	] )( 'returns an empty name for %s', ( _, referrer ) => {
		visit( '/shop/', 'shop' );

		setReferrer( referrer );

		expect( getPageBefore( SITE ) ).toBe( '' );
	} );

	it( 'never stores the URL, which can carry an order key', () => {
		visit( '/checkout/order-received/1550/?key=wc_order_abc123', 'post:8' );

		const stored = window.localStorage.getItem( RECENT_PAGES_KEY ) ?? '';
		expect( stored ).not.toContain( 'wc_order_abc123' );
		expect( stored ).not.toContain( 'order-received' );
	} );

	it( 'keeps one entry per URL, with its latest name', () => {
		visit( '/', 'front' );
		visit( '/shop/', 'shop' );
		visit( '/', 'post:7' );

		setReferrer( 'https://shop.example.com/' );

		expect( getPageBefore( SITE ) ).toBe( 'post:7' );
		expect(
			JSON.parse(
				window.localStorage.getItem( RECENT_PAGES_KEY ) ?? '[]'
			)
		).toHaveLength( 2 );
	} );

	it( 'keeps only the 20 newest pages', () => {
		for ( let i = 1; i <= 21; i++ ) {
			visit( `/product/p${ i }/`, `product:${ i }` );
		}

		setReferrer( 'https://shop.example.com/product/p1/' );
		expect( getPageBefore( SITE ) ).toBe( '' );

		setReferrer( 'https://shop.example.com/product/p2/' );
		expect( getPageBefore( SITE ) ).toBe( 'product:2' );
	} );

	it( 'ignores stored entries that are malformed', () => {
		window.localStorage.setItem( RECENT_PAGES_KEY, 'not-json' );
		expect( getPageBefore( SITE ) ).toBe( '' );

		window.localStorage.setItem(
			RECENT_PAGES_KEY,
			JSON.stringify( [ 'junk', [ 'x', 'shop' ], [ 1 ] ] )
		);
		visit( '/shop/', 'shop' );

		expect(
			JSON.parse(
				window.localStorage.getItem( RECENT_PAGES_KEY ) ?? '[]'
			)
		).toHaveLength( 1 );
	} );

	it( 'carries on when the browser blocks storage', () => {
		jest.spyOn( Storage.prototype, 'getItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		jest.spyOn( Storage.prototype, 'setItem' ).mockImplementation( () => {
			throw new Error( 'blocked' );
		} );
		setReferrer( 'https://shop.example.com/shop/' );

		expect( () => rememberPage( 'shop', SITE ) ).not.toThrow();
		expect( getPageBefore( SITE ) ).toBe( '' );
	} );

	it( 'ignores pages another store on the same domain remembered', () => {
		visit( '/en/product/boot/', 'product:12' );
		rememberPage( 'product:12', 'https://shop.example.com/en/' );

		setReferrer( 'https://shop.example.com/en/product/boot/' );

		expect( getPageBefore( 'https://shop.example.com/de/' ) ).toBe( '' );
		expect( getPageBefore( 'https://shop.example.com/en/' ) ).toBe( 'product:12' );
	} );

	it.each( [ 'pushState', 'replaceState' ] as const )(
		'calls back after %s changes the URL without loading a page',
		( method ) => {
			const calls: string[] = [];
			onUrlChange( () => calls.push( window.location.pathname ) );

			window.history[ method ]( {}, '', '/shop/page/2/' );

			expect( calls ).toEqual( [ '/shop/page/2/' ] );
		}
	);

	it( 'calls back when the shopper goes back or forward without loading a page', () => {
		const callback = jest.fn();
		onUrlChange( callback );

		window.dispatchEvent( new PopStateEvent( 'popstate' ) );

		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'forgets the recent pages', () => {
		visit( '/shop/', 'shop' );

		forgetRecentPages();

		expect( window.localStorage.getItem( RECENT_PAGES_KEY ) ).toBeNull();
	} );
} );
