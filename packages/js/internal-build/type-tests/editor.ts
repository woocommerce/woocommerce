/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import type { Equal, Expect } from './assertions';

// EditorProvider reads the current post ID by store name.
export function useCurrentPostId() {
	return useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostId(),
		[]
	);
}

export type EditorTypeTest = Expect<
	Equal< ReturnType< typeof useCurrentPostId >, number | string | null >
>;
