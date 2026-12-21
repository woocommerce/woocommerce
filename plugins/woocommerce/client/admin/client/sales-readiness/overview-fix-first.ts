/**
 * Internal dependencies
 */
import type { FixFirstItem, ReadinessView } from './types';

/** Fix first's row for the open required setup steps (`ReadinessCheckPage::SETUP_STEPS_ID`). */
export const SETUP_STEPS_ID = 'setup_steps';

/**
 * Fix first as the AI tools Overview shows it: without the setup steps row, since the AI shopping
 * card right above it already shows the steps left, with Continue setup (WOOAI-1934).
 */
export function overviewFixFirst( view: ReadinessView ): FixFirstItem[] {
	return ( view.fix_first?.items ?? [] ).filter(
		( item ) => item.id !== SETUP_STEPS_ID
	);
}

/** Whether a required setup step is still open, so the store isn't ready whatever the checks say. */
export function setupStepsOpen( view: ReadinessView ): boolean {
	return ( view.fix_first?.items ?? [] ).some(
		( item ) => item.id === SETUP_STEPS_ID
	);
}
