/**
 * External dependencies
 */
import { getSetting } from '@woocommerce/settings';

/**
 * Gets the totals item description text from PHP-computed setting.
 *
 * @return {string} The description text for the totals item.
 */
export const getTotalsItemDescription = (): string => {
	return getSetting( 'miniCartFooterDescription', '' );
};
