/**
 * External dependencies
 */
import { BlockEditProps } from '@wordpress/blocks';
import type { RemovableItemsBlockContext } from '@woocommerce/types';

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
	};
	layout: {
		orientation: string;
	};
};

export type EditProps = BlockEditProps< BlockAttributes > & {
	style: Record< string, string >;
	context: RemovableItemsBlockContext;
	name: string;
};
