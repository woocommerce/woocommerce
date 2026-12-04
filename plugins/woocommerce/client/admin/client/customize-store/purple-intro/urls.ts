/**
 * External dependencies
 */
import { getAdminLink } from '@woocommerce/settings';

/**
 * Internal dependencies
 */
import { isWooExpress } from '~/utils/is-woo-express';

export const getMarketplaceThemesUrl = () =>
	isWooExpress()
		? getAdminLink( 'themes.php' )
		: getAdminLink(
				'admin.php?page=wc-admin&tab=themes&path=%2Fextensions'
		  );

/**
 * Classic themes have no Site Editor, so they open in the Customizer.
 */
export const getCurrentThemeEditorUrl = ( isBlockTheme: boolean ) => {
	if ( isBlockTheme ) {
		return getAdminLink( 'site-editor.php' );
	}

	const returnUrl = getAdminLink( 'admin.php?page=wc-admin' );
	return getAdminLink(
		`customize.php?return=${ encodeURIComponent( returnUrl ) }`
	);
};
