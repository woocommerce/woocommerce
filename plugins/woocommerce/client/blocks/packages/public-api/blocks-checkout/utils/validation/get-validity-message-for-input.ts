/**
 * External dependencies
 */
import { __, sprintf, getLocaleData } from '@wordpress/i18n';

/**
 * Lowercases a label word by word. A word of two or more characters written
 * entirely in uppercase is treated as an acronym and left as it is. Words are
 * separated by any whitespace, including non-breaking spaces, and the
 * separators are kept as they are.
 *
 * @param label The label to lowercase.
 * @return The lowercased label, or undefined when there is no label.
 */
const lowercaseExceptUppercaseWords = ( label: string | undefined ) =>
	label
		?.split( /(\s+)/ )
		.map( ( word ) => {
			const isUppercaseWord =
				word.length > 1 &&
				word === word.toLocaleUpperCase() &&
				word !== word.toLocaleLowerCase();

			return isUppercaseWord ? word : word.toLocaleLowerCase();
		} )
		.join( '' );

/**
 * Get the field label with the correct casing. Certain locales (e.g. German)
 * require the field label to be in the original casing, while others (e.g. English)
 * require it to be in lowercase. Words written entirely in uppercase, such as
 * "CEP" or the "ZIP" in "ZIP Code", keep their casing in every locale.
 *
 * @param label The label to get the casing for.
 * @return The field label with the correct casing.
 */
export const getFieldLabel = ( label: string | undefined ) => {
	const localeData = getLocaleData();
	const isDachLocale = [ 'de', 'de_AT', 'de_CH' ].includes(
		localeData?.[ '' ]?.lang ?? 'en'
	);

	const fieldLabel = isDachLocale
		? label
		: lowercaseExceptUppercaseWords( label ) ||
			__( 'field', 'woocommerce' );

	return fieldLabel;
};

const defaultValidityMessage =
	( label: string | undefined, inputElement: HTMLInputElement ) =>
	( validity: ValidityState ): string | undefined => {
		const fieldLabel = getFieldLabel( label );
		let message = sprintf(
			/* translators: %s: field label, e.g. "city" or "CEP". The label can be any noun, so use a sentence that does not need to agree with its gender or number, e.g. "Please enter a valid value for %s". */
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
