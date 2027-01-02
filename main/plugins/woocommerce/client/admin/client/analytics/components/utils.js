/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { usesServerSideSearch } from '@woocommerce/data';
import { getCurrentDates } from '@woocommerce/date';

/**
 * Whether a report should render its empty search state.
 *
 * Only reports that resolve the search client side can know this: their query carries the
 * matching item IDs, so an active search without any means nothing matched.
 *
 * @param {Object} query   Current query object.
 * @param {Array}  limitBy Properties used to limit the results, search subject first.
 * @return {boolean} True when the search is known to have matched nothing.
 */
export function hasEmptySearchResults( query, limitBy ) {
	if ( ! query.search || usesServerSideSearch( limitBy ) ) {
		return false;
	}

	// The resolved IDs land on the search subject. Any further limit property is an
	// independent filter and says nothing about whether the term matched.
	const [ searchSubject ] = limitBy;
	if ( ! searchSubject ) {
		return false;
	}

	return ! ( query[ searchSubject ] && query[ searchSubject ].length );
}

/**
 * Returns the message explaining why a report has nothing to show.
 *
 * @param {Object} query   Current query object.
 * @param {Array}  limitBy Properties used to limit the results, search subject first.
 * @return {string} Message to render in place of the report.
 */
export function getEmptyMessage( query, limitBy ) {
	if ( hasEmptySearchResults( query, limitBy ) ) {
		// The client resolved the search itself, so it knows the term is what matched nothing.
		return __( 'No data for the current search', 'woocommerce' );
	}

	if ( query.search && usesServerSideSearch( limitBy ) ) {
		// The endpoint answers the same way whether the term matched nothing or matched items
		// without data in the period, so name both rather than blame the wrong one.
		return __(
			'No data for the current search in the selected date range',
			'woocommerce'
		);
	}

	return __( 'No data for the selected date range', 'woocommerce' );
}

/**
 * Label for the compared range in summary number tooltips, e.g. "Same date last year:".
 *
 * @param {Object} query            Current query object.
 * @param {string} defaultDateRange The store's default date range.
 * @return {string} The label.
 */
export function getComparisonLabel( query, defaultDateRange ) {
	return sprintf(
		/* translators: %s: name of the compared date range, e.g. "Same date last year" */
		__( '%s:', 'woocommerce' ),
		getCurrentDates( query, defaultDateRange ).secondary.label
	);
}
