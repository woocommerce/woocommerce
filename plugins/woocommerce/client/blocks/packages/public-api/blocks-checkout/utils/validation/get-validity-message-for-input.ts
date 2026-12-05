/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Get the field label to insert into a message, such as a validation error or
 * a select placeholder. The label is returned as displayed on the form.
 *
 * @param label The label of the field.
 * @return The label, or a generic label when the field has none.
 */
export const getFieldLabel = ( label: string | undefined ) =>
	label || __( 'field', 'woocommerce' );

const defaultValidityMessage =
	( label: string | undefined, inputElement: HTMLInputElement ) =>
	( validity: ValidityState ): string | undefined => {
		const fieldLabel = getFieldLabel( label );
		let message = sprintf(
			/* translators: %s: field label as displayed on the form, e.g. "City" or "CEP". The label can be any noun, so use a sentence that does not need to agree with its gender or number, e.g. "Please enter a valid value for %s". */
			__( 'Please enter a valid %s', 'woocommerce' ),
			fieldLabel
		);

		if ( inputElement.type === 'checkbox' ) {
			message = __(
				'Please check this box if you want to proceed.',
				'woocommerce'
			);
		}

		if (
			validity.valueMissing ||
			validity.badInput ||
			validity.typeMismatch
		) {
			return message;
		}
	};

/**
 * Converts an input's validityState to a string to display on the frontend.
 *
 * This returns custom messages for invalid/required fields. Other error types use defaults from the browser (these
 * could be implemented in the future but are not currently used by the block checkout).
 */
export const getValidityMessageForInput = (
	label: string | undefined,
	inputElement: HTMLInputElement,
	customValidityMessage?: ( validity: ValidityState ) => string
): string => {
	// No errors, or custom error - return early.
	if ( inputElement.validity.valid || inputElement.validity.customError ) {
		return inputElement.validationMessage;
	}

	const validityMessageCallback =
		customValidityMessage || defaultValidityMessage( label, inputElement );

	return (
		validityMessageCallback( inputElement.validity ) ||
		inputElement.validationMessage
	);
};
