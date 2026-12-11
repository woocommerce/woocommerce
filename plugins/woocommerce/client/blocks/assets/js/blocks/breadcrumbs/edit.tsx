/**
 * External dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { Disabled } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export type Attributes = {
	className?: string;
	fontSize?: string;
};

const Edit = () => {
	const blockProps = useBlockProps( {
		className: 'woocommerce wc-block-breadcrumbs',
	} );

	return (
		<div { ...blockProps }>
			<Disabled>
				<a href="/">{ __( 'Breadcrumbs', 'woocommerce' ) }</a>
				{ /* eslint-disable-next-line @wordpress/i18n-no-flanking-whitespace */ }
				{ __( ' / Navigation / Path', 'woocommerce' ) }
			</Disabled>
		</div>
	);
};

export default Edit;
