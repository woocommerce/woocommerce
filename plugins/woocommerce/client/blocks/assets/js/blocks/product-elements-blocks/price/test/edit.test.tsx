/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { ProductDataContextProvider } from '@woocommerce/shared-context';

/**
 * Internal dependencies
 */
import PriceEdit from '../edit';

jest.mock( '@woocommerce/block-settings', () => ( {
	...jest.requireActual( '@woocommerce/block-settings' ),
	isExperimentalWcRestApiV4Enabled: () => false,
} ) );

jest.mock( '@woocommerce/entities', () => ( {
	useProduct: () => ( { product: undefined } ),
} ) );

jest.mock( '@woocommerce/base-context/hooks', () => ( {
	...jest.requireActual( '@woocommerce/base-context/hooks' ),
	useStoreProducts: () => ( { products: [], productsLoading: false } ),
} ) );

const editProps = {
	attributes: { textAlign: 'left' as const, productId: 0 },
	setAttributes: jest.fn(),
	context: {} as { queryId: number; postId: number },
};

describe( 'Product Price edit', () => {
	it( 'shows a sample price when no product is in context, such as in a synced pattern', () => {
		const { container } = render( <PriceEdit { ...editProps } /> );

		expect( container ).toHaveTextContent( '$50.00' );
	} );

	it( 'shows no sample price when a parent block provides the product', () => {
		const product = {
			id: 1,
			prices: {
				currency_code: 'USD',
				currency_symbol: '$',
				currency_minor_unit: 2,
				currency_decimal_separator: '.',
				currency_thousand_separator: ',',
				currency_prefix: '$',
				currency_suffix: '',
				price: '1800',
				regular_price: '1800',
				sale_price: '1800',
				price_range: null,
			},
		};
		const { container } = render(
			<ProductDataContextProvider
				product={ product as never }
				isLoading={ false }
			>
				<PriceEdit { ...editProps } />
			</ProductDataContextProvider>
		);

		expect( container ).toHaveTextContent( '$18.00' );
		expect( container ).not.toHaveTextContent( '$50.00' );
	} );
} );
