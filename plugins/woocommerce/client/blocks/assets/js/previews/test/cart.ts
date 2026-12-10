/**
 * External dependencies
 */
import type { CartResponse } from '@woocommerce/types';

/**
 * Load the preview cart with prices shown with or without tax. The fixture reads this setting when it loads.
 */
const loadPreviewCart = ( displayWithTax: boolean ): CartResponse => {
	let previewCart: CartResponse | undefined;

	jest.isolateModules( () => {
		jest.doMock( '@woocommerce/settings', () => {
			const actual = jest.requireActual( '@woocommerce/settings' );
			return {
				...actual,
				getSetting: ( key: string, defaultValue?: unknown ) =>
					key === 'displayCartPricesIncludingTax'
						? displayWithTax
						: actual.getSetting( key, defaultValue ),
			};
		} );
		// eslint-disable-next-line @typescript-eslint/no-require-imports -- Loads a fresh copy with the mocked setting.
		( { previewCart } = require( '../cart' ) );
	} );

	return previewCart as CartResponse;
};

describe( 'previewCart', () => {
	it.each( [
		[ 'without tax', false, '1000' ],
		[ 'with tax', true, '1200' ],
	] )(
		'prices the first item so its quantity makes the line total, %s',
		( _label, displayWithTax, expectedPrice ) => {
			const [ item ] = loadPreviewCart( displayWithTax ).items;
			const lineTotal =
				parseInt( item.totals.line_subtotal, 10 ) +
				( displayWithTax
					? parseInt( item.totals.line_subtotal_tax, 10 )
					: 0 );

			expect( item.prices.price ).toBe( expectedPrice );
			expect( item.prices.regular_price ).toBe( expectedPrice );
			expect( item.prices.sale_price ).toBe( expectedPrice );
			expect( parseInt( item.prices.price, 10 ) * item.quantity ).toBe(
				lineTotal
			);
		}
	);
} );
