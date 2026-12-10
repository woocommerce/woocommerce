/**
 * External dependencies
 */
import * as navigation from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { getPages, updateLinkHref } from '../controller';
import { isFeatureEnabled } from '~/utils/features';

jest.mock( '@woocommerce/navigation', () => {
	const actual = jest.requireActual( '@woocommerce/navigation' );
	return {
		...actual,
		getHistory: jest.fn( actual.getHistory ),
	};
} );

jest.mock( '~/utils/features', () => ( {
	isFeatureEnabled: jest.fn().mockReturnValue( true ),
} ) );

describe( 'getPages', () => {
	const analyticsPaths = [
		'/analytics/overview',
		'/analytics/settings',
		'/customers',
		'/analytics/:report',
	];

	beforeEach( () => {
		isFeatureEnabled.mockReturnValue( true );
	} );

	it( 'registers analytics pages when analytics is enabled', () => {
		const paths = getPages().map( ( page ) => page.path );

		analyticsPaths.forEach( ( path ) => {
			expect( paths ).toContain( path );
		} );
	} );

	it( 'does not register analytics pages when analytics is disabled', () => {
		isFeatureEnabled.mockReturnValue( false );

		const paths = getPages().map( ( page ) => page.path );

		analyticsPaths.forEach( ( path ) => {
			expect( paths ).not.toContain( path );
		} );
	} );

	it( 'shows no spinner while the Sales readiness page loads', () => {
		const page = getPages().find(
			( { path } ) => path === '/sales-readiness'
		);

		expect( page.fallback() ).toBeNull();
	} );

	describe( 'the Customize your store page', () => {
		const originalFeatures = window.wcAdminFeatures;
		const getCustomizeStorePages = ( isPurpleOn ) => {
			window.wcAdminFeatures = {
				...originalFeatures,
				'customize-store-purple': isPurpleOn,
			};
			return getPages().filter(
				( { path } ) => path === '/customize-store/*'
			);
		};

		afterEach( () => {
			window.wcAdminFeatures = originalFeatures;
		} );

		it( 'keeps the current full-screen page when the flag is off', () => {
			const pages = getCustomizeStorePages( false );

			expect( pages ).toHaveLength( 1 );
			expect( pages[ 0 ].layout.header ).toBe( false );
			expect( pages[ 0 ].wpOpenMenu ).toBeUndefined();
			expect( pages[ 0 ].capability ).toBe( 'manage_woocommerce' );
		} );

		it( 'shows the WooCommerce header when the flag is on', () => {
			const pages = getCustomizeStorePages( true );

			expect( pages ).toHaveLength( 1 );
			expect( pages[ 0 ].layout ).toBeUndefined();
			expect( pages[ 0 ].wpOpenMenu ).toBe( 'toplevel_page_woocommerce' );
			expect( pages[ 0 ].capability ).toBe( 'manage_woocommerce' );
		} );
	} );
} );

describe( 'updateLinkHref', () => {
	const timeExcludedScreens = [ 'stock', 'settings', 'customers' ];

	const REPORT_URL =
		'http://example.com/wp-admin/admin.php?page=wc-admin&path=/analytics/orders';
	const DASHBOARD_URL = 'http://example.com/wp-admin/admin.php?page=wc-admin';
	const REPORT_URL_TIME_EXCLUDED =
		'http://example.com/wp-admin/admin.php?page=wc-admin&path=/analytics/settings';
	const WOO_URL =
		'http://example.com/wp-admin/edit.php?post_type=shop_coupon';
	const WP_ADMIN_URL = 'http://example.com/wp-admin/edit-comments.php';

	const nextQuery = {
		fruit: 'apple',
		dish: 'cobbler',
	};

	beforeEach( () => {
		jest.restoreAllMocks();
		navigation.getHistory.mockClear();
	} );

	it( 'should update report urls', () => {
		const item = { href: REPORT_URL };
		updateLinkHref( item, nextQuery, timeExcludedScreens );
		const encodedPath = encodeURIComponent( '/analytics/orders' );

		expect( item.href ).toBe(
			`admin.php?page=wc-admin&path=${ encodedPath }&fruit=apple&dish=cobbler`
		);
	} );

	it( 'should update dashboard urls', () => {
		const item = { href: DASHBOARD_URL };
		updateLinkHref( item, nextQuery, timeExcludedScreens );

		expect( item.href ).toBe(
			'admin.php?page=wc-admin&fruit=apple&dish=cobbler'
		);
	} );

	it( 'should not add the nextQuery to a time excluded screen', () => {
		const item = { href: REPORT_URL_TIME_EXCLUDED };
		updateLinkHref( item, nextQuery, timeExcludedScreens );
		const encodedPath = encodeURIComponent( '/analytics/settings' );

		expect( item.href ).toBe(
			`admin.php?page=wc-admin&path=${ encodedPath }`
		);
	} );

	it( 'should not update WooCommerce urls', () => {
		const item = { href: WOO_URL };
		updateLinkHref( item, nextQuery, timeExcludedScreens );

		expect( item.href ).toBe( WOO_URL );
	} );

	it( 'should not update wp-admin urls', () => {
		const item = { href: WP_ADMIN_URL };
		updateLinkHref( item, nextQuery, timeExcludedScreens );

		expect( item.href ).toBe( WP_ADMIN_URL );
	} );

	it( 'should filter out undefined query values', () => {
		const item = { href: REPORT_URL };
		updateLinkHref(
			item,
			{ ...nextQuery, test: undefined, anotherParam: undefined },
			timeExcludedScreens
		);
		const encodedPath = encodeURIComponent( '/analytics/orders' );

		expect( item.href ).toBe(
			`admin.php?page=wc-admin&path=${ encodedPath }&fruit=apple&dish=cobbler`
		);
	} );

	it( 'should not prevent default when Command key is pressed', () => {
		const item = { href: REPORT_URL };
		const event = {
			ctrlKey: false,
			metaKey: true,
			preventDefault: jest.fn(),
		};

		updateLinkHref( item, nextQuery, timeExcludedScreens );

		item.onclick( event );
		expect( navigation.getHistory ).not.toHaveBeenCalled();
		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'should not prevent default when Control key is pressed', () => {
		const item = { href: REPORT_URL };
		const event = {
			ctrlKey: true,
			metaKey: false,
			preventDefault: jest.fn(),
		};

		updateLinkHref( item, nextQuery, timeExcludedScreens );

		item.onclick( event );
		expect( navigation.getHistory ).not.toHaveBeenCalled();
		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'should prevent default on normal clicks', () => {
		const item = { href: REPORT_URL };
		const event = {
			ctrlKey: false,
			metaKey: false,
			preventDefault: jest.fn(),
		};

		updateLinkHref( item, nextQuery, timeExcludedScreens );

		item.onclick( event );
		expect( navigation.getHistory ).toHaveBeenCalledTimes( 1 );
		expect( event.preventDefault ).toHaveBeenCalledTimes( 1 );
	} );
} );
