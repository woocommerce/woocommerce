/**
 * External dependencies
 */
import { test, expect, type Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { ADMIN_STATE_PATH } from '../../playwright.config';
import {
	enableEmailEditor,
	disableEmailEditor,
} from './helpers/enable-email-editor-feature';
import { accessTheEmailEditor } from '../../utils/email';
import { locks, tags } from '../../fixtures/fixtures';

/**
 * Confirms the "used by multiple emails" warning.
 *
 * @param page The Playwright page.
 */
async function confirmEditTemplate( page: Page ) {
	const dialog = page.getByRole( 'dialog' );
	await expect( dialog ).toContainText(
		'This template is used by multiple emails.'
	);
	await dialog
		.getByRole( 'button', { name: 'Edit template', exact: true } )
		.click();
}

/**
 * Returns the post type open in the editor: the email or its template.
 *
 * @param page The Playwright page.
 */
function getOpenPostType( page: Page ) {
	return page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getCurrentPostType()
	);
}

test.describe(
	'WooCommerce Email Editor template areas',
	{ tag: [ tags.GUTENBERG ], lock: locks.EMAIL_FEATURE_FLAGS },
	() => {
		test.use( { storageState: ADMIN_STATE_PATH } );

		test.beforeAll( async ( { baseURL } ) => {
			await enableEmailEditor( baseURL );
		} );

		test.afterAll( async ( { baseURL } ) => {
			await disableEmailEditor( baseURL );
		} );

		test( 'Opens the template from the footer toolbar', async ( {
			page,
		} ) => {
			await accessTheEmailEditor( page, 'Customer note' );

			const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
			const footer = canvas.locator( '.is-email-template-area' ).last();
			await footer.scrollIntoViewIfNeeded();
			await footer.click();

			await page
				.getByRole( 'toolbar', { name: 'Block tools' } )
				.getByRole( 'button', { name: 'Edit template', exact: true } )
				.click();

			await confirmEditTemplate( page );

			await expect
				.poll( () => getOpenPostType( page ) )
				.toBe( 'wp_template' );
		} );

		test( 'Opens the template from the header button', async ( {
			page,
		} ) => {
			await accessTheEmailEditor( page, 'Customer note' );

			// The default template's header is a lone site title or logo, so it
			// gets the canvas button instead of the block toolbar.
			const canvas = page.frameLocator( 'iframe[name="editor-canvas"]' );
			await canvas
				.locator(
					'.woocommerce-email-editor-template-area-affordance__frame'
				)
				.click();
			await canvas
				.locator(
					'.woocommerce-email-editor-template-area-affordance__button'
				)
				.click();

			await confirmEditTemplate( page );

			await expect
				.poll( () => getOpenPostType( page ) )
				.toBe( 'wp_template' );
		} );
	}
);
