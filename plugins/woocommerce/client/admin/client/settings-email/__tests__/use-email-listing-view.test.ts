/**
 * External dependencies
 */
import { act, renderHook } from '@testing-library/react';
import type { ViewTable } from '@wordpress/dataviews';
import { dispatch, select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import { useEmailListingView } from '../use-email-listing-view';

const listingUrl = '/wp-admin/admin.php?page=wc-settings&tab=email';
const getSavedView = () =>
	select( preferencesStore ).get( 'woocommerce/email-listing', 'view' );

describe( 'Email listing view', () => {
	beforeEach( () => {
		window.history.replaceState( { other: true }, '', listingUrl );
		dispatch( preferencesStore ).set(
			'woocommerce/email-listing',
			'view',
			undefined
		);
	} );

	it( 'restores user preferences on a fresh visit without restoring session filters', () => {
		const { result, unmount } = renderHook( useEmailListingView );
		act( () =>
			result.current.onChangeView( {
				...result.current.view,
				fields: [ 'updates', 'status' ],
				perPage: 10,
				layout: { density: 'compact' },
				search: 'new order',
				page: 2,
			} )
		);
		expect( getSavedView() ).toEqual( {
			fields: [ 'updates', 'status' ],
			perPage: 10,
			density: 'compact',
		} );
		unmount();
		window.history.replaceState( null, '', listingUrl );
		expect(
			renderHook( useEmailListingView ).result.current.view
		).toMatchObject( {
			fields: [ 'updates', 'status' ],
			layout: { density: 'compact' },
			perPage: 10,
			page: 1,
			search: '',
		} );
	} );

	it( 'restores the current view after a refresh without including addresses in the URL', () => {
		const { result, unmount } = renderHook( useEmailListingView );
		const next: ViewTable = {
			...result.current.view,
			sort: { field: 'title', direction: 'desc' },
			page: 2,
			search: 'private@example.com',
			filters: [
				{
					field: 'status',
					operator: 'isAny',
					value: [ 'enabled', 'manual' ],
				},
				{ field: 'updates', operator: 'is', value: 'available' },
				{
					field: 'recipients',
					operator: 'isAny',
					value: [ 'admin@example.com' ],
				},
			],
		};
		act( () => result.current.onChangeView( next ) );
		unmount();
		expect( getSavedView() ).toBeUndefined();
		expect( window.history.state.other ).toBe( true );
		expect( window.location.search ).not.toContain( 'example.com' );
		expect( window.location.search ).toContain( 'email_per_page=20' );
		const refreshed = renderHook( useEmailListingView );
		expect( refreshed.result.current.view ).toEqual( next );
		act( () =>
			refreshed.result.current.onChangeView( {
				...next,
				sort: undefined,
				page: 1,
				filters: [],
				search: '',
			} )
		);
		expect( window.location.search ).toBe( '?page=wc-settings&tab=email' );
	} );

	it( 'ignores invalid query parameters', () => {
		window.history.replaceState(
			null,
			'',
			listingUrl +
				'&email_page=-2&email_per_page=0&email_sort=bad&email_order=asc&email_status=other'
		);
		expect(
			renderHook( useEmailListingView ).result.current.view
		).toMatchObject( {
			page: 1,
			perPage: 20,
			filters: [],
			sort: undefined,
		} );
	} );
} );
