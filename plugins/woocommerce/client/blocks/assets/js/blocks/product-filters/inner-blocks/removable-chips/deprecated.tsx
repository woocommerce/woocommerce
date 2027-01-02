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
	};
	chipText?: string;
	customChipText?: string;
	chipBackground?: string;
	customChipBackground?: string;
	chipBorder?: string;
	customChipBorder?: string;
};

const { color, __experimentalBorder: border, ...supports } = metadata.supports;

/**
 * Removable chips used to have their own text, background and border colors.
 * They move to the core text, background and border colors.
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
	},
	supports,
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
		const vars: Record< string, string > = {
			'--wc-product-filter-removable-chips-text': text,
			'--wc-product-filter-removable-chips-background': background,
			'--wc-product-filter-removable-chips-border': chipBorder,
		};

		return (
			<div
				{ ...useBlockProps.save( {
					className: clsx(
						'wc-block-product-filter-removable-chips',
						attributes.className,
						{
							'has-chip-text-color': text,
							'has-chip-background-color': background,
							'has-chip-border-color': chipBorder,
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

		return {
			...attributes,
			...( chipText && { textColor: chipText } ),
			...( chipBackground && { backgroundColor: chipBackground } ),
			...( chipBorder && { borderColor: chipBorder } ),
			...( ( style.color || style.border ) && { style } ),
		};
	},
};

export default [ v1 ];
