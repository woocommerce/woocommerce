/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';

// The orders list does not load the wc-components script, so the summary must
// not need it: an empty module stands in for a page without it.
jest.mock( '@woocommerce/components', () => ( {} ) );

/**
 * Internal dependencies
 */
import ImporterSummaryPanel from '../importer-summary';
import type { ImporterRowResult } from '../../data/types';

function renderRows( rows: ImporterRowResult[] ) {
	render(
		<ImporterSummaryPanel
			summary={ {
				created: rows.length,
				updated: 0,
				skipped: 0,
				failed: 0,
				notified: 0,
				rows,
			} }
		/>
	);
}

describe( 'ImporterSummaryPanel', () => {
	it( 'links a found order to the edit screen the server sent, in a new tab', () => {
		const url = `${ window.location.origin }/wp-admin/admin.php?page=wc-orders&action=edit&id=12`;
		renderRows( [
			{
				row: 2,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '1001',
				order_id: 12,
				order_edit_url: url,
			},
		] );

		const link = screen.getByRole( 'link', { name: /1001/ } );
		expect( link ).toHaveAttribute( 'href', url );
		expect( link ).toHaveAttribute( 'target', '_blank' );
	} );

	it( 'shows the order number without a link when the URL is missing or off-site', () => {
		renderRows( [
			{
				row: 2,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '1001',
				order_id: 12,
			},
			{
				row: 3,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '1002',
				order_id: 13,
				order_edit_url: 'https://example.org/wp-admin/post.php?post=13',
			},
		] );

		expect( screen.getByText( '1001' ) ).toBeInTheDocument();
		expect( screen.getByText( '1002' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );

	it( 'shows the order number from the file for a row whose order was not found', () => {
		renderRows( [
			{
				row: 4,
				status: 'failed',
				code: 'order_not_found',
				message: 'Order not found.',
				order_number: 'X-9',
			},
		] );

		expect( screen.getByText( 'X-9' ) ).toBeInTheDocument();
	} );
	it( 'shows the rows a hundred at a time with localized counts', () => {
		const rows: ImporterRowResult[] = Array.from(
			{ length: 1200 },
			( _, index ) => ( {
				row: index + 2,
				status: 'skipped',
				message: 'Already imported.',
				order_number: String( 1000 + index ),
			} )
		);
		renderRows( rows );

		const label = ( shown: number ) =>
			`Show more (showing ${ shown.toLocaleString() } of ${ ( 1200 ).toLocaleString() })`;
		expect( screen.getAllByRole( 'row' ) ).toHaveLength( 101 );

		fireEvent.click( screen.getByRole( 'button', { name: label( 100 ) } ) );

		expect( screen.getAllByRole( 'row' ) ).toHaveLength( 201 );
		expect(
			screen.getByRole( 'button', { name: label( 200 ) } )
		).toBeInTheDocument();
	} );
	it( 'lists each row with its number, status, order and message', () => {
		renderRows( [
			{
				row: 2,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '1001',
			},
			{
				row: 3,
				status: 'failed',
				code: 'order_not_found',
				message: 'Order not found.',
				order_number: 'X-9',
			},
		] );

		const table = screen.getByRole( 'table', { name: 'Import results' } );
		expect(
			within( table )
				.getAllByRole( 'columnheader' )
				.map( ( cell ) => cell.textContent )
		).toEqual( [ 'Row', 'Status', 'Order', 'Message' ] );
		const cells = within( table )
			.getAllByRole( 'row' )
			.slice( 1 )
			.map( ( row ) =>
				within( row )
					.getAllByRole( 'cell' )
					.map( ( cell ) => cell.textContent )
			);
		expect( cells ).toEqual( [
			[ '2', 'Created', '1001', 'Fulfillment created.' ],
			[ '3', 'Failed', 'X-9', 'Order not found.' ],
		] );
	} );
} );
