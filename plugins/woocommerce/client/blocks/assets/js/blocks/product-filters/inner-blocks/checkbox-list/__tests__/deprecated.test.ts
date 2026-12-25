/**
 * External dependencies
 */
import { parse } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import '../index';

const BLOCK = 'woocommerce/product-filter-checkbox-list';

// Markup saved by the List before it used the core text color.
const savedList = ( attributes: string, classes: string, style: string ) =>
	`<!-- wp:${ BLOCK } ${ attributes } -->\n<div class="wp-block-woocommerce-product-filter-checkbox-list wc-block-product-filter-checkbox-list ${ classes }" style="${ style }"></div>\n<!-- /wp:${ BLOCK } -->`;

describe( 'List block saved with its old colors', () => {
	it( 'moves a preset Label color to the text color and drops the option colors', () => {
		const [ block ] = parse(
			savedList(
				'{"customOptionElementBorder":"#d00000","optionElementSelected":"accent-1","customOptionElementSelected":"#ffffff","labelElement":"accent-4","customLabelElement":"#686868"}',
				'has-option-element-border-color has-option-element-selected-color has-label-element-color',
				'--wc-product-filter-checkbox-list-option-element-border:#d00000;--wc-product-filter-checkbox-list-option-element-selected:var(--wp--preset--color--accent-1);--wc-product-filter-checkbox-list-label-element:var(--wp--preset--color--accent-4)'
			)
		);

		expect( block.isValid ).toBe( true );
		expect( console ).toHaveInformed();
		expect( block.attributes.textColor ).toBe( 'accent-4' );
		expect( block.attributes ).not.toHaveProperty( 'labelElement' );
		expect( block.attributes ).not.toHaveProperty(
			'customOptionElementBorder'
		);
	} );

	it( 'moves a custom Label color to the text color', () => {
		const [ block ] = parse(
			savedList(
				'{"customOptionElement":"#fff0b3","customLabelElement":"#c00000"}',
				'has-option-element-color has-label-element-color',
				'--wc-product-filter-checkbox-list-option-element:#fff0b3;--wc-product-filter-checkbox-list-label-element:#c00000'
			)
		);

		expect( block.isValid ).toBe( true );
		expect( console ).toHaveInformed();
		expect( block.attributes.style ).toEqual( {
			color: { text: '#c00000' },
		} );
		expect( block.attributes ).not.toHaveProperty( 'textColor' );
		expect( block.attributes ).not.toHaveProperty( 'customLabelElement' );
	} );
} );
