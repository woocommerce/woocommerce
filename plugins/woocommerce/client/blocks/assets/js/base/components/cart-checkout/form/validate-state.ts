/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';
import { KeyedFormFields, ShippingAddress } from '@woocommerce/settings';
import { validationStore } from '@woocommerce/block-data';
import { __, sprintf } from '@wordpress/i18n';
import isShallowEqual from '@wordpress/is-shallow-equal';

export const validateState = (
	addressType: string,
	values: ShippingAddress,
	previousValues: ShippingAddress | undefined,
	stateField: KeyedFormFields[ number ]
) => {
	const validationErrorId = `${ addressType }_state`;
	const hasValidationError =
		select( validationStore ).getValidationError( validationErrorId );
	const isRequired = stateField.required;

	const addressChanged =
		previousValues !== undefined &&
		! isShallowEqual( previousValues, values );

	if ( hasValidationError ) {
		if ( ! isRequired || values.state ) {
			// Validation error has been set, but it's no longer required, or the state was provided, clear the error.
			void dispatch( validationStore ).clearValidationError(
				validationErrorId
			);
		} else if ( previousValues !== undefined && ! addressChanged ) {
			// Validation error has been set, there has not been an address change so show the error.
			void dispatch( validationStore ).showValidationError(
				validationErrorId
			);
		}
	} else if (
		! hasValidationError &&
		isRequired &&
		! values.state &&
		values.country
	) {
		// No validation has been set yet, if it's required, there is a country set and no state, set the error.
		void dispatch( validationStore ).setValidationErrors( {
			[ validationErrorId ]: {
				message: sprintf(
					/* translators: %s will be the state field label in lowercase e.g. "state" */
					__( 'Please select a %s', 'woocommerce' ),
					stateField.label.toLowerCase()
				),
				hidden: true,
			},
		} );
	}
};
