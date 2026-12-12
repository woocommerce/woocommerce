/**
 * External dependencies
 */
import {
	AlignmentToolbar,
	BlockControls,
	useBlockProps,
} from '@wordpress/block-editor';
import type { BlockEditProps } from '@wordpress/blocks';
import { ProductQueryContext as Context } from '@woocommerce/blocks/product-query/types';
import { useProduct } from '@woocommerce/entities';

/**
 * Internal dependencies
 */
import Block from './block';
import { BlockAttributes } from './types';
import './editor.scss';

const Edit = (
	props: BlockEditProps< BlockAttributes > & { context: Context }
): JSX.Element => {
	const { attributes, setAttributes, context } = props;
	const blockProps = useBlockProps( {
		className: 'wp-block-woocommerce-product-rating',
	} );
	const isDescendentOfQueryLoop = Number.isFinite( context.queryId );

	const { product } = useProduct( context.postId );

	return (
		<>
			<BlockControls>
				<AlignmentToolbar
					value={ attributes.textAlign }
					onChange={ ( newAlign ) => {
						setAttributes( { textAlign: newAlign || '' } );
					} }
				/>
			</BlockControls>
			<div { ...blockProps }>
				{ /* blockProps already holds the block's styles, so Block doesn't get them. */ }
				<Block
					isAdmin={ true }
					productId={ attributes.productId }
					postId={ context.postId }
					textAlign={ attributes.textAlign }
					shouldDisplayMockedReviewsWhenProductHasNoReviews={ true }
					isDescendentOfQueryLoop={ isDescendentOfQueryLoop }
					product={ product }
				/>
			</div>
		</>
	);
};

export default Edit;
