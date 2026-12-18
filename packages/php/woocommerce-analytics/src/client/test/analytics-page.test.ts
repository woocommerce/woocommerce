/**
 * @jest-environment-options {"url": "https://shop.example.com/product/boot/"}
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
import { Analytics } from '../analytics';
import { COOKIE_NAME } from '../constants';
import { forgetRecentPages, RECENT_PAGES_COOKIE, rememberPage } from '../page-name';
import { getCookie } from '../utils';
import SessionManager from '../session-manager';
import type { AnalyticsConfig } from '../types/shared';

type SentEvent = Record< string, unknown >;

const { pushState, replaceState } = window.history;

const changeConsent = ( value: 'allow' | 'deny' ) =>
	document.dispatchEvent(
		new CustomEvent( 'wp_listen_for_consent_change', { detail: { statistics: value } } )
	);

const setReferrer = ( referrer: string ) => {
	Object.defineProperty( document, 'referrer', {
		value: referrer,
		configurable: true,
	} );
};

/**
 * Run analytics on this page and return it with the events it sends, keyed by event name.
 *
 * @param config      - Analytics config for the page.
 * @param config.page - This page's name, or none as without ClickHouse.
 */
const runAnalytics = ( {
	page,
	paginationBase = 'page',
	loadedUrl = window.location.href,
	...config
}: Partial< AnalyticsConfig > & { page?: string; paginationBase?: string; loadedUrl?: string } ): {
	analytics: Analytics;
	sent: Record< string, SentEvent >;
} => {
	const sent: Record< string, SentEvent > = {};
	const analytics = new Analytics( new SessionManager(), {
		eventQueue: [ { eventName: 'product_view', props: { pi: 12 } } ],
		commonProps: {},
		pages: {},
		pageContext: page
			? { page, site: 'https://shop.example.com/', cookiePath: '/', paginationBase, url: loadedUrl }
			: undefined,
		...config,
		features: { ch: true, sessionTracking: true, ...config.features },
	} );

	if ( config.features?.proxy ) {
		// @ts-expect-error -- the API client is private; record what it would send.
		analytics.apiClient.addEvent = ( name: string, props: SentEvent ) => {
			sent[ name ] = props;
		};
	} else {
		window._wca = {
			push: ( props: SentEvent ) => {
				sent[
					String( props._en ).replace( 'woocommerceanalytics_', '' )
				] = props;
			},
		};
	}

	analytics.init();
	return { analytics, sent };
};

const runPage = ( config: Parameters< typeof runAnalytics >[ 0 ] ) => runAnalytics( config ).sent;

describe( 'page names on events', () => {
	beforeEach( () => {
		window.wp_has_consent = () => true;
	} );

	afterEach( () => {
		delete window.wp_has_consent;
		delete window.wp_consent_type;
		delete window._wca;
		forgetRecentPages();
		setReferrer( '' );
		document.cookie = `${ COOKIE_NAME }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
		document.cookie =
			'tk_ai=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
		jest.restoreAllMocks();
		window.history.pushState = pushState;
		window.history.replaceState = replaceState;
		window.history.pushState( {}, '', '/product/boot/' );
	} );

	it.each( [
		[ 'direct pixel', false ],
		[ 'proxy tracking', true ],
	] )(
		'sends this page and the page before on every event with %s',
		( _, proxy ) => {
			window.history.pushState( {}, '', '/product-category/shoes/' );
			rememberPage( 'term:45', '', 'https://shop.example.com/', '/' );
			window.history.pushState( {}, '', '/product/boot/' );
			setReferrer( 'https://shop.example.com/product-category/shoes/' );

			const sent = runPage( { page: 'product:12', features: { proxy } } );

			for ( const name of [
				'session_started',
				'page_view',
				'product_view',
			] ) {
				expect( sent[ name ] ).toMatchObject( {
					page: 'product:12',
					from_page: 'term:45',
				} );
			}
		}
	);

	it( 'sends an empty page before when the shopper came from another site', () => {
		setReferrer( 'https://search.example/?q=boots' );

		const sent = runPage( { page: 'product:12' } );

		expect( sent.page_view ).toMatchObject( {
			page: 'product:12',
			from_page: '',
		} );
	} );

	it( 'remembers this page for the next one', () => {
		runPage( { page: 'product:12' } );

		setReferrer( 'https://shop.example.com/product/boot/' );
		const next = runPage( { page: 'post:9' } );

		expect( next.page_view ).toMatchObject( {
			page: 'post:9',
			from_page: 'product:12',
		} );
	} );

	it( 'keeps the page that first led to a product page whose form posts back to its permalink', () => {
		window.history.pushState( {}, '', '/product-category/shoes/' );
		rememberPage( 'term:45', '', 'https://shop.example.com/', '/' );
		window.history.pushState( {}, '', '/product/boot/?color=blue' );
		setReferrer( 'https://shop.example.com/product-category/shoes/' );
		runPage( { page: 'product:12' } );

		window.history.pushState( {}, '', '/product/boot/' );
		setReferrer( 'https://shop.example.com/product/boot/?color=blue' );
		const postBack = runPage( { page: 'product:12' } );

		expect( postBack.page_view ).toMatchObject( { from_page: 'term:45' } );
		expect( getCookie( RECENT_PAGES_COOKIE )?.split( '|' ).pop() ).toMatch( /~product:12~term:45$/ );
	} );

	it( 'names the page that first led to a list after classic pagination loads its next page', () => {
		window.history.pushState( {}, '', '/' );
		rememberPage( 'front', '', 'https://shop.example.com/', '/' );
		window.history.pushState( {}, '', '/shop/' );
		setReferrer( 'https://shop.example.com/' );
		runPage( { page: 'shop' } );

		window.history.pushState( {}, '', '/shop/page/2/' );
		setReferrer( 'https://shop.example.com/shop/' );
		const pageTwo = runPage( { page: 'shop' } );

		expect( pageTwo.page_view ).toMatchObject( { page: 'shop', from_page: 'front' } );
	} );

	it( 'remembers this page again when consent is granted again on the page', () => {
		runPage( { page: 'product:12' } );
		changeConsent( 'deny' );
		forgetRecentPages();
		changeConsent( 'allow' );

		setReferrer( 'https://shop.example.com/product/boot/' );
		const next = runPage( { page: 'post:9' } );

		expect( next.page_view ).toMatchObject( { from_page: 'product:12' } );
	} );

	it( 'names the page before after block pagination changed its URL without loading a page', () => {
		window.history.pushState( {}, '', '/shop/' );
		runPage( { page: 'shop' } );
		window.history.pushState( {}, '', '/shop/page/2/' );

		window.history.pushState( {}, '', '/product/boot/' );
		setReferrer( 'https://shop.example.com/shop/page/2/' );
		const next = runPage( { page: 'product:12' } );

		expect( next.page_view ).toMatchObject( { from_page: 'shop' } );
	} );

	it( 'keeps the recent pages when the Mini-Cart refreshes the page through a cache-busting URL', () => {
		for ( let i = 1; i <= 9; i++ ) {
			window.history.pushState( {}, '', `/product/p${ i }/` );
			rememberPage( `product:${ i }`, '', 'https://shop.example.com/', '/' );
		}
		window.history.pushState( {}, '', '/shop/' );
		runPage( { page: 'shop' } );

		for ( let i = 0; i < 12; i++ ) {
			window.history.replaceState( {}, '', `/shop/?wc-cache-bust=${ i }` );
			window.history.replaceState( {}, '', '/shop/' );
		}

		// Loading the next page drops this page's history patch.
		window.history.pushState = pushState;
		window.history.pushState( {}, '', '/product/boot/' );
		setReferrer( 'https://shop.example.com/product/p1/' );
		const next = runPage( { page: 'product:12' } );

		expect( next.page_view ).toMatchObject( { from_page: 'product:1' } );
	} );

	it( 'remembers no page name for a URL on another path, as when a theme swaps the page in place', () => {
		window.history.pushState( {}, '', '/shop/' );
		runPage( { page: 'shop' } );
		window.history.pushState( {}, '', '/product-category/shoes/' );

		window.history.pushState( {}, '', '/product/boot/' );
		setReferrer( 'https://shop.example.com/product-category/shoes/' );
		const next = runPage( { page: 'product:12' } );

		expect( next.page_view ).toMatchObject( { from_page: '' } );
	} );

	it( 'sends no page names once the URL moves to another path in place, but keeps them through pagination', () => {
		window.history.pushState( {}, '', '/shop/' );
		const { analytics, sent } = runAnalytics( { page: 'shop' } );

		window.history.pushState( {}, '', '/shop/page/2/' );
		analytics.recordEvent( 'add_to_cart' );
		expect( sent.add_to_cart ).toMatchObject( { page: 'shop' } );

		window.history.pushState( {}, '', '/product-category/shoes/' );
		analytics.recordEvent( 'add_to_cart' );
		expect( sent.add_to_cart ).not.toHaveProperty( 'page' );
		expect( sent.add_to_cart ).not.toHaveProperty( 'from_page' );
	} );

	it( 'keeps the page name through block pagination on a store that renamed its pagination base', () => {
		window.history.pushState( {}, '', '/tienda/' );
		const { analytics, sent } = runAnalytics( { page: 'shop', paginationBase: 'pagina' } );

		window.history.pushState( {}, '', '/tienda/pagina/2/' );
		analytics.recordEvent( 'add_to_cart' );

		expect( sent.add_to_cart ).toMatchObject( { page: 'shop' } );
	} );

	it( 'sends and remembers no page name when the URL moved to another path before tracking started', () => {
		// As when a consent plugin holds tracking back while a theme swaps the shop for a category in place.
		window.history.pushState( {}, '', '/product-category/shoes/' );
		const sent = runPage( { page: 'shop', loadedUrl: 'https://shop.example.com/shop/' } );

		expect( sent.page_view ).not.toHaveProperty( 'page' );
		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'remembers no URL change after statistics consent is withdrawn', () => {
		window.history.pushState( {}, '', '/shop/' );
		runPage( { page: 'shop' } );
		window.wp_has_consent = () => false;
		changeConsent( 'deny' );
		forgetRecentPages();

		window.history.pushState( {}, '', '/shop/page/2/' );

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'remembers nothing when consent was withdrawn while the script loaded', () => {
		window.wp_has_consent = () => false;
		window.wp_consent_type = 'optin';

		runPage( { page: 'shop' } );

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'sends no page names when the page has none, as without ClickHouse', () => {
		const sent = runPage( {} );

		expect( sent.page_view ).not.toHaveProperty( 'page' );
		expect( sent.page_view ).not.toHaveProperty( 'from_page' );
	} );
} );
