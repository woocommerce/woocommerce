/**
 * External dependencies
 */
import React, {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { Badge, Link, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import ImporterCounters from './importer-counters';
import type { ImporterRowResult, ImporterSummary } from '../data/types';

interface Props {
	summary: ImporterSummary;
}

const STATUS_LABEL: Record< ImporterRowResult[ 'status' ], string > = {
	created: __( 'Created', 'woocommerce' ),
	updated: __( 'Updated', 'woocommerce' ),
	skipped: __( 'Skipped', 'woocommerce' ),
	failed: __( 'Failed', 'woocommerce' ),
};

const STATUS_INTENT: Record<
	ImporterRowResult[ 'status' ],
	'stable' | 'draft' | 'high'
> = {
	created: 'stable',
	updated: 'stable',
	skipped: 'draft',
	failed: 'high',
};

const ROWS_PER_PAGE = 100;

/**
 * Only link to an edit URL on this site.
 */
function sameOriginUrl( href: string | undefined ): string | null {
	if ( ! href ) {
		return null;
	}
	try {
		const url = new URL( href, window.location.origin );
		return url.origin === window.location.origin ? href : null;
	} catch {
		return null;
	}
}

/**
 * The order cell always shows the number the CSV referred to, even when the
 * order was not found. A found order links to the edit screen the server
 * sent, in a new tab so the summary stays put.
 */
function orderCell( row: ImporterRowResult ): React.ReactNode {
	const display =
		row.order_number ||
		( row.order_id !== undefined ? String( row.order_id ) : '' );
	const href = sameOriginUrl( row.order_edit_url );
	if ( ! href ) {
		return display;
	}
	return (
		<Link href={ href } openInNewTab>
			{ display }
		</Link>
	);
}

/**
 * Why rows were skipped, in the order a merchant should care about: the first
 * means their file is wrong, the other two mean there is nothing to do.
 */
const SKIP_REASONS: Array< {
	key: 'skipped_duplicate' | 'skipped_existing' | 'skipped_unchanged';
	label: string;
} > = [
	{
		key: 'skipped_duplicate',
		label: __( 'Duplicate in this file', 'woocommerce' ),
	},
	{
		key: 'skipped_existing',
		label: __( 'Tracking number already used', 'woocommerce' ),
	},
	{
		key: 'skipped_unchanged',
		label: __( 'Nothing to change', 'woocommerce' ),
	},
];

const ImporterSummaryPanel: React.FC< Props > = ( { summary } ) => {
	const { created, updated, skipped, failed, notified, rows } = summary;
	// A session that started before these counters existed reports a skipped total
	// with no reasons, and a breakdown of zeros under it would read as wrong.
	const countedSkips = SKIP_REASONS.reduce(
		( total, reason ) => total + ( summary[ reason.key ] ?? 0 ),
		0
	);
	const [ visibleCount, setVisibleCount ] = useState( ROWS_PER_PAGE );

	const visibleRows = useMemo(
		() => rows.slice( 0, visibleCount ),
		[ rows, visibleCount ]
	);

	const hasMore = rows.length > visibleCount;

	// "Show more" goes away with the last page, so focus moves to the first
	// row it added; that also tells a screen reader user where the new rows start.
	const firstNewRowRef = useRef< HTMLTableRowElement >( null );
	const [ firstNewRow, setFirstNewRow ] = useState< number | null >( null );
	useEffect( () => {
		if ( firstNewRow !== null ) {
			firstNewRowRef.current?.focus();
		}
	}, [ firstNewRow ] );

	const handleShowMore = useCallback( () => {
		setFirstNewRow( visibleCount );
		setVisibleCount( visibleCount + ROWS_PER_PAGE );
	}, [ visibleCount ] );

	let resultsBlock: React.ReactNode = null;
	if ( rows.length > 0 ) {
		resultsBlock = (
			<Stack
				direction="column"
				gap="md"
				className="woocommerce-fulfillment-importer-summary__rows"
			>
				<table className="woocommerce-fulfillment-importer-summary__table">
					<caption className="screen-reader-text">
						{ __( 'Import results', 'woocommerce' ) }
					</caption>
					<thead>
						<tr>
							<th scope="col">{ __( 'Row', 'woocommerce' ) }</th>
							<th scope="col">
								{ __( 'Status', 'woocommerce' ) }
							</th>
							<th scope="col">
								{ __( 'Order', 'woocommerce' ) }
							</th>
							<th scope="col">
								{ __( 'Message', 'woocommerce' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ visibleRows.map( ( row, index ) => (
							<tr
								key={ row.row }
								ref={
									index === firstNewRow
										? firstNewRowRef
										: undefined
								}
								tabIndex={
									index === firstNewRow ? -1 : undefined
								}
							>
								<td>{ row.row }</td>
								<td>
									<Badge
										intent={ STATUS_INTENT[ row.status ] }
									>
										{ STATUS_LABEL[ row.status ] }
									</Badge>
								</td>
								<td>{ orderCell( row ) }</td>
								<td>{ row.message }</td>
							</tr>
						) ) }
					</tbody>
				</table>
				{ hasMore ? (
					<Stack direction="row" justify="center">
						<Button variant="secondary" onClick={ handleShowMore }>
							{ sprintf(
								/* translators: 1: rows currently shown, 2: total rows */
								__(
									'Show more (showing %1$s of %2$s)',
									'woocommerce'
								),
								visibleRows.length.toLocaleString(),
								rows.length.toLocaleString()
							) }
						</Button>
					</Stack>
				) : null }
			</Stack>
		);
	}

	return (
		<Stack
			direction="column"
			gap="lg"
			className="woocommerce-fulfillment-importer-summary"
		>
			<ImporterCounters
				counts={ { created, updated, skipped, failed, notified } }
			/>

			{ countedSkips > 0 && (
				<div className="woocommerce-fulfillment-importer-summary__skips">
					<h3 className="woocommerce-fulfillment-importer-summary__skip-heading">
						{ __( 'Why rows were skipped', 'woocommerce' ) }
					</h3>
					<dl className="woocommerce-fulfillment-importer-summary__skip-reasons">
						{ SKIP_REASONS.map( ( reason ) => (
							<div
								key={ reason.key }
								className="woocommerce-fulfillment-importer-summary__skip-reason"
							>
								<dt>{ reason.label }</dt>
								<dd>
									{ (
										summary[ reason.key ] ?? 0
									).toLocaleString() }
								</dd>
							</div>
						) ) }
					</dl>
				</div>
			) }

			{ resultsBlock }
		</Stack>
	);
};

export default ImporterSummaryPanel;
