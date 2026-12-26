/**
 * External dependencies
 */
import { registerBlockType, type BlockAttributes } from '@wordpress/blocks';
import { Icon, starHalf } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import edit from './edit';

registerBlockType( metadata, {
	apiVersion: 3,
	icon: {
		src: (
			<Icon
				icon={ starHalf }
				className="wc-block-editor-components-block-icon"
			/>
		),
	},
	edit,
	deprecated: [
		// The block had its own `textAlign` attribute before it used core's text align.
		{
			attributes: { textAlign: { type: 'string' } },
			// Without supports, the editor drops style attributes such as fontSize when it migrates the block.
			supports: metadata.supports,
			save: () => null,
			isEligible: ( { textAlign }: BlockAttributes ) => !! textAlign,
			// Move the value to core's text align, as core blocks do.
			migrate: ( { textAlign, ...attributes }: BlockAttributes ) => ( {
				...attributes,
				style: {
					...attributes.style,
					typography: { ...attributes.style?.typography, textAlign },
				},
			} ),
		},
	],
} );
