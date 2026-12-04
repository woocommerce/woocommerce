/**
 * @jest-environment-options {"url": "https://shop.example/product/shirt/"}
 */

/**
 * External dependencies
 */
import { afterEach, describe, expect, it } from '@jest/globals';
import { readFileSync } from 'fs';
import { join } from 'path';

/**
 * Internal dependencies
 */
import { FOUND_FROM_COOKIE, rememberFoundFrom } from '../found-from';
import { getCookie } from '../utils';

const setReferrer = ( referrer: string ) => {
	Object.defineProperty( document, 'referrer', {
		value: referrer,
		configurable: true,
	} );
};

const storedEntries = (): unknown[] => {
	const raw = getCookie( FOUND_FROM_COOKIE );
	return raw ? JSON.parse( decodeURIComponent( raw ) ) : [];
};

const storeEntries = ( entries: unknown ) => {
	document.cookie = `${ FOUND_FROM_COOKIE }=${ encodeURIComponent( JSON.stringify( entries ) ) }; path=/`;
};

const PRIVATE_PAGES = {
	segments: [
		'order-received',
		'view-order',
		'my-account',
		'bestellung-erhalten',
	],
	prefixes: [ '/konto', '/bewertung' ],
};

const storedPages = () =>
	storedEntries().map( ( entry ) => ( entry as unknown[] )[ 1 ] );

describe( 'rememberFoundFrom', () => {
	afterEach( () => {
		document.cookie = `${ FOUND_FROM_COOKIE }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
		setReferrer( '' );
	} );

	it( 'remembers the on-site page the product page was reached from', () => {
		setReferrer(
			'https://shop.example/product-category/Computers/?orderby=price'
		);

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '/product-category/Computers/' ],
		] );
	} );

	it( 'writes exactly the cookie the server reads, from the fixture its PHP test also reads', () => {
		const fixture = JSON.parse(
			readFileSync(
				join(
					__dirname,
					'../../../tests/fixtures/found-from-cookie.json'
				),
				'utf8'
			)
		);
		setReferrer( fixture.referrer );

		rememberFoundFrom( [ fixture.productId ], PRIVATE_PAGES );

		expect( window.location.pathname ).toBe( fixture.productPage );
		expect( getCookie( fixture.name ) ).toBe( fixture.cookie );
	} );

	it( 'stores numbers in the previous page as 0', () => {
		setReferrer( 'https://shop.example/blog/2026/12/sale/' );

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '/blog/0/0/sale/' ],
		] );
	} );

	it.each( [
		[ 'https://shop.example/author/Jane-Smith/', '/author/0/' ],
		[
			'https://shop.example/en/members/jane/activity/',
			'/en/members/0/activity/',
		],
		[
			'https://shop.example/wishlist/view/3f2a9c1e-77b0-4c1d-9a55-0d6c2e1f8a90/',
			'/wishlist/view/0/',
		],
		[ 'https://shop.example/members/search/activity/', '/members/0' ],
		[ 'https://shop.example/search/Red%20Shoes/', '/search' ],
	] )(
		'stores names, UUIDs and searches in the previous page as the server keys them: %s',
		( referrer, stored ) => {
			setReferrer( referrer );

			rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

			expect( storedEntries() ).toEqual( [
				[ [ 12 ], '/product/shirt/', stored ],
			] );
		}
	);

	it.each( [
		'https://shop.example/checkout/order-received/1550/?key=wc_order_x',
		'https://shop.example/checkout/Bestellung-Erhalten/1550/',
		'https://shop.example/my-account/view-order/1550/',
		'https://shop.example/konto/edit-address/',
		'https://shop.example/bewertung/1550/',
		'https://shop.example/u/jane@example.com/',
		'https://shop.example/u/jane%40example.com/',
	] )(
		'stores an empty path for an account, order, review or email page: %s',
		( referrer ) => {
			setReferrer( referrer );

			rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

			expect( storedEntries() ).toEqual( [
				[ [ 12 ], '/product/shirt/', '' ],
			] );
		}
	);

	it( 'treats the www host as the same store', () => {
		setReferrer( 'https://www.shop.example/shop/' );

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'stores an empty path for another site or no referrer', () => {
		setReferrer( 'https://search.example/?q=shirt' );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );
		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '' ],
		] );

		setReferrer( '' );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );
		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '' ],
		] );
	} );

	it( 'keeps the first page when the product page reloads or posts back to itself', () => {
		setReferrer( 'https://shop.example/shop/' );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		setReferrer( 'https://shop.example/product/shirt/' );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'stores one entry for all of a grouped product page, however many children it has', () => {
		const ids = Array.from( { length: 12 }, ( _, i ) => 100 + i );
		setReferrer( 'https://shop.example/sale/' );

		rememberFoundFrom( ids, PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ ids, '/product/shirt/', '/sale/' ],
		] );
	} );

	it( 'replaces the entry for this page and moves it to the newest place', () => {
		storeEntries( [
			[ [ 12 ], '/product/shirt/', '/old/' ],
			[ [ 7 ], '/product/hat/', '/sale/' ],
		] );
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 7 ], '/product/hat/', '/sale/' ],
			[ [ 12 ], '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'keeps only the ten newest product pages', () => {
		storeEntries(
			Array.from( { length: 10 }, ( _, i ) => [
				[ i + 1 ],
				`/product/p${ i + 1 }/`,
				'/shop/',
			] )
		);
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 99 ], PRIVATE_PAGES );

		expect( storedPages() ).toEqual( [
			...Array.from( { length: 9 }, ( _, i ) => `/product/p${ i + 2 }/` ),
			'/product/shirt/',
		] );
	} );

	it( 'drops the oldest entries to stay under the cookie size limit', () => {
		const longPath = `/${ 'a'.repeat( 700 ) }/`;
		storeEntries(
			Array.from( { length: 5 }, ( _, i ) => [
				[ i + 1 ],
				`${ longPath }${ i }/`,
				longPath,
			] )
		);
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 99 ], PRIVATE_PAGES );

		const pages = storedPages();
		expect(
			( getCookie( FOUND_FROM_COOKIE ) ?? '' ).length
		).toBeLessThanOrEqual( 3000 );
		expect( pages[ pages.length - 1 ] ).toBe( '/product/shirt/' );
		expect( pages ).not.toContain( `${ longPath }0/` );
	} );

	it( 'writes nothing when one entry alone is over the cookie size limit', () => {
		setReferrer( `https://shop.example/${ 'a'.repeat( 3100 ) }/` );

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( getCookie( FOUND_FROM_COOKIE ) ).toBeNull();
	} );

	it( "drops this page's earlier entry when its new entry is too long to store", () => {
		const tooLong = `https://shop.example/${ 'a'.repeat( 3100 ) }/`;
		storeEntries( [
			[ [ 12 ], '/product/shirt/', '/old/' ],
			[ [ 7 ], '/product/hat/', '/sale/' ],
		] );
		setReferrer( tooLong );

		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( storedEntries() ).toEqual( [
			[ [ 7 ], '/product/hat/', '/sale/' ],
		] );

		storeEntries( [ [ [ 12 ], '/product/shirt/', '/old/' ] ] );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );

		expect( getCookie( FOUND_FROM_COOKIE ) ).toBeNull();
	} );

	it( 'ignores a malformed cookie and malformed entries', () => {
		document.cookie = `${ FOUND_FROM_COOKIE }=not-json; path=/`;
		setReferrer( 'https://shop.example/shop/' );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );
		expect( storedEntries() ).toEqual( [
			[ [ 12 ], '/product/shirt/', '/shop/' ],
		] );

		storeEntries( [
			[ 7, '/a/', '/b/' ],
			[ [ '7' ], '/a/', '/b/' ],
			[ [ 8 ], '/a/' ],
			'junk',
			[ [ 9 ], '/product/x/', '/y/' ],
			[ [ 10 ], '/product/z/', '/w/', 'a field added later' ],
		] );
		rememberFoundFrom( [ 12 ], PRIVATE_PAGES );
		expect( storedEntries() ).toEqual( [
			[ [ 9 ], '/product/x/', '/y/' ],
			[ [ 10 ], '/product/z/', '/w/', 'a field added later' ],
			[ [ 12 ], '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'writes nothing on pages without products', () => {
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [], PRIVATE_PAGES );

		expect( getCookie( FOUND_FROM_COOKIE ) ).toBeNull();
	} );
} );
