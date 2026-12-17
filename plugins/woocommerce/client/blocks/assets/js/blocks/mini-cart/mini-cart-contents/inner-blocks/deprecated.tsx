/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import type { BlockConfiguration } from '@wordpress/blocks';

/**
 * Checks for color classes that older versions saved on the placeholder.
 *
 * Without this, Gutenberg moves those classes into `className` and treats the block as valid, so the
 * deprecation never runs and the classes end up on the wrapper.
 */
export const hasLegacySupportClasses = (
	attributes: Record< string, unknown >,
	originalContent = ''
): boolean => {
	const savedClasses =
		/^\s*<div[^>]*\bclass="([^"]*)"/.exec( originalContent )?.[ 1 ] ?? '';
	const customClasses =
		typeof attributes.className === 'string'
			? attributes.className.split( /\s+/ )
			: [];

	return savedClasses
		.split( /\s+/ )
		.some(
			( name ) =>
				name.startsWith( 'has-' ) && ! customClasses.includes( name )
		);
};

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
		isEligible: (
			blockAttributes: Record< string, unknown >,
			_innerBlocks: unknown,
			{ block }: { block?: { originalContent?: string } } = {}
		) => hasLegacySupportClasses( blockAttributes, block?.originalContent ),
		save: () => <div { ...useBlockProps.save() }></div>,
		apiVersion: 3,
	},
];

export default getButtonDeprecated;
