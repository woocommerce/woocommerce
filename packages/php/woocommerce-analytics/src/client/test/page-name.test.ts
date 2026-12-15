/**
 * @jest-environment-options {"url": "https://shop.example.com/"}
 */

/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';
import { readFileSync } from 'fs';
import { join } from 'path';

/**
 * Internal dependencies
 */
import {
	forgetRecentPages,
	getPageBefore,
	isPageName,
	onUrlChange,
	pathWithoutPageNumber,
	RECENT_PAGES_COOKIE,
	rememberPage,
} from '../page-name';
import { getCookie } from '../utils';

const SITE = 'https://shop.example.com/';

const { pushState, replaceState } = window.history;

const setReferrer = ( referrer: string ) => {
	Object.defineProperty( document, 'referrer', { value: referrer, configurable: true } );
};

const visit = ( url: string, page: string, fromPage = '' ) => {
	window.history.pushState( {}, '', url );
	rememberPage( page, fromPage, SITE, '/' );
};

const storedEntries = () => ( getCookie( RECENT_PAGES_COOKIE ) ?? '' ).split( '|' ).filter( Boolean );

describe( 'page names', () => {
	afterEach( () => {
		forgetRecentPages();
		setReferrer( '' );
		window.history.pushState( {}, '', '/' );
		jest.restoreAllMocks();
		window.history.pushState = pushState;
		window.history.replaceState = replaceState;
	} );

	it( 'finds the name of the store page the shopper came from', () => {
		visit( '/product-category/shoes/?orderby=price', 'term:45', 'front' );
		visit( '/product/boot/', 'product:12', 'term:45' );

		setReferrer( 'https://shop.example.com/product-category/shoes/?orderby=price' );

		expect( getPageBefore( SITE ).page ).toBe( 'term:45' );
	} );

	it( 'stores each page with the page before it, for the server to read at add to cart', () => {
		visit( '/product/boot/', 'product:12', 'term:45' );

		expect( storedEntries() ).toEqual( [ expect.stringMatching( /^[0-9a-z]{1,7}~product:12~term:45$/ ) ] );
	} );

	it( 'writes exactly the cookie the server reads, from the fixture its PHP test also reads', () => {
		const fixture = JSON.parse(
			readFileSync( join( __dirname, '../../../tests/fixtures/recent-pages-cookie.json' ), 'utf8' )
		);

		for ( const { site, url, page, fromPage, cookie } of fixture.cases ) {
			forgetRecentPages();
			window.history.pushState( {}, '', url );
			rememberPage( page, fromPage, site, '/' );

			expect( getCookie( fixture.name ) ).toBe( cookie );
		}
	} );

	it( 'keeps exactly the page names the server accepts, from the fixture its PHP test also reads', () => {
		const { pageNames } = JSON.parse(
			readFileSync( join( __dirname, '../../../tests/fixtures/recent-pages-cookie.json' ), 'utf8' )
		);

		for ( const name of pageNames.valid ) {
			expect( [ name, isPageName( name ) ] ).toEqual( [ name, true ] );
		}
		for ( const name of pageNames.invalid ) {
			expect( [ name, isPageName( name ) ] ).toEqual( [ name, false ] );
		}
	} );

	it( 'returns the page before with the page that led to it', () => {
		visit( '/product/boot/?color=blue', 'product:12', 'term:45' );

		setReferrer( 'https://shop.example.com/product/boot/?color=blue' );

		expect( getPageBefore( SITE ) ).toEqual( { page: 'product:12', fromPage: 'term:45' } );
	} );

	it( 'matches a page visited with a fragment, which the referrer never has', () => {
		visit( '/shop/#main', 'shop' );

		setReferrer( 'https://shop.example.com/shop/' );

		expect( getPageBefore( SITE ).page ).toBe( 'shop' );
	} );

	it.each( [
		[ 'no referrer', '' ],
		[ 'another site', 'https://search.example/?q=boots' ],
		[ 'a store page not visited with analytics', 'https://shop.example.com/sale/' ],
	] )( 'returns an empty name for %s', ( _, referrer ) => {
		visit( '/shop/', 'shop' );

		setReferrer( referrer );

		expect( getPageBefore( SITE ).page ).toBe( '' );
	} );

	it( 'never stores the URL, which can carry an order key', () => {
		visit( '/checkout/order-received/1550/?key=wc_order_abc123', 'post:8' );

		expect( document.cookie ).not.toContain( 'wc_order_abc123' );
		expect( document.cookie ).not.toContain( 'order-received' );
	} );

	it( 'keeps one entry per URL, with its latest name', () => {
		visit( '/', 'front' );
		visit( '/shop/', 'shop' );
		visit( '/', 'post:7' );

		setReferrer( 'https://shop.example.com/' );

		expect( getPageBefore( SITE ).page ).toBe( 'post:7' );
		expect( storedEntries() ).toHaveLength( 2 );
	} );

	it( 'keeps only the 10 newest pages, in a small cookie', () => {
		for ( let i = 1; i <= 11; i++ ) {
			visit( `/product/p${ i }/`, `product:${ 10000 + i }`, 'term:12345' );
		}

		setReferrer( 'https://shop.example.com/product/p1/' );
		expect( getPageBefore( SITE ).page ).toBe( '' );

		setReferrer( 'https://shop.example.com/product/p2/' );
		expect( getPageBefore( SITE ).page ).toBe( 'product:10002' );
		expect( ( getCookie( RECENT_PAGES_COOKIE ) ?? '' ).length ).toBeLessThan( 330 );
	} );

	it( 'ignores pages another store on the same domain remembered', () => {
		window.history.pushState( {}, '', '/en/product/boot/' );
		rememberPage( 'product:12', '', 'https://shop.example.com/en/', '/' );

		setReferrer( 'https://shop.example.com/en/product/boot/' );

		expect( getPageBefore( 'https://shop.example.com/de/' ).page ).toBe( '' );
		expect( getPageBefore( 'https://shop.example.com/en/' ).page ).toBe( 'product:12' );
	} );

	it( 'keeps the recent pages under the store path, so other stores on the domain never receive them', () => {
		window.history.pushState( {}, '', '/store-a/shop/' );
		rememberPage( 'shop', '', 'https://shop.example.com/store-a/', '/store-a/' );

		window.history.pushState( {}, '', '/store-b/' );
		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();

		window.history.pushState( {}, '', '/store-a/product/boot/' );
		expect( storedEntries() ).toHaveLength( 1 );

		forgetRecentPages( '/store-a/' );
		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'reads its own cookie when a store at the domain root sends one of the same name', () => {
		const storeA = 'https://shop.example.com/store-a/';
		document.cookie = `${ RECENT_PAGES_COOKIE }=abc~front~; path=/`;
		window.history.pushState( {}, '', '/store-a/product-category/shoes/' );
		rememberPage( 'term:45', '', storeA, '/store-a/' );
		window.history.pushState( {}, '', '/store-a/product/boot/' );
		rememberPage( 'product:12', 'term:45', storeA, '/store-a/' );

		setReferrer( 'https://shop.example.com/store-a/product-category/shoes/' );

		expect( getPageBefore( storeA ).page ).toBe( 'term:45' );
		forgetRecentPages( '/store-a/' );
	} );

	it( 'writes the cookie for two days, for this site only, and only over HTTPS on an HTTPS store', () => {
		const set = jest.spyOn( document, 'cookie', 'set' );

		visit( '/shop/', 'shop' );

		expect( set ).toHaveBeenCalledWith(
			expect.stringMatching( /; path=\/; secure; samesite=strict; max-age=172800$/ )
		);
	} );

	it.each( [
		[ 'no fields', 'junk' ],
		[ 'two fields', 'k3x9q2~shop' ],
		[ 'an uppercase hash', 'ABC~shop~' ],
		[ 'a hash longer than 32 bits', 'abcdefgh~shop~' ],
		[ 'markup as the page', 'k3x9q2~<b>~' ],
		[ 'a page name the server never gives', 'k3x9q2~cart~' ],
		[ 'a zero ID', 'k3x9q2~post:0~' ],
		[ 'markup as the page before', 'k3x9q2~shop~<i>' ],
		[ 'a page before the server never gives', 'k3x9q2~shop~my-account' ],
	] )( 'drops a stored entry with %s', ( _, entry ) => {
		document.cookie = `${ RECENT_PAGES_COOKIE }=${ entry }; path=/`;

		visit( '/shop/', 'shop' );

		expect( storedEntries() ).toEqual( [ expect.stringMatching( /~shop~$/ ) ] );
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

	it( 'passes the URL a replaceState call replaced, and none for pushState', () => {
		window.history.pushState( {}, '', '/shop/' );
		const callback = jest.fn();
		onUrlChange( callback );

		window.history.replaceState( {}, '', '/shop/?wc-cache-bust=abc' );
		window.history.pushState( {}, '', '/shop/page/2/' );

		expect( callback.mock.calls ).toEqual( [ [ 'https://shop.example.com/shop/' ], [ undefined ] ] );
	} );

	it( 'drops the page under the URL this one replaced, as nothing can link from it now', () => {
		visit( '/shop/', 'shop' );
		window.history.replaceState( {}, '', '/shop/?wc-cache-bust=abc' );

		rememberPage( 'shop', '', SITE, '/', 'https://shop.example.com/shop/' );

		expect( storedEntries() ).toHaveLength( 1 );
		setReferrer( 'https://shop.example.com/shop/?wc-cache-bust=abc' );
		expect( getPageBefore( SITE ).page ).toBe( 'shop' );
	} );

	it.each( [
		[ '/shop/', '/shop' ],
		[ '/shop/page/2/', '/shop' ],
		[ '/product-category/shoes/page/12', '/product-category/shoes' ],
		[ '/page/2/?s=boots', '' ],
		[ '/product/page-builder/', '/product/page-builder' ],
	] )( 'gives %s the path %p without its page number', ( url, path ) => {
		expect( pathWithoutPageNumber( `https://shop.example.com${ url }` ) ).toBe( path );
	} );

	it.each( [
		[ '/tienda/pagina/2/', 'pagina', '/tienda' ],
		[ '/tienda/page/2/', 'pagina', '/tienda/page/2' ],
		[ '/магазин/страница/3/', 'страница', new URL( 'https://shop.example.com/магазин' ).pathname ],
	] )( 'gives %s the path without its page number when the pagination base is %p', ( url, base, path ) => {
		expect( pathWithoutPageNumber( `https://shop.example.com${ url }`, base ) ).toBe( path );
	} );

	it( 'keeps the URL change when the callback throws, so the store navigates as before', () => {
		onUrlChange( () => {
			throw new Error( 'boom' );
		} );

		expect( () => window.history.pushState( {}, '', '/shop/page/2/' ) ).not.toThrow();
		expect( window.location.pathname ).toBe( '/shop/page/2/' );
	} );

	it( 'calls back when the shopper goes back or forward without loading a page', () => {
		const callback = jest.fn();
		onUrlChange( callback );

		window.dispatchEvent( new PopStateEvent( 'popstate' ) );

		expect( callback ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'forgets the recent pages', () => {
		visit( '/shop/', 'shop' );

		forgetRecentPages();

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );
} );
