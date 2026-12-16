/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import type { BlockConfiguration } from '@wordpress/blocks';

/**
 * Preserve the shared placeholder markup from before styles moved to the inner link.
 */
const getButtonDeprecated = (
	attributes: BlockConfiguration[ 'attributes' ]
) => [
	{
		attributes,
		supports: {
			color: { text: true, background: true, gradients: true },
			typography: {
				fontSize: true,
				lineHeight: true,
				textAlign: true,
				__experimentalFontFamily: true,
				__experimentalFontWeight: true,
				__experimentalFontStyle: true,
				__experimentalTextTransform: true,
				__experimentalTextDecoration: true,
				__experimentalLetterSpacing: true,
			},
			__experimentalBorder: {
				color: true,
				radius: true,
				style: true,
				width: true,
			},
			spacing: { padding: true },
		},
		save: () => <div { ...useBlockProps.save() }></div>,
		apiVersion: 3,
	},
];

export default getButtonDeprecated;
