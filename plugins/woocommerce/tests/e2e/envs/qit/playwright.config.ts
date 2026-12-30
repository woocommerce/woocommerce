/**
 * External dependencies
 */
import { readFileSync } from 'fs';
import type { ReporterDescription } from '@playwright/test';

/**
 * Internal dependencies
 */
import defaultConfig, {
	coreSetupProjects,
	TESTS_ROOT_PATH,
	TESTS_RESULTS_PATH,
} from '../../playwright.config';
import { tags } from '../../fixtures/fixtures';

const grepInvert = new RegExp(
	`${ tags.SKIP_ON_QIT }|${ tags.SKIP_ON_EXTERNAL_ENV }`
);

const readSpecList = ( file: string ) =>
	readFileSync( `${ __dirname }/${ file }`, 'utf-8' )
		.split( '\n' )
		.filter( Boolean )
		.map( ( spec ) => `${ TESTS_ROOT_PATH }/${ spec }` );

const reporter: ReporterDescription[] = [
	[ 'list' ],
	[
		'playwright-ctrf-json-reporter',
		{
			outputDir: TESTS_RESULTS_PATH,
			outputFile: 'ctrf-report.json',
			appName: 'woocommerce-core',
		},
	],
];

// Only the published package installs allure-playwright; QIT reads its results from `allure-dir`.
if ( process.env.IS_QIT === 'true' ) {
	reporter.push( [
		'allure-playwright',
		{ resultsDir: `${ TESTS_ROOT_PATH }/allure-results` },
	] );
}

const config = {
	...defaultConfig,
	reporter,
	// A QIT run has one site per package, and several of the listed specs change site-wide settings.
	workers: 1,
	// The base config turns traces off on CI for remote sites; a QIT site is always remote, and its failures need them.
	use: { ...defaultConfig.use, trace: 'retain-on-failure' },
	projects: [
		...coreSetupProjects,
		{
			name: 'qit-e2e',
			testMatch: readSpecList( 'e2e-specs.txt' ),
			grepInvert,
			dependencies: [ 'site setup' ],
		},
		{
			name: 'qit-api',
			testMatch: readSpecList( 'api-specs.txt' ),
			grepInvert,
			dependencies: [ 'site setup' ],
		},
	],
};

export default config;
