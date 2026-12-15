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
			<ButtonStyleWrapper className={ className }>
				<a className="wp-block-button__link" href="/cart">
					Cart
				</a>
			</ButtonStyleWrapper>
		);

		expect( className ).toBe( 'is-style-theme-button' );
		expect( container.firstChild ).toHaveClass( 'is-style-theme-button' );
		expect( container.firstElementChild?.className ).toMatch(
			/\bis-style-theme-button-mini-cart-button-style-\d+\b/
		);
	} );
} );
