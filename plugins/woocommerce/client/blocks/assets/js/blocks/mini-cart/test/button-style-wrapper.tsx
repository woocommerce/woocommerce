/**
 * External dependencies
 */
import '@wordpress/block-editor';
import { render } from '@testing-library/react';
import {
	registerBlockType,
	registerBlockStyle,
	unregisterBlockType,
} from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import ButtonStyleWrapper, {
	getButtonStyleClassName,
	getButtonWrapperClassName,
} from '../mini-cart-contents/inner-blocks/button-style-wrapper';

describe( 'Mini-Cart button style variations', () => {
	beforeAll( () => {
		registerBlockType( 'core/button', {
			apiVersion: 3,
			title: 'Button',
			category: 'design',
			attributes: { className: { type: 'string' } },
			save: () => null,
		} );
		registerBlockStyle( 'core/button', {
			name: 'theme-button',
			label: 'Theme button',
		} );
	} );

	afterAll( () => {
		unregisterBlockType( 'core/button' );
	} );

	it( 'passes a theme-provided variation through Core editor styling', () => {
		const className = getButtonStyleClassName(
			'merchant-button is-style-theme-button',
			'is-style-outline'
		);
		const { container } = render(
			<ButtonStyleWrapper
				className={ className }
				blockProps={ {
					id: 'mini-cart-button',
					className:
						'wp-block-woocommerce-mini-cart-cart-button-block merchant-button',
				} }
			>
				<a className="wp-block-button__link" href="/cart">
					Cart
				</a>
			</ButtonStyleWrapper>
		);

		expect( className ).toBe( 'is-style-theme-button' );
		expect( container.firstChild ).toHaveClass( 'is-style-theme-button' );
		expect( container.firstChild ).toHaveClass(
			'wp-block-woocommerce-mini-cart-cart-button-block merchant-button'
		);
		expect( container.firstElementChild ).toHaveAttribute(
			'id',
			'mini-cart-button'
		);
		expect( container.firstElementChild ).not.toHaveAttribute( 'style' );
		expect( container.querySelectorAll( 'div' ) ).toHaveLength( 1 );
		expect( container.firstElementChild?.className ).toMatch(
			/\bis-style-theme-button-mini-cart-button-style-\d+\b/
		);
	} );

	it( 'removes support classes without removing editor or merchant classes', () => {
		const className = getButtonWrapperClassName(
			'wp-block-woocommerce-mini-cart-cart-button-block is-selected has-block-overlay has-merchant-flag is-style-outline has-border-color has-accent-1-border-color has-background has-accent-1-background-color has-small-font-size',
			'has-border-color has-accent-1-border-color has-background has-accent-1-background-color',
			{
				fontSize: 'small',
				className: 'has-merchant-flag is-style-outline',
			}
		);

		expect( className ).toBe(
			'wp-block-woocommerce-mini-cart-cart-button-block is-selected has-block-overlay has-merchant-flag is-style-outline'
		);
	} );

	it( 'preserves explicitly supplied classes even when support generates the same class', () => {
		expect(
			getButtonWrapperClassName(
				'has-background has-accent-1-background-color',
				'has-background has-accent-1-background-color',
				{
					className: 'has-background',
				}
			)
		).toBe( 'has-background' );
	} );
} );
