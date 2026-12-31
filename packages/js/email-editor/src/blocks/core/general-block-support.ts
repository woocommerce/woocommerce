/**
 * External dependencies
 */
import { getBlockTypes } from '@wordpress/blocks';
import domReady from '@wordpress/dom-ready';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { unregisterBlockStyleForEmail } from '../../config-tools/block-style';

// Block styles the email renderer supports: a list of style names, or `true` for all of them.
const BLOCK_STYLES_TO_PRESERVE: Record< string, string[] | true > = {
	'core/separator': [ 'default', 'wide', 'dots' ],
	'core/social-links': true,
};

/**
 * Remove block styles the email renderer doesn’t support (see BLOCK_STYLES_TO_PRESERVE)
 * We are removing these block styles because they might contain CSS not supported in the email editor renderer (or email clients).
 *
 * Block styles removed:
 * - Core block styles
 * - Block styles from plugins
 * - Block styles from themes
 * - Block styles from the user's custom styles
 */
function removeBlockStyles() {
	getBlockTypes().forEach( ( blockType ) => {
		const blockName = blockType.name;
		const preserved = BLOCK_STYLES_TO_PRESERVE[ blockName ];

		if ( preserved === true ) {
			return;
		}
		const blockStyles = select( 'core/blocks' ).getBlockStyles( blockName );
		if ( ! Array.isArray( blockStyles ) || blockStyles?.length === 0 ) {
			return;
		}

		blockStyles
			.filter(
				( blockStyle ) => ! preserved?.includes( blockStyle.name )
			)
			.forEach( ( blockStyle ) => {
				unregisterBlockStyleForEmail( blockName, blockStyle.name );
			} );
	} );
}

/**
 * Remove block styles for all blocks
 * See removeBlockStyles() for more details
 */
function removeBlockStylesFromAllBlocks() {
	domReady( removeBlockStyles );
}

export { removeBlockStylesFromAllBlocks };
