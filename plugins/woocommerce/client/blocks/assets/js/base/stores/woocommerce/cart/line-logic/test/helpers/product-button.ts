/**
 * External dependencies
 */
import type { CartItem } from '@woocommerce/types';

/**
 * Internal dependencies
 */
import { getInCartQuantity } from '../../../../../../../blocks/product-elements-blocks/button/utils';
import type { ProductData, QuantityTarget, ServerCart } from '../../types';

/**
 * The product data the mocked `woocommerce/products` store holds, which
 * `getInCartQuantity` reads. A test that counts with it mocks
 * `@wordpress/interactivity` to return this data as the store's state.
 */
export type ProductsStoreData = { current: ProductData };

/**
 * A product's quantity in a recorded cart, as the Product Button counts it.
 *
 * @param storeData The mocked products store's data.
 * @param cart      The cart.
 * @param products  The product data.
 * @param target    The product, and the selection if any.
 * @return The count.
 */
export const countInCart = (
	storeData: ProductsStoreData,
	cart: ServerCart,
	products: ProductData,
	target: QuantityTarget
): number => {
	storeData.current = products;
	// Every Store API line has a name, which `getInCartQuantity` reads to tell
	// it from an optimistic line. The recording doesn't keep it.
	return getInCartQuantity(
		cart.items.map( ( item ) => ( { name: '', ...item } ) ) as CartItem[],
		{
			id: target.id,
			...( target.selectedAttributes
				? { selectedAttributes: [ ...target.selectedAttributes ] }
				: {} ),
		}
	);
};
