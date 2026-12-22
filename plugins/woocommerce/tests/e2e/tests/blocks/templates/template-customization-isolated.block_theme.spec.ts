/**
 * External dependencies
 */
import { test } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { CUSTOMIZABLE_WC_TEMPLATES } from './constants';
import { getTemplateId, modifyAndRevertTemplate } from './utils';
import { locks } from '../../../fixtures/fixtures';

/**
 * Templates that few specs read, so these tests run in `blocks-parallel`. The
 * tests that a change to these templates can break share a lock with them. The
 * attribute template needs none: its other test does not read the saved content.
 * The other templates are in `template-customization.block_theme.spec.ts`.
 */
const templateLocks: Record< string, string | string[] > = {
	'product-search-results': locks.SEARCH_RESULTS_TEMPLATE,
	'taxonomy-product_cat': locks.TAXONOMY_TEMPLATES,
	// The template for the Recommended tag would replace this one on the page.
	'taxonomy-product_tag': [
		locks.TAXONOMY_TEMPLATES,
		locks.RECOMMENDED_TAG_TEMPLATE,
	],
};

test.describe( 'Template customization', () => {
	for ( const testData of CUSTOMIZABLE_WC_TEMPLATES.filter(
		( { modifyRunsInParallel } ) => modifyRunsInParallel
	) ) {
		// eslint-disable-next-line playwright/expect-expect -- The helper has the assertions.
		test(
			`"${ testData.templateName }" template can be modified and reverted`,
			{ lock: templateLocks[ testData.templatePath ] ?? [] },
			async ( {
				admin,
				cleanup,
				createProductTemplate,
				editor,
				frontendUtils,
				page,
				requestUtils,
			} ) => {
				const templateId = getTemplateId( testData );
				const deleteTemplate = () =>
					requestUtils.revertTemplate(
						testData.templateType,
						templateId
					);

				if ( testData.isTaxonomyTemplate ) {
					// A stopped run can leave the template, and then the Site
					// Editor does not offer it.
					await deleteTemplate().catch( ( error ) => {
						if ( error?.code !== 'rest_template_not_found' ) {
							throw error;
						}
					} );
				}

				let isReverted = false;
				cleanup( async () => {
					if ( ! isReverted ) {
						await deleteTemplate();
					}
				} );

				let { visitPage } = testData;
				if (
					testData.templatePath ===
					'external-product-add-to-cart-with-options'
				) {
					// An own product and template, so the site-wide Single Product
					// template does not change.
					const { productUrl } = await createProductTemplate(
						'wordpress-pennant',
						{
							content:
								'<!-- wp:woocommerce/add-to-cart-with-options /-->',
						}
					);
					visitPage = () => page.goto( productUrl );
				}

				await modifyAndRevertTemplate(
					{ ...testData, visitPage },
					{ admin, editor, frontendUtils, page, requestUtils }
				);
				isReverted = true;
			}
		);
	}
} );
