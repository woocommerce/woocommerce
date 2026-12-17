/**
 * External dependencies
 */
import type { Page } from '@playwright/test';

/**
 * Internal dependencies
 */
import { expect, request, test, locks, tags } from '../../fixtures/fixtures';
import { ADMIN_STATE_PATH } from '../../playwright.config';
import {
	deleteEmailPost,
	disableEmailEditor,
	enableEmailEditor,
} from './helpers/enable-email-editor-feature';
import { accessTheEmailEditor, openEmailPostInEditor } from '../../utils/email';
import { setOption } from '../../utils/options';

// WP 7.2 renamed "Preview in new tab" to "Preview" with an "(opens in a new tab)" icon label.
const PREVIEW_IN_NEW_TAB = /^Preview (in new tab|\(opens in a new tab\))$/;

// Reads the version from the admin body class of the site under test, for example
// `branch-7-2`, or `branch-7` for 7.0. `getInstalledWordPressVersion()` asks the
// local wp-env container, which doesn't exist when the suite runs against a remote site.
const isWordPressAtLeast = async (
	page: Page,
	major: number,
	minor: number
) => {
	const branch = await page.evaluate( () =>
		document.body.className
			.match( /\bbranch-(\d+)(?:-(\d+))?\b/ )
			?.slice( 1 )
	);
	expect( branch ).toBeDefined();
	const [ siteMajor, siteMinor ] = ( branch ?? [] ).map( ( part ) =>
		Number( part ?? 0 )
	);
	return siteMajor > major || ( siteMajor === major && siteMinor >= minor );
};

const isGutenbergPluginActive = async ( page: Page ) =>
	page.evaluate( async () => {
		try {
			const plugin = await window.wp.apiFetch( {
				path: '/wp/v2/plugins/gutenberg/gutenberg',
			} );
			return plugin.status === 'active';
		} catch {
			return false;
		}
	} );

test.describe(
	'WooCommerce Email Editor Core',
	{ tag: [ tags.GUTENBERG ], lock: locks.EMAIL_FEATURE_FLAGS },
	() => {
		test.use( { storageState: ADMIN_STATE_PATH } );

		const emailPostIds = new Set< string >();

		const captureEmailPostId = ( page: Page ) => {
			const postId = new URL( page.url() ).searchParams.get( 'post' );
			if ( postId && /^[1-9]\d*$/.test( postId ) ) {
				emailPostIds.add( postId );
			}
			return postId;
		};

		const accessAndTrackEmailPost = async ( page: Page ) => {
			const [ knownPostId ] = emailPostIds;
			let postId: string | null = null;
			try {
				// The settings page is slow, so only the first test in a worker opens
				// the editor through it. The lock keeps the post in place until afterAll.
				if ( knownPostId ) {
					await openEmailPostInEditor( page, knownPostId );
				} else {
					await accessTheEmailEditor( page, 'New order' );
				}
			} finally {
				postId = captureEmailPostId( page );
			}
			// The editor has to have opened a post, and its id is what afterAll deletes.
			expect( postId ).toMatch( /^[1-9]\d*$/ );
		};

		test.beforeAll( async ( { baseURL } ) => {
			await enableEmailEditor( baseURL );
		} );

		test.afterAll( async ( { baseURL } ) => {
			const cleanupErrors: unknown[] = [];

			for ( const postId of emailPostIds ) {
				try {
					await deleteEmailPost( baseURL, postId );
				} catch ( error ) {
					cleanupErrors.push( error );
				}
			}

			try {
				await disableEmailEditor( baseURL );
				const verification = await setOption(
					request,
					baseURL,
					'woocommerce_feature_block_email_editor_enabled',
					'no'
				);
				// The e2e test-helper plugin answers a no-op option write with this
				// wording, so the match proves disableEmailEditor already wrote `no`.
				// A failure here is cleanup failing, not the title that ran last.
				expect( verification ).toContain( 'already set to: no' );
			} catch ( error ) {
				cleanupErrors.push( error );
			}

			if ( cleanupErrors.length > 0 ) {
				throw new AggregateError(
					cleanupErrors,
					`Email editor cleanup failed: ${ cleanupErrors
						.map( ( error ) => String( error ) )
						.join( '; ' ) }`
				);
			}
		} );

		test( 'Can access the email editor', async ( { page } ) => {
			// Try with the new order email.
			await accessAndTrackEmailPost( page );
			// TODO: WP 7.0 compat - WP 7.0 changed the editor sidebar tab role from
			// tab to button. Simplify when WP 7.0 is the minimum supported version.
			const emailTab = page
				.getByRole( 'tab', { name: 'Email' } )
				.or(
					page.getByRole( 'button', { name: 'Email', exact: true } )
				);
			await emailTab.click();
			await expect(
				page.locator( '.editor-post-card-panel__title' )
			).toContainText( 'New order' );
			await expect(
				page
					.locator( 'iframe[name="editor-canvas"]' )
					.contentFrame()
					.getByLabel( 'Block: Heading' )
			).toContainText( `New order: #[woocommerce/order-number]` );
		} );

		test( 'Hides core menu items that change the site', async ( {
			page,
		} ) => {
			await accessAndTrackEmailPost( page );

			// Each hidden item is checked after a visible item of the same menu, so a
			// menu that failed to open can't pass as hidden.
			await page.getByRole( 'button', { name: 'Options' } ).click();
			await expect(
				page.getByRole( 'menuitem', { name: 'Keyboard shortcuts' } )
			).toBeVisible();
			await expect(
				page.getByRole( 'menuitem', { name: 'Preferences' } )
			).toBeHidden();

			// WP 7.2 moved the panels into a "Panels" submenu that opens on hover.
			// Before 7.2 "Panels" is the label of a group in the menu itself.
			await page
				.getByRole( 'menuitem', { name: 'Panels' } )
				.or( page.getByText( 'Panels', { exact: true } ) )
				.first()
				.hover();
			await expect(
				page.getByRole( 'menuitemcheckbox', { name: 'Email styles' } )
			).toBeVisible();
			// The site's Global Styles, which would change the storefront. Core only
			// adds the item for block themes.
			await expect(
				page.getByRole( 'menuitemcheckbox', {
					name: 'Styles',
					exact: true,
				} )
			).toBeHidden();
		} );

		test( 'Core Template panel edits the email template only', async ( {
			page,
		} ) => {
			await accessAndTrackEmailPost( page );
			test.skip(
				! ( await isWordPressAtLeast( page, 7, 2 ) ) &&
					! ( await isGutenbergPluginActive( page ) ),
				'Core renders the Template panel from WordPress 7.2, or earlier with the Gutenberg plugin.'
			);

			const templatePanelToggle = page.getByRole( 'button', {
				name: /^Template:/,
			} );
			await templatePanelToggle.click();
			const templatePanel = page
				.locator( '.components-panel__body' )
				.filter( { has: templatePanelToggle } );
			const editButton = templatePanel.getByRole( 'button', {
				name: 'Edit',
				exact: true,
			} );
			await expect( editButton ).toBeVisible();
			// "Create new" would add a site template, not an email template.
			await expect(
				templatePanel.getByRole( 'button', { name: 'Create new' } )
			).toBeHidden();

			// Core's notice talks about posts and pages; the email editor rewords it.
			await editButton.click();
			await expect(
				page
					.locator( '.components-snackbar' )
					.filter( { hasText: 'Editing template.' } )
			).toContainText(
				'Changes made here affect all emails that use the template.'
			);
		} );

		test( 'Can preview in new tab', async ( { page } ) => {
			await accessAndTrackEmailPost( page );
			await page
				.getByRole( 'button', { name: 'View', exact: true } )
				.click();

			// WP 7.1 adds a "Responsive styles" toggle to this menu; the email
			// editor disables it because the email renderer cannot inline
			// per-viewport styles. Also passes on older WP without the feature.
			await expect(
				page.getByRole( 'menuitemcheckbox', {
					name: 'Responsive styles',
				} )
			).toBeHidden();

			const [ newPage ] = await Promise.all( [
				page.waitForEvent( 'popup' ), // Waits for the new tab to open
				page
					.getByRole( 'menuitem', { name: PREVIEW_IN_NEW_TAB } )
					.click(),
			] );
			try {
				await newPage.bringToFront();
				await newPage.waitForLoadState( 'domcontentloaded' );
				// eslint-disable-next-line playwright/no-wait-for-selector -- wait for the tab to be loaded.
				await newPage.waitForSelector( '.wp-block-heading' );
				await page.close(); // close the original tab.
				// The editor strips preview_nonce from the preview link but keeps
				// preview=true, which is what makes WordPress serve the unsaved
				// post rather than the published one.
				expect(
					new URL( newPage.url() ).searchParams.get( 'preview' )
				).toBe( 'true' );
				await expect( newPage.locator( 'body' ) ).toContainText(
					'New order: #12345'
				);
			} finally {
				await newPage.close();
			}
		} );

		test( 'Can send test email', async ( { page } ) => {
			await accessAndTrackEmailPost( page );
			await page
				.getByRole( 'button', { name: 'View', exact: true } )
				.click();
			await page
				.getByRole( 'menuitem', { name: 'Send a test email' } )
				.click();
			const sendButton = page.getByRole( 'button', {
				name: 'Send test email',
			} );
			await expect( sendButton ).toBeEnabled();

			// Assert the response, not the error notice: a route path that drifted on
			// either side answers 404 and still renders the same notice. The test
			// environment has no mailer, so the real send fails and the route answers 400.
			const [ response ] = await Promise.all( [
				page.waitForResponse(
					( candidate ) =>
						candidate.request().method() === 'POST' &&
						decodeURIComponent( candidate.url() ).includes(
							'/woocommerce-email-editor/v1/send_preview_email'
						)
				),
				sendButton.click(),
			] );
			expect( response.status() ).toBe( 400 );
		} );

		test( 'Can edit and save content', async ( { page } ) => {
			await accessAndTrackEmailPost( page );
			await expect(
				page
					.locator( 'iframe[name="editor-canvas"]' )
					.contentFrame()
					.getByText( 'You’ve received a new' )
			).toBeVisible();

			// Note: fill with a single line of text. On WP 7.1 a value containing a
			// newline splits the paragraph but the edit never registers as a
			// dirtying change, so the Save button stays disabled. A single-line
			// edit commits normally and still exercises the edit → save → preview
			// flow this test covers.
			const editableParagraph = page
				.locator( 'iframe[name="editor-canvas"]' )
				.contentFrame()
				.getByText( 'You’ve received a new' );
			await editableParagraph.click();
			await expect( editableParagraph ).toBeEditable();
			await editableParagraph.fill( 'Hello world from Woo plugin' );
			await expect(
				page
					.locator( 'iframe[name="editor-canvas"]' )
					.contentFrame()
					.getByText( 'Hello world from Woo plugin' )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'Save', exact: true } )
			).toBeVisible();
			await page
				.getByRole( 'button', { name: 'Save', exact: true } )
				.click();
			// Assert the snackbar, not the a11y live region. @wordpress/a11y's speak()
			// clears every .a11y-speak-region before writing, so announcements replace
			// rather than accumulate: the region holds exactly one message, and any
			// later announcement during the save wipes this one. The snackbar carries
			// the same rewritten notice text and stays on screen.
			await expect(
				page
					.locator( '.components-snackbar' )
					.filter( { hasText: 'Email saved.' } )
			).toBeVisible();
			await expect(
				page
					.locator( 'iframe[name="editor-canvas"]' )
					.contentFrame()
					.getByText( 'Hello world from Woo' )
			).toBeVisible();
			await expect(
				page.getByRole( 'button', { name: 'View', exact: true } )
			).toBeVisible();
			await page
				.getByRole( 'button', { name: 'View', exact: true } )
				.click();
			const page1Promise = page.waitForEvent( 'popup' );
			await page
				.getByRole( 'menuitem', { name: PREVIEW_IN_NEW_TAB } )
				.click();
			const page1 = await page1Promise;
			try {
				await page1.bringToFront();
				await page1.waitForLoadState( 'domcontentloaded' );
				// Wait for the generated preview to replace the loading screen.
				await expect(
					page1.locator( '.wp-block-heading' ).first()
				).toBeVisible();
				await expect( page1.locator( 'body' ) ).toContainText(
					'Hello world from Woo plugin'
				);
			} finally {
				await page1.close();
			}
		} );

		test( 'Can use personalization tags in the Button block', async ( {
			page,
			baseURL,
		} ) => {
			// Redundant with beforeAll, which owns enablement for this suite and runs
			// again in a restarted worker. Kept so that merging this title forward
			// stays a merge: it is harmless, and removing it would be a behavior
			// change in a title this batch does not otherwise touch.
			await enableEmailEditor( baseURL );

			// WooCommerce's own categories fit on one row, so mock extra ones in the
			// REST response, as if extensions had registered them.
			const extraCategories = [
				'Subscriber',
				'Subscription',
				'Membership',
				'Booking',
				'Coupon',
				'Affiliate',
			];
			await page.route(
				/v1(\/|%2F)personalization_tags/,
				async ( route ) => {
					const response = await route.fetch();
					const registeredTags = await response.json();
					const extraTags = extraCategories.map( ( category ) => ( {
						...registeredTags[ 0 ],
						name: `${ category } tag`,
						token: `[e2e/${ category.toLowerCase() }-tag]`,
						category,
					} ) );
					await route.fulfill( {
						response,
						json: [ ...registeredTags, ...extraTags ],
					} );
				}
			);

			await accessAndTrackEmailPost( page );

			// The editor takes the tags from the data preloaded into the page, so
			// the mocked request is sent only when the tags are loaded again.
			await page.waitForFunction(
				() =>
					window.wp.data
						.select( 'email-editor/editor' )
						?.getPersonalizationTagsList().length > 0
			);
			await Promise.all( [
				page.waitForResponse( /v1(\/|%2F)personalization_tags/ ),
				page.evaluate( () =>
					window.wp.data
						.dispatch( 'email-editor/editor' )
						.invalidatePersonalizationTagsCache()
				),
			] );

			const canvas = page
				.locator( 'iframe[name="editor-canvas"]' )
				.contentFrame();

			// Set the insertion point inside the email content. The heading is not
			// touched by the other tests in this suite, unlike the first paragraph.
			await canvas.getByLabel( 'Block: Heading' ).click();

			// Insert a Button block.
			await page
				.getByRole( 'button', { name: 'Block Inserter' } )
				.click();
			await page
				.getByRole( 'searchbox', { name: 'Search' } )
				.fill( 'Buttons' );
			await page
				.getByRole( 'option', { name: 'Buttons', exact: true } )
				.click();

			// Focus the button text. The Personalization Tags toolbar button must be
			// available there — the button text field uses
			// `withoutInteractiveFormatting`, which hides the button when the
			// personalization tags format is registered as interactive.
			await canvas
				.getByRole( 'document', { name: 'Block: Button', exact: true } )
				.click();
			const personalizationTagsButton = page
				.getByRole( 'toolbar', { name: 'Block tools' } )
				.getByRole( 'button', { name: 'Personalization Tags' } );
			await expect( personalizationTagsButton ).toBeVisible();

			await personalizationTagsButton.click();
			await expect(
				page.getByRole( 'heading', { name: 'Personalization Tags' } )
			).toBeVisible();

			// Every category stays visible, with no sideways scrolling.
			const modal = page.locator(
				'.woocommerce-personalization-tags-modal'
			);
			for ( const category of [ 'All', ...extraCategories ] ) {
				await expect(
					modal.getByRole( 'menuitem', {
						name: category,
						exact: true,
					} )
				).toBeInViewport( { ratio: 1 } );
			}
			const horizontalOverflow = await modal
				.locator( '.components-modal__content' )
				.evaluate(
					( element ) => element.scrollWidth - element.clientWidth
				);
			expect( horizontalOverflow ).toBeLessThanOrEqual( 0 );

			// Set a URL personalization tag as the button link.
			await page
				.locator(
					'.woocommerce-personalization-tags-modal-category-group-item'
				)
				.filter( { hasText: 'Payment URL' } )
				.getByRole( 'button', { name: 'Set as URL' } )
				.click();
			await expect(
				page.getByRole( 'heading', { name: 'Personalization Tags' } )
			).toBeHidden();

			await expect
				.poll( () =>
					page.evaluate(
						() =>
							window.wp.data
								.select( 'core/block-editor' )
								.getSelectedBlock()?.attributes?.url
					)
				)
				.toBe( '[woocommerce/order-payment-url]' );
		} );
	}
);
