/**
 * External dependencies
 */

import { render, screen, waitFor } from '@testing-library/react';
import { registerCheckoutFilters } from '@woocommerce/blocks-checkout';
import { useCartEventsContext } from '@woocommerce/base-context';
import { useEffect } from '@wordpress/element';

jest.mock( '@woocommerce/base-context/hooks', () => ( {
	useStoreCart: jest.fn( () => ( {
		cartIsLoading: false,
		isLoadingRates: false,
	} ) ),
} ) );
/**
 * Internal dependencies
 */
import Block from '../block';
import { CartEventsProvider } from '../../../../../base/context/providers';

describe( 'Proceed to checkout block', () => {
	it.each( [ false, true ] )(
		'applies button overrides without styling the wrapper (serialized: %s)',
		( serialized ) => {
			const style = {
				color: { background: '#123456', text: '#ffffff' },
				border: { radius: '12px', width: '2px', style: 'solid' },
				spacing: { padding: { top: '20px' } },
				typography: { fontSize: '24px', textAlign: 'right' as const },
				shadow: 'var:preset|shadow|natural',
			};
			const { container } = render(
				<Block
					checkoutPageId={ 0 }
					buttonLabel="Proceed to Checkout"
					className=""
					textColor="contrast"
					style={ serialized ? JSON.stringify( style ) : style }
				/>
			);
			const button = screen.getByRole( 'link' );

			expect( button ).toHaveClass(
				'has-contrast-color',
				'has-background'
			);
			expect( button ).toHaveStyle( {
				backgroundColor: '#123456',
				color: '#ffffff',
				borderRadius: '12px',
				borderWidth: '2px',
				paddingTop: '20px',
				fontSize: '24px',
				textAlign: 'right',
				boxShadow: 'var(--wp--preset--shadow--natural)',
			} );
			expect( container.firstChild ).not.toHaveAttribute( 'style' );
		}
	);

	it( 'allows the text to be filtered', () => {
		registerCheckoutFilters( 'test-extension', {
			proceedToCheckoutButtonLabel: () => {
				return 'Proceed to step two';
			},
		} );
		render(
			<Block checkoutPageId={ 0 } buttonLabel={ '' } className={ '' } />
		);

		expect( screen.getByText( 'Proceed to step two' ) ).toBeInTheDocument();
	} );
	it( 'allows the link to be filtered', () => {
		registerCheckoutFilters( 'test-extension', {
			proceedToCheckoutButtonLink: () => {
				return 'https://woocommerce.com';
			},
		} );
		render(
			<Block checkoutPageId={ 0 } buttonLabel={ '' } className={ '' } />
		);
		const button = screen.getByText( 'Proceed to Checkout' );
		const link = button.closest( 'a' );
		expect( link?.href ).toBe( 'https://woocommerce.com/' );
	} );
	it( 'does not allow incorrect types to be applied to either button label or button link', () => {
		registerCheckoutFilters( 'test-extension', {
			proceedToCheckoutButtonLabel: () => {
				return 123;
			},
			proceedToCheckoutButtonLink: () => {
				return 123;
			},
		} );
		render(
			<Block checkoutPageId={ 0 } buttonLabel={ '' } className={ '' } />
		);
		//@todo When https://github.com/WordPress/gutenberg/issues/22850 is complete use that new matcher here for more specific error message assertion.
		expect( console ).toHaveErrored();
	} );
	it( 'dispatches the onProceedToCheckout event when the button is clicked', async () => {
		const mockObserver = jest.fn().mockReturnValue( { type: 'error' } );
		const MockObserverComponent = () => {
			const { onProceedToCheckout } = useCartEventsContext();
			useEffect( () => {
				return onProceedToCheckout( mockObserver );
			}, [ onProceedToCheckout ] );
			return <div>Mock observer</div>;
		};

		render(
			<CartEventsProvider>
				<div>
					<MockObserverComponent />
					<Block
						buttonLabel={ 'Proceed to Checkout' }
						checkoutPageId={ 0 }
						className="test-block"
					/>
				</div>
			</CartEventsProvider>
		);
		expect( screen.getByText( 'Mock observer' ) ).toBeInTheDocument();
		const button = screen.getByText( 'Proceed to Checkout' );

		// Forcibly set the button URL to # to prevent JSDOM error: `["Error: Not implemented: navigation (except hash changes)`
		button.closest( 'a' )?.removeAttribute( 'href' );

		button.click();
		await waitFor( () => {
			expect( mockObserver ).toHaveBeenCalled();
		} );
	} );
} );
