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
import type { ImporterRowResult, ImporterSummary } from '../../data/types';

function renderSummary( summary: Partial< ImporterSummary > ) {
	render(
		<ImporterSummaryPanel
			summary={ {
				created: 0,
				updated: 0,
				skipped: 0,
				failed: 0,
				notified: 0,
				rows: [],
				...summary,
			} }
		/>
	);
}

function renderRows( rows: ImporterRowResult[] ) {
	renderSummary( { created: rows.length, rows } );
}

function skipReasons() {
	const breakdown = document.querySelector(
		'.woocommerce-fulfillment-importer-summary__skip-reasons'
	);
	if ( ! breakdown ) {
		return null;
	}
	return Object.fromEntries(
		Array.from( breakdown.querySelectorAll( 'dt' ) ).map( ( term ) => [
			term.textContent,
			term.nextElementSibling?.textContent,
		] )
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

	it.each( [
		[ 'protocol-relative', '//evil.test/wp-admin/post.php?post=13' ],
		[ 'script', 'javascript:alert(1)' ],
		[ 'look-alike host', `${ window.location.origin }.evil.test/x` ],
	] )( 'does not link a %s URL', ( _label, url ) => {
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

		expect( screen.getByText( '1001' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );

	it( 'links a relative edit URL on this site', () => {
		renderRows( [
			{
				row: 2,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '1001',
				order_id: 12,
				order_edit_url: '/wp-admin/post.php?post=12&action=edit',
			},
		] );

		expect( screen.getByRole( 'link', { name: /1001/ } ) ).toHaveAttribute(
			'href',
			'/wp-admin/post.php?post=12&action=edit'
		);
	} );

	it( 'shows the order ID when the row has no order number', () => {
		renderRows( [
			{
				row: 2,
				status: 'created',
				message: 'Fulfillment created.',
				order_number: '',
				order_id: 77,
			},
		] );

		expect( screen.getByText( '77' ) ).toBeInTheDocument();
	} );

	it( 'moves focus to the first new row after "Show more"', () => {
		renderRows(
			Array.from( { length: 150 }, ( _, index ) => ( {
				row: index + 2,
				status: 'created' as const,
				message: 'Fulfillment created.',
				order_number: String( 1000 + index ),
			} ) )
		);
		const button = screen.getByRole( 'button', { name: /show more/i } );
		button.focus();

		fireEvent.click( button );

		// The button is gone with the last page, so focus must not drop to the body.
		expect(
			screen.queryByRole( 'button', { name: /show more/i } )
		).not.toBeInTheDocument();
		expect( screen.getByText( '1100' ).closest( 'tr' ) ).toHaveFocus();
	} );

	it( 'breaks the skipped total down by reason, under a heading', () => {
		renderSummary( {
			skipped: 4,
			skipped_duplicate: 1,
			skipped_existing: 2,
			skipped_unchanged: 1,
		} );

		expect(
			screen.getByRole( 'heading', { name: 'Why rows were skipped' } )
		).toBeInTheDocument();
		expect( skipReasons() ).toEqual( {
			'Duplicate in this file': '1',
			'Tracking number already used': '2',
			'Nothing to change': '1',
		} );
	} );

	it( 'shows zero for a reason the response left out', () => {
		renderSummary( { skipped: 3, skipped_duplicate: 3 } );

		expect( skipReasons() ).toEqual( {
			'Duplicate in this file': '3',
			'Tracking number already used': '0',
			'Nothing to change': '0',
		} );
	} );

	it.each( [
		[ 'nothing was skipped', { created: 2 } ],
		[ 'no reason was counted', { skipped: 2 } ],
	] )( 'leaves the breakdown out when %s', ( _label, summary ) => {
		renderSummary( summary );

		expect( skipReasons() ).toBeNull();
		expect(
			screen.queryByRole( 'heading', { name: 'Why rows were skipped' } )
		).not.toBeInTheDocument();
	} );
} );
