/**
 * External dependencies
 */
import { useCallback, useEffect } from '@wordpress/element';
import { useSelect, subscribe, dispatch } from '@wordpress/data';
import { store as coreDataStore } from '@wordpress/core-data';
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	EmailContentValidationRule,
	storeName as emailEditorStore,
} from '../store';
import { useShallowEqual } from './use-shallow-equal';
import { useValidationNotices } from './use-validation-notices';

// Shared reference to an empty array for cases where it is important to avoid
// returning a new array reference on every invocation
const EMPTY_ARRAY = [];

export type ContentValidationData = {
	validateContent: () => boolean;
};

export const validateEmailContent = (
	content: string,
	templateContent: string,
	{
		addValidationNotice,
		hasValidationNotice,
		removeValidationNotice,
	}: {
		addValidationNotice: (
			id: string,
			message: string,
			actions: unknown[]
		) => void;
		hasValidationNotice: ( id?: string ) => boolean;
		removeValidationNotice: ( id: string ) => void;
	}
): boolean => {
	const rules: EmailContentValidationRule[] = applyFilters(
		'woocommerce_email_editor_content_validation_rules',
		EMPTY_ARRAY
	) as EmailContentValidationRule[];

	let isValid = true;
	rules.forEach( ( { id, testContent, message, actions } ) => {
		// Check both content and template content for the rule.
		if ( testContent( content + templateContent ) ) {
			addValidationNotice( id, message, actions );
			isValid = false;
		} else if ( hasValidationNotice( id ) ) {
			removeValidationNotice( id );
		}
	} );
	return isValid;
};

/**
 * @param noticesContext The notices context for the validation errors. See useValidationNotices().
 */
export const useContentValidation = (
	noticesContext?: string
): ContentValidationData => {
	const { addValidationNotice, hasValidationNotice, removeValidationNotice } =
		useValidationNotices( noticesContext );

	const { editedContent, editedTemplateContent } = useSelect(
		( mapSelect ) => ( {
			editedContent:
				mapSelect( emailEditorStore ).getEditedEmailContent(),
			editedTemplateContent:
				mapSelect( emailEditorStore ).getCurrentTemplateContent(),
		} )
	);

	const content = useShallowEqual( editedContent );
	const templateContent = useShallowEqual( editedTemplateContent );

	const validateContent = useCallback( (): boolean => {
		return validateEmailContent( content, templateContent, {
			addValidationNotice,
			hasValidationNotice,
			removeValidationNotice,
		} );
	}, [
		content,
		templateContent,
		addValidationNotice,
		removeValidationNotice,
		hasValidationNotice,
	] );

	// Register the validation function with the store
	useEffect( () => {
		void dispatch( emailEditorStore ).setContentValidation( {
			validateContent,
		} );

		return () => {
			void dispatch( emailEditorStore ).setContentValidation( undefined );
		};
	}, [ validateContent ] );

	// Subscribe to updates so notices can be dismissed once resolved.
	useEffect( () => {
		const unsubscribe = subscribe( () => {
			if ( ! hasValidationNotice() ) {
				return;
			}
			validateContent();
		}, coreDataStore );

		return () => unsubscribe();
	}, [ hasValidationNotice, validateContent ] );

	return {
		validateContent,
	};
};
