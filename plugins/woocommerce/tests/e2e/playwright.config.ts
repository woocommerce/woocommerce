/**
 * External dependencies
 */
import { defineConfig, devices } from '@playwright/test';
import { randomUUID } from 'crypto';
import dotenv from 'dotenv';
import { execFileSync } from 'node:child_process';
import path from 'node:path';

/**
 * Internal dependencies
 */
import { adminFile as BLOCKS_ADMIN_STATE } from './utils/blocks/constants';

// __dirname is not natively available in ESM, but Playwright's config loader shims it.
dotenv.config( { path: __dirname + '/.env' } );

// A BASE_URL supplied by the environment or a .env file points at a site we do
// not manage (Pressable, WPCOM, a manually started wp-env). Only when nothing
// is set do we take charge of the local environment and start it ourselves.
const MANAGES_LOCAL_ENV = ! process.env.BASE_URL;

if ( MANAGES_LOCAL_ENV ) {
	// Synchronous on purpose: Playwright loads this config synchronously, and the
	// port has to be known before `webServer.url` below is evaluated. The same
	// script backs `env:e2e:start`, so starting the environment by hand and
	// starting it from here agree on the port — they must, because wp-env folds
	// the port into its config checksum and would otherwise re-provision.
	const port = execFileSync(
		process.execPath,
		[ path.join( __dirname, 'bin', 'find-port.mjs' ) ],
		{ encoding: 'utf8' }
	).trim();

	process.env.WP_ENV_PORT = port;
	process.env.BASE_URL = 'http://localhost:' + port;
}

// The blocks setup project uses @wordpress/e2e-test-utils-playwright, which derives
// the REST API root from WP_BASE_URL (its default is port 8889). Align it with the
// suite's base URL so REST setup targets the same WordPress instance.
if ( ! process.env.WP_BASE_URL ) {
	process.env.WP_BASE_URL = process.env.BASE_URL;
}

const { BASE_URL, CI, E2E_MAX_FAILURES, REPEAT_EACH } = process.env;

export const TESTS_ROOT_PATH = __dirname;
export const TESTS_RESULTS_PATH = `${ TESTS_ROOT_PATH }/test-results`;
export const STORAGE_DIR_PATH = `${ TESTS_ROOT_PATH }/.state/`;
export const ADMIN_STATE_PATH = `${ STORAGE_DIR_PATH }/admin.json`;
export const CUSTOMER_STATE_PATH = `${ STORAGE_DIR_PATH }/customer.json`;
export const CONSUMER_KEY = { name: '', key: '', secret: '' };

const reporter = [
	[ 'list' ],
	[
		'json',
		{
			outputFile: `${ TESTS_ROOT_PATH }/test-results/test-results-${ Date.now() }.json`,
		},
	],
	[
		'playwright-ctrf-json-reporter',
		{
			outputDir: `${ TESTS_ROOT_PATH }/test-results`,
			outputFile: `ctrf-report-${ Date.now() }-${ randomUUID() }.json`,
			branchName: process.env.GITHUB_REF_NAME || '',
			commit: process.env.GITHUB_SHA || '',
			appName: 'woocommerce-core',
			repositoryName: process.env.GITHUB_REPOSITORY || '',
		},
	],
];

if ( process.env.CI ) {
	reporter.push( [ `${ TESTS_ROOT_PATH }/reporters/skipped-tests.ts` ] );
	reporter.push( [
		'junit',
		{
			outputFile: `${ TESTS_ROOT_PATH }/test-results/results.xml`,
			stripANSIControlSequences: true,
			includeProjectInTestName: true,
		},
	] );
} else {
	reporter.push( [
		'html',
		{
			outputFolder: `${ TESTS_ROOT_PATH }/playwright-report`,
			open: 'never',
		},
	] );
}

export const coreSetupProjects = [
	{
		name: 'install wc',
		testDir: `${ TESTS_ROOT_PATH }/fixtures`,
		testMatch: 'install-wc.setup.ts',
	},
	{
		name: 'global authentication',
		testDir: `${ TESTS_ROOT_PATH }/fixtures`,
		testMatch: 'auth.setup.ts',
		dependencies: [ 'install wc' ],
	},
	{
		name: 'site setup',
		testDir: `${ TESTS_ROOT_PATH }/fixtures`,
		testMatch: `site.setup.ts`,
		dependencies: [ 'global authentication' ],
	},
];

const blocksSetupProject = {
	name: 'blocks setup',
	testDir: `${ TESTS_ROOT_PATH }/fixtures`,
	testMatch: 'blocks-setup.ts',
};

/**
 * Spec folders that must run serially in `core-serial` (they mutate global
 * state or share fixtures). Every other folder under `tests/` runs in
 * `core-parallel` by default, except the other-project folders in `nonCoreSpecs`.
 *
 * Specs that only race each other on the same options run in `core-parallel`
 * with a shared `locks` entry (see `fixtures/fixtures.ts`) instead. A lock
 * does not help when a spec changes a setting that unlocked specs read.
 */
const serialRunSpecs = [
	// Flips the global `woocommerce_default_customer_address` (geolocation) and
	// `woocommerce_enable_ajax_add_to_cart` settings, which change add-to-cart
	// behavior for every other worker. (`cart.spec.ts` runs in core-parallel — it
	// scopes its tax rate to a dedicated tax class instead of toggling global tax.)
	'**/tests/cart/add-to-cart.spec.ts',
	// Activates a test plugin with WP-CLI, which races other workers on the
	// `active_plugins` option.
	'**/tests/checkout/checkout-shortcode-custom-place-order-button.spec.ts',
	// Changes site visibility and the active plugins while checking llms.txt.
	'**/tests/llms-txt/*.spec.ts',
	// Mutate the global onboarding profile/options, site-visibility options and
	// the active theme.
	'**/tests/onboarding/**/*.spec.ts',
	// Toggles the global `woocommerce_downloads_grant_access_after_payment` setting.
	'**/tests/order/order-edit.spec.ts',
	// Submits and deletes product reviews via the Review Order form while it runs;
	// that concurrent churn on the shared reviews list makes `product-reviews`'
	// trash/undo/re-trash flow intermittently fail (proven by bisect: moving it
	// serial turns 3 consecutive product-reviews failures green).
	'**/tests/order/review-order-page.spec.ts',
	// Imports a fixed-content CSV (fixed SKUs/names) and asserts the imported rows
	// on the store-wide product list — collides with concurrently created products.
	'**/tests/product/product-import-csv.spec.ts',
	// Toggles the global out-of-stock catalog visibility setting while verifying
	// that converted external products remain visible on the storefront.
	'**/tests/product/product-grouped-stock-status.spec.ts',
	// Mutate global WooCommerce settings (store address/currency/country, tax)
	// that other workers' cart/checkout/storefront specs depend on.
	'**/tests/settings/settings-general.spec.ts',
	// Mutates the global woocommerce_permalinks option (the product base) and
	// restores it in teardown.
	'**/tests/settings/product-permalinks.spec.ts',
	'**/tests/settings/settings-tax.spec.ts',
	// Toggles the global `settings-ui` feature flag and resets all e2e feature flags
	// in afterAll.
	'**/tests/settings/settings-ui-feature-flag.spec.ts',
	// Toggles the global `woocommerce_cart_redirect_after_add` setting, which
	// changes add-to-cart behavior for every other worker — not parallel-safe.
	'**/tests/shop/cart-redirection.spec.ts',
];

/**
 * Spec folders owned by other Playwright projects — excluded from both core projects.
 * PayPal tests don't run well in parallel (https://github.com/woocommerce/woocommerce/pull/63068);
 * blocks specs need the `blocks setup` project and its storage state.
 */
const nonCoreSpecs = [
	'**/api-tests/**',
	'**/tests/paypal/**',
	'**/tests/blocks/**',
];

/**
 * Blocks specs that must run serially in `blocks-serial`, which resets the
 * database after each test. Every other blocks spec runs in `blocks-parallel`
 * by default, without that reset, against a site that other workers use at the
 * same time.
 *
 * A parallel spec must clean up what it creates and must not change state that
 * other specs read, unless it shares a `locks` entry (see `fixtures/fixtures.ts`)
 * with every spec that reads that state.
 *
 * Never run `blocks-serial` and `blocks-parallel` in the same invocation: the
 * serial resets wipe the data of the parallel workers.
 */
const blocksSerialSpecs = [
	// Switch the active theme. It is a site-wide setting, and every spec
	// renders with the active theme, so a test lock cannot isolate the switch.

	// Activates `theme-with-woo-templates` and saves its Single Product
	// template and Add to Cart + Options template part.
	'**/tests/blocks/add-to-cart-with-options/add-to-cart-with-options.block_theme_with_templates.spec.ts',
	// Activates three child themes of the block theme to check their notices,
	// and makes the Cart Shortcode page the cart page.
	'**/tests/blocks/cart/cart-checkout-block-notices-child-themes.shopper.block_theme.spec.ts',
	// Activates Storefront and three of its child themes to check notices in a
	// classic theme, and makes the Cart Shortcode page the cart page.
	'**/tests/blocks/cart/cart-checkout-block-notices.shopper.classic_theme.spec.ts',
	// Activates Storefront to check the Mini-Cart drawer with the classic AJAX
	// add-to-cart button.
	'**/tests/blocks/mini-cart/mini-cart.classic_theme.spec.ts',
	// Activates Storefront to check the Product Button block in a classic
	// theme.
	'**/tests/blocks/product-button/product-button.classic_theme.spec.ts',
	// Activates Storefront to check which block styles a classic theme loads.
	'**/tests/blocks/style.classic_theme.spec.ts',
	// Activates `theme-with-woo-templates` and saves its template for one
	// product.
	'**/tests/blocks/templates/single-product-template.block_theme_with_templates.spec.ts',
	// Saves each site-wide WooCommerce template and template part. The
	// template part priority tests also activate `theme-with-woo-templates`.
	'**/tests/blocks/templates/template-customization.block_theme.spec.ts',
	// Activates `theme-with-woo-templates` and saves each of its WooCommerce
	// templates.
	'**/tests/blocks/templates/template-customization.block_theme_with_templates.spec.ts',
	// Activates a Storefront child theme that has block template parts, and
	// saves its Mini-Cart template part.
	'**/tests/blocks/templates/template-part-customization.classic_theme_with_template_parts.spec.ts',
	// Activates two Storefront child themes with block template part support,
	// and saves the Mini-Cart template part.
	'**/tests/blocks/templates/template-part-customization.classic_theme_with_template_parts_support.spec.ts',
	// Activates `theme-with-woo-templates`, and saves the site-wide Single
	// Product, Product Catalog and Products by Category templates.
	'**/tests/blocks/templates/template-priority.block_theme.spec.ts',
	// Activates Storefront, because only a classic theme has the widget
	// editor.
	'**/tests/blocks/widget-area/widget-area.classic_theme.spec.ts',

	// Save site-wide templates, template parts or pages (single product, product
	// archive, header, cart, checkout), or the
	// `wc_blocks_use_blockified_product_grid_block_as_template` option. Every
	// spec that visits those pages reads them.

	// Saves the Single Product template and the Add to Cart + Options template
	// part for variable products, creates and changes visible products,
	// activates two test plugins, and turns off AJAX add to cart and turns on
	// the redirect to the cart.
	'**/tests/blocks/add-to-cart-with-options/add-to-cart-with-options.block_theme.spec.ts',
	// Sets the option to false and saves the Product Catalog template, to check
	// the Filter by Attribute block with the classic template on `/shop`.
	'**/tests/blocks/attributes-filter/attribute-filter-classic-template.block_theme.spec.ts',
	// Makes Beanie sold individually and saves the Single Product template.
	'**/tests/blocks/cart-store/cart-line-identity.block_theme.spec.ts',
	// Saves the Checkout page template. A post with a Checkout block is not the
	// checkout page, so it cannot replace this template. Also places orders for
	// Polo.
	'**/tests/blocks/checkout/checkout-block.merchant.block_theme.spec.ts',
	// Sets the option to false, to check that the Product Catalog template
	// then has the classic template block.
	'**/tests/blocks/classic-template/classic-template-blockified-option.block_theme.spec.ts',
	// Saves the header template part and changes the tax settings
	// `woocommerce_prices_include_tax` and `woocommerce_tax_display_cart`.
	'**/tests/blocks/mini-cart/mini-cart-block.shopper.block_theme.spec.ts',
	// Saves the header template part, which every frontend page shows. Its
	// only test is skipped.
	'**/tests/blocks/mini-cart/mini-cart-header-colors.block_theme.spec.ts',
	// Edits the content of the Cart and Checkout pages.
	'**/tests/blocks/page-content-wrapper/page-content-wrapper-page-edit.block_theme.spec.ts',
	// Sets the option to false and saves the Product Catalog template, to check
	// the Filter by Price block with the classic template on `/shop`.
	'**/tests/blocks/price-filter/price-filter-classic-template.block_theme.spec.ts',
	// Saves the Product Catalog and Product Search Results templates and the
	// templates for all categories and all tags, and changes the default
	// catalog order and the number of products per page.
	'**/tests/blocks/product-collection/product-collection-site-templates.block_theme.spec.ts',
	// Saves the Product Catalog template and checks term counts on `/shop`,
	// which only stay the same in a serial run.
	'**/tests/blocks/product-filters/product-filters-shop.block_theme.spec.ts',
	// Saves the Product Catalog and Product Search Results templates. No
	// narrower template can change only one of these pages.
	'**/tests/blocks/products/products-site-templates.block_theme.spec.ts',
	// Sets the option to false and saves the Product Catalog template, to check
	// the Filter by Rating block with the classic template on `/shop`.
	'**/tests/blocks/rating-filter/rating-filter-classic-template.block_theme.spec.ts',
	// Sets the option to false and saves the Product Catalog template, to check
	// the Filter by Stock block with the classic template on `/shop`.
	'**/tests/blocks/stock-filter/stock-filter-classic-template.block_theme.spec.ts',
	// Saves the Single Product template under the plugin template ID and
	// renames the `wp_theme` term of the plugin. Only a site-wide template has
	// this ID.
	'**/tests/blocks/templates/legacy-templates.block_theme.spec.ts',

	// Turn off AJAX add to cart, which every Product Button reads.
	'**/tests/blocks/product-button/product-button-ajax-disabled.block_theme.spec.ts',

	// Change global settings that cart, checkout and storefront specs read.

	// Adds, edits and deletes shipping zones and methods, and changes the
	// default customer location, local pickup and "Hide shipping costs until an
	// address is entered".
	'**/tests/blocks/cart/cart-checkout-block-shipping.block_theme.spec.ts',
	// Turns tax calculation off and on and adds a standard tax rate, which
	// changes the prices every cart and checkout spec shows.
	'**/tests/blocks/cart/cart-checkout-block-taxes.shopper.block_theme.spec.ts',
	// Switches the site language, which every spec reads.
	'**/tests/blocks/cart/cart-checkout-block-translations.shopper.block_theme.spec.ts',
	// Turns on Back in Stock Notifications sign-ups, which adds a form to every
	// out-of-stock product page.
	'**/tests/blocks/add-to-cart-with-options/back-in-stock-form.block_theme.spec.ts',
	// Changes local pickup, shipping methods, "Hide shipping costs until an
	// address is entered" and the countries the store ships to, and saves the
	// Checkout page template. Most tests also place orders, some for Beanie,
	// which changes the Best Sellers ranking.
	'**/tests/blocks/checkout/checkout-block.shopper.block_theme.spec.ts',
	// Logs out the admin user that all workers share. Also changes local pickup,
	// account creation settings and the `experimental-blocks` feature flag,
	// activates a test plugin, places orders for Beanie and opens the newest
	// order in the orders list.
	'**/tests/blocks/checkout/order-confirmation.block_theme.spec.ts',
	// Changes the shop page slug, so the `shop/` URL that other specs visit
	// stops working.
	'**/tests/blocks/templates/shop-page.block_theme.spec.ts',
];

export default defineConfig< { resetDatabaseAfterEachTest: boolean } >( {
	timeout: 120 * 1000,
	expect: { timeout: CI ? 20 * 1000 : 10 * 1000 },
	outputDir: TESTS_RESULTS_PATH,
	// Bring the local E2E environment up if it is not already running, so the
	// suite is a single command. Starting it also resets the store to the seeded
	// baseline; when the environment is already up Playwright reuses it as-is,
	// so run `pnpm env:e2e` yourself to force that reset between runs.
	webServer: MANAGES_LOCAL_ENV
		? {
				command: 'pnpm env:e2e',
				url: BASE_URL,
				cwd: path.resolve( TESTS_ROOT_PATH, '..', '..' ),
				reuseExistingServer: true,
				timeout: 15 * 60 * 1000,
				stdout: 'pipe',
		  }
		: undefined,
	testDir: `${ TESTS_ROOT_PATH }/tests`,
	retries: CI ? 1 : 0,
	repeatEach: REPEAT_EACH ? Number( REPEAT_EACH ) : 1,
	reportSlowTests: { max: 5, threshold: 30 * 1000 }, // 30 seconds threshold
	reporter,
	maxFailures: E2E_MAX_FAILURES ? Number( E2E_MAX_FAILURES ) : 0,
	forbidOnly: !! CI,
	use: {
		baseURL: `${ BASE_URL }/`.replace( /\/+$/, '/' ),
		screenshot: { mode: 'only-on-failure', fullPage: true },
		trace:
			/^https?:\/\/localhost/.test( BASE_URL ) || ! CI
				? 'retain-on-first-failure'
				: 'off',
		video: 'retain-on-failure',
		actionTimeout: CI ? 20 * 1000 : 10 * 1000,
		navigationTimeout: CI ? 20 * 1000 : 10 * 1000,
		contextOptions: {
			reducedMotion: 'reduce',
		},
		channel: 'chromium',
		...devices[ 'Desktop Chrome' ],
	},
	snapshotPathTemplate: '{testDir}/{testFilePath}-snapshots/{arg}',

	projects: [
		...coreSetupProjects,
		blocksSetupProject,
		{
			name: 'core-serial',
			testMatch: serialRunSpecs,
			dependencies: [ 'site setup' ],
			workers: 1,
		},
		{
			name: 'core-parallel',
			testIgnore: [ ...serialRunSpecs, ...nonCoreSpecs ],
			dependencies: [ 'site setup' ],
		},
		{
			name: 'api',
			testMatch: '**/api-tests/**',
			dependencies: [ 'site setup' ],
			workers: 4,
		},
		{
			name: 'paypal-standard',
			testMatch: [ '**/tests/paypal/**' ],
			dependencies: [ 'site setup' ],
			workers: 1,
		},
		{
			name: 'blocks-serial',
			testDir: `${ TESTS_ROOT_PATH }/tests/blocks`,
			testMatch: blocksSerialSpecs,
			// Lets `--shard` split a spec file between shards. With one worker,
			// the tests still run one at a time.
			fullyParallel: true,
			dependencies: [ 'blocks setup' ],
			workers: 1,
			use: {
				...devices[ 'Desktop Chrome' ],
				storageState: BLOCKS_ADMIN_STATE,
			},
		},
		{
			name: 'blocks-parallel',
			testDir: `${ TESTS_ROOT_PATH }/tests/blocks`,
			testIgnore: blocksSerialSpecs,
			// Lets `--shard` split a spec file between shards.
			fullyParallel: true,
			dependencies: [ 'blocks setup' ],
			use: {
				...devices[ 'Desktop Chrome' ],
				storageState: BLOCKS_ADMIN_STATE,
				resetDatabaseAfterEachTest: false,
			},
		},
	],
} );
