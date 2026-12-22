/**
 * External dependencies
 */
import { getBlockTypes, Block } from '@wordpress/blocks';

/**
 * Returns an array of block names that support the 'email' feature.
 */
export function getAllowedBlockNames(): string[] {
	try {
		return getBlockTypes()
			.filter( ( block ) => {
				return block.supports?.email === true;
			} )
			.map( ( block ) => block.name );
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'Failed to get allowed block names:', error );
		return [];
	}
}
