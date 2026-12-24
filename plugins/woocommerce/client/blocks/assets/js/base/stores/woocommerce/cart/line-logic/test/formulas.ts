/**
 * Internal dependencies
 */
import { CANT_TELL, computeChange } from '../index';
import type { Kind, PermissionName, ServerCart } from '../types';
import { cases, formulas, getRecorded } from './helpers/parity';

/**
 * The kind of a change the server accepted: an add whose answer holds a line
 * the cart before didn't is an add that creates a line.
 *
 * @param kind   The change's kind as posted.
 * @param before The cart before it.
 * @param after  The server's answer.
 * @return The kind.
 */
const getKind = (
	kind: 'add' | 'update' | 'remove',
	before: ServerCart,
	after: ServerCart
): Kind => {
	if ( kind !== 'add' ) {
		return kind;
	}
	const keys = new Set( before.items.map( ( { key } ) => key ) );
	return after.items.some( ( { key } ) => ! keys.has( key ) )
		? 'add_new'
		: 'add_existing';
};

describe( "the server model's formulas table", () => {
	it( 'lists, for each kind, the values the logic computes for a change of that kind the server accepted', () => {
		const computed: Record< Kind, Set< PermissionName > > = {
			add_new: new Set(),
			add_existing: new Set(),
			update: new Set(),
			remove: new Set(),
		};
		for ( const recorded of cases.map( getRecorded ) ) {
			recorded.changes.forEach( ( { change, status, cart }, index ) => {
				if ( status >= 400 ) {
					return;
				}
				const before = index
					? recorded.changes[ index - 1 ].cart
					: recorded.cart;
				const result = computeChange(
					before,
					recorded.products,
					change
				);
				const isKnown = ( value: unknown ) => value !== CANT_TELL;
				const values = computed[ getKind( change.kind, before, cart ) ];
				if ( isKnown( result.items ) ) {
					values.add( 'items' );
				}
				if ( Object.values( result.quantities ).some( isKnown ) ) {
					values.add( 'items.*.quantity' );
				}
				if ( Object.values( result.parents ).some( isKnown ) ) {
					values.add( 'items.*.parent_item_key' );
				}
				if ( isKnown( result.items_count ) ) {
					values.add( 'items_count' );
				}
			} );
		}

		const sorted = ( table: Record< Kind, Iterable< PermissionName > > ) =>
			Object.fromEntries(
				Object.entries( table ).map( ( [ kind, values ] ) => [
					kind,
					[ ...values ].sort(),
				] )
			);
		expect( sorted( computed ) ).toEqual( sorted( formulas ) );
	} );
} );
