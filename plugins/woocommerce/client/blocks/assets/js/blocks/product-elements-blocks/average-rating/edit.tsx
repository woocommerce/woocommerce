/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import Block from './block';

const Edit = (): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wp-block-woocommerce-product-average-rating',
	} );

	return (
		<div { ...blockProps }>
			<Block />
		</div>
	);
};

export default Edit;
