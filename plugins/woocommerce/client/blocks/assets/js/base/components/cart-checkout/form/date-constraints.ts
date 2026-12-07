/**
 * External dependencies
 */
import * as DurationFns from 'temporal-polyfill/fns/Duration';
import * as PlainDateFns from 'temporal-polyfill/fns/PlainDate';

/**
 * Formats a date as YYYY-MM-DD in local time.
 *
 * This replaces the previous `@wordpress/date` import, which pulled the
 * `wp-date` and `moment` scripts into the checkout frontend bundle on every
 * checkout even when no date fields are present. The server remains the
 * authority: it re-resolves and validates submitted values in the store
 * timezone, so this value only decides which dates the date input offers.
 * Using local time means the offered range can differ by a day from the
 * store timezone when the shopper's calendar day differs from the store's,
 * around midnight; the submitted value is still checked server-side.
 */
const formatToday = ( date: Date ): string => {
	const year = date.getFullYear();
	const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
	const day = String( date.getDate() ).padStart( 2, '0' );
	return `${ year }-${ month }-${ day }`;
};

/**
 * Resolves an ISO 8601-2 duration to a date relative to today.
 */
const resolveDuration = ( duration: string, today: string ): string => {
	const [ year, month, day ] = today.split( '-' ).map( Number );

	return PlainDateFns.toString(
		PlainDateFns.add(
			PlainDateFns.create( year, month, day ),
			DurationFns.fromString( duration )
		)
	);
};

// Constraints are re-resolved on every checkout render, so results are memoized. Today's date is
// part of the key so a session crossing midnight still follows the clock.
const resolvedDurations = new Map< string, string | undefined >();

/**
 * Resolves a date field's min/max constraint to a YYYY-MM-DD value for a date input.
 *
 * A constraint is either an absolute YYYY-MM-DD date or an ISO 8601-2 duration relative to today,
 * such as `P1D` or `-P18Y`. WooCommerce resolves the same expression in PHP when the submitted value is validated.
 *
 * @param constraint The constraint as registered, or undefined when the field is unconstrained.
 * @return The resolved date, or undefined if there is no constraint or it could not be parsed.
 */
export const resolveDateConstraint = (
	constraint: string | undefined
): string | undefined => {
	if ( ! constraint ) {
		return undefined;
	}

	const value = constraint.trim();

	// If it's already a date, return it.
	if ( /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return value;
	}

	const today = formatToday( new Date() );
	const cacheKey = `${ value }|${ today }`;

	if ( ! resolvedDurations.has( cacheKey ) ) {
		let resolved: string | undefined;

		try {
			resolved = resolveDuration( value, today );
		} catch {
			resolved = undefined;
		}

		resolvedDurations.set( cacheKey, resolved );
	}

	return resolvedDurations.get( cacheKey );
};

/**
 * Resolves both date limits and drops them when the range has no valid date.
 *
 * @param field     The date field's registered constraints.
 * @param field.min The minimum date or duration.
 * @param field.max The maximum date or duration.
 */
export const resolveDateConstraints = ( field: {
	min?: string;
	max?: string;
} ): { min: string | undefined; max: string | undefined } => {
	const min = resolveDateConstraint( field.min );
	const max = resolveDateConstraint( field.max );

	if ( min && max && min > max ) {
		return { min: undefined, max: undefined };
	}

	return { min, max };
};
