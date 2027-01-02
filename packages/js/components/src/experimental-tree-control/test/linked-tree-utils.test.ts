/**
 * Internal dependencies
 */
import { createLinkedTree } from '../linked-tree-utils';

const items = [
	{ value: '1', label: 'Shirts' },
	{ value: '2', label: 'Long sleeve (cotton)', parent: '1' },
];

describe( 'createLinkedTree', () => {
	it.each( [ '(', '(COT' ] )(
		'expands the parent of an item that contains "%s"',
		( text ) => {
			expect( createLinkedTree( items, text )[ 0 ].data.isExpanded ).toBe(
				true
			);
		}
	);

	it( 'does not treat the typed text as a pattern', () => {
		expect( createLinkedTree( items, 'l.ng' )[ 0 ].data.isExpanded ).toBe(
			false
		);
	} );
} );
