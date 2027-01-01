/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { createElement, Component } from '@wordpress/element';
import PropTypes from 'prop-types';

import { getComparePeriods, getValidCompare } from '@woocommerce/date';

/**
 * Internal dependencies
 */
import SegmentedSelection from '../segmented-selection';

class ComparePeriods extends Component {
	render() {
		const { onSelect, compare, period, after, before } = this.props;
		return (
			<SegmentedSelection
				options={ getComparePeriods( period, after, before ) }
				selected={ getValidCompare( period, compare, after, before ) }
				onSelect={ onSelect }
				name="compare"
				legend={ __( 'compare to', 'woocommerce' ) }
			/>
		);
	}
}

ComparePeriods.propTypes = {
	onSelect: PropTypes.func.isRequired,
	compare: PropTypes.string,
	period: PropTypes.string,
	after: PropTypes.object,
	before: PropTypes.object,
};

export default ComparePeriods;
