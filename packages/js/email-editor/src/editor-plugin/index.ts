/**
 * External dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { dispatch, resolveSelect } from '@wordpress/data';
import domReady from '@wordpress/dom-ready';
import { getPlugin, registerPlugin } from '@wordpress/plugins';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import { initBlocks } from '../blocks';
import { disableCollab } from '../disable-collab';
import { initEntityActions } from '../entity-actions';
import {
	initDomTracking,
	initEventCollector,
	initStoreTracking,
} from '../events';
import { initializeLayout } from '../layouts/flex-email';
import { initContentValidationMiddleware } from '../middleware/content-validation';
import { createStore, storeName } from '../store';
import { getEditorConfigFromWindow } from '../store/settings';
import { initTextHooks } from '../text-hooks';
import { EmailEditorPlugin } from './email-editor-plugin';

export const EDITOR_PLUGIN_NAME = 'woocommerce-email-editor';

/**
 * Hides the post editor's welcome guides on email screens. They are defaults,
 * not saved preferences, so posts keep their guide, and a user who turns the
 * guide on from the Options menu still sees it.
 */
function hideWelcomeGuides() {
	// The preferences store types don't include its actions.
	const { setDefaults } = dispatch( preferencesStore ) as unknown as {
		setDefaults: (
			scope: string,
			defaults: Record< string, unknown >
		) => void;
	};
	setDefaults( 'core/edit-post', {
		welcomeGuide: false,
		welcomeGuideTemplate: false,
	} );
}

/**
 * Runs `initBlocks()` once the post editor has registered the core blocks.
 * `initBlocks()` changes registered blocks, so it can't run earlier; running it
 * later would change blocks the editor has already rendered. The welcome guide
 * defaults are set at the same time, because `wp.editPost.initializeEditor()`
 * sets its own.
 */
function setUpAfterEditorLoads() {
	domReady( () => {
		// Set by core's edit-form-blocks.php. It resolves after wp.editPost.initializeEditor()
		// registers the core blocks and before React renders the editor.
		const editorLoaded = window._wpLoadBlockEditor;
		if ( ! editorLoaded ) {
			initBlocks();
			return;
		}
		void editorLoaded.then( () => {
			initBlocks();
			hideWelcomeGuides();
		} );
	} );
}

/**
 * Starts loading the templates list that `load_editor_plugin_assets()` preloads.
 * The post editor shows the default template for posts until the list loads,
 * and from WordPress 7.2 it drops preloaded data it hasn't asked for once it
 * has loaded its own, so the request has to start before that.
 */
function loadTemplatesList() {
	void resolveSelect( coreStore ).getEntityRecords(
		'postType',
		'wp_template',
		{
			per_page: -1,
		}
	);
}

/**
 * Registers the email editor as a plugin of the standard post editor.
 *
 * Experimental: the API may change, and the plugin covers only a part of the
 * standalone editor. It expects the same `window.WooCommerceEmailEditor` data
 * as `initializeEditor()`, and must load only on email editor screens.
 */
export function experimentalRegisterEmailEditorPlugin() {
	if ( getPlugin( EDITOR_PLUGIN_NAME ) ) {
		return;
	}

	disableCollab();
	initEventCollector();
	initStoreTracking();
	initDomTracking();
	createStore();
	initContentValidationMiddleware();
	initEntityActions();
	initTextHooks();
	initializeLayout();
	setUpAfterEditorLoads();

	const { current_post_id, current_post_type } =
		window.WooCommerceEmailEditor;
	if ( current_post_type !== 'wp_template' ) {
		loadTemplatesList();
	}
	void dispatch( storeName ).setEditorConfig( getEditorConfigFromWindow() );
	void dispatch( storeName ).setEmailPost(
		current_post_id,
		current_post_type
	);

	registerPlugin( EDITOR_PLUGIN_NAME, { render: EmailEditorPlugin } );
}

/**
 * Starts the standard post editor with the email editor plugin in the element
 * with the given ID. The post editor screen can't open templates, because their
 * IDs are strings, so an integration renders its own page for them and calls this.
 *
 * Experimental, like experimentalRegisterEmailEditorPlugin(). The page must load
 * the `wp-edit-post` script, and window.WooCommerceEmailEditor must include
 * `post_editor_settings`.
 *
 * @param htmlId - The ID of the HTML element to start the editor in.
 */
export function experimentalInitializeEmailEditorPlugin( htmlId: string ) {
	const { current_post_type, current_post_id, post_editor_settings } =
		window.WooCommerceEmailEditor;

	// The same promise core's post editor screen sets. The plugin waits for it
	// before it changes the registered blocks, so set it before registering.
	window._wpLoadBlockEditor = new Promise( ( resolve ) => {
		domReady( () => {
			resolve(
				window.wp.editPost.initializeEditor(
					htmlId,
					current_post_type,
					current_post_id,
					post_editor_settings,
					{}
				)
			);
		} );
	} );

	experimentalRegisterEmailEditorPlugin();
}
