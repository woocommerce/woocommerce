/**
 * Internal dependencies
 */
import { getColorCSSVar } from '../../utils/colors';
import { BlockAttributes } from './types';

/**
 * The core colors skip serialization, so they style each chip through these
 * variables instead of the wrapper.
 */
export function getColorVars( attributes: BlockAttributes ) {
	const { textColor, backgroundColor, borderColor, style } = attributes;

	const vars: Record< string, string > = {
		'--wc-product-filter-removable-chips-text': getColorCSSVar(
			textColor,
			style?.color?.text
		),
		'--wc-product-filter-removable-chips-background': getColorCSSVar(
			backgroundColor,
			style?.color?.background
		),
		'--wc-product-filter-removable-chips-border': getColorCSSVar(
			borderColor,
			style?.border?.color
		),
	};

	return Object.fromEntries(
		Object.entries( vars ).filter( ( [ , value ] ) => value )
	);
}

export function getColorClasses( attributes: BlockAttributes ) {
	const { textColor, backgroundColor, borderColor, style } = attributes;

	return {
		'has-chip-text-color': textColor || style?.color?.text,
		'has-chip-background-color':
			backgroundColor || style?.color?.background,
		'has-chip-border-color': borderColor || style?.border?.color,
	};
}
