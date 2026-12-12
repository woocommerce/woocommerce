/**
 * Tests for the inline detection script entry point.
 */

describe( 'Dependency Detection entry point', () => {
	const globals = globalThis as unknown as Record< string, unknown >;
	const win = window as unknown as Record< string, unknown >;

	beforeEach( () => {
		globals.__WC_GLOBAL_EXPORTS_PLACEHOLDER__ = {};
		globals.__WC_PLUGIN_URL_PLACEHOLDER__ =
			'https://example.com/wp-content/plugins/woocommerce/';
		delete win.wc;
	} );

	afterEach( () => {
		delete win.wc;
		delete globals.__WC_GLOBAL_EXPORTS_PLACEHOLDER__;
		delete globals.__WC_PLUGIN_URL_PLACEHOLDER__;
	} );

	it( 'keeps the same proxy when a script assigns window.wc back to itself', () => {
		jest.isolateModules( () => {
			// eslint-disable-next-line @typescript-eslint/no-var-requires
			require( '../index' );
		} );

		// The module logs an info message when it loads.
		expect( console ).toHaveInformed();

		const proxyBefore = win.wc;

		// Mirrors `this.wc = this.wc || {}` in scripts.
		win.wc = win.wc || {};
		win.wc = win.wc || {};

		expect( win.wc ).toBe( proxyBefore );
	} );
} );
