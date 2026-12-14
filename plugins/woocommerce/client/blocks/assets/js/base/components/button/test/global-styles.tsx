/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Button from '../index';
import withGlobalStyles from '../with-global-styles';

describe( 'Button global styles wrapper', () => {
	it( 'applies every supplied wrapper class without copying child classes', () => {
		const { container } = render(
			withGlobalStyles(
				<button className="button-only">Continue</button>,
				'is-style-outline merchant-button has-text-color'
			)
		);

		expect( container.firstChild ).toHaveClass(
			'wp-block-button',
			'is-style-outline',
			'merchant-button',
			'has-text-color'
		);
		expect( container.firstChild ).not.toHaveClass( 'button-only' );
		expect( container.firstChild ).toHaveStyle( { display: 'contents' } );
		expect( screen.getByRole( 'button' ) ).toHaveClass( 'button-only' );
	} );

	it.each( [ undefined, '/cart' ] )(
		'forwards supplied Button classes to the wrapper (href: %s)',
		( href ) => {
			const { container } = render(
				<Button
					{ ...( href ? { href } : {} ) }
					className="is-style-outline merchant-button"
				>
					Continue
				</Button>
			);
			const button = screen.getByRole( href ? 'link' : 'button' );

			expect( container.firstChild ).toHaveClass(
				'wp-block-button',
				'is-style-outline',
				'merchant-button'
			);
			expect( button.parentElement ).toBe( container.firstChild );
			expect( button ).toHaveClass(
				'wp-block-button__link',
				'is-style-outline',
				'merchant-button'
			);
			expect( container.firstChild ).not.toHaveClass(
				'wc-block-components-button'
			);
		}
	);
} );
