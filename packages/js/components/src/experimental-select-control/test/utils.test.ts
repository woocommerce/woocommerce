/**
 * Internal dependencies
 */
import { defaultGetFilteredItems, defaultGetItemLabel } from '../utils';

const toItems = ( labels: string[] ) =>
	labels.map( ( label ) => ( { label, value: label } ) );

const filterLabels = ( labels: string[], inputValue: string ) =>
	defaultGetFilteredItems(
		toItems( labels ),
		inputValue,
		[],
		defaultGetItemLabel
	).map( ( { label } ) => label );

describe( 'defaultGetFilteredItems', () => {
	it( 'keeps every item that matches', () => {
		expect(
			filterLabels( [ 'Apple', 'Apricot', 'Banana', 'Grape' ], 'ap' )
		).toEqual( [ 'Apple', 'Apricot', 'Grape' ] );
	} );
} );
