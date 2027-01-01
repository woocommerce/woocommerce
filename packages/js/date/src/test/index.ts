/**
 * External dependencies
 */
import moment from 'moment';
import { __ } from '@wordpress/i18n';
import {
	format as formatDate,
	getSettings as getDateSettings,
	setSettings as setDateSettings,
} from '@wordpress/date';
import { timeFormat as d3TimeFormat } from 'd3-time-format';

jest.mock( '@wordpress/i18n', () => ( {
	...jest.requireActual( '@wordpress/i18n' ),
	__: jest.fn( ( text: string ) => text ),
} ) );

/**
 * Internal dependencies
 */
import {
	appendTimestamp,
	toMoment,
	getLastPeriod,
	getCurrentPeriod,
	getRangeLabel,
	loadLocaleData,
	getCurrentDates,
	validateDateInputForRange,
	dateValidationMessages,
	isoDateFormat,
	getDateDifferenceInDays,
	getPreviousDate,
	getComparePeriods,
	presetValues,
	periods,
	getDateParamsFromQuery,
	getChartTypeForQuery,
	getAllowedIntervalsForQuery,
	getStoreTimeZoneMoment,
	getDateFormatsForIntervalPhp,
	getDateFormatsForIntervalD3,
	dayTicksThreshold,
	isLeapYear,
	containsLeapYear,
	getShortDateFormat,
} from '..';
declare global {
	interface Window {
		wcSettings: {
			timeZone?: string;
			admin?: {
				timeZone?: string;
				preloadSettings?: {
					general?: {
						woocommerce_default_country?: string;
					};
				};
			};
		};
	}
}

describe( 'appendTimestamp', () => {
	it( 'should append `start` timestamp', () => {
		expect( appendTimestamp( moment( '2018-01-01' ), 'start' ) ).toEqual(
			'2018-01-01T00:00:00'
		);
	} );

	it( 'should append `now` timestamp', () => {
		const nowTimestamp = moment().format( 'HH:mm:00' );
		expect(
			appendTimestamp( moment( '2018-01-01 ' + nowTimestamp ), 'now' )
		).toEqual( '2018-01-01T' + nowTimestamp );
	} );

	it( 'should append `end` timestamp', () => {
		expect( appendTimestamp( moment( '2018-01-01' ), 'end' ) ).toEqual(
			'2018-01-01T23:59:59'
		);
	} );

	it( 'should throw and error if `timeOfDay` is not valid', () => {
		// @ts-expect-error appendTimestamp should be called with timeOfDay param but this test is testing the error handling.
		expect( () => appendTimestamp( moment( '2018-01-01' ) ) ).toThrow(
			Error
		);
	} );
} );

describe( 'toMoment', () => {
	it( 'should pass through a valid Moment object as an argument', () => {
		const now = moment();
		const myMoment = toMoment( 'YYYY', now );
		expect( myMoment ).toEqual( now );
	} );

	it( 'should handle isoFormat dates', () => {
		const myMoment = toMoment( 'YYYY', '2018-04-15' );
		if ( myMoment === null ) {
			fail( 'myMoment should not be null' );
		}

		expect( moment.isMoment( myMoment ) ).toBe( true );
		expect( myMoment.isValid() ).toBe( true );
	} );

	it( 'should handle local formats', () => {
		const longDate = toMoment( 'MMMM D, YYYY', 'April 15, 2018' );
		if ( longDate === null ) {
			fail( 'longDate should not be null' );
		}

		expect( moment.isMoment( longDate ) ).toBe( true );
		expect( longDate.isValid() ).toBe( true );
		expect( longDate.date() ).toBe( 15 );
		expect( longDate.month() ).toBe( 3 );
		expect( longDate.year() ).toBe( 2018 );

		const shortDate = toMoment( 'DD/MM/YYYY', '15/04/2018' );
		if ( shortDate === null ) {
			fail( 'shortDate should not be null' );
		}

		expect( moment.isMoment( shortDate ) ).toBe( true );
		expect( shortDate.isValid() ).toBe( true );
		expect( shortDate.date() ).toBe( 15 );
		expect( shortDate.month() ).toBe( 3 );
		expect( shortDate.year() ).toBe( 2018 );
	} );

	it( 'should throw on an invalid argument', () => {
		const fn = () => toMoment( '', 77 );
		expect( fn ).toThrow();
	} );

	it( 'should return null on invalid date', () => {
		const invalidDate = toMoment( 'YYYY', '2018-00-00' );
		expect( invalidDate ).toBe( null );
	} );
} );

describe( 'getAllowedIntervalsForQuery', () => {
	it( 'should return days when query period is defined but empty', () => {
		const allowedIntervals = getAllowedIntervalsForQuery( {
			period: '',
			compare: 'previous_year',
		} );
		expect( allowedIntervals ).toEqual( [ 'day' ] );
	} );

	it( 'should return days, hours when query period is empty but defaultDateRange is today and yesterday', () => {
		const allowedIntervals = getAllowedIntervalsForQuery(
			{
				period: '',
				compare: 'previous_year',
			},
			'period=today&compare=previous_year'
		);
		expect( allowedIntervals ).toEqual( [ 'hour', 'day' ] );

		const allowedIntervalsYesterday = getAllowedIntervalsForQuery(
			{
				period: '',
				compare: 'previous_year',
			},
			'period=yesterday&compare=previous_year'
		);
		expect( allowedIntervalsYesterday ).toEqual( [ 'hour', 'day' ] );
	} );

	it( 'should return days and hours for today and yesterday periods', () => {
		const allowedIntervalsToday = getAllowedIntervalsForQuery( {
			period: 'today',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsToday ).toEqual( [ 'hour', 'day' ] );

		const allowedIntervalsYesterday = getAllowedIntervalsForQuery( {
			period: 'yesterday',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsYesterday ).toEqual( [ 'hour', 'day' ] );
	} );

	it( 'should return day for week and last_week periods', () => {
		const allowedIntervalsWeek = getAllowedIntervalsForQuery( {
			period: 'week',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsWeek ).toEqual( [ 'day' ] );

		const allowedIntervalsLastWeek = getAllowedIntervalsForQuery( {
			period: 'last_week',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsLastWeek ).toEqual( [ 'day' ] );
	} );

	it( 'should return day, week for month and last_month periods', () => {
		const allowedIntervalsMonth = getAllowedIntervalsForQuery( {
			period: 'month',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsMonth ).toEqual( [ 'day', 'week' ] );

		const allowedIntervalsLastMonth = getAllowedIntervalsForQuery( {
			period: 'last_month',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsLastMonth ).toEqual( [ 'day', 'week' ] );
	} );

	it( 'should return day, week, month for quarter and last_quarter periods', () => {
		const allowedIntervalsQuarter = getAllowedIntervalsForQuery( {
			period: 'quarter',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsQuarter ).toEqual( [ 'day', 'week', 'month' ] );

		const allowedIntervalsLastQuarter = getAllowedIntervalsForQuery( {
			period: 'last_quarter',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsLastQuarter ).toEqual( [
			'day',
			'week',
			'month',
		] );
	} );

	it( 'should return day, week, month, quarter for year and last_year periods', () => {
		const allowedIntervalsYear = getAllowedIntervalsForQuery( {
			period: 'year',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsYear ).toEqual( [
			'day',
			'week',
			'month',
			'quarter',
		] );

		const allowedIntervalsLastYear = getAllowedIntervalsForQuery( {
			period: 'last_year',
			compare: 'previous_year',
		} );
		expect( allowedIntervalsLastYear ).toEqual( [
			'day',
			'week',
			'month',
			'quarter',
		] );
	} );
} );

describe( 'getCurrentPeriod', () => {
	it( 'should return a DateValue object with correct properties', () => {
		const dateValue = getCurrentPeriod( 'day', 'previous_period' );

		expect( dateValue.primaryStart ).toBeDefined();
		expect( dateValue.primaryEnd ).toBeDefined();
		expect( dateValue.secondaryStart ).toBeDefined();
		expect( dateValue.secondaryEnd ).toBeDefined();
	} );

	// day
	const today = moment();
	const yesterday = moment().subtract( 1, 'days' );
	const todayLastYear = moment().subtract( 1, 'years' );

	// week
	const thisWeekStart = moment().startOf( 'week' );
	const lastWeekStart = thisWeekStart.clone().subtract( 1, 'week' );
	const todayLastWeek = today.clone().subtract( 1, 'week' );

	// month
	const thisMonthStart = moment().startOf( 'month' );
	const lastMonthStart = thisMonthStart.clone().subtract( 1, 'month' );
	const todayLastMonth = today.clone().subtract( 1, 'month' );

	// quarter
	const thisQuarterStart = moment().startOf( 'quarter' );
	const lastQuarterStart = thisQuarterStart.clone().subtract( 1, 'quarter' );
	const todayLastQuarter = today.clone().subtract( 1, 'quarter' );

	// year
	const thisYearStart = moment().startOf( 'year' );
	const lastYearStart = thisYearStart.clone().subtract( 1, 'year' );

	describe( 'day', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getCurrentPeriod( 'day', 'previous_period' );

			expect( today.isSame( dateValue.primaryStart, 'day' ) ).toBe(
				true
			);
			expect( today.isSame( dateValue.primaryEnd, 'day' ) ).toBe( true );
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getCurrentPeriod( 'day', 'previous_period' );

			expect( yesterday.isSame( dateValue.secondaryStart, 'day' ) ).toBe(
				true
			);
			expect( yesterday.isSame( dateValue.secondaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getCurrentPeriod( 'day', 'previous_year' );

			expect(
				todayLastYear.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastYear.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_month', () => {
			const dateValue = getCurrentPeriod( 'day', 'previous_month' );

			expect(
				todayLastMonth.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastMonth.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'week', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getCurrentPeriod( 'week', 'previous_period' );

			expect(
				thisWeekStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( today.isSame( dateValue.primaryEnd, 'day' ) ).toBe( true );
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getCurrentPeriod( 'week', 'previous_period' );

			expect(
				lastWeekStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastWeek.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getCurrentPeriod( 'week', 'previous_year' );
			const daysSoFar = today.diff( thisWeekStart, 'days' );
			// Last year weeks are aligned by calendar date not day of week.
			const thisWeekLastYearStart = thisWeekStart
				.clone()
				.subtract( 1, 'years' );
			const todayThisWeekLastYear = thisWeekLastYearStart
				.clone()
				.add( daysSoFar, 'days' );

			expect(
				thisWeekLastYearStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayThisWeekLastYear.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'month', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getCurrentPeriod( 'month', 'previous_period' );

			expect(
				thisMonthStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( today.isSame( dateValue.primaryEnd, 'day' ) ).toBe( true );
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getCurrentPeriod( 'month', 'previous_period' );

			expect(
				lastMonthStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastMonth.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getCurrentPeriod( 'month', 'previous_year' );
			const daysSoFar = today.diff( thisMonthStart, 'days' );

			const thisMonthLastYearStart = thisMonthStart
				.clone()
				.subtract( 1, 'years' );
			const thisMonthLastYearEnd = thisMonthLastYearStart
				.clone()
				.add( daysSoFar, 'days' );

			expect(
				thisMonthLastYearStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				thisMonthLastYearEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'quarter', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getCurrentPeriod( 'quarter', 'previous_period' );

			expect(
				thisQuarterStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( today.isSame( dateValue.primaryEnd, 'day' ) ).toBe( true );
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getCurrentPeriod( 'quarter', 'previous_period' );

			expect(
				lastQuarterStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastQuarter.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getCurrentPeriod( 'quarter', 'previous_year' );
			const daysSoFar = today.diff( thisQuarterStart, 'days' );

			const thisQuarterLastYearStart = thisQuarterStart
				.clone()
				.subtract( 1, 'years' );
			const thisQuarterLastYearEnd = thisQuarterLastYearStart
				.clone()
				.add( daysSoFar, 'days' );

			expect(
				thisQuarterLastYearStart.isSame(
					dateValue.secondaryStart,
					'day'
				)
			).toBe( true );
			expect(
				thisQuarterLastYearEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'year', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getCurrentPeriod( 'year', 'previous_period' );

			expect(
				thisYearStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( today.isSame( dateValue.primaryEnd, 'day' ) ).toBe( true );
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getCurrentPeriod( 'year', 'previous_period' );

			expect(
				lastYearStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				todayLastYear.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getCurrentPeriod( 'year', 'previous_year' );
			const daysSoFar = today.diff( thisYearStart, 'days' );

			const lastYearEnd = lastYearStart.clone().add( daysSoFar, 'days' );

			expect(
				lastYearStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect( lastYearEnd.isSame( dateValue.secondaryEnd, 'day' ) ).toBe(
				true
			);
		} );
	} );
} );

describe( 'getLastPeriod', () => {
	it( 'should return a DateValue object with correct properties', () => {
		const dateValue = getLastPeriod( 'day', 'previous_period' );

		expect( dateValue.primaryStart ).toBeDefined();
		expect( dateValue.primaryEnd ).toBeDefined();
		expect( dateValue.secondaryStart ).toBeDefined();
		expect( dateValue.secondaryEnd ).toBeDefined();
	} );

	// day
	const yesterday = moment().subtract( 1, 'days' );
	const twoDaysAgo = moment().subtract( 2, 'days' );
	const yesterdayLastYear = moment()
		.subtract( 1, 'days' )
		.subtract( 1, 'years' );

	// week
	const lastWeekStart = moment().startOf( 'week' ).subtract( 1, 'week' );
	const lastWeekEnd = lastWeekStart.clone().endOf( 'week' );

	// month
	const lastMonthStart = moment().startOf( 'month' ).subtract( 1, 'month' );
	const lastMonthEnd = lastMonthStart.clone().endOf( 'month' );

	// quarter
	const lastQuarterStart = moment()
		.startOf( 'quarter' )
		.subtract( 1, 'quarter' );
	const lastQuarterEnd = lastQuarterStart.clone().endOf( 'quarter' );

	// year
	const lastYearStart = moment().startOf( 'year' ).subtract( 1, 'year' );
	const lastYearEnd = lastYearStart.clone().endOf( 'year' );
	const twoYearsAgoStart = moment().startOf( 'year' ).subtract( 2, 'year' );

	describe( 'day', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getLastPeriod( 'day', 'previous_period' );

			expect( yesterday.isSame( dateValue.primaryStart, 'day' ) ).toBe(
				true
			);
			expect( yesterday.isSame( dateValue.primaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getLastPeriod( 'day', 'previous_period' );

			expect( twoDaysAgo.isSame( dateValue.secondaryStart, 'day' ) ).toBe(
				true
			);
			expect( twoDaysAgo.isSame( dateValue.secondaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getLastPeriod( 'day', 'previous_year' );

			expect(
				yesterdayLastYear.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				yesterdayLastYear.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_week', () => {
			const dateValue = getLastPeriod( 'day', 'previous_week' );
			const yesterdayLastWeek = yesterday.clone().subtract( 1, 'week' );

			expect(
				yesterdayLastWeek.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				yesterdayLastWeek.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_month', () => {
			const dateValue = getLastPeriod( 'day', 'previous_month' );
			const yesterdayLastMonth = yesterday.clone().subtract( 1, 'month' );

			expect(
				yesterdayLastMonth.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				yesterdayLastMonth.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'week', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getLastPeriod( 'week', 'previous_period' );

			expect(
				lastWeekStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( lastWeekEnd.isSame( dateValue.primaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getLastPeriod( 'week', 'previous_period' );

			const twoWeeksAgoStart = lastWeekStart
				.clone()
				.subtract( 1, 'week' );
			const twoWeeksAgoEnd = twoWeeksAgoStart.clone().endOf( 'week' );

			expect(
				twoWeeksAgoStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				twoWeeksAgoEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getLastPeriod( 'week', 'previous_year' );

			// Last year weeks are aligned by calendar date not day of week.
			const lastWeekLastYearStart = lastWeekStart
				.clone()
				.subtract( 1, 'year' );
			const lastWeekLastYearEnd = lastWeekEnd
				.clone()
				.subtract( 1, 'year' );

			expect(
				lastWeekLastYearStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				lastWeekLastYearEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'month', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getLastPeriod( 'month', 'previous_period' );

			expect(
				lastMonthStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( lastMonthEnd.isSame( dateValue.primaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getLastPeriod( 'month', 'previous_period' );
			const daysDiff = lastMonthEnd.diff( lastMonthStart, 'days' );

			const twoMonthsAgoEnd = lastMonthStart
				.clone()
				.subtract( 1, 'days' );
			const twoMonthsAgoStart = twoMonthsAgoEnd
				.clone()
				.subtract( daysDiff, 'days' );

			expect(
				twoMonthsAgoStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				twoMonthsAgoEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getLastPeriod( 'month', 'previous_year' );

			const lastMonthkLastYearStart = lastMonthStart
				.clone()
				.subtract( 1, 'year' );
			const lastMonthkLastYearEnd = lastMonthkLastYearStart
				.clone()
				.endOf( 'month' );
			expect(
				lastMonthkLastYearStart.isSame(
					dateValue.secondaryStart,
					'day'
				)
			).toBe( true );
			expect(
				lastMonthkLastYearEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values on a leap year', () => {
			// Mock the current time as a year and month after a leap year month, March 2021.
			const dateNowSpy = jest
				.spyOn( Date, 'now' )
				.mockImplementation( () => 1615587095000 );

			const dateValue = getLastPeriod( 'month', 'previous_year' );

			expect( dateValue.secondaryEnd.date() ).toBe( 29 );

			dateNowSpy.mockRestore();
		} );
	} );

	describe( 'quarter', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getLastPeriod( 'quarter', 'previous_period' );

			expect(
				lastQuarterStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( lastQuarterEnd.isSame( dateValue.primaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getLastPeriod( 'quarter', 'previous_period' );
			const daysDiff = lastQuarterEnd.diff( lastQuarterStart, 'days' );

			const twoQuartersAgoEnd = lastQuarterStart
				.clone()
				.subtract( 1, 'days' );
			const twoQuartersAgoStart = twoQuartersAgoEnd
				.clone()
				.subtract( daysDiff, 'days' );

			expect(
				twoQuartersAgoStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				twoQuartersAgoEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getLastPeriod( 'quarter', 'previous_year' );
			const lastQuarterLastYearStart = lastQuarterStart
				.clone()
				.subtract( 1, 'year' );
			const lastQuarterLastYearEnd = lastQuarterLastYearStart
				.clone()
				.endOf( 'quarter' );

			expect(
				lastQuarterLastYearStart.isSame(
					dateValue.secondaryStart,
					'day'
				)
			).toBe( true );
			expect(
				lastQuarterLastYearEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );

	describe( 'year', () => {
		it( 'should return correct values for primary period', () => {
			const dateValue = getLastPeriod( 'year', 'previous_period' );

			expect(
				lastYearStart.isSame( dateValue.primaryStart, 'day' )
			).toBe( true );
			expect( lastYearEnd.isSame( dateValue.primaryEnd, 'day' ) ).toBe(
				true
			);
		} );

		it( 'should return correct values for previous_period', () => {
			const dateValue = getLastPeriod( 'year', 'previous_period' );
			const twoYearsAgoEnd = twoYearsAgoStart.clone().endOf( 'year' );

			expect(
				twoYearsAgoStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				twoYearsAgoEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );

		it( 'should return correct values for previous_year', () => {
			const dateValue = getLastPeriod( 'year', 'previous_year' );
			const twoYearsAgoEnd = twoYearsAgoStart.clone().endOf( 'year' );

			expect(
				twoYearsAgoStart.isSame( dateValue.secondaryStart, 'day' )
			).toBe( true );
			expect(
				twoYearsAgoEnd.isSame( dateValue.secondaryEnd, 'day' )
			).toBe( true );
		} );
	} );
} );

describe( 'start of week setting', () => {
	const originalSettings = getDateSettings();
	const originalDow = moment.localeData().firstDayOfWeek();

	afterEach( () => {
		setDateSettings( originalSettings );
		moment.updateLocale( moment.locale(), {
			week: { dow: originalDow },
		} );
	} );

	it( 'getCurrentPeriod should start the week on the day from the WordPress setting', () => {
		setDateSettings( {
			...originalSettings,
			l10n: { ...originalSettings.l10n, startOfWeek: 1 },
		} );

		const dateValue = getCurrentPeriod( 'week', 'previous_period' );

		expect( dateValue.primaryStart.day() ).toBe( 1 );
		expect( dateValue.primaryStart.isSameOrBefore( moment(), 'day' ) ).toBe(
			true
		);
	} );

	it( 'getLastPeriod should start and end the week on days from the WordPress setting', () => {
		setDateSettings( {
			...originalSettings,
			l10n: { ...originalSettings.l10n, startOfWeek: 3 },
		} );

		const dateValue = getLastPeriod( 'week', 'previous_period' );

		expect( dateValue.primaryStart.day() ).toBe( 3 );
		expect( dateValue.primaryEnd.day() ).toBe( 2 );
	} );

	it( 'should leave the moment default when the setting is invalid', () => {
		setDateSettings( {
			...originalSettings,
			l10n: {
				...originalSettings.l10n,
				startOfWeek: 7 as unknown as 0,
			},
		} );

		const dateValue = getCurrentPeriod( 'week', 'previous_period' );

		expect( dateValue.primaryStart.day() ).toBe( originalDow );
	} );
} );

describe( 'weekday names', () => {
	const HEBREW_WEEKDAYS_SHORT = [ 'א', 'ב', 'ג', 'ד', 'ה', 'ו', 'ש' ];
	const ENGLISH_WEEKDAYS_SHORT = [
		'Sun',
		'Mon',
		'Tue',
		'Wed',
		'Thu',
		'Fri',
		'Sat',
	];
	const ENGLISH_WEEKDAYS_MIN = [ 'Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa' ];
	const GERMAN_WEEKDAYS_SHORT = [
		'So.',
		'Mo.',
		'Di.',
		'Mi.',
		'Do.',
		'Fr.',
		'Sa.',
	];
	const GERMAN_WEEKDAYS_MIN = [ 'So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa' ];
	const RUSSIAN_WEEKDAYS_SHORT = [ 'вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб' ];

	/**
	 * Defines a locale and loads the package against it, on a moment of their
	 * own so the surrounding tests keep theirs. Without a `weekdaysMin` this is
	 * the shape WordPress leaves behind, and moment falls back to the English
	 * names.
	 *
	 * @param {Object} config - Locale configuration.
	 * @return {Object} - The locale data moment holds once the package loaded.
	 */
	function loadWithLocale( config: moment.LocaleSpecification ) {
		let localeData = moment.localeData();

		jest.isolateModules( () => {
			/* eslint-disable @typescript-eslint/no-require-imports -- isolateModules only tracks synchronous requires. */
			const momentLib = require( 'moment' );

			momentLib.defineLocale( 'test_locale', config );
			require( '../index' );
			/* eslint-enable @typescript-eslint/no-require-imports */

			localeData = momentLib.localeData();
		} );

		return localeData;
	}

	it( 'should fill in the missing weekdaysMin from the translated short names', () => {
		const localeData = loadWithLocale( {
			weekdaysShort: HEBREW_WEEKDAYS_SHORT,
		} );

		expect( localeData.weekdaysMin() ).toEqual( HEBREW_WEEKDAYS_SHORT );
	} );

	it( 'should keep the rest of the locale data untouched', () => {
		const localeData = loadWithLocale( {
			weekdaysShort: HEBREW_WEEKDAYS_SHORT,
			longDateFormat: {
				L: 'DD/MM/YYYY',
				LL: 'D [ב]MMMM YYYY',
				LLL: 'D [ב]MMMM YYYY HH:mm',
				LLLL: 'dddd, D [ב]MMMM YYYY HH:mm',
				LT: 'HH:mm',
				LTS: 'HH:mm:ss',
			},
		} );

		expect( localeData.weekdaysMin() ).toEqual( HEBREW_WEEKDAYS_SHORT );
		expect( localeData.longDateFormat( 'L' ) ).toBe( 'DD/MM/YYYY' );
		expect( localeData.longDateFormat( 'LL' ) ).toBe( 'D [ב]MMMM YYYY' );
		expect( localeData.weekdaysShort() ).toEqual( HEBREW_WEEKDAYS_SHORT );
	} );

	it( 'should leave an English locale on the moment fallback', () => {
		const localeData = loadWithLocale( {
			weekdaysShort: ENGLISH_WEEKDAYS_SHORT,
		} );

		expect( localeData.weekdaysMin() ).toEqual( ENGLISH_WEEKDAYS_MIN );
	} );

	it( 'should keep the weekdaysMin something else already supplied', () => {
		const localeData = loadWithLocale( {
			weekdaysShort: GERMAN_WEEKDAYS_SHORT,
			weekdaysMin: GERMAN_WEEKDAYS_MIN,
		} );

		expect( localeData.weekdaysMin() ).toEqual( GERMAN_WEEKDAYS_MIN );
	} );

	it( 'should leave a locale that holds its short names in another shape alone', () => {
		const localeData = loadWithLocale( {
			weekdaysShort: {
				format: RUSSIAN_WEEKDAYS_SHORT,
				standalone: RUSSIAN_WEEKDAYS_SHORT,
			} as unknown as string[],
		} );

		expect( localeData.weekdaysMin() ).toEqual( ENGLISH_WEEKDAYS_MIN );
	} );
} );

describe( 'getRangeLabel', () => {
	it( 'should return correct string for dates on the same day', () => {
		const label = getRangeLabel(
			moment( '2018-04-15' ),
			moment( '2018-04-15' )
		);
		expect( label ).toBe( 'Apr 15, 2018' );
	} );

	it( 'should return correct string for dates in the same month', () => {
		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);
		expect( label ).toBe( 'Apr 1 - 15, 2018' );
	} );

	it( 'should return correct string for dates in the same year, but different months', () => {
		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-05-15' )
		);
		expect( label ).toBe( 'Apr 1 - May 15, 2018' );
	} );

	it( 'should return correct string for dates in different years', () => {
		const label = getRangeLabel(
			moment( '2017-04-01' ),
			moment( '2018-05-15' )
		);
		expect( label ).toBe( 'Apr 1, 2017 - May 15, 2018' );
	} );

	it( 'should fall back to the shared month when the format holds no day token', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'YYYY年M月' );

		const label = getRangeLabel(
			moment( '2024-10-01' ),
			moment( '2024-10-31' )
		);

		expect( label ).toBe( '2024年10月' );
	} );

	it( 'should keep the range when the format uses a localized format token', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'LL' );

		const label = getRangeLabel(
			moment( '2024-10-01' ),
			moment( '2024-10-31' )
		);

		expect( label ).toBe( 'October 1 - 31, 2024' );
	} );

	it( 'should keep the range when the format uses an abbreviated localized format token', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'll' );

		const label = getRangeLabel(
			moment( '2024-10-01' ),
			moment( '2024-10-31' )
		);

		expect( label ).toBe( 'Oct 1 - 31, 2024' );
	} );

	it( 'should leave a bracketed localized format token alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '[LL] MMM D, YYYY' );

		const label = getRangeLabel(
			moment( '2024-10-01' ),
			moment( '2024-10-31' )
		);

		expect( label ).toBe( 'LL Oct 1 - 31, 2024' );
	} );

	it( 'should leave a backslash escaped localized format token alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '\\LL MMM D, YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'LL Oct 1 - 31, 2024' );

		( __ as jest.Mock ).mockReturnValueOnce( '\\L\\L MMM D, YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'LL Oct 1 - 31, 2024' );
	} );

	it( 'should keep the zero padding a "DD" format asks for', () => {
		// Mirrors the Serbian translation of the format.
		( __ as jest.Mock ).mockReturnValueOnce( 'DD. MMM YYYY.' );

		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);

		expect( label ).toBe( '01 - 15. Apr 2018.' );
	} );

	it( 'should keep the ordinal a "Do" format asks for', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'MMM Do, YYYY' );

		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);

		expect( label ).toBe( 'Apr 1st - 15th, 2018' );
	} );

	it( 'should leave a bracketed day literal alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '[Day] MMM D, YYYY' );

		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);

		expect( label ).toBe( 'Day Apr 1 - 15, 2018' );
	} );

	it( 'should leave a bracketed month literal alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '[MMMM] MMM D, YYYY' );

		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);

		expect( label ).toBe( 'MMMM Apr 1 - 15, 2018' );
	} );

	it( 'should leave a backslash escaped day literal alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '\\D MMM D, YYYY' );

		const label = getRangeLabel(
			moment( '2018-04-01' ),
			moment( '2018-04-15' )
		);

		expect( label ).toBe( 'D Apr 1 - 15, 2018' );
	} );

	it( 'should not mistake day of year tokens for the day of month', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'DDDD, YYYY' );

		expect(
			getRangeLabel( moment( '2018-04-01' ), moment( '2018-04-15' ) )
		).toBe( '091, 2018' );

		( __ as jest.Mock ).mockReturnValueOnce( 'DDDo, YYYY' );

		expect(
			getRangeLabel( moment( '2018-04-01' ), moment( '2018-04-15' ) )
		).toBe( '91st, 2018' );
	} );

	describe( 'with a locale whose month names contain digits', () => {
		// Mirrors moment's Japanese locale, which renders October as "10月".
		const monthNames = Array.from(
			{ length: 12 },
			( _, index ) => `${ index + 1 }月`
		);
		let originalLocale: string;

		beforeAll( () => {
			originalLocale = moment.locale();
			moment.defineLocale( 'digit-months', {
				months: monthNames,
				monthsShort: monthNames,
			} );
			moment.locale( 'digit-months' );
		} );

		afterAll( () => {
			moment.locale( originalLocale );
		} );

		it( 'should not expand the day range inside the month name', () => {
			const label = getRangeLabel(
				moment( '2024-10-01' ),
				moment( '2024-10-31' )
			);
			expect( label ).toBe( '10月 1 - 31, 2024' );
		} );

		it( 'should not expand the day range inside a month name sharing the day digits', () => {
			const label = getRangeLabel(
				moment( '2024-12-12' ),
				moment( '2024-12-31' )
			);
			expect( label ).toBe( '12月 12 - 31, 2024' );
		} );

		it( 'should leave single day, cross month and cross year labels alone', () => {
			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-01' ) )
			).toBe( '10月 1, 2024' );
			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-12-31' ) )
			).toBe( '10月 1 - 12月 31, 2024' );
			expect(
				getRangeLabel( moment( '2023-10-01' ), moment( '2024-12-31' ) )
			).toBe( '10月 1, 2023 - 12月 31, 2024' );
		} );
	} );

	describe( 'with a locale that renders non-Latin digits', () => {
		// Mirrors moment's Arabic locale, which maps digits when formatting.
		const arabicDigits = [
			'٠',
			'١',
			'٢',
			'٣',
			'٤',
			'٥',
			'٦',
			'٧',
			'٨',
			'٩',
		];
		const monthNames = [
			'يناير',
			'فبراير',
			'مارس',
			'أبريل',
			'مايو',
			'يونيو',
			'يوليو',
			'أغسطس',
			'سبتمبر',
			'أكتوبر',
			'نوفمبر',
			'ديسمبر',
		];
		let originalLocale: string;

		beforeAll( () => {
			originalLocale = moment.locale();
			moment.defineLocale( 'non-latin-digits', {
				months: monthNames,
				monthsShort: monthNames,
				postformat: ( value: string ) =>
					value.replace(
						/\d/g,
						( digit ) => arabicDigits[ Number( digit ) ]
					),
			} );
			moment.locale( 'non-latin-digits' );
		} );

		afterAll( () => {
			moment.locale( originalLocale );
		} );

		it( 'should keep both ends of the range', () => {
			const label = getRangeLabel(
				moment( '2024-10-01' ),
				moment( '2024-10-31' )
			);
			expect( label ).toBe( 'أكتوبر ١ - ٣١, ٢٠٢٤' );
		} );

		it( 'should leave a single day label alone', () => {
			const label = getRangeLabel(
				moment( '2024-10-01' ),
				moment( '2024-10-01' )
			);
			expect( label ).toBe( 'أكتوبر ١, ٢٠٢٤' );
		} );
	} );
	it( 'should leave a whole backslash escaped token alone', () => {
		( __ as jest.Mock ).mockReturnValueOnce( '\\MMMM MMM D, YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'MMMM Oct 1 - 31, 2024' );

		( __ as jest.Mock ).mockReturnValueOnce( '\\DD MMM D, YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'DD Oct 1 - 31, 2024' );

		( __ as jest.Mock ).mockReturnValueOnce( '\\DDDo MMM D, YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'DDDo Oct 1 - 31, 2024' );
	} );

	it( 'should escape no more of a backslashed day run than moment does', () => {
		// Moment reads "\DDDDD" as an escaped "DDDD" and a live day of month
		// token, so the fifth "D" still carries the range.
		( __ as jest.Mock ).mockReturnValueOnce( '\\DDDDD MMM YYYY' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'DDDD1 - 31 Oct 2024' );
	} );

	it( 'should render a weekday from the start of the range', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'ddd, MMM D, YYYY' );

		// Oct 1 2024 is a Tuesday, Oct 31 a Thursday.
		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'Tue, Oct 1 - 31, 2024' );
	} );

	it( 'should render a week number from the start of the range', () => {
		( __ as jest.Mock ).mockReturnValueOnce( 'MMM D, YYYY [w]w' );

		expect(
			getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
		).toBe( 'Oct 1 - 31, 2024 w40' );
	} );

	describe( 'with a locale that inflects the month name', () => {
		// Moment picks the genitive month name over the nominative one by
		// testing the format string for a day token next to the month one, and
		// locales disagree on how: some rely on moment's own regex, some ship a
		// stricter one, and some replace the month names with a function that
		// tests the format itself. Each is covered here because a format string
		// that stops matching renders the wrong grammatical form.
		const genitive = Array.from(
			{ length: 12 },
			( _, index ) => `month${ index + 1 }-genitive`
		);
		const nominative = Array.from(
			{ length: 12 },
			( _, index ) => `month${ index + 1 }-nominative`
		);
		let originalLocale: string;

		beforeAll( () => {
			originalLocale = moment.locale();
		} );

		afterEach( () => {
			moment.locale( originalLocale );
		} );

		it( "should keep the genitive month name of moment's own format test", () => {
			moment.defineLocale( 'inflected-months', {
				months: { format: genitive, standalone: nominative },
				monthsShort: { format: genitive, standalone: nominative },
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'D MMMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 month10-genitive 2024' );
		} );

		it( 'should keep the genitive month name of a locale that allows only whitespace before the month', () => {
			// Mirrors the Catalan locale's stricter `isFormat`.
			moment.defineLocale( 'inflected-months-strict', {
				months: {
					format: genitive,
					standalone: nominative,
					isFormat: /D[oD]?(\s)+MMMM/,
				},
				monthsShort: { format: genitive, standalone: nominative },
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'D MMMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 month10-genitive 2024' );
		} );

		it( 'should keep the genitive month name of a locale that tests the format itself', () => {
			// Mirrors the Polish locale, which resolves month names in code.
			moment.defineLocale( 'inflected-months-fn', {
				months: ( monthMoment, format ) =>
					( /D MMMM/.test( format || '' ) ? genitive : nominative )[
						monthMoment.month()
					],
				monthsShort: { format: genitive, standalone: nominative },
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'D MMMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 month10-genitive 2024' );
		} );

		it( 'should keep the genitive short month name of a "MMM" format', () => {
			const shortGenitive = Array.from(
				{ length: 12 },
				( _, index ) => `short${ index + 1 }-genitive`
			);
			const shortNominative = Array.from(
				{ length: 12 },
				( _, index ) => `short${ index + 1 }-nominative`
			);
			moment.defineLocale( 'inflected-months-abbreviated', {
				months: { format: genitive, standalone: nominative },
				monthsShort: {
					format: shortGenitive,
					standalone: shortNominative,
				},
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'D MMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 short10-genitive 2024' );
		} );

		it( 'should keep the genitive month name behind a localized format token', () => {
			// The WOOAIRR-105 shape itself: the translation resolves to a
			// localized token, and only its expansion reveals the day sitting
			// next to the month.
			moment.defineLocale( 'inflected-months-localized', {
				months: { format: genitive, standalone: nominative },
				monthsShort: { format: genitive, standalone: nominative },
				longDateFormat: {
					LT: 'HH:mm',
					LTS: 'HH:mm:ss',
					L: 'DD/MM/YYYY',
					LL: 'D MMMM YYYY',
					LLL: 'D MMMM YYYY HH:mm',
					LLLL: 'dddd, D MMMM YYYY HH:mm',
				},
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'LL' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 month10-genitive 2024' );
		} );

		it( 'should keep the nominative month name when the format holds no day token', () => {
			moment.defineLocale( 'inflected-months-standalone', {
				months: { format: genitive, standalone: nominative },
				monthsShort: { format: genitive, standalone: nominative },
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'MMMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( 'month10-nominative 2024' );
		} );
	} );

	describe( 'with a locale that inflects the weekday name', () => {
		// Mirrors the Ukrainian locale, which renders the genitive weekday
		// whenever a bracketed literal precedes "dddd" - exactly the shape the
		// month and day substitutions leave behind.
		const weekdayGenitive = Array.from(
			{ length: 7 },
			( _, index ) => `weekday${ index }-genitive`
		);
		const weekdayNominative = Array.from(
			{ length: 7 },
			( _, index ) => `weekday${ index }-nominative`
		);
		const weekdays = ( dayMoment: moment.Moment, format?: string ) =>
			( /\] ?dddd/.test( format || '' )
				? weekdayGenitive
				: weekdayNominative )[ dayMoment.day() ];
		let originalLocale: string;

		beforeAll( () => {
			originalLocale = moment.locale();
		} );

		afterEach( () => {
			moment.locale( originalLocale );
		} );

		it( 'should keep the nominative weekday after the month name', () => {
			moment.defineLocale( 'inflected-weekdays', { weekdays } );
			( __ as jest.Mock ).mockReturnValueOnce( 'MMM dddd D YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( 'Oct weekday2-nominative 1 - 31 2024' );
		} );

		it( 'should keep the nominative weekday after the day of month', () => {
			moment.defineLocale( 'inflected-weekdays-after-day', { weekdays } );
			( __ as jest.Mock ).mockReturnValueOnce( 'D dddd MMM YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( '1 - 31 weekday2-nominative Oct 2024' );
		} );

		it( 'should keep the genitive weekday of a format that asks for it', () => {
			moment.defineLocale( 'inflected-weekdays-literal', { weekdays } );
			( __ as jest.Mock ).mockReturnValueOnce( '[у] dddd, MMM D, YYYY' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( 'у weekday2-genitive, Oct 1 - 31, 2024' );
		} );
	} );

	describe( 'with a locale that nests localized format tokens', () => {
		// `loadLocaleData` below builds "LLL" from a translation that still
		// holds "LT", so on a real site an expansion can itself hold a
		// localized token and a single pass is not enough.
		let originalLocale: string;

		beforeAll( () => {
			originalLocale = moment.locale();
		} );

		afterEach( () => {
			moment.locale( originalLocale );
		} );

		it( 'should expand a localized format token that expands to another', () => {
			moment.defineLocale( 'nested-long-formats', {
				longDateFormat: {
					LT: 'HH:mm',
					LTS: 'HH:mm:ss',
					L: 'MM/DD/YYYY',
					LL: 'LLL',
					LLL: 'MMMM D, YYYY',
					LLLL: 'dddd, MMMM D, YYYY',
				},
			} );
			( __ as jest.Mock ).mockReturnValueOnce( 'LL' );

			expect(
				getRangeLabel( moment( '2024-10-01' ), moment( '2024-10-31' ) )
			).toBe( 'October 1 - 31, 2024' );
		} );
	} );
} );

describe( 'getShortDateFormat', () => {
	const translateShortDateFormat = ( translation: string ) =>
		( __ as jest.Mock ).mockImplementation( ( text: string ) =>
			text === 'MM/DD/YYYY' ? translation : text
		);

	afterEach( () => {
		( __ as jest.Mock ).mockImplementation( ( text: string ) => text );
	} );

	it.each( [
		[ 'MM/DD/YYYY', 'MM/DD/YYYY' ],
		[ 'DD/MM/YYYY', 'DD/MM/YYYY' ],
		[ 'DD.MM.YYYY', 'DD.MM.YYYY' ],
		[ 'YYYY-MM-DD', 'YYYY-MM-DD' ],
		// Strict parsing rejects "09" for "M", so single tokens are padded.
		[ 'D/M/YYYY', 'DD/MM/YYYY' ],
		[ 'D. M. YYYY', 'DD. MM. YYYY' ],
		[ '[D] D/M/YYYY', '[D] DD/MM/YYYY' ],
		[ 'D/M/YYYY \\D', 'DD/MM/YYYY \\D' ],
		[ 'Do MMM YYYY', 'Do MMM YYYY' ],
		// Translations from real language packs that aren't Moment.js formats.
		[ 'MM/DD/RRRR', 'MM/DD/YYYY' ],
		[ 'JJ/MM/AAAA', 'MM/DD/YYYY' ],
		[ 'KK/PP/AAAA', 'MM/DD/YYYY' ],
		[ 'MM/DD/AAAA', 'MM/DD/YYYY' ],
		[ 'MM/DD/VVVV', 'MM/DD/YYYY' ],
		[ 'dd/mm/aaaa', 'MM/DD/YYYY' ],
		[ 'મમ/દદ/વવવવ', 'MM/DD/YYYY' ],
		[ 'DD/MM', 'MM/DD/YYYY' ],
		[ 'DD/YYYY', 'MM/DD/YYYY' ],
		[ 'MM/YYYY', 'MM/DD/YYYY' ],
		// Localized tokens would make loadLocaleData() define "L" as itself.
		[ 'L', 'MM/DD/YYYY' ],
		[ 'l', 'MM/DD/YYYY' ],
		[ 'LL', 'MM/DD/YYYY' ],
		[ 'DD/MM/YYYY LT', 'MM/DD/YYYY' ],
		[ 'DD/MM/YYYY [L]', 'DD/MM/YYYY [L]' ],
	] )( 'returns %s as %s', ( translation, expected ) => {
		translateShortDateFormat( translation );
		expect( getShortDateFormat() ).toBe( expected );
	} );

	describe( 'with a store country', () => {
		const originalWcSettings = window.wcSettings;

		afterEach( () => {
			window.wcSettings = originalWcSettings;
		} );

		it.each( [
			// Untranslated.
			[ 'PT', 'MM/DD/YYYY', 'YYYY-MM-DD' ],
			[ 'CA:ON', 'MM/DD/YYYY', 'YYYY-MM-DD' ],
			// Padding makes this the US format, so it's treated as untranslated.
			[ 'GB', 'M/D/YYYY', 'YYYY-MM-DD' ],
			// Translations that aren't usable Moment.js formats.
			[ 'CZ', 'MM/DD/RRRR', 'YYYY-MM-DD' ],
			[ 'FR', 'L', 'YYYY-MM-DD' ],
			[ 'US', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'US:CA', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'US:CA', 'MM/DD/RRRR', 'MM/DD/YYYY' ],
			// US territories are separate countries in WooCommerce.
			[ 'AS', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'GU', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'MP', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'PR', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'UM', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ 'VI', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			[ '', 'MM/DD/YYYY', 'MM/DD/YYYY' ],
			// Usable translations win whatever the store country is.
			[ 'DE:DE-BE', 'DD.MM.YYYY', 'DD.MM.YYYY' ],
			[ 'US:CA', 'DD/MM/YYYY', 'DD/MM/YYYY' ],
		] )(
			'for a store in "%s", returns %s as %s',
			( country, translation, expected ) => {
				window.wcSettings = {
					admin: {
						preloadSettings: {
							general: { woocommerce_default_country: country },
						},
					},
				};
				translateShortDateFormat( translation );
				expect( getShortDateFormat() ).toBe( expected );
			}
		);
	} );

	it( 'validates month names with the current locale', () => {
		const originalLocale = moment.locale();
		moment.defineLocale( 'xx-short-date', {
			monthsShort:
				'sij_velj_ožu_tra_svi_lip_srp_kol_ruj_lis_stu_pro'.split( '_' ),
		} );
		translateShortDateFormat( 'D MMM YYYY' );

		const format = getShortDateFormat();
		moment.locale( originalLocale );
		moment.updateLocale( 'xx-short-date', null );

		expect( format ).toBe( 'DD MMM YYYY' );
	} );

	it( 'parses padded and formats padded dates for a single-token translation', () => {
		translateShortDateFormat( 'D/M/YYYY' );
		const format = getShortDateFormat();

		expect(
			toMoment( format, '25/09/2026' )?.format( isoDateFormat )
		).toBe( '2026-09-25' );
		expect(
			toMoment( format, '05/10/2026' )?.format( isoDateFormat )
		).toBe( '2026-10-05' );
		expect( moment( '2026-10-05' ).format( format ) ).toBe( '05/10/2026' );
	} );
} );

describe( 'loadLocaleData', () => {
	const originalLocale = {
		siteLocale: 'en_US',
		userLocale: 'en_US',
	};
	beforeEach( () => {
		// Reset to default settings
		loadLocaleData( originalLocale );
	} );

	it( 'should load locale data on user locale', () => {
		// initialize locale. Gutenberg normally does this, but not in test environment.
		moment.locale( 'fr_FR', {} );

		const weekdaysShort = [
			'dim',
			'lun',
			'mar',
			'mer',
			'jeu',
			'ven',
			'sam',
		];

		loadLocaleData( {
			userLocale: 'fr_FR',
			weekdaysShort,
		} );
		expect( moment.localeData().weekdaysMin() ).toEqual( weekdaysShort );
	} );

	it( 'falls back to MM/DD/YYYY for "L" when the translation is not a Moment.js format', () => {
		moment.locale( 'cs_CZ', {} );
		( __ as jest.Mock ).mockImplementation( ( text: string ) =>
			text === 'MM/DD/YYYY' ? 'MM/DD/RRRR' : text
		);

		loadLocaleData( { userLocale: 'cs_CZ' } );

		( __ as jest.Mock ).mockImplementation( ( text: string ) => text );
		expect( moment.localeData().longDateFormat( 'L' ) ).toBe(
			'MM/DD/YYYY'
		);
	} );
} );

describe( 'getCurrentDates', () => {
	it( 'should return a correctly shaped object', () => {
		const query = {};
		const currentDates = getCurrentDates( query );

		expect( currentDates.primary ).toBeDefined();
		expect( typeof currentDates.primary.label ).toBe( 'string' );
		expect( typeof currentDates.primary.range ).toBe( 'string' );
		expect( moment.isMoment( currentDates.primary.after ) ).toBe( true );
		expect( moment.isMoment( currentDates.primary.before ) ).toBe( true );

		expect( currentDates.secondary ).toBeDefined();
		expect( typeof currentDates.secondary.label ).toBe( 'string' );
		expect( typeof currentDates.secondary.range ).toBe( 'string' );
		expect( moment.isMoment( currentDates.secondary.after ) ).toBe( true );
		expect( moment.isMoment( currentDates.secondary.before ) ).toBe( true );
	} );

	it( 'should apply a custom default date range saved in the settings', () => {
		const { primary, secondary } = getCurrentDates(
			{},
			'period=custom&amp;compare=previous_year&amp;after=2024-03-01&amp;before=2024-03-31'
		);

		expect( primary.after.format( isoDateFormat ) ).toBe( '2024-03-01' );
		expect( primary.before.format( isoDateFormat ) ).toBe( '2024-03-31' );
		expect( secondary.after.format( isoDateFormat ) ).toBe( '2023-03-01' );
		expect( secondary.before.format( isoDateFormat ) ).toBe( '2023-03-31' );
	} );

	it.each( [ 'extra=x&extra[a]=b', 'period[a]=b' ] )(
		'should keep the saved date range when it also contains %s',
		( extra ) => {
			const savedRange = 'period=last_week&compare=previous_period';
			const expected = getCurrentDates( {
				period: 'last_week',
				compare: 'previous_period',
			} );

			expect(
				getCurrentDates( {}, `${ savedRange }&${ extra }` )
			).toEqual( expected );
		}
	);

	it( 'should use the last value when the saved date range repeats a parameter', () => {
		const expected = getCurrentDates( {
			period: 'last_week',
			compare: 'previous_period',
		} );

		expect(
			getCurrentDates(
				{},
				'period=today&compare=previous_period&period=last_week'
			)
		).toEqual( expected );
	} );

	it( 'should correctly apply default values', () => {
		const query = {};
		const today = moment().format( isoDateFormat );
		const startOfMonth = moment()
			.startOf( 'month' )
			.format( isoDateFormat );
		const startOfMonthYearAgo = moment()
			.startOf( 'month' )
			.subtract( 1, 'year' )
			.format( isoDateFormat );
		const todayLastYear = moment()
			.subtract( 1, 'year' )
			.format( isoDateFormat );
		const currentDates = getCurrentDates( query );

		// Ensure default period is 'month'
		expect( currentDates.primary.after.format( isoDateFormat ) ).toBe(
			startOfMonth
		);
		expect( currentDates.primary.before.format( isoDateFormat ) ).toBe(
			today
		);

		// Ensure default compare is `previous_period`
		expect( currentDates.secondary.after.format( isoDateFormat ) ).toBe(
			startOfMonthYearAgo
		);
		expect( currentDates.secondary.before.format( isoDateFormat ) ).toBe(
			todayLastYear
		);
	} );

	it( 'should compare a custom range to the same dates in the previous month', () => {
		const currentDates = getCurrentDates( {
			period: 'custom',
			compare: 'previous_month',
			after: '2026-03-31',
			before: '2026-03-31',
		} );

		expect( currentDates.secondary.label ).toBe( 'Same date last month' );
		expect( currentDates.secondary.after.format( isoDateFormat ) ).toBe(
			'2026-02-28'
		);
		expect( currentDates.secondary.before.format( isoDateFormat ) ).toBe(
			'2026-02-28'
		);
	} );
} );

describe( 'getComparePeriods', () => {
	const values = ( period: string, after?: string, before?: string ) =>
		getComparePeriods(
			period,
			after ? moment( after ) : null,
			before ? moment( before ) : null
		).map( ( { value, label } ) => `${ value }: ${ label }` );

	it( 'should offer the same unit and larger units for a day', () => {
		const dayOptions = [
			'previous_period: Previous day',
			'previous_week: Same day last week',
			'previous_month: Same date last month',
			'previous_year: Same date last year',
			'previous_year_match_day_of_week: Same weekday last year',
		];
		expect( values( 'today' ) ).toEqual( dayOptions );
		expect( values( 'yesterday' ) ).toEqual( dayOptions );
		expect( values( 'custom', '2026-09-01', '2026-09-01' ) ).toEqual(
			dayOptions
		);
	} );

	it( 'should not offer options that repeat the previous period', () => {
		expect( values( 'last_week' ) ).toEqual( [
			'previous_period: Previous week',
			'previous_year: Same dates last year',
			'previous_year_match_day_of_week: Same weekdays last year',
		] );
		expect( values( 'month' ) ).toEqual( [
			'previous_period: Previous period',
			'previous_year: Same month last year',
		] );
		expect( values( 'quarter' ) ).toEqual( [
			'previous_period: Previous period',
			'previous_year: Same quarter last year',
		] );
		expect( values( 'last_year' ) ).toEqual( [
			'previous_period: Previous year',
		] );
	} );

	it( 'should offer range-specific options for every preset except custom', () => {
		presetValues
			.filter( ( { value } ) => value !== 'custom' )
			.forEach( ( { value } ) => {
				expect( getComparePeriods( value ) ).not.toBe( periods );
			} );
	} );

	it( 'should offer generic options for a multi-day custom range', () => {
		expect( values( 'custom', '2026-09-01', '2026-09-10' ) ).toEqual( [
			'previous_period: Previous period',
			'previous_year: Previous year',
		] );
	} );
} );

describe( 'getDateParamsFromQuery', () => {
	it( 'should fall back to previous_period when compare is not offered for the period', () => {
		expect(
			getDateParamsFromQuery( {
				period: 'year',
				compare: 'previous_month',
			} ).compare
		).toBe( 'previous_period' );
	} );

	it( 'should fall back to previous_period for a default range that is not offered', () => {
		expect(
			getDateParamsFromQuery( {}, 'period=year&compare=previous_year' )
				.compare
		).toBe( 'previous_period' );
	} );

	it( 'should keep a compare value that is offered for the period', () => {
		expect(
			getDateParamsFromQuery( {
				period: 'today',
				compare: 'previous_week',
			} ).compare
		).toBe( 'previous_week' );
	} );
} );

describe( 'validateDateInputForRange', () => {
	const dateFormat = 'YYYY-MM-DD';

	it( 'should return a valid date in Moment object', () => {
		const validated = validateDateInputForRange(
			'after',
			'2018-04-15',
			null,
			null,
			dateFormat
		);
		expect( moment.isMoment( validated.date ) ).toBe( true );
		expect( validated.error ).toBe( undefined );
	} );

	it( 'should return a null date on invalid date string', () => {
		const validated = validateDateInputForRange(
			'after',
			'BAd-2018-Date-Format/15/4',
			null,
			null,
			dateFormat
		);
		expect( validated.date ).toBe( null );
		expect( validated.error ).toBe( dateValidationMessages.invalid );
	} );

	it( 'should return a correct error for a date in the future', () => {
		const futureDateString = moment()
			.add( 1, 'months' )
			.format( dateFormat );
		const validated = validateDateInputForRange(
			'after',
			futureDateString,
			null,
			null,
			dateFormat
		);
		expect( validated.date ).toBe( null );
		expect( validated.error ).toBe( dateValidationMessages.future );
	} );

	it( 'should return a correct error for start', () => {
		const futureDateString = moment()
			.add( 1, 'months' )
			.format( dateFormat );
		const validated = validateDateInputForRange(
			'after',
			futureDateString,
			null,
			null,
			dateFormat
		);
		expect( validated.date ).toBe( null );
		expect( validated.error ).toBe( dateValidationMessages.future );
	} );

	it( 'should return a correct error for start after end', () => {
		const end = moment().subtract( 5, 'months' );
		const value = end.clone().add( 1, 'months' ).format( dateFormat );
		const validated = validateDateInputForRange(
			'after',
			value,
			end,
			null,
			dateFormat
		);
		expect( validated.date ).toBe( null );
		expect( validated.error ).toBe( dateValidationMessages.startAfterEnd );
	} );

	it( 'should return a correct error for end after start', () => {
		const start = moment().subtract( 5, 'months' );
		const value = start
			.clone()
			.subtract( 1, 'months' )
			.format( dateFormat );
		const validated = validateDateInputForRange(
			'before',
			value,
			null,
			start,
			dateFormat
		);
		expect( validated.date ).toBe( null );
		expect( validated.error ).toBe( dateValidationMessages.endBeforeStart );
	} );
} );

describe( 'getDateDifferenceInDays', () => {
	it( 'should calculate the day difference between two dates', () => {
		const difference = getDateDifferenceInDays(
			'2018-08-22',
			'2018-05-22'
		);
		expect( difference ).toBe( 92 );
	} );
} );

describe( 'secondary range shift', () => {
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'is a year shift for previous year and for the year presets, an offset otherwise', () => {
		jest.useFakeTimers().setSystemTime( new Date( '2025-03-15T12:00:00' ) );

		expect( getLastPeriod( 'month', 'previous_year' ).secondaryShift ).toBe(
			'year'
		);
		expect(
			getCurrentPeriod( 'week', 'previous_year' ).secondaryShift
		).toBe( 'year' );
		expect(
			getLastPeriod( 'year', 'previous_period' ).secondaryShift
		).toBe( 'year' );
		expect(
			getCurrentPeriod( 'year', 'previous_period' ).secondaryShift
		).toBe( 'year' );
		expect(
			getLastPeriod( 'month', 'previous_period' ).secondaryShift
		).toBe( 'offset' );
		expect(
			getCurrentPeriod( 'quarter', 'previous_period' ).secondaryShift
		).toBe( 'offset' );
	} );

	it( 'is an offset for the week and month shifted compare options', () => {
		jest.useFakeTimers().setSystemTime( new Date( '2025-03-15T12:00:00' ) );

		expect(
			getCurrentPeriod( 'day', 'previous_week' ).secondaryShift
		).toBe( 'offset' );
		expect( getLastPeriod( 'day', 'previous_month' ).secondaryShift ).toBe(
			'offset'
		);
		expect(
			getCurrentDates( {
				period: 'custom',
				compare: 'previous_month',
				after: '2025-03-15',
				before: '2025-03-15',
			} ).secondary.shift
		).toBe( 'offset' );
	} );

	it( 'shifts the weekday-aligned year back 52 weeks, onto the same weekday', () => {
		jest.useFakeTimers().setSystemTime( new Date( '2025-03-15T12:00:00' ) );
		const compare = 'previous_year_match_day_of_week';
		const ranges = [
			getCurrentPeriod( 'day', compare ),
			getLastPeriod( 'day', compare ),
			getCurrentPeriod( 'week', compare ),
			getLastPeriod( 'week', compare ),
		];

		ranges.forEach( ( range ) => {
			expect(
				range.primaryStart.diff( range.secondaryStart, 'days' )
			).toBe( 364 );
			expect( range.secondaryStart.day() ).toBe(
				range.primaryStart.day()
			);
			expect( range.secondaryShift ).toBe( 'offset' );
		} );

		const { secondary } = getCurrentDates( {
			period: 'custom',
			compare,
			after: '2025-03-15',
			before: '2025-03-15',
		} );
		expect( secondary.after.format( isoDateFormat ) ).toBe( '2024-03-16' );
		expect( secondary.label ).toBe( 'Same weekday last year' );
	} );

	it( 'ends a year shifted current period on the same calendar day a year earlier', () => {
		jest.useFakeTimers().setSystemTime( new Date( '2025-06-15T12:00:00' ) );
		const { secondaryStart, secondaryEnd } = getCurrentPeriod(
			'year',
			'previous_year'
		);
		expect( secondaryStart.format( isoDateFormat ) ).toBe( '2024-01-01' );
		expect( secondaryEnd.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe(
			'2024-06-15 23:59:59'
		);
	} );

	it( 'keeps the previous period of the last year on the store clock around New Year', () => {
		// 09:30 UTC on 1st January: every browser zone east of -09:30 is
		// already in 2027 while a Honolulu store is still on 31st December.
		jest.useFakeTimers().setSystemTime(
			new Date( '2027-01-01T09:30:00Z' )
		);
		const previousWcSettings = global.window.wcSettings;
		global.window.wcSettings = {
			...previousWcSettings,
			timeZone: 'Pacific/Honolulu',
		};

		try {
			const { primaryStart, secondaryStart, secondaryEnd } =
				getLastPeriod( 'year', 'previous_period' );
			expect( primaryStart.format( isoDateFormat ) ).toBe( '2025-01-01' );
			expect( secondaryStart.format( isoDateFormat ) ).toBe(
				'2024-01-01'
			);
			expect( secondaryEnd.format( 'YYYY-MM-DD HH:mm:ss' ) ).toBe(
				'2024-12-31 23:59:59'
			);
		} finally {
			global.window.wcSettings = previousWcSettings;
		}
	} );

	it( 'is exposed on the secondary date picker options', () => {
		jest.useFakeTimers().setSystemTime( new Date( '2026-09-09T12:00:00' ) );
		expect(
			getCurrentDates( {
				period: 'last_year',
				compare: 'previous_period',
			} ).secondary.shift
		).toBe( 'year' );

		const custom = {
			period: 'custom',
			after: '2024-12-01',
			before: '2025-12-01',
		};

		expect(
			getCurrentDates( { ...custom, compare: 'previous_year' } ).secondary
				.shift
		).toBe( 'year' );
		expect(
			getCurrentDates( { ...custom, compare: 'previous_period' } )
				.secondary.shift
		).toBe( 'offset' );
	} );
} );

describe( 'getPreviousDate', () => {
	it( 'should use the shift over the compare value when given', () => {
		const yearShifted = getPreviousDate(
			'2024-03-01',
			'2024-01-01',
			'2023-01-01',
			'previous_period',
			'day',
			'year'
		);
		expect( yearShifted.format( isoDateFormat ) ).toBe( '2023-03-01' );

		const offset = getPreviousDate(
			'2025-03-01',
			'2024-12-01',
			'2023-12-01',
			'previous_year',
			'day',
			'offset'
		);
		expect( offset.format( isoDateFormat ) ).toBe( '2024-02-29' );
	} );
	it( 'should shift by calendar dates when the range starts sit on different sides of a DST change', () => {
		// Last quarter (Q2) against the previous period on a New York store:
		// April starts in EDT, the last day of December in EST.
		const primaryStart = moment.parseZone( '2026-04-01T00:00:00-04:00' );
		const secondaryStart = moment.parseZone( '2025-12-31T00:00:00-05:00' );

		expect(
			getPreviousDate(
				'2026-04-01 00:00:00',
				primaryStart,
				secondaryStart,
				'previous_period',
				'day',
				'offset'
			).format( isoDateFormat )
		).toBe( '2025-12-31' );
		expect(
			getPreviousDate(
				'2026-04-01 00:00:00',
				primaryStart,
				secondaryStart,
				'previous_period',
				'week'
			).format( isoDateFormat )
		).toBe( '2025-12-31' );

		// Quarter to date against the previous period: April against January.
		expect(
			getPreviousDate(
				'2026-05-01 00:00:00',
				primaryStart,
				moment.parseZone( '2026-01-01T00:00:00-05:00' ),
				'previous_period',
				'month'
			).format( isoDateFormat )
		).toBe( '2026-02-01' );
	} );
	it( 'should return valid date for previous period by days', () => {
		const date = '2018-08-21';
		const primaryStart = '2018-08-25';
		const secondaryStart = '2018-08-15';
		const previousDate = getPreviousDate(
			date,
			primaryStart,
			secondaryStart,
			'previous_period',
			'day'
		);
		expect( previousDate.format( isoDateFormat ) ).toBe( '2018-08-11' );
	} );
	it( 'should return valid date for previous period by months', () => {
		const date = '2018-08-21';
		const primaryStart = '2018-08-01';
		const secondaryStart = '2018-07-01';
		const previousDate = getPreviousDate(
			date,
			primaryStart,
			secondaryStart,
			'previous_period',
			'month'
		);
		expect( previousDate.format( isoDateFormat ) ).toBe( '2018-07-21' );
	} );
	it( 'should return valid date for previous year', () => {
		const date = '2018-08-21';
		const primaryStart = '2018-08-01';
		const secondaryStart = '2018-07-01';
		const previousDate = getPreviousDate(
			date,
			primaryStart,
			secondaryStart,
			'previous_year',
			'day'
		);
		expect( previousDate.format( isoDateFormat ) ).toBe( '2017-08-21' );
	} );
	it( 'should default to previous_year when compare is undefined', () => {
		const date = '2020-03-01 00:00:00';
		const primaryStart = '2020-02-28';
		const secondaryStart = '2020-02-28';
		const previousDate = getPreviousDate(
			date,
			primaryStart,
			secondaryStart,
			undefined,
			'day'
		);
		expect( previousDate.format( isoDateFormat ) ).toBe( '2019-03-01' );
	} );
} );

describe( 'getChartTypeForQuery', () => {
	it( 'should return allowed type', () => {
		const query = {
			chartType: 'bar',
		};
		expect( getChartTypeForQuery( query ) ).toBe( 'bar' );
	} );

	it( 'should default to line', () => {
		expect( getChartTypeForQuery( {} ) ).toBe( 'line' );
	} );

	it( 'should return line for not allowed type', () => {
		const query = {
			chartType: 'burrito',
		};
		expect( getChartTypeForQuery( query ) ).toBe( 'line' );
	} );
} );

describe( 'getStoreTimeZoneMoment', () => {
	const previousWcSettings = global.window.wcSettings;

	afterEach( () => {
		jest.restoreAllMocks();
		// These tests mutate the global store settings; restore them so a
		// leaked time zone cannot make later tests order-dependent.
		global.window.wcSettings = previousWcSettings;
	} );

	it( 'should return the default moment when no timezone exists', () => {
		const utcOffset = jest.spyOn( moment.prototype, 'utcOffset' );

		expect( getStoreTimeZoneMoment() ).toHaveProperty( '_isAMomentObject' );

		expect( utcOffset ).not.toHaveBeenCalled();
	} );

	it( 'should resolve the offset for a named timezone', () => {
		global.window.wcSettings = {
			timeZone: 'Asia/Taipei',
		};

		// Taipei is a fixed UTC+8 (no DST) => +480 minutes.
		expect( getStoreTimeZoneMoment().utcOffset() ).toBe( 480 );
	} );

	it( 'should use the utc offset when it is set', () => {
		const utcOffset = jest.spyOn( moment.prototype, 'utcOffset' );

		global.window.wcSettings = {
			timeZone: '+06:00',
		};

		getStoreTimeZoneMoment();

		expect( utcOffset ).toHaveBeenCalledWith( '+06:00' );

		global.window.wcSettings = {
			timeZone: '-04:00',
		};

		getStoreTimeZoneMoment();

		expect( utcOffset ).toHaveBeenCalledWith( '-04:00' );
	} );

	it( 'should fall back to wcSettings.admin.timeZone when wcSettings.timeZone is not set', () => {
		global.window.wcSettings = {
			admin: {
				timeZone: 'America/New_York',
			},
		};

		// New York is UTC-5 (EST) or UTC-4 (EDT) depending on the date.
		expect( [ -300, -240 ] ).toContain(
			getStoreTimeZoneMoment().utcOffset()
		);
	} );

	it( 'should use wcSettings.admin.timeZone utc offset when wcSettings.timeZone is not set', () => {
		const utcOffset = jest.spyOn( moment.prototype, 'utcOffset' );

		global.window.wcSettings = {
			admin: {
				timeZone: '+05:00',
			},
		};

		getStoreTimeZoneMoment();

		expect( utcOffset ).toHaveBeenCalledWith( '+05:00' );
	} );

	it( 'should prefer wcSettings.timeZone over wcSettings.admin.timeZone', () => {
		global.window.wcSettings = {
			timeZone: 'Asia/Taipei',
			admin: {
				timeZone: 'America/New_York',
			},
		};

		// Resolves Taipei (+480), not New York.
		expect( getStoreTimeZoneMoment().utcOffset() ).toBe( 480 );
	} );

	it( 'should not rely on the clobberable window.moment.tz (regression for #64020)', () => {
		// A third-party plugin can replace window.moment with a build that
		// has no timezone data, removing the `.tz` method. Because the admin
		// build externalised moment-timezone to window.moment, this used to
		// crash getStoreTimeZoneMoment with `TypeError: tz is not a function`.
		// The offset is now resolved via the browser Intl API, so the
		// missing `.tz` no longer matters.
		global.window.wcSettings = {
			timeZone: 'America/New_York',
		};

		const momentWithTz = moment as unknown as { tz?: unknown };
		const momentProtoWithTz = moment.prototype as unknown as {
			tz?: unknown;
		};
		const originalStaticTz = momentWithTz.tz;
		const originalProtoTz = momentProtoWithTz.tz;
		delete momentWithTz.tz;
		delete momentProtoWithTz.tz;

		try {
			let result: moment.Moment | undefined;

			expect( () => {
				result = getStoreTimeZoneMoment();
			} ).not.toThrow();

			expect( [ -300, -240 ] ).toContain( result?.utcOffset() );
		} finally {
			momentWithTz.tz = originalStaticTz;
			momentProtoWithTz.tz = originalProtoTz;
		}
	} );

	it( 'keeps named-zone range boundaries DST-correct across a transition (#64020)', () => {
		// "Now" is summer (EDT, UTC-4); the previous-year range lands in
		// winter (EST, UTC-5). A single "now" offset would leave the boundary
		// an hour off, so each boundary is re-anchored against its own date.
		jest.useFakeTimers().setSystemTime(
			new Date( '2026-07-15T12:00:00Z' )
		);
		global.window.wcSettings = { timeZone: 'America/New_York' };

		try {
			const { primaryStart, primaryEnd, secondaryStart, secondaryEnd } =
				getLastPeriod( 'year', 'previous_period' );

			// Every boundary lands in winter (EST, -300) even though the
			// current offset is EDT, and each is anchored against its own date
			// (not "now"), with its wall-clock preserved.
			expect( primaryStart.utcOffset() ).toBe( -300 );
			expect( primaryStart.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2025-01-01T00:00:00'
			);
			expect( primaryEnd.utcOffset() ).toBe( -300 );
			expect( primaryEnd.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2025-12-31T23:59:59'
			);
			expect( secondaryStart.utcOffset() ).toBe( -300 );
			expect( secondaryStart.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2024-01-01T00:00:00'
			);
			expect( secondaryEnd.utcOffset() ).toBe( -300 );
			expect( secondaryEnd.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2024-12-31T23:59:59'
			);
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'anchors getCurrentPeriod boundaries to their own dates across a DST transition (#64020)', () => {
		// "Now" is summer (EDT, -240); the year-to-date range opens in winter
		// (EST, -300). Each boundary must resolve its own date's offset, so a
		// single "now" offset is not reused across the range. This also covers
		// getCurrentPeriod, whose boundary math differs from getLastPeriod.
		jest.useFakeTimers().setSystemTime(
			new Date( '2026-07-15T12:00:00Z' )
		);
		global.window.wcSettings = { timeZone: 'America/New_York' };

		try {
			const { primaryStart, primaryEnd, secondaryStart, secondaryEnd } =
				getCurrentPeriod( 'year', 'previous_year' );

			// January is EST (-300); "now" in July is EDT (-240).
			expect( primaryStart.utcOffset() ).toBe( -300 );
			expect( primaryStart.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2026-01-01T00:00:00'
			);
			expect( primaryEnd.utcOffset() ).toBe( -240 );

			// The previous-year comparison opens in winter and ends in summer,
			// so its boundaries carry different offsets too.
			expect( secondaryStart.utcOffset() ).toBe( -300 );
			expect( secondaryStart.format( 'YYYY-MM-DDTHH:mm:ss' ) ).toBe(
				'2025-01-01T00:00:00'
			);
			expect( secondaryEnd.utcOffset() ).toBe( -240 );
		} finally {
			jest.useRealTimers();
		}
	} );
} );

describe( 'getDateFormatsForIntervalPhp', () => {
	test.each( [
		{ interval: 'hour', ticks: 0 },
		{ interval: 'day', ticks: dayTicksThreshold - 1 },
		{ interval: 'day', ticks: dayTicksThreshold + 1 },
		{ interval: 'week', ticks: dayTicksThreshold - 1 },
		{ interval: 'week', ticks: dayTicksThreshold + 1 },
		{ interval: 'quarter', ticks: 0 },
		{ interval: 'month', ticks: 0 },
		{ interval: 'year', ticks: 0 },
		{ interval: 'default', ticks: 0 },
	] )(
		'should return formatted date same as getDateFormatsForIntervalD3 when interval is $interval and ticks is $ticks',
		( { interval, ticks } ) => {
			const date = new Date();

			const dateFormatsPhp = getDateFormatsForIntervalPhp(
				interval,
				ticks
			);
			const dateFormatsD3 = getDateFormatsForIntervalD3(
				interval,
				ticks
			);

			expect(
				formatDate( dateFormatsPhp.screenReaderFormat, date )
			).toBe(
				d3TimeFormat( dateFormatsD3.screenReaderFormat )(
					date
				).trimStart() // trim the leading space since d3.timeFormat adds it but it does not affect the UI
			);

			expect(
				formatDate( dateFormatsPhp.tooltipLabelFormat, date )
			).toBe(
				d3TimeFormat( dateFormatsD3.tooltipLabelFormat )(
					date
				).trimStart()
			);

			expect( formatDate( dateFormatsPhp.xFormat, date ) ).toBe(
				d3TimeFormat( dateFormatsD3.xFormat )( date ).trimStart()
			);

			expect( formatDate( dateFormatsPhp.x2Format, date ) ).toBe(
				d3TimeFormat( dateFormatsD3.x2Format )( date ).trimStart()
			);
		}
	);

	describe( 'isLeapYear', () => {
		test( 'returns true for a leap year divisible by 4 but not by 100', () => {
			expect( isLeapYear( 2024 ) ).toBe( true );
		} );

		test( 'returns true for a leap year divisible by 400', () => {
			expect( isLeapYear( 2000 ) ).toBe( true );
		} );

		test( 'returns false for a non-leap year divisible by 100 but not by 400', () => {
			expect( isLeapYear( 1900 ) ).toBe( false );
		} );

		test( 'returns false for a non-leap year not divisible by 4', () => {
			expect( isLeapYear( 2019 ) ).toBe( false );
		} );
	} );

	describe( 'containsLeapYear', () => {
		test( 'returns true when date range contains at least one leap year', () => {
			expect( containsLeapYear( '2020-01-01', '2022-12-31' ) ).toBe(
				true
			);
		} );

		test( 'returns false when date range does not contain any leap years', () => {
			expect( containsLeapYear( '2018-01-01', '2019-12-31' ) ).toBe(
				false
			);
		} );

		test( 'returns true when the date range starts and ends in the same leap year', () => {
			expect( containsLeapYear( '2024-01-01', '2024-12-31' ) ).toBe(
				true
			);
		} );

		test( 'returns true when the start and end dates are the same and it’s a leap year', () => {
			expect( containsLeapYear( '2024-02-29', '2024-02-29' ) ).toBe(
				true
			);
		} );

		test( 'handles incorrect date formats gracefully', () => {
			expect( containsLeapYear( 'invalid-date', '2022-12-31' ) ).toBe(
				false
			);
		} );

		test( 'uses the written year of date-only strings west of UTC', () => {
			// Date-only strings parse as UTC midnight, so west of UTC the
			// local year of a Jan 1 date is the previous year. Simulate UTC-5.
			jest.spyOn( Date.prototype, 'getFullYear' ).mockImplementation(
				function ( this: Date ) {
					return new Date(
						this.getTime() - 5 * 60 * 60 * 1000
					).getUTCFullYear();
				}
			);

			expect( containsLeapYear( '2024-01-01', '2024-01-01' ) ).toBe(
				true
			);
			expect( containsLeapYear( '2025-01-01', '2025-12-31' ) ).toBe(
				false
			);
		} );
	} );
} );
