/**
 * External dependencies
 */
import { test, expect } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { locks } from '../../../fixtures/fixtures';

const blockData = {
	name: 'Filter by Attribute',
	slug: 'woocommerce/attribute-filter',
	urlSearchParamWhenFilterIsApplied: 'filter_size=small&query_type_size=or',
};

test.describe(
	`${ blockData.name } Block - with PHP classic template`,
	{ lock: locks.TSHIRTS_CATEGORY_TEMPLATE },
	() => {
		test( 'filters the PHP classic template by attribute', async ( {
			admin,
			createCategoryTemplate,
			editor,
			frontendUtils,
			page,
		} ) => {
			// A template for one category, so no other page changes.
			const template = await createCategoryTemplate(
				'tshirts',
				'<!-- wp:woocommerce/legacy-template {"template":"taxonomy-product_cat"} /-->'
			);
			await admin.visitSiteEditor( {
				postId: template.id,
				postType: 'wp_template',
				canvas: 'edit',
			} );

			await editor.insertBlock( {
				name: 'woocommerce/filter-wrapper',
				attributes: {
					filterType: 'attribute-filter',
					heading: 'Filter By Attribute',
				},
			} );
			const attributeFilter = await editor.getBlockByName(
				blockData.slug
			);

			await attributeFilter.getByText( 'Size' ).click();
			await attributeFilter.getByText( 'Done' ).click();
			await editor.saveSiteEditorEntities( {
				isOnlyCurrentEntityDirty: true,
			} );
			await page.goto( '/product-category/clothing/tshirts/' );

			const legacyTemplate = await frontendUtils.getBlockByName(
				'woocommerce/legacy-template'
			);
			const productTitles = legacyTemplate.locator(
				'.woocommerce-loop-product__title'
			);

			await expect( productTitles.first() ).toBeVisible();
			expect( await productTitles.allTextContents() ).not.toHaveLength(
				0
			);
			for ( const name of [ 'Small', 'Medium', 'Large' ] ) {
				await expect(
					page.getByRole( 'checkbox', { name } )
				).toBeVisible();
			}

			await page.getByRole( 'checkbox', { name: 'Small' } ).click();
			await expect( page ).toHaveURL(
				new RegExp( blockData.urlSearchParamWhenFilterIsApplied )
			);
			await expect( productTitles ).toHaveText( [ 'V-Neck T-Shirt' ] );
		} );
	}
);
