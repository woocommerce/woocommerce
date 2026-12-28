/**
 * Internal dependencies
 */
import { getColorCSSVar } from '../../utils/colors';
import { BlockAttributes } from './types';

// Element colors are saved as `var:preset|color|slug` for theme colors.
function getPresetCSSVar( value = '' ) {
	const slug = value.match( /^var:preset\|color\|(.+)$/ )?.[ 1 ];
	return getColorCSSVar( slug, value );
}

/**
 * The core colors skip serialization, so they style each chip through these
 * variables instead of the wrapper. The Button colors style selected and
 * hovered chips; without them, those chips swap text and background.
 */
export function getColorVars( attributes: BlockAttributes ) {
	const { textColor, backgroundColor, borderColor, style } = attributes;

	const button = style?.elements?.button?.color;
	const vars: Record< string, string > = {
		'--wc-product-filter-chips-text': getColorCSSVar(
			textColor,
			style?.color?.text
		),
		'--wc-product-filter-chips-background': getColorCSSVar(
			backgroundColor,
			style?.color?.background
		),
		'--wc-product-filter-chips-border': getColorCSSVar(
			borderColor,
			style?.border?.color
		),
		'--wc-product-filter-chips-selected-text': getPresetCSSVar(
			button?.text
		),
		'--wc-product-filter-chips-selected-background': getPresetCSSVar(
			button?.background
		),
		// Old saved markup draws the selected border in the text color, so only new markup sets it.
		'--wc-product-filter-chips-selected-border': getPresetCSSVar(
			button?.background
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
		'has-selected-chip-border-color':
			style?.elements?.button?.color?.background,
	};
}

/**
 * Remove every border color, including per-side ones, so the chips get their
 * border color only from the CSS variable, which selected and hovered chips
 * change.
 */
export function withoutBorderColor( attributes: BlockAttributes ) {
	const border = Object.fromEntries(
		Object.entries(
			( attributes.style?.border ?? {} ) as Record< string, unknown >
		)
			.filter( ( [ key ] ) => key !== 'color' )
			.map( ( [ key, value ] ) => [
				key,
				value && typeof value === 'object'
					? { ...value, color: undefined }
					: value,
			] )
	);
	return {
		...attributes,
		borderColor: undefined,
		style: { ...attributes.style, border },
	};
}
