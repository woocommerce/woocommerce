/**
 * External dependencies
 */
import {
	getCategories,
	parse,
	registerBlockType,
	serialize,
	setCategories,
	unregisterBlockType,
} from '@wordpress/blocks';
import type { BlockConfiguration } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import cartMetadata from '../mini-cart-contents/inner-blocks/mini-cart-cart-button-block/block.json';
import checkoutMetadata from '../mini-cart-contents/inner-blocks/mini-cart-checkout-button-block/block.json';
import shoppingMetadata from '../mini-cart-contents/inner-blocks/mini-cart-shopping-button-block/block.json';
import { Save as CartSave } from '../mini-cart-contents/inner-blocks/mini-cart-cart-button-block/edit';
import { Save as CheckoutSave } from '../mini-cart-contents/inner-blocks/mini-cart-checkout-button-block/edit';
import { Save as ShoppingSave } from '../mini-cart-contents/inner-blocks/mini-cart-shopping-button-block/edit';

describe.each( [
	[ cartMetadata, CartSave, 'cartButtonLabel' ],
	[ checkoutMetadata, CheckoutSave, 'checkoutButtonLabel' ],
	[ shoppingMetadata, ShoppingSave, 'startShoppingButtonLabel' ],
] as const )( '%s saved button compatibility', ( metadata, save, label ) => {
	const categories = getCategories();

	beforeAll( () => {
		setCategories( [
			...getCategories(),
			{ slug: 'woocommerce', title: 'WooCommerce' },
		] );
		registerBlockType( metadata.name, {
			...metadata,
			// JSON imports widen literal attribute types.
			attributes:
				metadata.attributes as BlockConfiguration[ 'attributes' ],
			save,
		} );
	} );

	afterAll( () => {
		unregisterBlockType( metadata.name );
		setCategories( categories );
	} );

	it.each( [ '', 'is-style-fill merchant-button', 'is-style-outline' ] )(
		'keeps existing saved markup valid without a migration (%s)',
		( className ) => {
			const attributes = {
				[ label ]: 'My custom button',
				...( className ? { className } : {} ),
			};
			const saved = `<!-- wp:${ metadata.name } ${ JSON.stringify(
				attributes
			) } -->\n<div class="wp-block-${ metadata.name.replace(
				'/',
				'-'
			) }${ className ? ` ${ className }` : '' }"></div>\n<!-- /wp:${
				metadata.name
			} -->`;
			const blocks = parse( saved );

			expect( blocks[ 0 ].isValid ).toBe( true );
			expect( blocks[ 0 ].attributes[ label ] ).toBe(
				'My custom button'
			);
			expect( serialize( blocks ) ).toBe( saved );
		}
	);

	it( 'preserves previously saved palette colors without a migration', () => {
		const saved = `<!-- wp:${ metadata.name } {"${ label }":"Custom label","backgroundColor":"base","textColor":"contrast"} -->\n<div class="wp-block-${ metadata.name.replace(
			'/',
			'-'
		) } has-contrast-color has-base-background-color has-text-color has-background"></div>\n<!-- /wp:${
			metadata.name
		} -->`;
		const blocks = parse( saved );

		expect( blocks[ 0 ].isValid ).toBe( true );
		expect( serialize( blocks ) ).toBe( saved );
	} );

	it( 'preserves previously saved custom colors without a migration', () => {
		const saved = `<!-- wp:${ metadata.name } {"${ label }":"Custom label","style":{"color":{"text":"#123456","background":"#abcdef"}}} -->\n<div class="wp-block-${ metadata.name.replace(
			'/',
			'-'
		) } has-text-color has-background" style="color:#123456;background-color:#abcdef"></div>\n<!-- /wp:${
			metadata.name
		} -->`;
		const blocks = parse( saved );

		expect( blocks[ 0 ].isValid ).toBe( true );
		expect( serialize( blocks ) ).toBe( saved );
	} );
} );
