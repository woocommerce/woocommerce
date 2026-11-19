/**
 * External dependencies
 */
import { noticeContexts } from '@woocommerce/base-context';
import {
	StoreNoticesContainer,
	ValidatedTextInput,
} from '@woocommerce/blocks-components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { checkoutStore } from '@woocommerce/block-data';
import { removeNoticesWithContext } from '@woocommerce/base-utils';

/**
 * Internal dependencies
 */
import { useRegulatoryFields } from './use-regulatory-fields';

const Block = (): JSX.Element => {
	const fields = useRegulatoryFields();
	const values = useSelect(
		( select ) => select( checkoutStore ).getRegulatoryFields(),
		[]
	);
	const { __internalSetRegulatoryFields } = useDispatch( checkoutStore );

	// A rejection notice refers to a value the shopper has since edited, or to a section that is going away.
	useEffect(
		() => () =>
			removeNoticesWithContext( noticeContexts.REGULATORY_FIELDS ),
		[]
	);

	return (
		<>
			<StoreNoticesContainer
				context={ noticeContexts.REGULATORY_FIELDS }
			/>
			{ fields.map( ( field ) => (
				<ValidatedTextInput
					key={ field.id }
					id={ `regulatory-${ field.id }` }
					errorId={ `regulatory_${ field.id }` }
					type="text"
					label={ field.label }
					required={ field.required }
					value={ values[ field.id ] || '' }
					onChange={ ( value ) => {
						removeNoticesWithContext(
							noticeContexts.REGULATORY_FIELDS
						);
						__internalSetRegulatoryFields( {
							[ field.id ]: value,
						} );
					} }
				/>
			) ) }
		</>
	);
};

export default Block;
