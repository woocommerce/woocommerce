/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { RECENT_PAGES_COOKIE } from '../page-name';
import { getCookie } from '../utils';

const TRACKING_SCRIPT_URL = 'https://stats.wp.com/s-202642.js';

jest.mock( '../public-path', () => ( {} ) );

const mockInitAnalytics = jest.fn();
jest.mock( '../init', () => {
	mockInitAnalytics();
	return {};
} );

const addedListeners: Array< [ string, EventListenerOrEventListenerObject ] > = [];

const getTrackingScripts = () =>
	Array.from( document.querySelectorAll< HTMLScriptElement >( 'script' ) ).filter(
		script => script.getAttribute( 'src' ) === TRACKING_SCRIPT_URL
	);

const isTrackingScriptLoaded = () =>
	getTrackingScripts().some( script => script.getAttribute( 'type' ) !== 'text/plain' );

/**
 * Print the s.js tag the way PHP does, then run the entry point as a fresh page load and let its dynamic import settle.
 *
 * @param printedTag              - `held` with a consent plugin, `regular` without one.
 * @param consentManaged          - Whether a consent plugin decides, so the client waits for a delayed WP Consent API script.
 * @param statisticsConsentCookie - The cookie the WP Consent API stores the statistics choice in.
 * @param cookiePath              - The store's path, which the recent pages cookie is kept under.
 */
async function loadPage(
	printedTag: 'held' | 'regular' = 'held',
	consentManaged = printedTag === 'held',
	statisticsConsentCookie?: string,
	cookiePath?: string
) {
	const tag = document.createElement( 'script' );
	tag.setAttribute( 'src', TRACKING_SCRIPT_URL );
	if ( printedTag === 'held' ) {
		tag.setAttribute( 'type', 'text/plain' );
		tag.setAttribute( 'data-wc-analytics-consent', 'statistics' );
	}
	document.head.appendChild( tag );

	window.wcAnalytics = {
		trackEndpoint: '',
		eventQueue: [],
		commonProps: {},
		features: {},
		pages: {},
		assets_url: '',
		consentManaged,
		statisticsConsentCookie,
		cookiePath,
	};
	// A fresh registry also makes the dynamic import of `../init` run its mock factory again.
	jest.resetModules();
	require( '../index' );
	await flushPromises();
}

const flushPromises = () => jest.advanceTimersByTimeAsync( 0 );

/**
 * Load the WP Consent API script that a delay-JS plugin held back, and run the client's next check for it.
 *
 * @param hasConsent - What `wp_has_consent()` answers.
 */
async function loadDelayedConsentApi( hasConsent: boolean | ( () => boolean ) ) {
	window.wp_has_consent = typeof hasConsent === 'function' ? hasConsent : () => hasConsent;
	await jest.runOnlyPendingTimersAsync();
}

function changeConsent( value: 'allow' | 'deny' ) {
	document.dispatchEvent(
		new CustomEvent( 'wp_listen_for_consent_change', {
			detail: { statistics: value },
		} )
	);
}

describe( 'client entry point', () => {
	beforeEach( () => {
		( window as unknown as { jQuery: ( callback: () => void ) => void } ).jQuery = callback =>
			callback();

		jest.useFakeTimers();

		// Track listeners so one test's page cannot react to events dispatched in the next.
		const addEventListener = document.addEventListener.bind( document );
		jest.spyOn( document, 'addEventListener' ).mockImplementation(
			( type: string, listener, options ) => {
				addedListeners.push( [ type, listener ] );
				addEventListener( type, listener, options );
			}
		);
	} );

	afterEach( () => {
		addedListeners.forEach( ( [ type, listener ] ) =>
			document.removeEventListener( type, listener )
		);
		addedListeners.length = 0;
		jest.useRealTimers();
		jest.restoreAllMocks();
		mockInitAnalytics.mockClear();
		document.head.replaceChildren();
		delete window.wcAnalytics;
		delete window.wp_has_consent;
		delete window.waitfor_consent_hook;
		delete window.wp_consent_type;
		delete window.wp_fallback_consent_type;
		delete window._wca;
		document.cookie = 'tk_or=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
		document.cookie = `${ RECENT_PAGES_COOKIE }=; path=/store-a/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
		document.cookie = `${ RECENT_PAGES_COOKIE }=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT`;
		document.cookie = 'wp_consent_statistics=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT';
		window.history.pushState( {}, '', '/' );
	} );

	it( 'loads s.js and analytics when statistics consent is given', async () => {
		window.wp_has_consent = () => true;

		await loadPage();

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads neither s.js nor analytics without statistics consent', async () => {
		window.wp_has_consent = () => false;

		await loadPage();

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'loads s.js and analytics once consent is granted on the page', async () => {
		window.wp_has_consent = () => false;
		await loadPage();

		changeConsent( 'allow' );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads neither s.js nor analytics while a delayed WP Consent API script has not loaded', async () => {
		await loadPage();

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'loads s.js and analytics once a delayed WP Consent API script reports consent', async () => {
		await loadPage();

		await loadDelayedConsentApi( true );

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads neither s.js nor analytics once a delayed WP Consent API script reports no consent', async () => {
		await loadPage();

		await loadDelayedConsentApi( false );

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'loads s.js and analytics once consent is granted after a delayed WP Consent API script loads', async () => {
		await loadPage();
		await loadDelayedConsentApi( false );

		changeConsent( 'allow' );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads s.js and analytics once when consent is granted as a delayed WP Consent API script loads', async () => {
		await loadPage();

		window.wp_has_consent = () => true;
		changeConsent( 'allow' );
		await jest.runOnlyPendingTimersAsync();

		expect( getTrackingScripts() ).toHaveLength( 1 );
		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads s.js and analytics without waiting for a delayed WP Consent API script that no consent plugin uses', async () => {
		await loadPage( 'held', false );

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads s.js and analytics when a plugin set an opt-in consent type in the browser and no consent plugin decides', async () => {
		// Google for WooCommerce and Google Analytics for WooCommerce set this fallback when no consent plugin sets a type.
		window.wp_fallback_consent_type = '';
		window.wp_consent_type = 'optin';
		window.wp_has_consent = () => false;

		await loadPage( 'held', false, 'wp_consent_statistics' );

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads neither s.js nor analytics under an opt-in fallback consent type when the shopper denied statistics', async () => {
		window.wp_fallback_consent_type = '';
		window.wp_consent_type = 'optin';
		window.wp_has_consent = () => false;
		document.cookie = 'wp_consent_statistics=deny; path=/';

		await loadPage( 'held', false, 'wp_consent_statistics' );

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'loads neither s.js nor analytics under an opt-in consent type the server registered', async () => {
		window.wp_fallback_consent_type = 'optin';
		window.wp_consent_type = 'optin';
		window.wp_has_consent = () => false;

		await loadPage( 'held', true, 'wp_consent_statistics' );

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'waits for the consent type after a delayed WP Consent API script loads', async () => {
		await loadPage();

		// The script sets the hook from the page, and reports consent until a consent type is set.
		window.waitfor_consent_hook = '1';
		await loadDelayedConsentApi( () => window.wp_consent_type === undefined );
		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();

		window.wp_consent_type = 'optin';
		document.dispatchEvent( new CustomEvent( 'wp_consent_type_defined' ) );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'leaves a regular s.js tag alone when there is no consent plugin', async () => {
		await loadPage( 'regular' );

		expect( getTrackingScripts() ).toHaveLength( 1 );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'waits for the consent type before checking consent', async () => {
		// WP Consent API reports consent until a consent type is set.
		window.wp_has_consent = () => window.wp_consent_type === undefined;
		window.waitfor_consent_hook = '1';

		await loadPage();
		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();

		window.wp_consent_type = 'optin';
		document.dispatchEvent( new CustomEvent( 'wp_consent_type_defined' ) );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();
	} );

	it( 'loads s.js and analytics when consent is granted before the consent type is defined', async () => {
		window.wp_has_consent = () => false;
		window.waitfor_consent_hook = '1';
		await loadPage();

		changeConsent( 'allow' );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'loads s.js and analytics once a late consent type allows statistics', async () => {
		window.wp_has_consent = () => true;
		window.waitfor_consent_hook = '1';

		await loadPage();
		expect( isTrackingScriptLoaded() ).toBe( false );
		expect( mockInitAnalytics ).not.toHaveBeenCalled();

		window.wp_consent_type = 'optout';
		document.dispatchEvent( new CustomEvent( 'wp_consent_type_defined' ) );
		await flushPromises();

		expect( isTrackingScriptLoaded() ).toBe( true );
		expect( mockInitAnalytics ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'clears the tracking cookies when statistics consent is withdrawn on the page', async () => {
		window.wp_has_consent = () => true;
		await loadPage();
		document.cookie = 'tk_or=1; path=/';

		changeConsent( 'deny' );

		expect( document.cookie ).not.toContain( 'tk_or=' );
	} );

	it( 'drops the events waiting for s.js when statistics consent is withdrawn before it loads', async () => {
		window.wp_has_consent = () => true;
		await loadPage();
		window._wca = [ { _en: 'woocommerceanalytics_page_view' } ] as unknown as typeof window._wca;

		changeConsent( 'deny' );

		expect( window._wca ).toEqual( [] );
	} );

	it( 'clears tracking cookies from an earlier visit when statistics consent is denied on load', async () => {
		window.wp_has_consent = () => false;
		document.cookie = 'tk_or=1; path=/';

		await loadPage();

		expect( document.cookie ).not.toContain( 'tk_or=' );
	} );

	it( 'clears tracking cookies from an earlier visit once a delayed WP Consent API script reports no consent', async () => {
		document.cookie = 'tk_or=1; path=/';
		await loadPage();

		expect( document.cookie ).toContain( 'tk_or=1' );

		await loadDelayedConsentApi( false );

		expect( document.cookie ).not.toContain( 'tk_or=' );
	} );

	it( 'clears cookies from an earlier visit right away when a stored choice denies statistics, before a delayed WP Consent API script loads', async () => {
		document.cookie = 'wp_consent_statistics=deny; path=/';
		document.cookie = 'tk_or=1; path=/';
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/`;

		await loadPage( 'held', true, 'wp_consent_statistics' );

		expect( document.cookie ).not.toContain( 'tk_or=' );
		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'clears the recent pages under the store path right away when a stored choice denies statistics', async () => {
		window.history.pushState( {}, '', '/store-a/shop/' );
		document.cookie = 'wp_consent_statistics=deny; path=/';
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/store-a/`;

		await loadPage( 'held', true, 'wp_consent_statistics', '/store-a/' );

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'keeps cookies while a delayed WP Consent API script has not loaded and no choice is stored', async () => {
		document.cookie = 'tk_or=1; path=/';
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/`;

		await loadPage( 'held', true, 'wp_consent_statistics' );

		expect( document.cookie ).toContain( 'tk_or=1' );
		expect( getCookie( RECENT_PAGES_COOKIE ) ).not.toBeNull();
	} );

	it( 'forgets the recent pages when statistics consent is withdrawn on the page', async () => {
		window.wp_has_consent = () => true;
		await loadPage();
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/`;

		changeConsent( 'deny' );

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'forgets the recent pages under the store path when statistics consent is withdrawn', async () => {
		window.history.pushState( {}, '', '/store-a/shop/' );
		window.wp_has_consent = () => true;
		await loadPage();
		Object.assign( window.wcAnalytics ?? {}, { cookiePath: '/store-a/' } );
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/store-a/`;

		changeConsent( 'deny' );

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'forgets the recent pages from an earlier visit when statistics consent is denied on load', async () => {
		window.wp_has_consent = () => false;
		document.cookie = `${ RECENT_PAGES_COOKIE }=k3x9q2~shop~; path=/`;

		await loadPage();

		expect( getCookie( RECENT_PAGES_COOKIE ) ).toBeNull();
	} );

	it( 'keeps the tracking cookies when there is no consent plugin', async () => {
		document.cookie = 'tk_or=1; path=/';

		await loadPage( 'regular' );

		expect( document.cookie ).toContain( 'tk_or=1' );
	} );
} );
