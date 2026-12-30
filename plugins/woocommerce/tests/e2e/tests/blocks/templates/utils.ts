/**
 * External dependencies
 */
import { expect, BLOCK_THEME_SLUG } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import type { TemplateCustomizationTest } from './constants';

type Fixtures = Parameters< TemplateCustomizationTest[ 'visitPage' ] >[ 0 ];

export const getTemplateId = ( {
	templatePath,
	templateType,
}: TemplateCustomizationTest ) =>
	`${
		templateType === 'wp_template'
			? BLOCK_THEME_SLUG
			: 'woocommerce/woocommerce'
	}//${ templatePath }`;

/**
 * Adds a paragraph to a template in the Site Editor, checks that the page shows
 * it, then reverts the template and checks that the paragraph is gone.
 */
export const modifyAndRevertTemplate = async (
	testData: TemplateCustomizationTest,
	fixtures: Fixtures
) => {
	const { admin, editor, page, requestUtils } = fixtures;
	const templateId = getTemplateId( testData );
	const userText = `Hello World in the ${ testData.templateName } template`;

	if ( testData.isTaxonomyTemplate ) {
		await admin.visitSiteEditor( { postType: 'wp_template' } );
		await editor.createTemplate( {
			templateName: testData.templateName,
		} );
	} else {
		await admin.visitSiteEditor( {
			postId: templateId,
			postType: testData.templateType,
			canvas: 'edit',
		} );
	}

	await editor.canvas.locator( 'body' ).waitFor( { timeout: 20000 } );

	await editor.insertBlock( {
		name: 'core/paragraph',
		attributes: { content: userText },
	} );
	await editor.saveSiteEditorEntities( {
		isOnlyCurrentEntityDirty: true,
	} );

	// Verify template name didn't change.
	// See: https://github.com/woocommerce/woocommerce/issues/42221
	await expect(
		page.getByRole( 'heading', {
			name:
				testData.templateType === 'wp_template'
					? 'template'
					: 'template part',
		} )
	).toBeVisible();

	await testData.visitPage( fixtures );
	await expect( page.getByText( userText ).first() ).toBeVisible();

	// Verify the edition can be reverted.
	await requestUtils.revertTemplate( testData.templateType, templateId );
	await testData.visitPage( fixtures );
	await expect( page.getByText( userText ) ).toBeHidden();
};
