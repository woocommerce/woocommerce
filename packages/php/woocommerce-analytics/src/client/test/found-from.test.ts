/**
 * @jest-environment-options {"url": "https://shop.example/product/shirt/"}
 */

/**
 * External dependencies
 */
import { afterEach, describe, expect, it } from '@jest/globals';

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

describe( 'rememberFoundFrom', () => {
	afterEach( () => {
		document.cookie = `${ FOUND_FROM_COOKIE }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
		setReferrer( '' );
	} );

	it( 'remembers the on-site page the product page was reached from', () => {
		setReferrer(
			'https://shop.example/product-category/Computers/?orderby=price'
		);

		rememberFoundFrom( [ 12 ] );

		expect( storedEntries() ).toEqual( [
			[ 12, '/product/shirt/', '/product-category/Computers/' ],
		] );
	} );

	it( 'treats the www host as the same store', () => {
		setReferrer( 'https://www.shop.example/shop/' );

		rememberFoundFrom( [ 12 ] );

		expect( storedEntries() ).toEqual( [
			[ 12, '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'stores an empty path for another site or no referrer', () => {
		setReferrer( 'https://search.example/?q=shirt' );
		rememberFoundFrom( [ 12 ] );
		expect( storedEntries() ).toEqual( [ [ 12, '/product/shirt/', '' ] ] );

		setReferrer( '' );
		rememberFoundFrom( [ 13 ] );
		expect( storedEntries() ).toEqual( [
			[ 12, '/product/shirt/', '' ],
			[ 13, '/product/shirt/', '' ],
		] );
	} );

	it( 'keeps the first page when the product page reloads or posts back to itself', () => {
		setReferrer( 'https://shop.example/shop/' );
		rememberFoundFrom( [ 12 ] );

		setReferrer( 'https://shop.example/product/shirt/' );
		rememberFoundFrom( [ 12 ] );

		expect( storedEntries() ).toEqual( [
			[ 12, '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'records every product of a grouped product page, replacing older entries for them', () => {
		storeEntries( [
			[ 21, '/product/old/', '/old/' ],
			[ 7, '/product/hat/', '/sale/' ],
		] );
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 20, 21 ] );

		expect( storedEntries() ).toEqual( [
			[ 7, '/product/hat/', '/sale/' ],
			[ 20, '/product/shirt/', '/shop/' ],
			[ 21, '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'keeps only the ten newest entries', () => {
		storeEntries(
			Array.from( { length: 10 }, ( _, i ) => [
				i + 1,
				`/product/p${ i + 1 }/`,
				'/shop/',
			] )
		);
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 99 ] );

		const ids = storedEntries().map(
			( entry ) => ( entry as unknown[] )[ 0 ]
		);
		expect( ids ).toEqual( [ 2, 3, 4, 5, 6, 7, 8, 9, 10, 99 ] );
	} );

	it( 'drops the oldest entries to stay under the cookie size limit', () => {
		const longPath = `/${ 'a'.repeat( 700 ) }/`;
		storeEntries(
			Array.from( { length: 5 }, ( _, i ) => [
				i + 1,
				longPath,
				longPath,
			] )
		);
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [ 99 ] );

		const raw = getCookie( FOUND_FROM_COOKIE ) ?? '';
		const ids = storedEntries().map(
			( entry ) => ( entry as unknown[] )[ 0 ]
		);
		expect( raw.length ).toBeLessThanOrEqual( 3000 );
		expect( ids[ ids.length - 1 ] ).toBe( 99 );
		expect( ids ).not.toContain( 1 );
	} );

	it( 'ignores a malformed cookie and malformed entries', () => {
		document.cookie = `${ FOUND_FROM_COOKIE }=not-json; path=/`;
		setReferrer( 'https://shop.example/shop/' );
		rememberFoundFrom( [ 12 ] );
		expect( storedEntries() ).toEqual( [
			[ 12, '/product/shirt/', '/shop/' ],
		] );

		storeEntries( [
			[ '7', '/a/', '/b/' ],
			[ 8, '/a/' ],
			'junk',
			[ 9, '/product/x/', '/y/' ],
		] );
		rememberFoundFrom( [ 12 ] );
		expect( storedEntries() ).toEqual( [
			[ 9, '/product/x/', '/y/' ],
			[ 12, '/product/shirt/', '/shop/' ],
		] );
	} );

	it( 'writes nothing on pages without products', () => {
		setReferrer( 'https://shop.example/shop/' );

		rememberFoundFrom( [] );

		expect( getCookie( FOUND_FROM_COOKIE ) ).toBeNull();
	} );
} );
