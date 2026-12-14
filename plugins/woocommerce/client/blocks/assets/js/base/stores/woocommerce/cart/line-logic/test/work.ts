/**
 * External dependencies
 */
import md5 from 'md5';

/**
 * Internal dependencies
 */
import { CANT_TELL, computeChange, replayChanges } from '../index';
import type {
	CartChange,
	Kind,
	ProductInput,
	ServerCart,
	ServerCartItem,
} from '../types';

// The model builds an add's line key once each time it runs the add in a
// reading, so the calls to `md5` count the readings it runs.
jest.mock( 'md5', () =>
	jest.fn( jest.requireActual< typeof import( 'md5' ) >( 'md5' ) )
);

const ALL_KINDS: readonly Kind[] = [
	'add_new',
	'add_existing',
	'update',
	'remove',
];
const ALL = {
	properties: {
		items: ALL_KINDS,
		'items.*.quantity': ALL_KINDS,
		'items.*.parent_item_key': ALL_KINDS,
		items_count: ALL_KINDS,
	},
};

const getProduct = (
	id: number,
	maximum: number,
	overrides: Partial< ProductInput > = {}
): ProductInput => ( {
	id,
	parent: 0,
	type: 'simple',
	is_purchasable: true,
	is_in_stock: true,
	sold_individually: false,
	is_password_protected: false,
	add_to_cart: { minimum: 1, maximum, multiple_of: 1 },
	attributes: [],
	variations: [],
	...overrides,
} );

const getVariationLine = (
	index: number,
	maximum: number
): ServerCartItem => ( {
	key: `line-${ index }`,
	parent_item_key: null,
	id: 100 + index,
	type: 'variation',
	quantity: 1,
	quantity_limits: { minimum: 1, maximum, multiple_of: 1, editable: true },
	sold_individually: false,
	variation: [ { attribute: 'Color', value: 'Red' } ],
} );

/**
 * A variable product with one variation, and a cart of lines of other
 * products' variations whose product data isn't given.
 *
 * @param maximum The maximum the product, its variation and the lines show.
 * @param lines   How many lines the cart holds.
 * @return The cart, the product data and an add of the variation.
 */
const getVariationAdd = ( maximum: number, lines: number ) => {
	const cart: ServerCart = {
		items_count: lines,
		items: Array.from( { length: lines }, ( _, index ) =>
			getVariationLine( index, maximum )
		),
	};
	const products = {
		products: {
			1: getProduct( 1, maximum, {
				type: 'variable',
				attributes: [
					{
						name: 'Size',
						taxonomy: null,
						has_variations: true,
						terms: [ { name: 'S', slug: 'S' } ],
					},
				],
				variations: [
					{ id: 2, attributes: [ { name: 'Size', value: 'S' } ] },
				],
			} ),
		},
		productVariations: {
			2: getProduct( 2, maximum, { type: 'variation', parent: 1 } ),
		},
	};
	const add: CartChange = { kind: 'add', input: { id: 2, quantity: 1 } };
	return { cart, products, add };
};

describe( 'the work of the line logic', () => {
	beforeEach( () => {
		( md5 as unknown as jest.Mock ).mockClear();
	} );

	it( 'runs each add in one reading when every reading of the stock check agrees', () => {
		const products = {
			products: Object.fromEntries(
				Array.from( { length: 20 }, ( _, index ) => [
					index + 1,
					getProduct( index + 1, 9999 ),
				] )
			),
			productVariations: {},
		};
		const changes: CartChange[] = Array.from(
			{ length: 20 },
			( _, index ) => ( {
				kind: 'add',
				input: { id: index + 1, quantity: 1 },
			} )
		);

		const result = replayChanges(
			{ items: [], items_count: 0 },
			products,
			changes,
			ALL
		);

		expect( result.items_count ).toEqual( {
			value: 20,
			status: 'optimistic',
		} );
		expect( md5 ).toHaveBeenCalledTimes( 20 );
	} );

	it( "runs an add of a variation in one reading when the other variation lines can't take its stock past the maximum", () => {
		const { cart, products, add } = getVariationAdd( 9999, 12 );

		expect( computeChange( cart, products, add ).items_count ).toBe( 13 );
		expect( md5 ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'gives up on an add that would need too many readings, and answers CANT_TELL for what it can change', () => {
		const { cart, products, add } = getVariationAdd( 10, 12 );

		const result = computeChange( cart, products, add );

		expect( result.items_count ).toBe( CANT_TELL );
		expect( result.quantities[ 'line-0' ] ).toBe( 1 );
		// The model keeps at most 64 readings. Each one kept, and each split
		// of one, takes a run.
		expect(
			( md5 as unknown as jest.Mock ).mock.calls.length
		).toBeLessThanOrEqual( 2 * 64 + 1 );
	} );
} );
