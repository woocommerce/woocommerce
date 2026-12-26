/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import clsx from 'clsx';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import { getColorCSSVar } from '../../utils/colors';

type V1Attributes = {
	className?: string;
	style?: {
		color?: Record< string, string >;
		border?: Record< string, unknown >;
		elements?: Record< string, unknown >;
	};
	chipText?: string;
	customChipText?: string;
	chipBackground?: string;
	customChipBackground?: string;
	chipBorder?: string;
	customChipBorder?: string;
	selectedChipText?: string;
	customSelectedChipText?: string;
	selectedChipBackground?: string;
	customSelectedChipBackground?: string;
	selectedChipBorder?: string;
	customSelectedChipBorder?: string;
};

const { color, ...supports } = metadata.supports;
const { color: borderColor, ...border } =
	metadata.supports.__experimentalBorder;

/**
 * Chips used to have six colors of their own: text, background and border, for
 * normal and selected chips. The normal colors move to the core text,
 * background and border colors. The selected text and background move to the
 * core Button colors, and so does a selected border when no background was set.
 */
const v1 = {
	apiVersion: metadata.apiVersion,
	attributes: {
		chipText: { type: 'string' },
		customChipText: { type: 'string' },
		chipBackground: { type: 'string' },
		customChipBackground: { type: 'string' },
		chipBorder: { type: 'string' },
		customChipBorder: { type: 'string' },
		selectedChipText: { type: 'string' },
		customSelectedChipText: { type: 'string' },
		selectedChipBackground: { type: 'string' },
		customSelectedChipBackground: { type: 'string' },
		selectedChipBorder: { type: 'string' },
		customSelectedChipBorder: { type: 'string' },
	},
	supports: { ...supports, __experimentalBorder: border },
	save( { attributes }: { attributes: V1Attributes } ) {
		const text = getColorCSSVar(
			attributes.chipText,
			attributes.customChipText
		);
		const background = getColorCSSVar(
			attributes.chipBackground,
			attributes.customChipBackground
		);
		const chipBorder = getColorCSSVar(
			attributes.chipBorder,
			attributes.customChipBorder
		);
		const selectedText = getColorCSSVar(
			attributes.selectedChipText,
			attributes.customSelectedChipText
		);
		const selectedBackground = getColorCSSVar(
			attributes.selectedChipBackground,
			attributes.customSelectedChipBackground
		);
		const selectedBorder = getColorCSSVar(
			attributes.selectedChipBorder,
			attributes.customSelectedChipBorder
		);
		const vars: Record< string, string > = {
			'--wc-product-filter-chips-text': text,
			'--wc-product-filter-chips-background': background,
			'--wc-product-filter-chips-border': chipBorder,
			'--wc-product-filter-chips-selected-text': selectedText,
			'--wc-product-filter-chips-selected-background': selectedBackground,
			'--wc-product-filter-chips-selected-border': selectedBorder,
		};

		return (
			<div
				{ ...useBlockProps.save( {
					className: clsx(
						'wc-block-product-filter-chips',
						attributes.className,
						{
							'has-chip-text-color': text,
							'has-chip-background-color': background,
							'has-chip-border-color': chipBorder,
							'has-selected-chip-text-color': selectedText,
							'has-selected-chip-background-color':
								selectedBackground,
							'has-selected-chip-border-color': selectedBorder,
						}
					),
					style: Object.fromEntries(
						Object.entries( vars ).filter(
							( [ , value ] ) => value
						)
					),
				} ) }
			/>
		);
	},
	migrate( {
		chipText,
		customChipText,
		chipBackground,
		customChipBackground,
		chipBorder,
		customChipBorder,
		selectedChipText,
		customSelectedChipText,
		selectedChipBackground,
		customSelectedChipBackground,
		selectedChipBorder,
		customSelectedChipBorder,
		...attributes
	}: V1Attributes & Record< string, unknown > ) {
		// The old color picker saved the hex value next to a theme color slug, so the slug wins.
		const style = { ...attributes.style };
		if ( ! chipText && customChipText ) {
			style.color = { ...style.color, text: customChipText };
		}
		if ( ! chipBackground && customChipBackground ) {
			style.color = { ...style.color, background: customChipBackground };
		}
		if ( ! chipBorder && customChipBorder ) {
			style.border = { ...style.border, color: customChipBorder };
		}
		const selectedText = selectedChipText
			? `var:preset|color|${ selectedChipText }`
			: customSelectedChipText;
		// Swatches only had a selected border color, so it becomes the Button background, which draws their ring.
		const selectedBackground =
			( selectedChipBackground &&
				`var:preset|color|${ selectedChipBackground }` ) ||
			customSelectedChipBackground ||
			( selectedChipBorder &&
				`var:preset|color|${ selectedChipBorder }` ) ||
			customSelectedChipBorder;
		if ( selectedText || selectedBackground ) {
			style.elements = {
				button: {
					color: {
						...( selectedText && { text: selectedText } ),
						...( selectedBackground && {
							background: selectedBackground,
						} ),
					},
				},
			};
		}

		return {
			...attributes,
			...( chipText && { textColor: chipText } ),
			...( chipBackground && { backgroundColor: chipBackground } ),
			...( chipBorder && { borderColor: chipBorder } ),
			...( ( style.color || style.border || style.elements ) && {
				style,
			} ),
		};
	},
};

export default [ v1 ];
