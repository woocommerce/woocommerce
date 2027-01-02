/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { store as preferencesStore } from '@wordpress/preferences';
import type { ViewTable } from '@wordpress/dataviews';
import { isEqual } from 'lodash';

/**
 * Internal dependencies
 */
import { EMAIL_STATUSES } from './settings-email-listing-status';

const SCOPE = 'woocommerce/email-listing';
const COLUMNS = [ 'recipients', 'status', 'updates' ];
const PAGE_SIZES = [ 10, 20, 50, 100 ];

function getPreferences( view: ViewTable ) {
	return {
		fields: view.fields,
		perPage: view.perPage,
		density: view.layout?.density,
	};
}

function getInitialView(): ViewTable {
	const saved = select( preferencesStore ).get( SCOPE, 'view' ) as
		ReturnType< typeof getPreferences > | undefined;
	const params = new URLSearchParams( window.location.search );
	const page = Number( params.get( 'email_page' ) );
	const perPage =
		[ Number( params.get( 'email_per_page' ) ), saved?.perPage ].find(
			( size ) => size && PAGE_SIZES.includes( size )
		) ?? 20;
	const field = params.get( 'email_sort' );
	const direction = params.get( 'email_order' );
	const status = params
		.getAll( 'email_status' )
		.filter( ( value ) =>
			EMAIL_STATUSES.some( ( option ) => option.value === value )
		);
	const updates = params.get( 'email_updates' );
	const privateState = window.history.state?.emailListing;
	const filters: NonNullable< ViewTable[ 'filters' ] > = [];

	if ( status.length ) {
		filters.push( { field: 'status', operator: 'isAny', value: status } );
	}
	if ( updates === 'available' || updates === 'none' ) {
		filters.push( { field: 'updates', operator: 'is', value: updates } );
	}
	if (
		Array.isArray( privateState?.recipients ) &&
		privateState.recipients.length
	) {
		filters.push( {
			field: 'recipients',
			operator: 'isAny',
			value: privateState.recipients,
		} );
	}

	return {
		type: 'table',
		titleField: 'title',
		descriptionField: 'description',
		showTitle: true,
		fields: Array.isArray( saved?.fields )
			? saved.fields.filter( ( id ) => COLUMNS.includes( id ) )
			: COLUMNS,
		layout: { density: saved?.density },
		perPage,
		page: Number.isSafeInteger( page ) && page > 0 ? page : 1,
		sort:
			field &&
			[ 'title', 'status', 'recipients' ].includes( field ) &&
			( direction === 'asc' || direction === 'desc' )
				? { field, direction }
				: undefined,
		search:
			typeof privateState?.search === 'string' ? privateState.search : '',
		filters,
	};
}

function saveSession( view: ViewTable ) {
	const url = new URL( window.location.href );
	const params = url.searchParams;
	for ( const key of [
		'email_page',
		'email_per_page',
		'email_sort',
		'email_order',
		'email_status',
		'email_updates',
	] ) {
		params.delete( key );
	}
	if ( view.page && view.page > 1 ) {
		params.set( 'email_page', String( view.page ) );
		params.set( 'email_per_page', String( view.perPage ) );
	}
	if ( view.sort ) {
		params.set( 'email_sort', view.sort.field );
		params.set( 'email_order', view.sort.direction );
	}
	let recipients;
	for ( const { field, value } of view.filters ?? [] ) {
		if ( field === 'status' && Array.isArray( value ) ) {
			value.forEach( ( item ) => params.append( 'email_status', item ) );
		} else if ( field === 'updates' && value ) {
			params.set( 'email_updates', String( value ) );
		} else if ( field === 'recipients' ) {
			recipients = value;
		}
	}

	// Recipient filters and searches can contain email addresses. Keep them out of shared URLs.
	window.history.replaceState(
		{
			...window.history.state,
			emailListing: { search: view.search, recipients },
		},
		'',
		url
	);
}

export function useEmailListingView() {
	const [ view, setView ] = useState( getInitialView );
	const onChangeView = ( next: ViewTable ) => {
		const preferences = getPreferences( next );
		if ( ! isEqual( preferences, getPreferences( view ) ) ) {
			dispatch( preferencesStore ).set( SCOPE, 'view', preferences );
		}
		saveSession( next );
		setView( next );
	};

	return { view, onChangeView };
}
