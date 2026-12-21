/**
 * Internal dependencies
 */
import { requestCollection } from '../collect';
import { config, SettingsSearchConfig } from '../config';

const defaultConfig: SettingsSearchConfig = { ...config };

describe( 'requestCollection', () => {
	const fetch = jest.fn();

	beforeEach( () => {
		fetch.mockReset().mockResolvedValue( {} );
		window.fetch = fetch;
		Object.assign( config, defaultConfig, {
			ajaxUrl: '/wp-admin/admin-ajax.php',
			collectAction: 'wc_settings_search_collect',
			collectNonce: 'abc123',
		} );
	} );

	it( 'asks an admin request to collect the settings screens when what is stored is out of date', () => {
		config.needsCollection = true;

		requestCollection();

		expect( fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = fetch.mock.calls[ 0 ];
		expect( url ).toBe( '/wp-admin/admin-ajax.php' );
		expect( options.method ).toBe( 'POST' );
		expect( Object.fromEntries( options.body ) ).toEqual( {
			action: 'wc_settings_search_collect',
			_ajax_nonce: 'abc123',
		} );
	} );

	it( 'asks nothing when what is stored is up to date', () => {
		config.needsCollection = false;

		requestCollection();

		expect( fetch ).not.toHaveBeenCalled();
	} );

	it( 'ignores a failed request', async () => {
		config.needsCollection = true;
		fetch.mockRejectedValue( new Error( 'Offline' ) );

		requestCollection();
		await Promise.resolve();

		expect( fetch ).toHaveBeenCalledTimes( 1 );
	} );
} );
