/**
 * External dependencies
 */
import {
	store as coreStore,
	useEntityProp,
	type User,
} from '@wordpress/core-data';
import { dispatch, useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { Equal, Expect } from './assertions';

type TemplateData = { sender_settings: { from_name: string } };

export function useCoreDataTypes() {
	// SiteHub gets the site title without supplying a record ID.
	const siteTitle = useSelect(
		( select ) => select( coreStore ).getSite()?.title,
		[]
	);

	// useUserPreferences awaits the saved user from the dispatched action.
	const savedUser = useDispatch( coreStore ).saveUser( { id: 1 } );

	// TemplateSenderPanel updates the sender settings on its template entity.
	const [ templateData, setTemplateData, rawTemplateData ] = useEntityProp<
		TemplateData | undefined
	>( 'postType', 'wp_template', 'woocommerce_data' );
	setTemplateData( { sender_settings: { from_name: 'Store' } } );

	// @ts-expect-error The sender name must be a string.
	setTemplateData( { sender_settings: { from_name: 42 } } );

	return { siteTitle, savedUser, templateData, rawTemplateData };
}

export const deletedUser = dispatch( 'core' ).deleteUser( 1 );

type CoreDataTypes = ReturnType< typeof useCoreDataTypes >;

export type CoreDataTypeTests = [
	Expect< Equal< CoreDataTypes[ 'siteTitle' ], string | undefined > >,
	Expect<
		Equal<
			CoreDataTypes[ 'savedUser' ],
			Promise< User< 'edit' > | undefined >
		>
	>,
	Expect<
		Equal<
			typeof deletedUser,
			Promise< User< 'edit' > | false | undefined >
		>
	>,
	Expect<
		Equal< CoreDataTypes[ 'templateData' ], TemplateData | undefined >
	>,
	Expect<
		Equal< CoreDataTypes[ 'rawTemplateData' ], TemplateData | undefined >
	>,
];
