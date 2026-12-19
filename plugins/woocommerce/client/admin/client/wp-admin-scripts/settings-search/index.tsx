/**
 * Adds the settings search box to the header of the WooCommerce settings screens,
 * and locates the setting that a search result points to when its screen opens.
 */

/**
 * External dependencies
 */
import domReady from '@wordpress/dom-ready';
import { registerPlugin } from '@wordpress/plugins';
import { WooHeaderItem } from '@woocommerce/admin-layout';

/**
 * Internal dependencies
 */
import './style.scss';
import { handleArrival } from './arrival';
import { requestCollection } from './collect';
import { SearchBox } from './search-box';

registerPlugin( 'woocommerce-settings-search', {
	scope: 'woocommerce-admin',
	render: () => (
		<WooHeaderItem order={ 5 }>
			<SearchBox />
		</WooHeaderItem>
	),
} );

domReady( handleArrival );
window.addEventListener( 'load', requestCollection );
