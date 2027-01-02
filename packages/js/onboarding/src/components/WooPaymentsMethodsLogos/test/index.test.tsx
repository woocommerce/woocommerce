/**
 * External dependencies
 */
import { createElement } from '@wordpress/element';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { WooPaymentsMethodsLogos } from '../';

describe( 'WooPaymentsMethodsLogos', () => {
	it( 'shows as many logos in the popover as the "+N" count', async () => {
		const { container } = render(
			<WooPaymentsMethodsLogos country="GB" maxElements={ 10 } />
		);

		const count = screen.getByRole( 'button' );
		expect( container.querySelectorAll( 'img' ) ).toHaveLength( 10 );
		expect( count ).toHaveTextContent( '+ 8' );

		fireEvent.click( count );

		await waitFor( () =>
			expect(
				document.querySelectorAll(
					'.woocommerce-woopayments-payment-methods-logos-popover img'
				)
			).toHaveLength( 8 )
		);
	} );

	it( 'shows no "+N" count when all the logos fit', () => {
		const { container } = render(
			<WooPaymentsMethodsLogos country="AE" maxElements={ 10 } />
		);

		expect( container.querySelectorAll( 'img' ) ).toHaveLength( 9 );
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
	} );
} );
