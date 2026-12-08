/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import domReady from '@wordpress/dom-ready';
import { getPlugin, registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { initBlocks } from '../blocks';
import { disableCollab } from '../disable-collab';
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
 * Runs `initBlocks()` once the post editor has registered the core blocks.
 * `initBlocks()` changes registered blocks, so it can't run earlier; running it
 * later would change blocks the editor has already rendered.
 */
function initBlocksAfterEditorLoads() {
	domReady( () => {
		// Set by core's edit-form-blocks.php. It resolves after wp.editPost.initializeEditor()
		// registers the core blocks and before React renders the editor.
		const editorLoaded = window._wpLoadBlockEditor;
		if ( ! editorLoaded ) {
			initBlocks();
			return;
		}
		void editorLoaded.then( () => initBlocks() );
	} );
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
	initTextHooks();
	initializeLayout();
	initBlocksAfterEditorLoads();

	const { current_post_id, current_post_type } =
		window.WooCommerceEmailEditor;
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
