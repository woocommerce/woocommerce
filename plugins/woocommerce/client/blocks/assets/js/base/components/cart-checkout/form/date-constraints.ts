/**
 * External dependencies
 */
import { getSetting } from '@woocommerce/settings';
import * as DurationFns from 'temporal-polyfill/fns/Duration';
import * as PlainDateFns from 'temporal-polyfill/fns/PlainDate';

const pad = ( value: number ): string => String( value ).padStart( 2, '0' );

// The formatter is cached because constraints are re-resolved on every checkout render.
let cachedFormatter:
	{ timeZone: string; format: Intl.DateTimeFormat } | undefined;

/**
 * Formats a date as YYYY-MM-DD in the store timezone.
 *
 * Relative bounds are resolved against today in the store timezone, matching
 * how WooCommerce resolves and validates them server-side. This replaces the
 * previous `@wordpress/date` import, which pulled the `wp-date` and `moment`
 * scripts into the checkout frontend bundle on every checkout even when no
 * date fields are present; the store timezone is exposed through the
 * checkout settings instead.
 *
 * @param date The current date.
 * @return Today's date in the store timezone, as YYYY-MM-DD.
 */
const formatToday = ( date: Date ): string => {
	const timeZone = getSetting< string >( 'storeTimezone', '' );

	if ( timeZone ) {
		try {
			if ( ! cachedFormatter || cachedFormatter.timeZone !== timeZone ) {
				cachedFormatter = {
					timeZone,
					format: new Intl.DateTimeFormat( 'en-US', {
						timeZone,
						year: 'numeric',
						month: '2-digit',
						day: '2-digit',
					} ),
				};
			}

			const parts = cachedFormatter.format.formatToParts( date );
			const part = ( type: string ): string =>
				parts.find( ( { type: partType } ) => partType === type )
					?.value ?? '';

			return `${ part( 'year' ) }-${ part( 'month' ) }-${ part(
				'day'
			) }`;
		} catch {
			// Fall through to the offset handling below.
		}

		// wp_timezone_string() returns a UTC offset such as +05:45 when the
		// store has no named timezone, and older browsers reject those as
		// Intl time zones, so apply the offset manually.
		const offset = /^([+-])(\d{2}):(\d{2})$/.exec( timeZone );

		if ( offset ) {
			const sign = offset[ 1 ] === '-' ? -1 : 1;
			const minutes =
				sign * ( Number( offset[ 2 ] ) * 60 + Number( offset[ 3 ] ) );
			const shifted = new Date( date.getTime() + minutes * 60000 );

			return `${ shifted.getUTCFullYear() }-${ pad(
				shifted.getUTCMonth() + 1
			) }-${ pad( shifted.getUTCDate() ) }`;
		}
	}

	return `${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad(
		date.getDate()
	) }`;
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
