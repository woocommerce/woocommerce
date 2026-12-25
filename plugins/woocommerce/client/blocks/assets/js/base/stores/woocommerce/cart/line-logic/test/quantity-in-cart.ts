/**
 * Internal dependencies
 */
import { replayChanges } from '../index';
import type { QuantityTarget } from '../types';
import { cases, getRecorded, getTargets } from './helpers/parity';
import { countInCart } from './helpers/product-button';
import type { ProductsStoreData } from './helpers/product-button';

const mockProductsStoreData: ProductsStoreData = {
	current: { products: {}, productVariations: {} },
};

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: () => ( {
			state: {
				get products() {
					return mockProductsStoreData.current.products;
				},
				get productVariations() {
					return mockProductsStoreData.current.productVariations;
				},
			},
		} ),
	} ),
	{ virtual: true }
);

jest.mock( '@woocommerce/stores/woocommerce/products', () => ( {} ) );

describe( 'replayChanges with no changes', () => {
	it.each( cases.map( ( parityCase ) => [ parityCase.id, parityCase ] ) )(
		'%s: every recorded cart is confirmed as it is, and a product counts as the Product Button counts it',
		( _id, parityCase ) => {
			const recorded = getRecorded( parityCase );
			const targets: Record< string, QuantityTarget > = {
				...getTargets( parityCase, recorded ),
				// Each line's product and variation, selected with the line's
				// own attributes as the Store API shows them.
				...Object.fromEntries(
					[
						recorded.cart,
						...recorded.changes.map( ( { cart } ) => cart ),
					]
						.flatMap( ( cart ) => cart.items )
						.map( ( item ) => [
							`line ${ item.key }`,
							{
								id: item.id,
								selectedAttributes: item.variation.map(
									( { attribute, value } ) => ( {
										attribute,
										value,
									} )
								),
							},
						] )
				),
			};

			for ( const cart of [
				recorded.cart,
				...recorded.changes.map( ( step ) => step.cart ),
			] ) {
				const result = replayChanges(
					cart,
					recorded.products,
					[],
					null
				);

				expect( result.items ).toEqual( {
					value: cart.items.map( ( { key } ) => key ),
					status: 'confirmed',
				} );
				expect( result.items_count ).toEqual( {
					value: cart.items_count,
					status: 'confirmed',
				} );
				expect( result.quantities ).toEqual(
					Object.fromEntries(
						cart.items.map( ( { key, quantity } ) => [
							key,
							{ value: quantity, status: 'confirmed' },
						] )
					)
				);
				for ( const [ name, target ] of Object.entries( targets ) ) {
					expect( {
						name,
						...result.quantityInCart( target ),
					} ).toEqual( {
						name,
						value: countInCart(
							mockProductsStoreData,
							cart,
							recorded.products,
							target
						),
						status: 'confirmed',
					} );
				}
			}
		}
	);
} );
