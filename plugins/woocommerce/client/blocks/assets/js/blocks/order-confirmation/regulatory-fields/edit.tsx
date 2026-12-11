/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { __ } from '@wordpress/i18n';

const Edit = (): JSX.Element => {
	const blockProps = useBlockProps( {
		className: 'wc-block-order-confirmation-regulatory-fields',
	} );

	return (
		<div { ...blockProps }>
			<h2 className="wp-block-heading">
				{ __( 'Identification details', 'woocommerce' ) }
			</h2>
			<dl className="wc-block-components-additional-fields-list">
				<dt>{ __( 'CPF/CNPJ', 'woocommerce' ) }</dt>
				<dd>529.982.247-25</dd>
			</dl>
		</div>
	);
};

export default Edit;
