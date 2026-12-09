/**
 * External dependencies
 */
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import type { ReadinessView } from './types';
import { overviewFixFirst } from './overview-fix-first';

/** Where the event happened: AI shopping health, the AI tools Overview, or AI shopping. */
export type Surface = 'page' | 'overview' | 'shopping';

type Props = Record< string, string | number | boolean >;

/**
 * Records a Sales readiness event; Tracks adds the wcadmin_ prefix and respects the store's
 * tracking opt-in.
 */
export function trackReadiness( name: string, props: Props ) {
	recordEvent( 'sales_readiness_' + name, props );
}

/**
 * What the merchant saw when the view loaded: whether the store was checked, and how many
 * checks were in each state. A check shown in two cards counts once; each card's
 * "couldn't check" row (id cant_check) counts on its own.
 */
export function viewedProps( view: ReadinessView, surface: Surface ): Props {
	const counts = { open: 0, required: 0, unknown: 0, pass: 0 };
	const seen = new Set< string >();
	for ( const section of view.sections ) {
		for ( const row of [ ...section.rows, ...section.folded ] ) {
			const key =
				row.id === 'cant_check' ? section.id + '/' + row.id : row.id;
			if ( seen.has( key ) ) {
				continue;
			}
			seen.add( key );
			counts[ row.state ]++;
		}
	}
	return {
		surface,
		checked: view.checked,
		pending: view.run.pending,
		fix_first_count:
			surface === 'overview'
				? overviewFixFirst( view ).length
				: ( view.fix_first?.items.length ?? 0 ),
		open_count: counts.open,
		required_count: counts.required,
		unknown_count: counts.unknown,
		pass_count: counts.pass,
	};
}
