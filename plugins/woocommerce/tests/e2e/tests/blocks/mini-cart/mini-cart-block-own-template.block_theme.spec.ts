/**
 * External dependencies
 */
import { randomUUID } from 'crypto';
import type { Page } from '@playwright/test';
import {
	expect,
	test as base,
	guestFile,
	WPTemplate,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { SIMPLE_PHYSICAL_PRODUCT_NAME } from '../checkout/constants';

const PRODUCT_COLLECTION = `<!-- wp:woocommerce/product-collection {"queryId":0,"query":{"perPage":9,"pages":0,"offset":0,"postType":"product","order":"asc","orderBy":"title","search":"","exclude":[],"inherit":false,"taxQuery":{},"isProductCollectionBlock":true,"featured":false,"woocommerceOnSale":false,"woocommerceStockStatus":["instock","outofstock","onbackorder"],"woocommerceAttributes":[],"woocommerceHandPickedProducts":[]},"tagName":"div","displayLayout":{"type":"flex","columns":3,"shrinkColumns":true},"queryContextIncludes":["collection"]} -->
<div class="wp-block-woocommerce-product-collection"><!-- wp:woocommerce/product-template -->
<!-- wp:post-title {"level":3,"isLink":true,"__woocommerceNamespace":"woocommerce/product-collection/product-title"} /-->
<!-- wp:woocommerce/product-button /-->
<!-- /wp:woocommerce/product-template -->
<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->
<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination --></div>
<!-- /wp:woocommerce/product-collection -->`;

/**
 * Mini-Cart tests that need their own block attributes or header colors. Each
 * post has its own `single-post-<slug>` template with a Mini-Cart block, so the
 * site-wide header does not change.
 */
const test = base.extend< {
	guestPage: Page;
	createMiniCartPost: (
		header: string
	) => Promise< { link: string; template: WPTemplate } >;
} >( {
	// A guest cart, because all workers share the admin cart.
	guestPage: async ( { browser }, use ) => {
		const context = await browser.newContext( {
			storageState: guestFile,
		} );
		await use( await context.newPage() );
		await context.close();
	},
	createMiniCartPost: async ( { requestUtils, cleanup }, use ) => {
		await use( async ( header ) => {
			const slug = `mini-cart-${ randomUUID() }`;
			const template = ( await requestUtils.createTemplate(
				'wp_template',
				{
					slug: `single-post-${ slug }`,
					title: 'Post with its own Mini-Cart',
					content: `${ header }<!-- wp:post-content /-->`,
				}
			) ) as WPTemplate;
			cleanup( () =>
				requestUtils.revertTemplate( 'wp_template', template.id )
			);
			const post = await requestUtils.rest< {
				id: number;
				link: string;
			} >( {
				method: 'POST',
				path: 'wp/v2/posts',
				data: {
					title: 'Post with its own Mini-Cart',
					slug,
					status: 'publish',
					content: PRODUCT_COLLECTION,
				},
			} );
			cleanup( () =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `wp/v2/posts/${ post.id }`,
					params: { force: true },
				} )
			);
			return { link: post.link, template };
		} );
	},
} );

test.describe( 'Mini-Cart Block with its own template', () => {
	test( 'Shopper can add item to cart, and will not see a notice in the mini cart', async ( {
		admin,
		createMiniCartPost,
		editor,
		guestPage,
	} ) => {
		const checkMiniCartTitle = async ( itemCount: number ) => {
			const miniCartTitleLabelBlock = guestPage.locator(
				'[data-block-name="woocommerce/mini-cart-title-label-block"]'
			);

			// `count()` samples the DOM once and never waits, so a title block
			// that is still rendering would send us down the legacy branch and
			// fail there on markup that was never going to appear. Wait for it
			// instead, and treat the timeout as "this build ships the legacy
			// Mini Cart".
			const usesIapiMiniCart = await miniCartTitleLabelBlock
				.waitFor( { state: 'visible', timeout: 5000 } )
				.then(
					() => true,
					() => false
				);

			if ( usesIapiMiniCart ) {
				// iAPI Mini Cart.
				const miniCartTitleItemsCounterBlock = guestPage.locator(
					'[data-block-name="woocommerce/mini-cart-title-items-counter-block"]'
				);
				await expect( miniCartTitleLabelBlock ).toHaveText(
					'Your cart'
				);
				await expect( miniCartTitleItemsCounterBlock ).toBeVisible();
				await expect( miniCartTitleItemsCounterBlock ).toContainText(
					String( itemCount )
				);
			} else {
				// Legacy React Mini Cart.
				await expect(
					guestPage.getByText( 'Your cart', { exact: true } )
				).toBeVisible();
				await expect(
					guestPage.getByText(
						`(${ itemCount } item${ itemCount > 1 ? 's' : '' })`
					)
				).toBeVisible();
			}
		};

		const { link, template } = await createMiniCartPost(
			'<!-- wp:woocommerce/mini-cart /-->'
		);
		await admin.visitSiteEditor( {
			postId: template.id,
			postType: 'wp_template',
			canvas: 'edit',
		} );
		const miniCart = await editor.getBlockByName( 'woocommerce/mini-cart' );
		await editor.selectBlocks( miniCart );
		await editor.openDocumentSettingsSidebar();
		await editor.page.getByLabel( 'Open drawer when adding' ).check();
		await editor.saveSiteEditorEntities( {
			isOnlyCurrentEntityDirty: true,
		} );

		await guestPage.goto( link );
		const addToCartButton = guestPage.getByLabel(
			`Add to cart: “${ SIMPLE_PHYSICAL_PRODUCT_NAME }”`
		);
		await addToCartButton.click();

		await checkMiniCartTitle( 1 );

		await guestPage.getByLabel( 'Close', { exact: true } ).click();
		// Mini cart gets out of sync if triggered to open and close very quickly. PW interacts too quickly
		// and this isn't something that you'll see often in real use. This waits for the mini cart to close.
		await expect( guestPage.getByRole( 'dialog' ) ).toBeHidden();
		await addToCartButton.click();

		await checkMiniCartTitle( 2 );

		await expect(
			guestPage
				.getByRole( 'dialog' )
				.getByText(
					`The quantity of "${ SIMPLE_PHYSICAL_PRODUCT_NAME }" was`
				)
		).toBeHidden();
	} );

	// Regression coverage for https://github.com/woocommerce/woocommerce/pull/63014.
	test( 'badge uses the inverted header colors and keeps them after client-side navigation', async ( {
		createMiniCartPost,
		guestPage,
	} ) => {
		const { link } = await createMiniCartPost(
			`<!-- wp:group {"className":"e2e-header","style":{"color":{"background":"#112233","text":"#ddeeff"}}} -->
<div class="wp-block-group e2e-header has-text-color has-background" style="color:#ddeeff;background-color:#112233"><!-- wp:woocommerce/mini-cart /--></div>
<!-- /wp:group -->`
		);
		await guestPage.goto( link );
		await guestPage
			.getByLabel( `Add to cart: “${ SIMPLE_PHYSICAL_PRODUCT_NAME }”` )
			.click();

		const badge = guestPage.locator( '.wc-block-mini-cart__badge' );
		const expectInvertedColors = async () => {
			await expect( badge ).toHaveText( '1' );
			await expect( badge ).toHaveCSS(
				'background-color',
				'rgb(221, 238, 255)'
			);
			await expect( badge ).toHaveCSS( 'color', 'rgb(17, 34, 51)' );
		};
		await expectInvertedColors();

		// A full page load removes this marker.
		await guestPage.evaluate( () => {
			document.documentElement.dataset.e2eMarker = 'kept';
		} );
		await guestPage.getByRole( 'link', { name: 'Next Page' } ).click();
		await expect( guestPage ).toHaveURL( /[?&]query-0-page=2(&|$)/ );
		await expect( guestPage.locator( 'html' ) ).toHaveAttribute(
			'data-e2e-marker',
			'kept'
		);
		await expectInvertedColors();
	} );
} );
