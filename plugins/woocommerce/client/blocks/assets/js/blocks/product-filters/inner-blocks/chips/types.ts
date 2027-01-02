/**
 * External dependencies
 */
import { BlockEditProps } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import type { SelectableItemsBlockContext } from '@woocommerce/types';
import type { VisualAttributeTerm } from '../../../../base/utils/visual-attribute-terms';

export type BlockAttributes = {
	className: string;
	textColor?: string;
	backgroundColor?: string;
	borderColor?: string;
	style?: {
		color?: {
			text?: string;
			background?: string;
		};
		border?: {
			color?: string;
		};
		elements?: {
			button?: {
				color?: {
					text?: string;
					background?: string;
				};
			};
		};
		typography?: {
			fontStyle?: string;
			fontWeight?: string;
			lineHeight?: string | number;
		};
	};
};

export type EditProps = BlockEditProps< BlockAttributes > & {
	style: Record< string, string >;
	context: SelectableItemsBlockContext< {
		count?: number;
		visual?: VisualAttributeTerm;
	} >;
};
