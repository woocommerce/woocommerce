/**
 * External dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { Equal, Expect } from './assertions';

export function useBlockEditorTypes() {
	// Checkout's view switcher reads the selected client ID by store name.
	const blockId = useSelect(
		( select ) => select( 'core/block-editor' ).getSelectedBlockClientId(),
		[]
	);

	// The product summary upgrade gets its replacement action by store name.
	const replacedBlock = useDispatch( 'core/block-editor' ).replaceBlock(
		'product-summary',
		[]
	);

	return { blockId, replacedBlock };
}

type BlockEditorTypes = ReturnType< typeof useBlockEditorTypes >;

export type BlockEditorTypeTests = [
	Expect< Equal< BlockEditorTypes[ 'blockId' ], string | null > >,
	Expect< Equal< BlockEditorTypes[ 'replacedBlock' ], Promise< void > > >,
];
