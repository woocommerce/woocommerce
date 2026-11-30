/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import type { Currency, RangeInputContext } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import PriceSliderEdit from '../edit';

const eur: Currency = {
	code: 'EUR',
	symbol: '€',
	minorUnit: 2,
	decimalSeparator: ',',
	thousandSeparator: '.',
	prefix: '€',
	suffix: '',
};

const renderSlider = ( rangeInput: RangeInputContext ) => {
	const props = {
		clientId: 'price-slider',
		context: { 'woocommerce/rangeInput': rangeInput },
		attributes: { showInputFields: false, inlineInput: false },
		setAttributes: jest.fn(),
	};
	// withColors() adds the color props.
	// eslint-disable-next-line @typescript-eslint/no-explicit-any
	return render( <PriceSliderEdit { ...( props as any ) } /> );
};

describe( 'PriceSliderEdit', () => {
	it( 'formats the amounts with the currency of the context', () => {
		renderSlider( {
			min: 10,
			max: 1200,
			currentMin: 10,
			currentMax: 1200,
			storeNamespace: 'woocommerce/product-filters',
			currency: eur,
		} );

		expect( screen.getByText( '€10' ) ).toBeInTheDocument();
		expect( screen.getByText( '€1.200' ) ).toBeInTheDocument();
	} );

	it( 'formats the amounts with the store currency when the context has no currency', () => {
		renderSlider( {
			min: 10,
			max: 120,
			currentMin: 10,
			currentMax: 120,
			storeNamespace: 'woocommerce/product-filters',
		} );

		expect( screen.getByText( '$10' ) ).toBeInTheDocument();
		expect( screen.getByText( '$120' ) ).toBeInTheDocument();
	} );
} );
