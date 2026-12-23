/**
 * External dependencies
 */
import { test, expect } from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { locks } from '../../../fixtures/fixtures';

const blockData = {
	name: 'Filter by Stock',
	urlSearchParamWhenFilterIsApplied: 'filter_stock_status=outofstock',
};

test.describe(
	`${ blockData.name } Block - with PHP classic template`,
	{ lock: locks.TSHIRTS_CATEGORY_TEMPLATE },
	() => {
		test.beforeEach(
			async ( { admin, page, editor, createCategoryTemplate } ) => {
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
						filterType: 'stock-filter',
						heading: 'Filter By Stock',
					},
				} );
				await editor.saveSiteEditorEntities( {
					isOnlyCurrentEntityDirty: true,
				} );
				await page.goto( '/product-category/clothing/tshirts/' );
			}
		);

		test( 'filters the classic product template by stock status', async ( {
			frontendUtils,
			page,
		} ) => {
			const stockFilter = await frontendUtils.getBlockByName(
				'woocommerce/filter-wrapper'
			);
			await stockFilter.getByText( 'Out of Stock' ).click();

			await expect( page ).toHaveURL(
				new RegExp( blockData.urlSearchParamWhenFilterIsApplied )
			);

			const legacyTemplate = await frontendUtils.getBlockByName(
				'woocommerce/legacy-template'
			);
			const products = legacyTemplate
				.getByRole( 'list' )
				.locator( '.product' );

			await expect( products ).toHaveCount( 1 );
			await expect(
				products.getByRole( 'heading', { name: 'T-Shirt with Logo' } )
			).toBeVisible();
		} );
	}
);
