/**
 * External dependencies
 */
import {
	AlignmentToolbar,
	BlockControls,
	useBlockProps,
} from '@wordpress/block-editor';
import type { BlockAlignment } from '@wordpress/blocks';
import { isExperimentalWcRestApiV4Enabled } from '@woocommerce/block-settings';
import { useProduct } from '@woocommerce/entities';
import { useProductDataContext } from '@woocommerce/shared-context';

/**
 * Internal dependencies
 */
import Block from './block';
import { useIsDescendentOfSingleProductTemplate } from '../shared/use-is-descendent-of-single-product-template';

type UnsupportedAlignments = 'wide' | 'full';
type AllowedAlignments = Exclude< BlockAlignment, UnsupportedAlignments >;

interface BlockAttributes {
	textAlign?: AllowedAlignments;
}

interface Attributes {
	textAlign: 'left' | 'center' | 'right';
	productId: number;
}

interface Context {
	queryId: number;
	postId: number;
}

interface Props {
	attributes: Attributes;
	setAttributes: (
		attributes: Partial< BlockAttributes > & Record< string, unknown >
	) => void;
	context: Context;
}

const PriceEdit = ( {
	attributes,
	setAttributes,
	context,
}: Props ): JSX.Element => {
	const blockProps = useBlockProps();
	const blockAttrs = {
		...attributes,
		...context,
	};
	const isDescendentOfQueryLoop = Number.isFinite( context.queryId );

	const { isDescendentOfSingleProductTemplate: isInSingleProductTemplate } =
		useIsDescendentOfSingleProductTemplate();
	const { product: contextProduct } = useProductDataContext();
	// With no product to show, such as in a synced pattern, show the same sample price as the Single Product template.
	const isDescendentOfSingleProductTemplate =
		( ! context.postId &&
			! attributes.productId &&
			! contextProduct?.id ) ||
		( isInSingleProductTemplate && ! isDescendentOfQueryLoop );

	const isExperimentalWcRestApiEnabled = isExperimentalWcRestApiV4Enabled();

	const { product } = useProduct( context.postId );

	return (
		<>
			<BlockControls>
				<AlignmentToolbar
					value={ attributes.textAlign }
					onChange={ ( textAlign: AllowedAlignments ) => {
						setAttributes( { textAlign } );
					} }
				/>
			</BlockControls>
			<div { ...blockProps }>
				{
					// If experimental WC API is not available we must fallback to "old" way of fetching product data.
					// Once it's available everywhere we can remove this fallback.
					isExperimentalWcRestApiEnabled ? (
						<Block
							{ ...blockAttrs }
							isDescendentOfSingleProductTemplate={
								isDescendentOfSingleProductTemplate
							}
							isAdmin={ true }
							product={ product }
							isExperimentalWcRestApiV4Enabled={
								isExperimentalWcRestApiEnabled
							}
						/>
					) : (
						<Block
							{ ...blockAttrs }
							isDescendentOfSingleProductTemplate={
								isDescendentOfSingleProductTemplate
							}
							product={ undefined }
							isAdmin={ false }
							isExperimentalWcRestApiV4Enabled={ false }
						/>
					)
				}
			</div>
		</>
	);
};

export default PriceEdit;
