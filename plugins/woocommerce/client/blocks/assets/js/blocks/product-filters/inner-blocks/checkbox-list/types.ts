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
};

export type EditProps = BlockEditProps< BlockAttributes > & {
	context: SelectableItemsBlockContext< {
		count?: number;
		visual?: VisualAttributeTerm;
		depth?: number;
	} >;
};
