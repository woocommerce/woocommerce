/**
 * Initialize hacks for the email editor.
 *
 * This module contains temporary workarounds and fixes for compatibility issues
 * with WordPress/Gutenberg features. These should be reviewed and potentially
 * removed when better long-term solutions are available.
 */

/**
 * Internal dependencies
 */
import { modifyTemplateActions } from './modify-template-actions';
import { modifyMoveToTrashAction } from './move-to-trash';
import { registerEntityAction, unregisterEntityAction } from '../private-apis';

/**
 * Initialize all hacks.
 */
export function initHacks() {
	// WordPress 7.2 removed these private actions and registers entity actions on the server.
	if (
		typeof registerEntityAction !== 'function' ||
		typeof unregisterEntityAction !== 'function'
	) {
		return;
	}
	modifyMoveToTrashAction();
	modifyTemplateActions();
}
