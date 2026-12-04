/**
 * External dependencies
 */
import { Text } from '@wordpress/ui';
import { Spinner } from '@wordpress/components';

/**
 * Internal dependencies
 */
import type { ReadinessView } from '../types';
import { RowLink } from './check-row';

/**
 * The check's status before the first results: a spinner and the message while it runs, with how
 * long the first check takes, and the message itself when the check is stuck, with a button to
 * Scheduled Actions.
 */
export const RunStatus = ( { run }: { run: ReadinessView[ 'run' ] } ) => {
	if ( run.pending && ! run.stalled ) {
		return (
			<>
				<div
					className="wc-sales-readiness-checked__running"
					role="status"
				>
					<Spinner />
					<Text variant="body-md">{ run.message }</Text>
				</div>
				{ run.note && (
					<Text
						variant="body-sm"
						className="wc-sales-readiness__muted"
					>
						{ run.note }
					</Text>
				) }
			</>
		);
	}
	if ( ! run.message ) {
		return null;
	}
	return (
		<div className="wc-sales-readiness-run-status" role="status">
			<Text variant="body-sm" className="wc-sales-readiness__muted">
				{ run.message }
			</Text>
			{ run.link && (
				<div className="wc-sales-readiness-row__action">
					<RowLink link={ run.link } />
				</div>
			) }
		</div>
	);
};
