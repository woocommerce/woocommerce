/**
 * @jest-environment jest-fixed-jsdom
 */

describe( 'WP Consent API integration', () => {
	// Listeners the integration adds to `document`, removed after each test so events reach only the current one.
	let listeners = [];

	const loadIntegration = ( {
		consentType,
		waitForConsentHook,
		hasConsent,
		storedChoice = '',
		siteAllowsTracking = true,
		consentApiLoaded = true,
	} ) => {
		window.wp_consent_type = consentType;
		window.waitfor_consent_hook = waitForConsentHook;
		if ( consentApiLoaded ) {
			window.wp_has_consent = jest.fn( () => hasConsent );
			window.consent_api = { cookie_prefix: 'wp_consent' };
			window.consent_api_get_cookie = jest.fn( ( name ) =>
				name === 'wp_consent_marketing' ? storedChoice : ''
			);
		}
		window.wc_order_attribution = {
			params: { consentCategory: 'marketing', siteAllowsTracking },
			setOrderTracking: jest.fn(),
		};
		const addEventListener = jest.spyOn( document, 'addEventListener' );
		jest.isolateModules( () => require( '../wp-consent-api-integration' ) );
		listeners = [ ...addEventListener.mock.calls ];
		addEventListener.mockRestore();
	};

	afterEach( () => {
		listeners.forEach( ( [ type, listener ] ) => document.removeEventListener( type, listener ) );
		listeners = [];
		delete window.wp_consent_type;
		delete window.waitfor_consent_hook;
		delete window.wp_has_consent;
		delete window.consent_api;
		delete window.consent_api_get_cookie;
		delete window.wc_order_attribution;
	} );

	test( 'waits for the consent type when the consent plugin defines it later', () => {
		loadIntegration( { consentType: undefined, waitForConsentHook: '1', hasConsent: true } );

		expect( window.wc_order_attribution.setOrderTracking ).not.toHaveBeenCalled();

		document.dispatchEvent( new CustomEvent( 'wp_consent_type_defined' ) );

		expect( window.wp_has_consent ).toHaveBeenCalledWith( 'marketing' );
		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenCalledWith( true );
	} );

	test( 'checks consent on load when the consent type is already defined', () => {
		loadIntegration( { consentType: 'optin', waitForConsentHook: '1', hasConsent: true } );

		expect( window.wp_has_consent ).toHaveBeenCalledWith( 'marketing' );
		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenCalledWith( true );
	} );

	test( 'checks consent on load when no consent plugin defines the consent type', () => {
		loadIntegration( { consentType: undefined, waitForConsentHook: '', hasConsent: false } );

		expect( window.wp_has_consent ).toHaveBeenCalledWith( 'marketing' );
		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenCalledWith( false );
	} );

	test( 'removes tracking when consent is revoked', () => {
		loadIntegration( { consentType: 'optin', waitForConsentHook: '1', hasConsent: true } );

		document.dispatchEvent(
			new CustomEvent( 'wp_listen_for_consent_change', { detail: { marketing: 'deny' } } )
		);

		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenLastCalledWith( false );
	} );

	test( 'keeps a stored rejection when the consent type is not defined yet', () => {
		// wp_has_consent() grants every category when no consent type is known.
		loadIntegration( { consentType: undefined, waitForConsentHook: '', hasConsent: true, storedChoice: 'deny' } );

		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenCalledWith( false );
	} );

	test( 'does not throw when wp-consent-api.js is not loaded yet', () => {
		expect( () =>
			loadIntegration( { consentType: 'optin', waitForConsentHook: '', consentApiLoaded: false } )
		).not.toThrow();
		expect( window.wc_order_attribution.setOrderTracking ).not.toHaveBeenCalled();
	} );

	test( 'does not track a consenting visitor when the site disables tracking', () => {
		loadIntegration( { consentType: 'optin', waitForConsentHook: '1', hasConsent: true, siteAllowsTracking: false } );

		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenCalledWith( false );

		document.dispatchEvent(
			new CustomEvent( 'wp_listen_for_consent_change', { detail: { marketing: 'allow' } } )
		);

		expect( window.wc_order_attribution.setOrderTracking ).toHaveBeenLastCalledWith( false );
	} );
} );
