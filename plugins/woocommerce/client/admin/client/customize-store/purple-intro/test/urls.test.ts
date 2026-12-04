/**
 * Internal dependencies
 */
import { getCurrentThemeEditorUrl, getMarketplaceThemesUrl } from '../urls';

jest.mock( '@woocommerce/settings', () => ( {
	...jest.requireActual( '@woocommerce/settings' ),
	getAdminLink: ( path: string ) =>
		`https://example.com/shop/wp-admin/${ path }`,
} ) );

describe( 'getMarketplaceThemesUrl', () => {
	afterEach( () => {
		delete window.wcCalypsoBridge;
	} );

	it( 'opens the themes tab of the Marketplace', () => {
		expect( getMarketplaceThemesUrl() ).toBe(
			'https://example.com/shop/wp-admin/admin.php?page=wc-admin&tab=themes&path=%2Fextensions'
		);
	} );

	it( 'opens Appearance > Themes on Woo Express', () => {
		window.wcCalypsoBridge = { isWooExpress: true };

		expect( getMarketplaceThemesUrl() ).toBe(
			'https://example.com/shop/wp-admin/themes.php'
		);
	} );
} );

describe( 'getCurrentThemeEditorUrl', () => {
	it( 'opens the Site Editor for block themes', () => {
		expect( getCurrentThemeEditorUrl( true ) ).toBe(
			'https://example.com/shop/wp-admin/site-editor.php'
		);
	} );

	it( 'opens the Customizer for classic themes and returns to WooCommerce Home', () => {
		const url = new URL( getCurrentThemeEditorUrl( false ) );

		expect( url.pathname ).toBe( '/shop/wp-admin/customize.php' );
		expect( url.searchParams.get( 'return' ) ).toBe(
			'https://example.com/shop/wp-admin/admin.php?page=wc-admin'
		);
	} );
} );
