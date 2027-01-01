/**
 * External dependencies
 */
import { useState } from '@wordpress/element';
import { exitingProps, usePresence } from '@woocommerce/base-hooks';
import { getSettingWithCoercion } from '@woocommerce/settings';
import { ServerAddressAutocompleteProvider } from '@woocommerce/type-defs/address-autocomplete';
import { ValidatedTextInput } from '@woocommerce/blocks-components';

/**
 * Internal dependencies
 */
import AddressLine2Field from './address-line-2-field';
import { AddressLineFieldsProps } from './types';
import { createFieldProps } from './utils';
import { AddressAutocomplete } from '../address-autocomplete/address-autocomplete';

const AddressLineFields = ( {
	formId,
	houseNumberHint,
	address1,
	address2,
	addressType,
	onChange,
}: AddressLineFieldsProps ): JSX.Element => {
	const address1FieldProps = createFieldProps(
		address1.field,
		formId,
		addressType
	);
	const address2FieldProps = createFieldProps(
		address2.field,
		formId,
		addressType
	);

	const [ blurredAddress, setBlurredAddress ] = useState( '' );
	const hintId = address1FieldProps.id + '-house-number-hint';
	const hint = usePresence(
		houseNumberHint &&
			blurredAddress === address1.value &&
			blurredAddress.trim() &&
			! /\d/.test( blurredAddress )
			? houseNumberHint
			: null,
		{ collapse: true }
	);

	const serverProviders = getSettingWithCoercion<
		ServerAddressAutocompleteProvider[]
	>(
		'addressAutocompleteProviders',
		[],
		( type: unknown ): type is ServerAddressAutocompleteProvider[] => {
			if ( ! Array.isArray( type ) ) {
				return false;
			}

			return type.every( ( item ) => {
				return (
					typeof item.name === 'string' &&
					typeof item.id === 'string' &&
					typeof item.branding_html === 'string'
				);
			} );
		}
	);

	// Address autocomplete keys its providers by billing/shipping, so it only
	// applies to an address form.
	const isAddressForm =
		addressType === 'billing' || addressType === 'shipping';
	const useAutocomplete = serverProviders.length > 0 && isAddressForm;
	const Address1Component = useAutocomplete
		? AddressAutocomplete
		: ValidatedTextInput;

	return (
		<>
			{ address1 && (
				<Address1Component
					{ ...address1FieldProps }
					type={ address1.field.type }
					{ ...( useAutocomplete ? { addressType } : {} ) }
					className={ `wc-block-components-address-form__address_1` }
					value={ address1.value }
					onBlurCapture={ ( event ) =>
						setBlurredAddress(
							houseNumberHint ? event.currentTarget.value : ''
						)
					}
					ariaDescribedBy={
						hint.value && ! hint.isExiting ? hintId : ''
					}
					feedback={
						hint.value ? (
							<div
								ref={ hint.ref }
								className="wc-block-components-address-form__house-number-hint"
								{ ...exitingProps( hint.isExiting ) }
							>
								<small id={ hintId } role="status">
									{ hint.value }
								</small>
							</div>
						) : null
					}
					onChange={ ( newValue: string ) =>
						onChange( 'address_1', newValue )
					}
				/>
			) }
			{ address2.field && ! address2.field.hidden && (
				<AddressLine2Field
					field={ address2.field }
					props={ address2FieldProps }
					onChange={ ( newValue: string ) =>
						onChange( 'address_2', newValue )
					}
					value={ address2.value }
				/>
			) }
		</>
	);
};

export default AddressLineFields;
