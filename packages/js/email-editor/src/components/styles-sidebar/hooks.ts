/**
 * External dependencies
 */
import { useMemo } from '@wordpress/element';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { storeName } from '../../store';

/**
 * Theme settings scoped to the background color control only. Background
 * image and gradient stay disabled — the global styles Background screen
 * manages just the email background color; per-block background images are
 * unaffected.
 */
export function useBackgroundScreenSettings() {
	const theme = useSelect( ( select ) => select( storeName ).getTheme(), [] );
	return useMemo(
		() => ( {
			...theme?.settings,
			background: {
				backgroundImage: false,
				backgroundSize: false,
				gradient: false,
			},
		} ),
		[ theme?.settings ]
	);
}
