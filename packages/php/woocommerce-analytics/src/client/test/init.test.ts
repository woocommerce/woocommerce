/**
 * External dependencies
 */
import { afterEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import type { AnalyticsConfig } from '../types/shared';

jest.mock( '../analytics', () => ( {
	Analytics: jest.fn().mockImplementation( () => ( { init: jest.fn() } ) ),
} ) );
jest.mock( '../session-manager', () => jest.fn() );

const SITE = 'https://shop.example.com/';

/**
 * Load the script with what the server printed, and return the page context it gives analytics.
 *
 * @param printed - What the server printed, and the URL the entry point saw the page load at.
 */
const pageContextFor = ( printed: {
	page?: string;
	site?: string;
	cookiePath?: string;
	paginationBase?: string;
	loadedUrl?: string;
} ) => {
	window.wcAnalytics = {
		trackEndpoint: '',
		eventQueue: [],
		commonProps: {},
		features: {},
		pages: {},
		assets_url: '',
		...printed,
	};
	let config: AnalyticsConfig | undefined;
	jest.isolateModules( () => {
		const { Analytics } = require( '../analytics' ) as {
			Analytics: jest.Mock;
		};
		require( '../init' );
		config = Analytics.mock.calls[ 0 ][ 1 ] as AnalyticsConfig;
	} );
	return config?.pageContext;
};

describe( 'init', () => {
	afterEach( () => {
		delete window.wcAnalytics;
	} );

	it( 'tracks the page with its site, path, pagination base and the URL it loaded at', () => {
		expect(
			pageContextFor( {
				page: 'term:45',
				site: SITE,
				cookiePath: '/',
				paginationBase: 'pagina',
				loadedUrl: 'https://shop.example.com/product-category/shoes/',
			} )
		).toEqual( {
			page: 'term:45',
			site: SITE,
			cookiePath: '/',
			paginationBase: 'pagina',
			url: 'https://shop.example.com/product-category/shoes/',
		} );
	} );

	it( 'uses the default pagination base for page markup cached before it was printed', () => {
		expect( pageContextFor( { page: 'shop', site: SITE, cookiePath: '/' } )?.paginationBase ).toBe( 'page' );
	} );

	it.each( [
		[
			'no page name, as without ClickHouse',
			{ site: SITE, cookiePath: '/' },
		],
		[ 'no site', { page: 'shop', cookiePath: '/' } ],
		[ 'no cookie path', { page: 'shop', site: SITE } ],
		[
			'a page name this script does not know',
			{ page: 'cart', site: SITE, cookiePath: '/' },
		],
	] )( 'tracks no page with %s', ( _, printed ) => {
		expect( pageContextFor( printed ) ).toBeUndefined();
	} );
} );
