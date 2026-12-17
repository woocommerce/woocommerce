/**
 * External dependencies
 */
import { useProductDataContext } from '@woocommerce/shared-context';
import { __ } from '@wordpress/i18n';
import { withProductDataContext } from '@woocommerce/shared-hocs';

export const Block = (): JSX.Element => {
	const { product } = useProductDataContext();

	return (
		<div className="wc-block-components-product-average-rating">
			{ Number( product.average_rating ) > 0
				? product.average_rating
				: __( 'No ratings', 'woocommerce' ) }
		</div>
	);
};

export default withProductDataContext( Block );
