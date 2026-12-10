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
 * The check's status before its results: a spinner beside the message and how long to wait while
 * it runs, and the message itself when the check is stuck, with a button to Scheduled Actions.
 */
export const RunStatus = ( { run }: { run: ReadinessView[ 'run' ] } ) => {
	if ( run.pending && ! run.stalled ) {
		return (
			<div className="wc-sales-readiness-checked__running" role="status">
				<Spinner />
				<div className="wc-sales-readiness-checked__running-text">
					<Text variant="body-md">{ run.message }</Text>
					{ run.note && (
						<Text
							variant="body-sm"
							className="wc-sales-readiness__muted"
						>
							{ run.note }
						</Text>
					) }
				</div>
			</div>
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
