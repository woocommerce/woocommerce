/**
 * External dependencies
 */
import { BlockEditProps } from '@wordpress/blocks';

export type BlockAttributes = {
	priceRanges?: number[] | undefined;
	showCounts?: boolean | undefined;
};

export type EditProps = BlockEditProps< BlockAttributes >;
