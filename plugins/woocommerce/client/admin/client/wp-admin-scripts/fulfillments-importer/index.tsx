/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import { createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import FulfillmentsImporterPage from './components/fulfillments-importer-page';
import { recordImporterEvent } from './utils/tracks';
import './style.scss';

const settings = window.wcFulfillmentsImporterSettings;

// Printed by FulfillmentsCsvImporterController on the import screen only.
const container = document.getElementById(
	'wc_fulfillments_importer_panel_container'
);

if ( container ) {
	recordImporterEvent( 'fulfillment_import_opened', {
		source: settings?.source ?? 'direct',
	} );
	createRoot( container ).render( <FulfillmentsImporterPage /> );
}

// On the orders list the script only links to the import screen. The link goes
// after the one that adds an order, like Import on the products list. A user who
// cannot add orders has no link and gets no button.
if ( settings?.importerUrl ) {
	const addOrderLink = document.querySelector( '.wrap .page-title-action' );
	if ( addOrderLink ) {
		const link = document.createElement( 'a' );
		link.href = settings.importerUrl;
		link.className = 'page-title-action wc-fulfillment-import-trigger';
		link.textContent = __( 'Import fulfillments', 'woocommerce' );
		addOrderLink.after( link );
	}
}
