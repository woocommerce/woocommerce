/**
 * External dependencies
 */
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { registerEntityAction, unregisterEntityAction } from '../private-apis';
import { addActionForEmail } from '../config-tools/filters';
import getTrashEmailPostAction from '../components/header/trash-email-post';
import { storeName } from '../store';

const removeDefaultMoveToTrashActionAddCustom = ( postType: string ) => {
	// Remove the default move to trash action.
	unregisterEntityAction( 'postType', postType, 'move-to-trash' );

	// Add the custom trash email post action.
	registerEntityAction( 'postType', postType, getTrashEmailPostAction() );
};

function modifyMoveToTrashAction() {
	addActionForEmail(
		'core.registerPostTypeSchema',
		'woocommerce-email-editor/modify-move-to-trash-action',
		( postType ) => {
			// Other post types, such as attachments in the media editor, keep core's action.
			if ( postType !== select( storeName ).getEmailPostType() ) {
				return;
			}
			removeDefaultMoveToTrashActionAddCustom( postType );
		}
	);
}

export { modifyMoveToTrashAction };
