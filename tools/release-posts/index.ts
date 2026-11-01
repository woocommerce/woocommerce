/**
 * External dependencies
 */
import { Command } from '@commander-js/extra-typings';
import { Logger } from '@woocommerce/monorepo-utils/src/core/logger';
import { existsSync } from 'fs';
import { writeFile } from 'fs/promises';
import { tmpdir } from 'os';
import { join } from 'path';

/**
 * Internal dependencies
 */
import { generateContributors } from './lib/contributors';
import { renderTemplate } from './lib/render-template';

if ( existsSync( '.env' ) ) {
	process.loadEnvFile();
}

const program = new Command()
	.name( 'release-post' )
	.description( 'Utilities for WooCommerce release posts.' );

program
	.command( 'contributors' )
	.description(
		'Generate an HTML contributors list for a WooCommerce release.'
	)
	.argument( '<currentRef>', 'The Git ref for the current release.' )
	.argument( '<previousRef>', 'The Git ref for the previous release.' )
	.action( async ( currentRef, previousRef ) => {
		Logger.startTask( 'Generating contributors list...' );

		const contributors = await generateContributors(
			currentRef,
			previousRef
		);
		const contributorNames = Array.from(
			new Set(
				Object.values( contributors ).flatMap( ( packageData ) =>
					packageData.contributors
						.map( ( contributor ) => contributor.login )
						.filter(
							( login ): login is string =>
								typeof login === 'string' && login.length > 0
						)
				)
			)
		).sort( ( firstContributor, secondContributor ) =>
			firstContributor.localeCompare( secondContributor )
		);

		Logger.endTask();

		const html = await renderTemplate( 'contributors.ejs', {
			contributors,
			contributorNames,
		} );

		const tmpFile = join(
			tmpdir(),
			`contributors-${ currentRef.replaceAll( '/', '-' ) }.html`
		);

		await writeFile( tmpFile, html );

		Logger.notice( `Contributors counted: ${ contributorNames.length }` );
		Logger.notice( `Contributors HTML generated at ${ tmpFile }` );
	} );

program.parse( process.argv );
