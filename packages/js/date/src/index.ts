/**
 * External dependencies
 */
import moment from 'moment';
import { getTimezoneOffset } from 'date-fns-tz';
import { getSettings as getDateSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

type Query = {
	[ key: string ]: string | undefined;
};

const memoize = < T extends ( ...args: never[] ) => unknown >(
	fn: T,
	getKey: ( ...args: Parameters< T > ) => string
) => {
	const cache = new Map< string, ReturnType< T > >();
	return ( ...args: Parameters< T > ) => {
		const key = getKey( ...args );
		if ( ! cache.has( key ) ) {
			cache.set( key, fn( ...args ) as ReturnType< T > );
		}
		return cache.get( key ) as ReturnType< T >;
	};
};

export const isoDateFormat = 'YYYY-MM-DD';
export const defaultDateTimeFormat = 'YYYY-MM-DDTHH:mm:ss';

/**
 * DateValue Object
 *
 * @typedef  {Object} DateValue - DateValue data about the selected period.
 * @property {moment.Moment}  primaryStart     - Primary start of the date range.
 * @property {moment.Moment}  primaryEnd       - Primary end of the date range.
 * @property {moment.Moment}  secondaryStart   - Secondary start of the date range.
 * @property {moment.Moment}  secondaryEnd     - Secondary End of the date range.
 * @property {SecondaryShift} [secondaryShift] - How the secondary range was derived from the primary one.
 */
export type DateValue = {
	primaryStart: moment.Moment;
	primaryEnd: moment.Moment;
	secondaryStart: moment.Moment;
	secondaryEnd: moment.Moment;
	secondaryShift?: SecondaryShift;
};

/**
 * How a secondary (comparison) date range relates to the primary one.
 *
 * `year`: the same calendar dates one year earlier, so a primary date maps to
 * the secondary date with the same month and day.
 * `offset`: shifted back by the distance between the two range starts, so a
 * primary date maps to the secondary date the same number of days earlier.
 */
export type SecondaryShift = 'year' | 'offset';

/**
 * DataPickerOptions Object
 *
 * @typedef  {Object}  DataPickerOptions - Describes the date range supplied by the date picker.
 * @property {string}         label   - The translated value of the period.
 * @property {string}         range   - The human readable value of a date range.
 * @property {moment.Moment}  after   - Start of the date range.
 * @property {moment.Moment}  before  - End of the date range.
 * @property {SecondaryShift} [shift] - Secondary range only: how it was derived from the primary one.
 */
export type DataPickerOptions = {
	label: string;
	range: string;
	after: moment.Moment;
	before: moment.Moment;
	shift?: SecondaryShift;
};

/**
 * DateParams Object
 *
 * @typedef {Object} DateParams - date parameters derived from query parameters.
 * @property {string}             period  - period value, ie `last_week`
 * @property {string}             compare - compare valuer, ie previous_year
 * @param    {moment.Moment|null} after   - If the period supplied is "custom", this is the after date
 * @param    {moment.Moment|null} before  - If the period supplied is "custom", this is the before date
 */
export type DateParams = {
	period: string;
	compare: string;
	after: moment.Moment | null;
	before: moment.Moment | null;
};

export const presetValues = [
	{ value: 'today', label: __( 'Today', 'woocommerce' ) },
	{ value: 'yesterday', label: __( 'Yesterday', 'woocommerce' ) },
	{ value: 'week', label: __( 'Week to date', 'woocommerce' ) },
	{ value: 'last_week', label: __( 'Last week', 'woocommerce' ) },
	{ value: 'month', label: __( 'Month to date', 'woocommerce' ) },
	{ value: 'last_month', label: __( 'Last month', 'woocommerce' ) },
	{ value: 'quarter', label: __( 'Quarter to date', 'woocommerce' ) },
	{ value: 'last_quarter', label: __( 'Last quarter', 'woocommerce' ) },
	{ value: 'year', label: __( 'Year to date', 'woocommerce' ) },
	{ value: 'last_year', label: __( 'Last year', 'woocommerce' ) },
	{ value: 'custom', label: __( 'Custom', 'woocommerce' ) },
];

export const periods = [
	{
		value: 'previous_period',
		label: __( 'Previous period', 'woocommerce' ),
	},
	{
		value: 'previous_year',
		label: __( 'Previous year', 'woocommerce' ),
	},
];

const periodUnits: Record< string, string > = {
	today: 'day',
	yesterday: 'day',
	week: 'week',
	last_week: 'week',
	month: 'month',
	last_month: 'month',
	quarter: 'quarter',
	last_quarter: 'quarter',
	year: 'year',
	last_year: 'year',
};

// Compare values that move the primary range back by a fixed distance.
const compareShifts: Record<
	string,
	[ number, moment.unitOfTime.DurationConstructor ]
> = {
	previous_week: [ 1, 'weeks' ],
	previous_month: [ 1, 'months' ],
	// 52 weeks rather than a calendar year, so the range starts on the same weekday.
	previous_year_match_day_of_week: [ 52, 'weeks' ],
};

const shiftBack = ( date: moment.Moment, compare: string ) =>
	date.clone().subtract( ...compareShifts[ compare ] );

const compareOptions: Record<
	string,
	Array< { value: string; label: string } >
> = {
	day: [
		{
			value: 'previous_period',
			label: __( 'Previous day', 'woocommerce' ),
		},
		{
			value: 'previous_week',
			label: __( 'Same day last week', 'woocommerce' ),
		},
		{
			// "Date", not "day": this keeps the calendar date, so the weekday changes.
			value: 'previous_month',
			label: __( 'Same date last month', 'woocommerce' ),
		},
		{
			value: 'previous_year',
			label: __( 'Same date last year', 'woocommerce' ),
		},
		{
			value: 'previous_year_match_day_of_week',
			/* translators: Compares one day with the same weekday 52 weeks earlier. Singular, for a single-day range. */
			label: __( 'Same weekday last year', 'woocommerce' ),
		},
	],
	week: [
		{
			value: 'previous_period',
			label: __( 'Previous week', 'woocommerce' ),
		},
		{
			// Not "Same week last year": these are the same calendar dates, which
			// start on a different weekday, so they are not a week of the store's.
			value: 'previous_year',
			label: __( 'Same dates last year', 'woocommerce' ),
		},
		{
			value: 'previous_year_match_day_of_week',
			/* translators: Compares a week with the seven days 52 weeks earlier, which start on the same weekday. Plural, for a multi-day range. */
			label: __( 'Same weekdays last year', 'woocommerce' ),
		},
	],
	month: [
		{
			// Not "Previous month": for Last month this is the same number of days before it, not the calendar month.
			value: 'previous_period',
			label: __( 'Previous period', 'woocommerce' ),
		},
		{
			value: 'previous_year',
			label: __( 'Same month last year', 'woocommerce' ),
		},
	],
	quarter: [
		{
			// Not "Previous quarter": for Last quarter this is the same number of days before it, not the calendar quarter.
			value: 'previous_period',
			label: __( 'Previous period', 'woocommerce' ),
		},
		{
			value: 'previous_year',
			label: __( 'Same quarter last year', 'woocommerce' ),
		},
	],
	year: [
		{
			value: 'previous_period',
			label: __( 'Previous year', 'woocommerce' ),
		},
	],
};

/**
 * Get the compare options that make sense for a period. A range is compared to the
 * previous range of the same unit, or to the same range in a larger unit, without
 * repeating an option that gives the same dates as the previous period.
 *
 * A multi-day custom range or an unknown period gets the generic `periods` options.
 *
 * @param {string}             period   - period value, ie `last_week`
 * @param {moment.Moment|null} [after]  - after date, read only for a custom period
 * @param {moment.Moment|null} [before] - before date, read only for a custom period
 * @return {Array<{value: string, label: string}>} - compare options, the first one is the default
 */
export function getComparePeriods(
	period: string,
	after?: moment.Moment | null,
	before?: moment.Moment | null
) {
	const isSingleCustomDay =
		period === 'custom' && after && before && before.isSame( after, 'day' );
	const unit = isSingleCustomDay ? 'day' : periodUnits[ period ];

	// A custom range of more than one day has no unit, so it keeps the generic options.
	return compareOptions[ unit ] ?? periods;
}

/**
 * Get a compare value that is offered for the period, falling back to the first option.
 *
 * @param {string}             period   - period value, ie `last_week`
 * @param {string}             compare  - compare value, ie `previous_year`
 * @param {moment.Moment|null} [after]  - after date if custom period
 * @param {moment.Moment|null} [before] - before date if custom period
 * @return {string} - a compare value offered for the period
 */
export function getValidCompare(
	period: string,
	compare: string,
	after?: moment.Moment | null,
	before?: moment.Moment | null
) {
	const options = getComparePeriods( period, after, before );
	return options.some( ( option ) => option.value === compare )
		? compare
		: options[ 0 ].value;
}

const isValidMomentInput = ( input: unknown ): input is moment.MomentInput =>
	moment( input as moment.MomentInput ).isValid();

/**
 * Adds timestamp to a string date.
 *
 * @param {moment.Moment} date      - Date as a moment object.
 * @param {string}        timeOfDay - Either `start`, `now` or `end` of the day.
 * @return {string} - String date with timestamp attached.
 */
export const appendTimestamp = ( date: moment.Moment, timeOfDay: string ) => {
	if ( timeOfDay === 'start' ) {
		return date.startOf( 'day' ).format( defaultDateTimeFormat );
	}
	if ( timeOfDay === 'now' ) {
		// Set seconds to 00 to avoid consecutives calls happening before the previous
		// one finished.
		return date.format( defaultDateTimeFormat );
	}
	if ( timeOfDay === 'end' ) {
		return date.endOf( 'day' ).format( defaultDateTimeFormat );
	}
	throw new Error(
		'appendTimestamp requires second parameter to be either `start`, `now` or `end`'
	);
};

/**
 * Convert a string to Moment object
 *
 * @param {string}  format - localized date string format
 * @param {unknown} str    - date string or moment object
 * @return {moment.Moment|null} - Moment object representing given string
 */
export function toMoment( format: string, str: unknown ) {
	if ( moment.isMoment( str ) ) {
		return str.isValid() ? str : null;
	}
	if ( typeof str === 'string' ) {
		const date = moment( str, [ isoDateFormat, format ], true );
		return date.isValid() ? date : null;
	}
	throw new Error( 'toMoment requires a string to be passed as an argument' );
}

/**
 * Expands moment's localized format tokens ("L", "LL", "ll", ...) into the
 * underlying format the locale defines for them.
 *
 * Moment resolves those tokens only while formatting, so a day rendered through
 * one is invisible to the day token scan below and the range end would be
 * dropped. This mirrors moment's own expansion, including its pass limit, so
 * the expanded format renders exactly what the original one would.
 *
 * @param {string}        format     - localized date string format
 * @param {moment.Locale} localeData - locale the format will be rendered with
 * @return {string} - format string with its localized tokens expanded, leaving
 *                      escaped and bracketed ones as the literals they are
 */
function expandLocalizedFormat( format: string, localeData: moment.Locale ) {
	// Bracketed sections and backslash escapes are moment's literals, so an "L"
	// inside one is text; matching them first leaves them untouched, as
	// `longDateFormat` has no entry for them.
	const localizedTokens = /\[[^[]*\]|\\?(?:LTS|LT|LL?L?L?|l{1,4})/g;
	let expanded = format;
	// An expansion can itself hold localized tokens; moment allows six passes.
	let passes = 6;

	while ( passes-- > 0 ) {
		localizedTokens.lastIndex = 0;

		if ( ! localizedTokens.test( expanded ) ) {
			break;
		}

		expanded = expanded.replace(
			localizedTokens,
			( token ) =>
				localeData.longDateFormat(
					token as moment.LongDateFormatKey
				) || token
		);
	}

	return expanded;
}

/**
 * Renders the month and weekday names of a moment format string into escaped
 * literals.
 *
 * Moment picks the grammatical form of both names by pattern-testing the
 * format string while rendering: month choosers look for a day token next to
 * the month one, and Ukrainian renders the genitive weekday whenever a
 * bracketed literal sits before "dddd" - exactly the shape the substitutions
 * here leave behind. Months and weekdays are the only tokens moment resolves
 * against the format, so rendering every name in one pass, against the format
 * as the locale received it, settles each choice before any substitution can
 * flip one.
 *
 * @param {string}        format     - localized date string format
 * @param {moment.Moment} date       - date whose month and weekday to render
 * @param {moment.Locale} localeData - locale the format will be rendered with
 * @return {string} - format string with its month and weekday tokens escaped
 */
function escapeNameTokens(
	format: string,
	date: moment.Moment,
	localeData: moment.Locale
) {
	// Backslash escapes and bracketed sections are moment's literals, so an
	// "M" or "d" inside one is text. A backslash escapes the whole token that
	// follows it; the escaped alternatives mirror moment's own tokens. "MM",
	// "M", "Mo", "do" and "d" render digits, which carry no grammar.
	return format.replace(
		/\\(?:Mo|MM?M?M?|ddd?d?|do?)|\\.|\[[^\]]*\]|M{3,4}|d{2,4}/g,
		( token ) => {
			if ( token.startsWith( 'M' ) ) {
				const name =
					token.length === 4
						? localeData.months( date, format )
						: localeData.monthsShort( date, format );

				return `[${ name }]`;
			}

			if ( ! token.startsWith( 'd' ) ) {
				return token;
			}

			if ( token.length === 4 ) {
				return `[${ localeData.weekdays( date, format ) }]`;
			}

			const name =
				token.length === 3
					? localeData.weekdaysShort( date )
					: localeData.weekdaysMin( date );

			return `[${ name }]`;
		}
	);
}

/**
 * Swaps the day of month token of a moment format string for an escaped literal.
 *
 * Substituting in the format instead of in the formatted date keeps the value
 * away from the rest of the localized output: Japanese renders October as
 * "10月", where replacing the day "1" lands on the month instead, and locales
 * with non-Latin digits never match a Latin day number at all.
 *
 * @param {string}   format      - localized date string format
 * @param {Function} replacement - builds the literal text to render in place of
 *                               the day, from the token it replaces
 * @return {string|null} - format string, or null when it holds no day token
 */
function replaceDayToken(
	format: string,
	replacement: ( dayToken: string ) => string
) {
	let replaced = false;
	// Backslash escapes and bracketed sections are moment's literals, so a "D"
	// inside one is text. A backslash escapes the whole token that follows it,
	// not just its first character; the escaped alternatives mirror moment's
	// own day tokens, so a longer run of "D"s leaves the rest live.
	const dayRangeFormat = format.replace(
		/\\(?:Do|DDDo|DD?D?D?)|\\.|\[[^\]]*\]|D+o?/g,
		( token ) => {
			// Runs longer than "DD" are day of year tokens, not day of month.
			const dayDigits = token.endsWith( 'o' )
				? token.length - 1
				: token.length;

			if (
				replaced ||
				token.startsWith( '[' ) ||
				token.startsWith( '\\' ) ||
				dayDigits > 2
			) {
				return token;
			}

			replaced = true;
			return `[${ replacement( token ) }]`;
		}
	);

	return replaced ? dayRangeFormat : null;
}

/**
 * Given two dates, derive a string representation
 *
 * @param {moment.Moment} after  - start date
 * @param {moment.Moment} before - end date
 * @return {string} - text value for the supplied date range
 */
export function getRangeLabel( after: moment.Moment, before: moment.Moment ) {
	const isSameYear = after.year() === before.year();
	const isSameMonth = isSameYear && after.month() === before.month();
	const isSameDay =
		isSameYear && isSameMonth && after.isSame( before, 'day' );
	const fullDateFormat = __( 'MMM D, YYYY', 'woocommerce' );

	if ( isSameDay ) {
		return after.format( fullDateFormat );
	} else if ( isSameMonth ) {
		// Formatting each day through the token it replaces keeps whatever the
		// format asked for, such as the zero padding of "DD" or the ordinal of "Do".
		// Everything else still renders from `after`, so a weekday, week number
		// or time in the format stays the one the range starts on.
		const localeData = after.localeData();
		const dayRangeFormat = replaceDayToken(
			escapeNameTokens(
				expandLocalizedFormat( fullDateFormat, localeData ),
				after,
				localeData
			),
			( dayToken ) =>
				`${ after.format( dayToken ) } - ${ before.format( dayToken ) }`
		);

		// No day of month token to swap: the format either omits the day or
		// holds only a day of year token, which is left alone. Either way the
		// shared month is as much of the range as this format can carry.
		if ( dayRangeFormat === null ) {
			return after.format( fullDateFormat );
		}

		return after.format( dayRangeFormat );
	} else if ( isSameYear ) {
		const monthDayFormat = __( 'MMM D', 'woocommerce' );
		return `${ after.format( monthDayFormat ) } - ${ before.format(
			fullDateFormat
		) }`;
	}
	return `${ after.format( fullDateFormat ) } - ${ before.format(
		fullDateFormat
	) }`;
}

/**
 * Reads the configured store time zone from `wcSettings`.
 *
 * @return {string | undefined} - IANA zone name or `±HH:mm` offset, if set.
 */
function getStoreTimeZoneSetting() {
	// Optional chaining does not protect the free `window` reference, so guard
	// it for non-browser environments before falling back to the local moment.
	if ( typeof window === 'undefined' ) {
		return undefined;
	}

	return window.wcSettings?.timeZone || window.wcSettings?.admin?.timeZone;
}

/**
 * Gets the current time in the store time zone if set.
 *
 * @return {moment.Moment} - Moment object in the store time zone.
 */
export function getStoreTimeZoneMoment() {
	const timeZone = getStoreTimeZoneSetting();

	if ( typeof timeZone !== 'string' || timeZone.length === 0 ) {
		return moment();
	}

	if ( [ '+', '-' ].includes( timeZone.charAt( 0 ) ) ) {
		return moment().utcOffset( timeZone );
	}

	// Named IANA zone (e.g. `America/New_York`). Resolve the current UTC
	// offset with `date-fns-tz` (which uses the browser `Intl` API) rather
	// than `moment-timezone`'s `.tz()`: the admin build externalises `moment`
	// to the global `window.moment`, so a plugin replacing `window.moment`
	// can strip `.tz` and crash Analytics (#64020).
	const offsetInMinutes = getTimezoneOffset( timeZone ) / 60000;

	if ( Number.isNaN( offsetInMinutes ) ) {
		return moment();
	}

	return moment().utcOffset( offsetInMinutes );
}

/**
 * Re-applies the store time zone's UTC offset for a moment's own date, keeping
 * its wall-clock time. `getStoreTimeZoneMoment` resolves a named IANA zone's
 * offset for "now", so a range boundary in a different DST period (e.g. last
 * year/quarter) would otherwise be an hour off; this corrects each boundary
 * against its own date. Fixed `±HH:mm` offsets and the no-zone case are
 * returned unchanged (#64020).
 *
 * @param {moment.Moment} date - The moment to anchor.
 * @return {moment.Moment} - The anchored moment.
 */
function anchorToStoreTimeZone( date: moment.Moment ) {
	const timeZone = getStoreTimeZoneSetting();

	if (
		typeof timeZone !== 'string' ||
		timeZone.length === 0 ||
		[ '+', '-' ].includes( timeZone.charAt( 0 ) )
	) {
		return date;
	}

	const offsetInMinutes =
		getTimezoneOffset( timeZone, date.toDate() ) / 60000;

	return Number.isNaN( offsetInMinutes )
		? date
		: date.utcOffset( offsetInMinutes, true );
}

/**
 * Anchors every boundary of a date range to the store time zone.
 * See {@link anchorToStoreTimeZone}.
 *
 * @param {DateValue} range - The computed range.
 * @return {DateValue} - The range with each boundary anchored.
 */
function anchorRangeToStoreTimeZone( range: DateValue ): DateValue {
	return {
		primaryStart: anchorToStoreTimeZone( range.primaryStart ),
		primaryEnd: anchorToStoreTimeZone( range.primaryEnd ),
		secondaryStart: anchorToStoreTimeZone( range.secondaryStart ),
		secondaryEnd: anchorToStoreTimeZone( range.secondaryEnd ),
		secondaryShift: range.secondaryShift,
	};
}

/**
 * Aligns the moment locale's start of the week with the WordPress
 * "Week Starts On" setting. WordPress core applies the setting to the moment
 * locale, but `wp.date.setSettings` then redefines the locale without a `week`
 * key, resetting the start of the week to Sunday; without this correction,
 * week ranges and calendar layouts ignore the setting.
 */
function ensureMomentStartOfWeek() {
	const startOfWeek = getDateSettings().l10n?.startOfWeek;

	if (
		typeof startOfWeek !== 'number' ||
		! Number.isInteger( startOfWeek ) ||
		startOfWeek < 0 ||
		startOfWeek > 6
	) {
		return;
	}

	if ( moment.localeData().firstDayOfWeek() !== startOfWeek ) {
		moment.updateLocale( moment.locale(), {
			week: { dow: startOfWeek },
		} );
	}
}

ensureMomentStartOfWeek();

/**
 * Compares two lists of weekday names.
 *
 * @param {Array} names      - Names to compare.
 * @param {Array} otherNames - Names to compare against.
 * @return {boolean} - Whether both lists hold the same names in the same order.
 */
function isSameNames( names: string[], otherNames: string[] ) {
	return (
		names.length === otherNames.length &&
		names.every( ( name, index ) => name === otherNames[ index ] )
	);
}

/**
 * Fills the moment locale's minimal weekday names in from the translated short
 * ones. WordPress sets the locale up with translated `weekdays` and
 * `weekdaysShort` but never `weekdaysMin`, so moment keeps its English fallback
 * for that one. react-dates builds the calendar week header from `weekdaysMin`,
 * which is why the date picker headers stay English on a translated site.
 *
 * The names are read back off moment so they always belong to the locale that
 * is actually active.
 */
function ensureMomentWeekdayNames() {
	const localeData = moment.localeData();
	const weekdaysMin = localeData.weekdaysMin();
	const weekdaysShort = localeData.weekdaysShort();

	// A locale can hold its weekday names in shapes other than a plain list.
	if ( ! Array.isArray( weekdaysMin ) || ! Array.isArray( weekdaysShort ) ) {
		return;
	}

	const englishLocaleData = moment.localeData( 'en' );

	// Anything that already replaced the English fallback is a better source
	// than the short names, so leave it alone.
	if ( ! isSameNames( weekdaysMin, englishLocaleData.weekdaysMin() ) ) {
		return;
	}

	// The English fallback is already right for English locales.
	if ( isSameNames( weekdaysShort, englishLocaleData.weekdaysShort() ) ) {
		return;
	}

	moment.updateLocale( moment.locale(), {
		weekdaysMin: [ ...weekdaysShort ],
	} );
}

ensureMomentWeekdayNames();

/**
 * Get a DateValue object for a period prior to the current period.
 *
 * @param {moment.DurationInputArg2} period  - the chosen period
 * @param {string}                   compare - `previous_period`, `previous_year`, `previous_year_match_day_of_week`, `previous_week` or `previous_month`
 * @return {DateValue} - DateValue data about the selected period
 */
export function getLastPeriod(
	period: moment.DurationInputArg2,
	compare: string
) {
	ensureMomentStartOfWeek();

	const primaryStart = getStoreTimeZoneMoment()
		.startOf( period )
		.subtract( 1, period );
	const primaryEnd = primaryStart.clone().endOf( period );
	let secondaryStart;
	let secondaryEnd;
	let secondaryShift: SecondaryShift = 'year';

	if ( compare === 'previous_period' ) {
		if ( period === 'year' ) {
			// Subtract a whole year rather than the primary day count, so a leap
			// year cannot shift the range. Derive it from the primary start: the
			// browser clock can sit in a different year than the store clock
			// around New Year.
			secondaryStart = primaryStart.clone().subtract( 1, period );
			secondaryEnd = secondaryStart.clone().endOf( period );
		} else {
			// Otherwise, use days in primary period to figure out how far to go back
			// This is necessary for calculating weeks instead of using `endOf`.
			const daysDiff = primaryEnd.diff( primaryStart, 'days' );
			secondaryEnd = primaryStart.clone().subtract( 1, 'days' );
			secondaryStart = secondaryEnd.clone().subtract( daysDiff, 'days' );
			secondaryShift = 'offset';
		}
	} else if ( compareShifts[ compare ] ) {
		secondaryStart = shiftBack( primaryStart, compare );
		secondaryEnd = shiftBack( primaryEnd, compare );
		secondaryShift = 'offset';
	} else if ( period === 'week' ) {
		secondaryStart = primaryStart.clone().subtract( 1, 'years' );
		secondaryEnd = primaryEnd.clone().subtract( 1, 'years' );
	} else {
		secondaryStart = primaryStart.clone().subtract( 1, 'years' );
		secondaryEnd = secondaryStart.clone().endOf( period );
	}

	// When the period is month, be sure to force end of month to take into account leap year
	if ( period === 'month' ) {
		secondaryEnd = secondaryEnd.clone().endOf( 'month' );
	}

	return anchorRangeToStoreTimeZone( {
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift,
	} );
}

/**
 * Get a DateValue object for a current period. The period begins on the first day of the period,
 * and ends on the current day.
 *
 * @param {moment.DurationInputArg2} period  - the chosen period
 * @param {string}                   compare - `previous_period`, `previous_year`, `previous_year_match_day_of_week`, `previous_week` or `previous_month`
 * @return {DateValue} - DateValue data about the selected period
 */
export function getCurrentPeriod(
	period: moment.DurationInputArg2,
	compare: string
) {
	ensureMomentStartOfWeek();

	const primaryStart = getStoreTimeZoneMoment().startOf( period );
	const primaryEnd = getStoreTimeZoneMoment();

	let secondaryStart;
	let secondaryEnd;
	let secondaryShift: SecondaryShift = 'year';

	if ( compare === 'previous_period' ) {
		secondaryStart = primaryStart.clone().subtract( 1, period );
		secondaryEnd = primaryEnd.clone().subtract( 1, period );
		if ( period !== 'year' ) {
			secondaryShift = 'offset';
		}
	} else if ( compareShifts[ compare ] ) {
		secondaryStart = shiftBack( primaryStart, compare );
		secondaryEnd = shiftBack( primaryEnd, compare );
		secondaryShift = 'offset';
	} else {
		secondaryStart = primaryStart.clone().subtract( 1, 'years' );
		secondaryEnd = primaryEnd.clone().subtract( 1, 'years' ).endOf( 'day' );
	}
	return anchorRangeToStoreTimeZone( {
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift,
	} );
}

/**
 * Get a DateValue object for a period described by a period, compare value, and start/end
 * dates, for custom dates.
 *
 * @param {string}             period   - the chosen period
 * @param {string}             compare  - `previous_period`, `previous_year`, `previous_year_match_day_of_week`, `previous_week` or `previous_month`
 * @param {moment.Moment|null} [after]  - after date if custom period
 * @param {moment.Moment|null} [before] - before date if custom period
 * @return {DateValue} - DateValue data about the selected period
 */
const getDateValue = memoize<
	(
		...args: [ string, string, moment.Moment | null, moment.Moment | null ]
	) => DateValue | undefined
>(
	( period, compare, after, before ) => {
		switch ( period ) {
			case 'today':
				return getCurrentPeriod( 'day', compare );
			case 'yesterday':
				return getLastPeriod( 'day', compare );
			case 'week':
				return getCurrentPeriod( 'week', compare );
			case 'last_week':
				return getLastPeriod( 'week', compare );
			case 'month':
				return getCurrentPeriod( 'month', compare );
			case 'last_month':
				return getLastPeriod( 'month', compare );
			case 'quarter':
				return getCurrentPeriod( 'quarter', compare );
			case 'last_quarter':
				return getLastPeriod( 'quarter', compare );
			case 'year':
				return getCurrentPeriod( 'year', compare );
			case 'last_year':
				return getLastPeriod( 'year', compare );
			case 'custom':
				if ( ! after || ! before ) {
					throw Error(
						'Custom date range requires both after and before dates.'
					);
				}

				const difference = before.diff( after, 'days' );
				if ( compare === 'previous_period' ) {
					const secondaryEnd = after.clone().subtract( 1, 'days' );
					const secondaryStart = secondaryEnd
						.clone()
						.subtract( difference, 'days' );
					return {
						primaryStart: after,
						primaryEnd: before,
						secondaryStart,
						secondaryEnd,
						secondaryShift: 'offset',
					};
				}
				if ( compareShifts[ compare ] ) {
					return {
						primaryStart: after,
						primaryEnd: before,
						secondaryStart: shiftBack( after, compare ),
						secondaryEnd: shiftBack( before, compare ),
						secondaryShift: 'offset',
					};
				}
				return {
					primaryStart: after,
					primaryEnd: before,
					secondaryStart: after.clone().subtract( 1, 'years' ),
					secondaryEnd: before.clone().subtract( 1, 'years' ),
					secondaryShift: 'year',
				};
		}
	},
	( period, compare, after, before ) =>
		[
			period,
			compare,
			after && after.format(),
			before && before.format(),
		].join( ':' )
);

/**
 * Memoized internal logic of getDateParamsFromQuery().
 *
 * @param {string|undefined} period           - period value, ie `last_week`
 * @param {string|undefined} compare          - compare value, ie `previous_year`
 * @param {string|undefined} after            - date in iso date format, ie `2018-07-03`
 * @param {string|undefined} before           - date in iso date format, ie `2018-07-03`
 * @param {string}           defaultDateRange - the store's default date range
 * @return {DateParams} - date parameters derived from query parameters with added defaults
 */
const getDateParamsFromQueryMemoized = memoize<
	(
		...args: [
			string | undefined,
			string | undefined,
			string | undefined,
			string | undefined,
			string,
		]
	) => DateParams
>(
	(
		period: string | undefined,
		compare: string | undefined,
		after: string | undefined,
		before: string | undefined,
		defaultDateRange: string
	) => {
		if ( period && compare ) {
			const afterMoment = after ? moment( after ) : null;
			const beforeMoment = before ? moment( before ) : null;
			return {
				period,
				compare: getValidCompare(
					period,
					compare,
					afterMoment,
					beforeMoment
				),
				after: afterMoment,
				before: beforeMoment,
			};
		}
		const queryDefaults = Object.fromEntries(
			new URLSearchParams( defaultDateRange.replace( /&amp;/g, '&' ) )
		);

		if ( typeof queryDefaults.period !== 'string' ) {
			/* eslint-disable no-console */
			console.warn(
				`Unexpected default period type ${ queryDefaults.period }`
			);
			/* eslint-enable no-console */
			queryDefaults.period = '';
		}

		if ( typeof queryDefaults.compare !== 'string' ) {
			/* eslint-disable no-console */
			console.warn(
				`Unexpected default compare type ${ queryDefaults.compare }`
			);
			/* eslint-enable no-console */
			queryDefaults.compare = '';
		}

		const defaultAfter =
			queryDefaults.after && isValidMomentInput( queryDefaults.after )
				? moment( queryDefaults.after )
				: null;
		const defaultBefore =
			queryDefaults.before && isValidMomentInput( queryDefaults.before )
				? moment( queryDefaults.before )
				: null;

		return {
			period: queryDefaults.period,
			compare: getValidCompare(
				queryDefaults.period,
				queryDefaults.compare,
				defaultAfter,
				defaultBefore
			),
			after: defaultAfter,
			before: defaultBefore,
		};
	},
	( period, compare, after, before, defaultDateRange ) =>
		[ period, compare, after, before, defaultDateRange ].join( ':' )
);

/**
 * Add default date-related parameters to a query object
 *
 * @param {Object} query            - query object
 * @param {string} query.period     - period value, ie `last_week`
 * @param {string} query.compare    - compare value, ie `previous_year`
 * @param {string} query.after      - date in iso date format, ie `2018-07-03`
 * @param {string} query.before     - date in iso date format, ie `2018-07-03`
 * @param {string} defaultDateRange - the store's default date range
 * @return {DateParams} - date parameters derived from query parameters with added defaults
 */
export const getDateParamsFromQuery = (
	query: Query,
	defaultDateRange = 'period=month&compare=previous_year'
) => {
	const { period, compare, after, before } = query;

	return getDateParamsFromQueryMemoized(
		period,
		compare,
		after,
		before,
		defaultDateRange
	);
};

/**
 * Memoized internal logic of getCurrentDates().
 *
 * @param {string|undefined} period         - period value, ie `last_week`
 * @param {string|undefined} compare        - compare value, ie `previous_year`
 * @param {Object}           primaryStart   - primary query start DateTime, in Moment instance.
 * @param {Object}           primaryEnd     - primary query start DateTime, in Moment instance.
 * @param {Object}           secondaryStart - secondary query start DateTime, in Moment instance.
 * @param {Object}           secondaryEnd   - secondary query start DateTime, in Moment instance.
 * @param {SecondaryShift}   secondaryShift - how the secondary range was derived from the primary one.
 * @return {{primary: DataPickerOptions, secondary: DataPickerOptions}} - Primary and secondary DataPickerOptions objects
 */
const getCurrentDatesMemoized = memoize<
	(
		...args: [
			string,
			string,
			moment.Moment,
			moment.Moment,
			moment.Moment,
			moment.Moment,
			SecondaryShift | undefined,
		]
	) => {
		primary: DataPickerOptions;
		secondary: DataPickerOptions;
	}
>(
	(
		period,
		compare,
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift
	) => {
		const primaryItem = presetValues.find(
			( item ) => item.value === period
		);
		if ( ! primaryItem ) {
			throw new Error( `Cannot find period: ${ period }` );
		}
		const secondaryItem = getComparePeriods(
			period,
			primaryStart,
			primaryEnd
		).find( ( item ) => item.value === compare );
		if ( ! secondaryItem ) {
			throw new Error( `Cannot find compare: ${ compare }` );
		}

		return {
			primary: {
				label: primaryItem.label,
				range: getRangeLabel( primaryStart, primaryEnd ),
				after: primaryStart,
				before: primaryEnd,
			},
			secondary: {
				label: secondaryItem.label,
				range: getRangeLabel( secondaryStart, secondaryEnd ),
				after: secondaryStart,
				before: secondaryEnd,
				shift: secondaryShift,
			},
		};
	},
	(
		period,
		compare,
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift
	) =>
		[
			period,
			compare,
			primaryStart && primaryStart.format(),
			primaryEnd && primaryEnd.format(),
			secondaryStart && secondaryStart.format(),
			secondaryEnd && secondaryEnd.format(),
			secondaryShift,
		].join( ':' )
);

/**
 * Get Date Value Objects for a primary and secondary date range
 *
 * @param {Object} query            - query object
 * @param {string} query.period     - period value, ie `last_week`
 * @param {string} query.compare    - compare value, ie `previous_year`
 * @param {string} query.after      - date in iso date format, ie `2018-07-03`
 * @param {string} query.before     - date in iso date format, ie `2018-07-03`
 * @param {string} defaultDateRange - the store's default date range
 * @return {{primary: DataPickerOptions, secondary: DataPickerOptions}} - Primary and secondary DataPickerOptions objects
 */
export const getCurrentDates = (
	query: Query,
	defaultDateRange = 'period=month&compare=previous_year'
) => {
	const { period, compare, after, before } = getDateParamsFromQuery(
		query,
		defaultDateRange
	);

	const dateValue = getDateValue( period, compare, after, before );

	if ( ! dateValue ) {
		throw Error( 'Invalid date range' );
	}

	const {
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift,
	} = dateValue;

	return getCurrentDatesMemoized(
		period,
		compare,
		primaryStart,
		primaryEnd,
		secondaryStart,
		secondaryEnd,
		secondaryShift
	);
};

/**
 * Calculates the date difference between two dates. Used in calculating a matching date for previous period.
 *
 * @param {string} date  - Date to compare
 * @param {string} date2 - Secondary date to compare
 * @return {number}  - Difference in days.
 */
export const getDateDifferenceInDays = (
	date: moment.MomentInput,
	date2: moment.MomentInput
) => {
	const _date = moment( date );
	const _date2 = moment( date2 );
	return _date.diff( _date2, 'days' );
};

/**
 * Get the previous date for either the previous period of year.
 *
 * @param {moment.MomentInput}     date     - Base date
 * @param {moment.MomentInput}     date1    - primary start
 * @param {moment.MomentInput}     date2    - secondary start
 * @param {string}                 compare  - a compare value such as `previous_period`, read only when `shift` is not given
 * @param {moment.unitOfTime.Diff} interval - interval
 * @param {SecondaryShift}         [shift]  - how the secondary range was derived, see `DataPickerOptions.shift`. Takes precedence over `compare` when given.
 * @return {Object}  - Calculated date
 */
export const getPreviousDate = (
	date: moment.MomentInput,
	date1: moment.MomentInput,
	date2: moment.MomentInput,
	compare = 'previous_year',
	interval: moment.unitOfTime.Diff | moment.DurationInputArg2,
	shift?: SecondaryShift
) => {
	const dateMoment = moment( date );
	const yearShifted = shift ? shift === 'year' : compare === 'previous_year';

	if ( yearShifted ) {
		return dateMoment.clone().subtract( 1, 'years' );
	}

	// Range boundaries are anchored to their own UTC offset, so two starts on
	// different sides of a DST change differ by an hour as instants and the
	// diff floors to one interval short. Compare and shift the wall-clock
	// dates instead, then return a local moment like the year shift does.
	const wallClock = ( value: moment.MomentInput ) =>
		moment.utc( moment( value ).format( defaultDateTimeFormat ) );
	const difference = wallClock( date1 ).diff( wallClock( date2 ), interval );

	return moment(
		wallClock( date )
			.subtract( difference, interval )
			.format( defaultDateTimeFormat )
	);
};

/**
 * Returns the allowed selectable intervals for a specific query.
 *
 * @param {Query}  query            Current query
 * @param {string} defaultDateRange - the store's default date range
 * @return {Array} Array containing allowed intervals.
 */
export function getAllowedIntervalsForQuery(
	query: Query,
	defaultDateRange = 'period=&compare=previous_year'
) {
	const { period } = getDateParamsFromQuery( query, defaultDateRange );
	let allowed = [];
	if ( period === 'custom' ) {
		const { primary } = getCurrentDates( query );
		const differenceInDays = getDateDifferenceInDays(
			primary.before,
			primary.after
		);
		if ( differenceInDays >= 365 ) {
			allowed = [ 'day', 'week', 'month', 'quarter', 'year' ];
		} else if ( differenceInDays >= 90 ) {
			allowed = [ 'day', 'week', 'month', 'quarter' ];
		} else if ( differenceInDays >= 28 ) {
			allowed = [ 'day', 'week', 'month' ];
		} else if ( differenceInDays >= 7 ) {
			allowed = [ 'day', 'week' ];
		} else if ( differenceInDays > 1 && differenceInDays < 7 ) {
			allowed = [ 'day' ];
		} else {
			allowed = [ 'hour', 'day' ];
		}
	} else {
		switch ( period ) {
			case 'today':
			case 'yesterday':
				allowed = [ 'hour', 'day' ];
				break;
			case 'week':
			case 'last_week':
				allowed = [ 'day' ];
				break;
			case 'month':
			case 'last_month':
				allowed = [ 'day', 'week' ];
				break;
			case 'quarter':
			case 'last_quarter':
				allowed = [ 'day', 'week', 'month' ];
				break;
			case 'year':
			case 'last_year':
				allowed = [ 'day', 'week', 'month', 'quarter' ];
				break;
			default:
				allowed = [ 'day' ];
				break;
		}
	}
	return allowed;
}

/**
 * Returns the current interval to use.
 *
 * @param {Query}  query            Current query
 * @param {string} defaultDateRange - the store's default date range
 * @return {string} Current interval.
 */
export function getIntervalForQuery(
	query: Query,
	defaultDateRange = 'period=&compare=previous_year'
) {
	const allowed = getAllowedIntervalsForQuery( query, defaultDateRange );
	const defaultInterval = allowed[ 0 ];
	let current = query.interval || defaultInterval;
	if ( query.interval && ! allowed.includes( query.interval ) ) {
		current = defaultInterval;
	}

	return current;
}

/**
 * Returns the current chart type to use.
 *
 * @param {Query}  query           Current query
 * @param {string} query.chartType
 * @return {string} Current chart type.
 */
export function getChartTypeForQuery( { chartType }: Query ) {
	if ( chartType !== undefined && [ 'line', 'bar' ].includes( chartType ) ) {
		return chartType;
	}
	return 'line';
}

export const dayTicksThreshold = 63;
export const weekTicksThreshold = 9;
export const defaultTableDateFormat = 'm/d/Y';

/**
 * Returns d3 date formats for the current interval.
 * See https://github.com/d3/d3-time-format for chart formats.
 *
 * @param {string} interval Interval to get date formats for.
 * @param {number} [ticks]  Number of ticks the axis will have.
 * @return {string} Current interval.
 */
export function getDateFormatsForIntervalD3( interval: string, ticks = 0 ) {
	let screenReaderFormat = '%B %-d, %Y';
	let tooltipLabelFormat = '%B %-d, %Y';
	let xFormat = '%Y-%m-%d';
	let x2Format = '%b %Y';
	let tableFormat = defaultTableDateFormat;

	switch ( interval ) {
		case 'hour':
			screenReaderFormat = '%_I%p %B %-d, %Y';
			tooltipLabelFormat = '%_I%p %b %-d, %Y';
			xFormat = '%_I%p';
			x2Format = '%b %-d, %Y';
			tableFormat = 'h A';
			break;
		case 'day':
			if ( ticks < dayTicksThreshold ) {
				xFormat = '%-d';
			} else {
				xFormat = '%b';
				x2Format = '%Y';
			}
			break;
		case 'week':
			if ( ticks < weekTicksThreshold ) {
				xFormat = '%-d';
				x2Format = '%b %Y';
			} else {
				xFormat = '%b';
				x2Format = '%Y';
			}
			// eslint-disable-next-line @wordpress/i18n-translator-comments
			screenReaderFormat = __( 'Week of %B %-d, %Y', 'woocommerce' );
			// eslint-disable-next-line @wordpress/i18n-translator-comments
			tooltipLabelFormat = __( 'Week of %B %-d, %Y', 'woocommerce' );
			break;
		case 'quarter':
		case 'month':
			screenReaderFormat = '%B %Y';
			tooltipLabelFormat = '%B %Y';
			xFormat = '%b';
			x2Format = '%Y';
			break;
		case 'year':
			screenReaderFormat = '%Y';
			tooltipLabelFormat = '%Y';
			xFormat = '%Y';
			break;
	}

	return {
		screenReaderFormat,
		tooltipLabelFormat,
		xFormat,
		x2Format,
		tableFormat,
	};
}

/**
 * Returns php date formats for the current interval.
 * See see https://www.php.net/manual/en/datetime.format.php.
 *
 * @param {string} interval Interval to get date formats for.
 * @param {number} [ticks]  Number of ticks the axis will have.
 * @return {string} Current interval.
 */
export function getDateFormatsForIntervalPhp( interval: string, ticks = 0 ) {
	let screenReaderFormat = 'F j, Y';
	let tooltipLabelFormat = 'F j, Y';
	let xFormat = 'Y-m-d';
	let x2Format = 'M Y';
	let tableFormat = defaultTableDateFormat;

	switch ( interval ) {
		case 'hour':
			screenReaderFormat = 'gA F j, Y';
			tooltipLabelFormat = 'gA M j, Y';
			xFormat = 'gA';
			x2Format = 'M j, Y';
			tableFormat = 'h A';
			break;
		case 'day':
			if ( ticks < dayTicksThreshold ) {
				xFormat = 'j';
			} else {
				xFormat = 'M';
				x2Format = 'Y';
			}
			break;
		case 'week':
			if ( ticks < weekTicksThreshold ) {
				xFormat = 'j';
				x2Format = 'M Y';
			} else {
				xFormat = 'M';
				x2Format = 'Y';
			}

			// Since some alphabet letters have php associated formats, we need to escape them first.
			const escapedWeekOfStr = __( 'Week of', 'woocommerce' ).replace(
				/(\w)/g,
				'\\$1'
			);

			screenReaderFormat = `${ escapedWeekOfStr } F j, Y`;
			tooltipLabelFormat = `${ escapedWeekOfStr } F j, Y`;
			break;
		case 'quarter':
		case 'month':
			screenReaderFormat = 'F Y';
			tooltipLabelFormat = 'F Y';
			xFormat = 'M';
			x2Format = 'Y';
			break;
		case 'year':
			screenReaderFormat = 'Y';
			tooltipLabelFormat = 'Y';
			xFormat = 'Y';
			break;
	}

	return {
		screenReaderFormat,
		tooltipLabelFormat,
		xFormat,
		x2Format,
		tableFormat,
	};
}

/**
 * Returns date formats for the current interval.
 *
 * @param {string} interval      Interval to get date formats for.
 * @param {number} [ticks]       Number of ticks the axis will have.
 * @param {Object} [option]      Options
 * @param {string} [option.type] Date format type, d3 or php, defaults to d3.
 * @return {string} Current interval.
 */
export function getDateFormatsForInterval(
	interval: string,
	ticks = 0,
	option = { type: 'd3' }
) {
	switch ( option.type ) {
		case 'php':
			return getDateFormatsForIntervalPhp( interval, ticks );

		case 'd3':
		default:
			return getDateFormatsForIntervalD3( interval, ticks );
	}
}

const usShortDateFormat = 'MM/DD/YYYY';

// WooCommerce lists the US territories as countries, but they write dates in US order too.
const usDateOrderCountries = [ 'US', 'AS', 'GU', 'MP', 'PR', 'UM', 'VI' ];

/**
 * Returns the date format to use when there is no usable translated one: ISO
 * for stores outside the US and its territories, where "MM/DD/YYYY" is easily misread. Keeps
 * "MM/DD/YYYY" when the store country isn't available.
 *
 * @return {string} Moment.js date format.
 */
function getFallbackShortDateFormat() {
	// Stored as "country" or "country:state", like "US:CA".
	const storeLocation =
		typeof window === 'undefined'
			? undefined
			: window.wcSettings?.admin?.preloadSettings?.general
					?.woocommerce_default_country;
	const country =
		typeof storeLocation === 'string'
			? storeLocation.split( ':' )[ 0 ]
			: '';

	return ! country || usDateOrderCountries.includes( country )
		? usShortDateFormat
		: isoDateFormat;
}

/**
 * Pads single "D" and "M" tokens to "DD" and "MM", leaving literals, "Do",
 * "DDD" and the month name tokens alone. Strict parsing rejects a
 * leading zero for "D" and "M", but the hint and formatted dates both pad.
 *
 * @param {string} format Moment.js date format.
 * @return {string} Format with single day and month tokens padded.
 */
function padShortDateTokens( format: string ) {
	return format.replace( /\[[^[]*\]|\\?(?:D+o?|M+o?)/g, ( token ) => {
		if ( token === 'D' ) {
			return 'DD';
		}
		return token === 'M' ? 'MM' : token;
	} );
}

/**
 * Returns the translated Moment.js format for typing a date, like "DD/MM/YYYY".
 * Falls back to a format based on the store country when the string is untranslated
 * or translated to `MM/DD/YYYY` itself, or when the translation doesn't format and parse
 * a date back to itself because it isn't a Moment.js format (e.g. "MM/DD/RRRR").
 *
 * @return {string} Moment.js date format for date inputs.
 */
export function getShortDateFormat() {
	const format = padShortDateTokens(
		/* translators: Moment.js date format for typed dates. Keep the DD, MM and YYYY tokens. */
		__( 'MM/DD/YYYY', 'woocommerce' )
	);
	if ( format === usShortDateFormat ) {
		return getFallbackShortDateFormat();
	}
	// Localized tokens ("L", "l", "LT", ...) round-trip, but loadLocaleData()
	// would then define "L" in terms of itself.
	if ( /[Ll]/.test( format.replace( /\[[^[]*\]|\\./g, '' ) ) ) {
		return getFallbackShortDateFormat();
	}
	// Created per call so month names format and parse in the current locale.
	const checkDate = moment( '2001-02-03', isoDateFormat );
	const parsed = moment( checkDate.format( format ), format, true );
	return parsed.isSame( checkDate, 'day' )
		? format
		: getFallbackShortDateFormat();
}

/**
 * Gutenberg's moment instance is loaded with i18n values, which are
 * PHP date formats, ie 'LLL: "F j, Y g:i a"'. Override those with translations
 * of moment style js formats.
 *
 * @param {Object} config               Locale config object, from store settings.
 * @param {string} config.userLocale
 * @param {Array}  config.weekdaysShort
 */
export function loadLocaleData( {
	userLocale,
	weekdaysShort,
}: {
	userLocale: string;
	weekdaysShort?: moment.LocaleSpecification[ 'weekdaysMin' ];
} ) {
	// Don't update if the wp locale hasn't been set yet, like in unit tests, for instance.
	if ( moment.locale() !== 'en' ) {
		moment.updateLocale( userLocale, {
			longDateFormat: {
				L: getShortDateFormat(),
				LL: __( 'MMMM D, YYYY', 'woocommerce' ),
				LLL: __( 'D MMMM YYYY LT', 'woocommerce' ),
				LLLL: __( 'dddd, D MMMM YYYY LT', 'woocommerce' ),
				LT: __( 'HH:mm', 'woocommerce' ),
				// Set LTS to default LTS locale format because we don't have a specific format for it.
				// Reference https://github.com/moment/moment/blob/develop/dist/moment.js
				LTS: 'h:mm:ss A',
			},
			weekdaysMin: weekdaysShort,
		} );
	}
}

export const dateValidationMessages = {
	invalid: __( 'Invalid date', 'woocommerce' ),
	future: __( 'Select a date in the past', 'woocommerce' ),
	startAfterEnd: __( 'Start date must be before end date', 'woocommerce' ),
	endBeforeStart: __( 'Start date must be before end date', 'woocommerce' ),
};

/**
 * @typedef {Object} validatedDate
 * @property {Object|null} date  - A resulting Moment date object or null, if invalid
 * @property {string}      error - An optional error message if date is invalid
 */

/**
 * Validate text input supplied for a date range.
 *
 * @param {string}      type     - Designate beginning or end of range, eg `before` or `after`.
 * @param {string}      value    - User input value
 * @param {Object|null} [before] - If already designated, the before date parameter
 * @param {Object|null} [after]  - If already designated, the after date parameter
 * @param {string}      format   - The expected date format in a user's locale
 * @return {Object} validatedDate - validated date object
 */
export function validateDateInputForRange(
	type: string,
	value: string,
	before: moment.MomentInput | null,
	after: moment.MomentInput | null,
	format: string
) {
	const date = toMoment( format, value );
	if ( ! date ) {
		return {
			date: null,
			error: dateValidationMessages.invalid,
		};
	}
	if ( moment().isBefore( date, 'day' ) ) {
		return {
			date: null,
			error: dateValidationMessages.future,
		};
	}
	if ( type === 'after' && before && date.isAfter( before, 'day' ) ) {
		return {
			date: null,
			error: dateValidationMessages.startAfterEnd,
		};
	}
	if ( type === 'before' && after && date.isBefore( after, 'day' ) ) {
		return {
			date: null,
			error: dateValidationMessages.endBeforeStart,
		};
	}
	return { date };
}

/**
 * Checks whether the year is a leap year.
 *
 * @param  year Year to check
 * @return {boolean} True if leap year
 */
export function isLeapYear( year: number ) {
	return ( year % 4 === 0 && year % 100 !== 0 ) || year % 400 === 0;
}

/**
 * Get the calendar year of a date string, or NaN if the date is invalid.
 *
 * Date-only ISO strings (YYYY, YYYY-MM, YYYY-MM-DD) are parsed as UTC
 * midnight, so getFullYear() returns the previous year west of UTC on Jan 1.
 * For those, use the year as written.
 *
 * @param {string} date Date string.
 * @return {number} The year.
 */
function getYear( date: string ) {
	const parsed = new Date( date );
	if ( isNaN( parsed.getTime() ) ) {
		return NaN;
	}
	const dateOnly = /^(\d{4})(?:-\d{2}(?:-\d{2})?)?$/.exec( date );
	return dateOnly ? Number( dateOnly[ 1 ] ) : parsed.getFullYear();
}

/**
 * Checks whether a date range contains leap year.
 *
 * @param {string} startDate Start date
 * @param {string} endDate   End date
 * @return {boolean} True if date range contains a leap year
 */
export function containsLeapYear( startDate: string, endDate: string ) {
	const startYear = getYear( startDate );
	const endYear = getYear( endDate );

	if ( ! isNaN( startYear ) && ! isNaN( endYear ) ) {
		// Check each year in the range
		for ( let year = startYear; year <= endYear; year++ ) {
			if ( isLeapYear( year ) ) {
				return true;
			}
		}
	}

	return false; // No leap years in the range or invalid date
}
