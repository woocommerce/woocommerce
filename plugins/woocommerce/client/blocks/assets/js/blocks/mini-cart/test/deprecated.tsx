/**
 * External dependencies
 */
import '@wordpress/block-editor';
import {
	parse,
	registerBlockType,
	unregisterBlockType,
} from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '../mini-cart-contents/inner-blocks/mini-cart-checkout-button-block/block.json';
import attributes from '../mini-cart-contents/inner-blocks/mini-cart-checkout-button-block/attributes';
import { Save } from '../mini-cart-contents/inner-blocks/mini-cart-checkout-button-block/edit';
import deprecated from '../mini-cart-contents/inner-blocks/deprecated';

const blockName = 'woocommerce/mini-cart-checkout-button-block';

describe( 'Mini-Cart button deprecation', () => {
	beforeAll( () => {
		// eslint-disable-next-line @typescript-eslint/ban-ts-comment
		// @ts-ignore -- block.json supports are wider than the registration types.
		registerBlockType( blockName, {
			...metadata,
			// The woocommerce category is only registered on the server.
			category: 'widgets',
			attributes: { ...metadata.attributes, ...attributes },
			save: Save,
			deprecated: deprecated.map( ( version ) => ( {
				...version,
				attributes,
			} ) ),
		} );
	} );

	afterAll( () => {
		unregisterBlockType( blockName );
	} );

	it( 'keeps preset color classes saved by older versions out of className', () => {
		const [ block ] = parse(
			`<!-- wp:${ blockName } {"backgroundColor":"accent-1","textColor":"contrast","className":"is-style-outline"} -->
<div class="wp-block-woocommerce-mini-cart-checkout-button-block is-style-outline has-contrast-color has-accent-1-background-color has-text-color has-background"></div>
<!-- /wp:${ blockName } -->`
		);

		expect( block.isValid ).toBe( true );
		expect( block.attributes ).toMatchObject( {
			backgroundColor: 'accent-1',
			textColor: 'contrast',
			className: 'is-style-outline',
		} );
	} );

	it( 'keeps has- classes that the merchant added', () => {
		const [ block ] = parse(
			`<!-- wp:${ blockName } {"className":"has-merchant-flag"} -->
<div class="wp-block-woocommerce-mini-cart-checkout-button-block has-merchant-flag"></div>
<!-- /wp:${ blockName } -->`
		);

		expect( block.isValid ).toBe( true );
		expect( block.attributes.className ).toBe( 'has-merchant-flag' );
	} );
} );
