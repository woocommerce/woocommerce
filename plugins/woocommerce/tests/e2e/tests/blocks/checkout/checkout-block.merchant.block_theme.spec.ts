/**
 * External dependencies
 */
import {
	test as base,
	expect,
	BlockData,
	BLOCK_THEME_SLUG,
} from '@woocommerce/e2e-utils';

/**
 * Internal dependencies
 */
import { CheckoutPage } from './checkout.page';
import { REGULAR_PRICED_PRODUCT_NAME } from './constants';

const blockData: BlockData = {
	name: 'Checkout',
	slug: 'woocommerce/checkout',
	mainClass: '.wp-block-woocommerce-checkout',
	selectors: {
		editor: {
			block: '.wp-block-woocommerce-checkout',
			insertButton: "//button//span[text()='Checkout']",
		},
		frontend: {},
	},
};

const test = base.extend< { checkoutPageObject: CheckoutPage } >( {
	checkoutPageObject: async ( { page }, use ) => {
		const pageObject = new CheckoutPage( {
			page,
		} );
		await use( pageObject );
	},
} );

test.describe( 'Merchant → Checkout', () => {
	// `as string` is safe here because we know the variable is a string, it is defined above.
	const blockSelectorInEditor = blockData.selectors.editor.block as string;

	test( 'Merchant can see T&S and Privacy Policy links with checkbox', async ( {
		frontendUtils,
		checkoutPageObject,
		admin,
		editor,
	} ) => {
		await admin.visitSiteEditor( {
			postId: `${ BLOCK_THEME_SLUG }//page-checkout`,
			postType: 'wp_template',
			canvas: 'edit',
		} );
		await editor.openDocumentSettingsSidebar();
		await editor.selectBlocks(
			blockSelectorInEditor +
				'  [data-type="woocommerce/checkout-terms-block"]'
		);
		let requireTermsCheckbox = editor.page.getByRole( 'checkbox', {
			name: 'Require checkbox',
			exact: true,
		} );
		await requireTermsCheckbox.check();
		await editor.saveSiteEditorEntities();
		await frontendUtils.goToShop();
		await frontendUtils.addToCart( REGULAR_PRICED_PRODUCT_NAME );
		await frontendUtils.goToCheckout();
		await checkoutPageObject.fillInCheckoutWithTestData();
		await checkoutPageObject.placeOrder( false );

		const checkboxWithError = frontendUtils.page.getByLabel(
			'You must accept our Terms and Conditions and Privacy Policy to continue with your purchase.'
		);
		await expect( checkboxWithError ).toHaveAttribute(
			'aria-invalid',
			'true'
		);

		await frontendUtils.page
			.getByLabel(
				'You must accept our Terms and Conditions and Privacy Policy to continue with your purchase.'
			)
			.check();

		await checkoutPageObject.placeOrder();
		await expect(
			frontendUtils.page.getByText(
				'Thank you. Your order has been received'
			)
		).toBeVisible();

		await admin.visitSiteEditor( {
			postId: `${ BLOCK_THEME_SLUG }//page-checkout`,
			postType: 'wp_template',
			canvas: 'edit',
		} );
		await editor.openDocumentSettingsSidebar();
		await editor.selectBlocks(
			blockSelectorInEditor +
				'  [data-type="woocommerce/checkout-terms-block"]'
		);
		requireTermsCheckbox = editor.page.getByRole( 'checkbox', {
			name: 'Require checkbox',
			exact: true,
		} );
		await requireTermsCheckbox.uncheck();
		await editor.saveSiteEditorEntities();
	} );
} );
