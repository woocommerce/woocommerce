/**
 * Internal dependencies
 */
import { LineItem, Order, Refund } from '../../data/types';
import { getItemsNotInAnyFulfillment } from '../order-utils';

jest.mock( '../../data/shipment-providers', () => [] );

const lineItem = ( props: Partial< LineItem > ) => props as LineItem;

const refundOf = ( props: Partial< LineItem > ) =>
	( { id: 200, line_items: [ lineItem( props ) ] } ) as Refund;

// Two variations of the same product.
const order = {
	id: 1,
	line_items: [
		lineItem( { id: 10, product_id: 5, variation_id: 51, quantity: 2 } ),
		lineItem( { id: 11, product_id: 5, variation_id: 52, quantity: 2 } ),
	],
} as Order;

const getRemaining = ( refunds: Refund[] ) =>
	getItemsNotInAnyFulfillment( [], order, refunds ).map(
		( { item_id, selection } ) => [ item_id, selection.length ]
	);

describe( 'getItemsNotInAnyFulfillment', () => {
	it( 'takes a refund off the variation that was refunded', () => {
		expect(
			getRemaining( [
				refundOf( {
					id: 20,
					product_id: 5,
					variation_id: 52,
					quantity: -2,
					meta_data: [
						{ id: 1, key: '_refunded_item_id', value: '11' },
					],
				} ),
			] )
		).toEqual( [ [ 10, 2 ] ] );
	} );

	it( 'falls back to the product when the refund does not name the item', () => {
		expect(
			getRemaining( [
				refundOf( { id: 20, product_id: 5, quantity: -1 } ),
			] )
		).toEqual( [
			[ 10, 1 ],
			[ 11, 2 ],
		] );
	} );
} );
