/**
 * External dependencies
 */
import { getSetting } from '@woocommerce/settings';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import StoreNotices from '../store-notices';

let mockCartUrl = '/shop/cart/';

jest.mock( '@woocommerce/settings', () => ( {
	...jest.requireActual( '@woocommerce/settings' ),
	getSetting: jest.fn(
		jest.requireActual( '@woocommerce/settings' ).getSetting
	),
} ) );

jest.mock( '@woocommerce/block-settings', () => ( {
	...jest.requireActual( '@woocommerce/block-settings' ),
	get CART_URL() {
		return mockCartUrl;
	},
} ) );

const renderError = ( id: string ) =>
	render(
		<StoreNotices
			className="test"
			notices={ [
				{
					id,
					status: 'error',
					isDismissible: true,
					content: 'Remove this product.',
				},
			] }
		/>
	);

describe( 'Cart links in checkout notices', () => {
	beforeEach( () => {
		jest.mocked( getSetting ).mockImplementation( ( key, fallback ) =>
			key === 'isCheckoutBlock' ? true : fallback
		);
		mockCartUrl = '/shop/cart/';
	} );

	it.each( [
		'woocommerce_rest_product_out_of_stock',
		'woocommerce_rest_product_not_purchasable',
		'woocommerce_rest_product_partially_out_of_stock',
		'woocommerce_rest_product_too_many_in_cart',
		'woocommerce_rest_cart_item_error',
	] )( 'links to the cart for %s', ( code ) => {
		const screen = renderError( code );
		expect(
			screen.getByRole( 'link', { name: 'Edit your cart' } )
		).toHaveAttribute( 'href', mockCartUrl );
	} );

	it( 'omits the link on the cart page', () => {
		jest.mocked( getSetting ).mockReturnValue( false );
		const screen = renderError( 'woocommerce_rest_product_out_of_stock' );
		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );

	it( 'omits the link without a cart page', () => {
		mockCartUrl = '';
		const screen = renderError( 'woocommerce_rest_product_out_of_stock' );
		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );

	it( 'leaves payment errors alone', () => {
		const screen = renderError( 'woocommerce_rest_payment_error' );
		expect( screen.queryByRole( 'link' ) ).toBeNull();
	} );
} );
