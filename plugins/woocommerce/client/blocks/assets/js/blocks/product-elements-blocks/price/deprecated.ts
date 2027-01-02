/**
 * External dependencies
 */
import type { BlockAttributes } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import save from '../save';

const { attributes: blockAttributes, supports } = metadata;
const textAlignAttribute = { textAlign: { type: 'string', default: '' } };

// Moves the block's own `textAlign` to core's text align, as core blocks do.
const migrateTextAlign = ( { textAlign, ...attributes }: BlockAttributes ) => {
	if ( ! textAlign ) {
		return attributes;
	}
	return {
		...attributes,
		style: {
			...attributes.style,
			typography: { ...attributes.style?.typography, textAlign },
		},
	};
};

// The block had its own `textAlign` attribute before it used core's text align.
const v2 = {
	attributes: { ...blockAttributes, ...textAlignAttribute },
	// Without supports, the editor drops style attributes such as fontSize when it migrates the block.
	supports,
	save: () => null,
	isEligible: ( { textAlign }: BlockAttributes ) => !! textAlign,
	migrate: migrateTextAlign,
	apiVersion: 3,
};

// In https://github.com/woocommerce/woocommerce/pull/66287, the `isDescendentOf*` attributes were removed from editor-load updates and block attributes.
const v1 = {
	attributes: {
		...blockAttributes,
		...textAlignAttribute,
		isDescendentOfQueryLoop: { type: 'boolean', default: false },
		isDescendentOfSingleProductTemplate: {
			type: 'boolean',
			default: false,
		},
		isDescendentOfSingleProductBlock: {
			type: 'boolean',
			default: false,
		},
	},
	save,
	migrate: migrateTextAlign,
	apiVersion: 3,
};

const deprecated = [ v2, v1 ];

export default deprecated;
