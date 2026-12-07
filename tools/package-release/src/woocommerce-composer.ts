/**
 * External dependencies
 */
import { readFileSync, writeFileSync } from 'fs';
import { join } from 'path';

/**
 * Internal dependencies
 */
import { WOOCOMMERCE_PLUGIN_ROOT } from './const';

type ComposerRepository = {
	options?: { versions?: Record< string, string > };
};

/**
 * Update the version that the WooCommerce plugin declares for its bundled copy of a PHP package.
 *
 * WooCommerce ships package code from the monorepo, which can be newer than the released package. The fourth
 * digit makes the Jetpack autoloader prefer that copy over the same release, but not over the next one.
 * Packages without a version override in the plugin's composer.json are left alone.
 *
 * @param {string} composerName    Composer package name.
 * @param {string} releasedVersion Package version being released.
 */
export const updateWooCommerceVersionOverride = (
	composerName: string,
	releasedVersion: string
) => {
	const composerJsonPath = join( WOOCOMMERCE_PLUGIN_ROOT, 'composer.json' );
	const composerJson = JSON.parse( readFileSync( composerJsonPath, 'utf8' ) );
	const versions = composerJson.repositories.find(
		( repository: ComposerRepository ) =>
			repository.options?.versions?.[ composerName ]
	)?.options.versions;

	if ( ! versions ) {
		return;
	}

	versions[ composerName ] = `${ releasedVersion }.1`;
	writeFileSync(
		composerJsonPath,
		JSON.stringify( composerJson, null, '\t' ) + '\n'
	);
};
