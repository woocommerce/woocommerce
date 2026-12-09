/**
 * External dependencies
 */
import { test, expect } from '@playwright/test';

/**
 * Internal dependencies
 */
import { ADMIN_STATE_PATH } from '../../playwright.config';

// On PHP below 8.1, WooCommerce shows the PHP 8.1 requirement admin notice, which
// enqueues wc-admin-notices.js. Remove this once that notice is removed in WooCommerce 11.6.
const phpVersion = process.env.WP_ENV_PHP_VERSION;
const php81NoticeScripts =
	phpVersion && parseFloat( phpVersion ) < 8.1 ? 1 : 0;

const pageGroups = [
	{
		name: 'shopper pages',
		storageState: undefined,
		pages: [
			{ name: 'Shop page', url: 'shop/', expectedCount: 50 },
			// TODO: WP 7.0 compat - threshold bumped from 55 for WP 7.0 extra
			// core scripts. Re-evaluate when WP 7.0 is the minimum version.
			{ name: 'Cart', url: 'cart/', expectedCount: 65 },
			{ name: 'Checkout', url: 'checkout/', expectedCount: 65 },
		],
	},
	{
		name: 'admin pages',
		storageState: ADMIN_STATE_PATH,
		pages: [
			{
				name: 'WC Dashboard',
				url: 'wp-admin/admin.php?page=wc-admin',
				// TODO: WP 7.0 compat - threshold bumped from 84 for WP 7.0 extra
				// core scripts. Re-evaluate when WP 7.0 is the minimum version.
				expectedCount: 90,
			},
			{
				name: 'Reports',
				url: 'wp-admin/admin.php?page=wc-reports',
				expectedCount: 150,
			},
			{
				name: 'Orders page',
				url: 'wp-admin/admin.php?page=wc-orders',
				expectedCount: 150,
			},
			{
				name: 'Products page',
				url: 'wp-admin/edit.php?post_type=product',
				expectedCount: 150,
			},
			{
				name: 'Add new product',
				url: 'wp-admin/post-new.php?post_type=product',
				// WP 7.2 disables admin script concatenation by default.
				// https://github.com/WordPress/wordpress-develop/pull/13090
				expectedCount: 154 + php81NoticeScripts,
			},
			{
				name: 'Analytics page',
				url: 'wp-admin/admin.php?page=wc-admin&path=%2Fanalytics%2Foverview',
				expectedCount: 120,
			},
			{
				name: 'Marketing Overview',
				url: 'wp-admin/admin.php?page=wc-admin&path=%2Fmarketing',
				expectedCount: 120,
			},
		],
	},
];

for ( const group of pageGroups ) {
	test.describe( `JS file count on ${ group.name }`, () => {
		test.use( { storageState: group.storageState } );

		for ( const { name, url, expectedCount } of group.pages ) {
			test( `${ name } should load at most ${ expectedCount } JS files`, async ( {
				page,
			} ) => {
				// Count the scripts in the server HTML, not the live DOM. Loaders such as
				// TinyMCE and webpack add a script tag per lazy file and remove it once loaded,
				// so a DOM count depends on what is still in flight at that moment.
				const response = await page.goto( url );
				expect( response?.ok() ).toBe( true );
				const javascriptFiles = await page.evaluate(
					( html ) =>
						Array.from(
							new DOMParser()
								.parseFromString( html, 'text/html' )
								.querySelectorAll( 'script[src]' ),
							( s ) => s.getAttribute( 'src' )
						),
					await response!.text()
				);

				expect
					.soft(
						javascriptFiles.length,
						`${ url } loaded ${
							javascriptFiles.length
						} JS files, expected max ${ expectedCount }:\n${ javascriptFiles.join(
							'\n'
						) }`
					)
					.toBeLessThanOrEqual( expectedCount );
			} );
		}
	} );
}
