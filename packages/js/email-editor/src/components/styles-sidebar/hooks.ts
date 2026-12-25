/**
 * External dependencies
 */
import { useMemo } from '@wordpress/element';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { storeName } from '../../store';
import { useHasStylesBackgroundPanel } from '../../private-apis';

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

/**
 * Whether the styles sidebar has a Background screen. False when the theme
 * settings turn off background color, for example through the
 * `woocommerce_email_editor_theme_json` filter.
 */
export function useHasBackgroundScreen(): boolean {
	return useHasStylesBackgroundPanel( useBackgroundScreenSettings() );
}
