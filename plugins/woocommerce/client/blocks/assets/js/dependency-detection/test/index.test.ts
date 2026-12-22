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
			// eslint-disable-next-line @typescript-eslint/no-require-imports -- Loads a fresh copy with the placeholders set.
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

	it( 'wraps a new object assigned to window.wc', () => {
		globals.__WC_GLOBAL_EXPORTS_PLACEHOLDER__ = {
			blocksCheckout: 'wc-blocks-checkout',
		};

		jest.isolateModules( () => {
			// eslint-disable-next-line @typescript-eslint/no-require-imports -- Loads a fresh copy with the placeholders set.
			require( '../index' );
		} );

		expect( console ).toHaveInformed();

		// Load an empty registry so the check runs straight away.
		const updateRegistry = ( win.wc as Record< string, unknown > )
			.wcUpdateDependencyRegistry as ( registry: unknown ) => void;
		updateRegistry( {} );

		const proxyBefore = win.wc;
		const newWc = { blocksCheckout: {} };

		win.wc = newWc;

		expect( win.wc ).not.toBe( proxyBefore );
		expect( win.wc ).not.toBe( newWc );

		const blocksCheckout = ( win.wc as Record< string, unknown > )
			.blocksCheckout;

		expect( blocksCheckout ).toBe( newWc.blocksCheckout );
		// The test caller is not a registered script, so the check warns.
		expect( console ).toHaveWarned();
	} );
} );
