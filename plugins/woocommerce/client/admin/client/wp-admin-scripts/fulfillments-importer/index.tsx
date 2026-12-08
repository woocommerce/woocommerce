/**
 * External dependencies
 */
import React, { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { createPortal, createRoot } from '@wordpress/element';

/**
 * Internal dependencies
 */
import FulfillmentsImporterModal from './components/fulfillments-importer-modal';
import './style.scss';

interface Props {
	buttonSlot: HTMLElement | null;
}

const FulfillmentsImporter: React.FC< Props > = ( { buttonSlot } ) => {
	// "Run Importer" under Tools > Import lands on the orders list with the
	// wizard open. wp_localize_script sends that flag as '1'.
	const [ isOpen, setIsOpen ] = useState(
		window.wcFulfillmentsImporterSettings?.autoOpen === '1'
	);

	return (
		<>
			{ buttonSlot
				? createPortal(
						<button
							type="button"
							className="page-title-action wc-fulfillment-import-trigger"
							onClick={ () => setIsOpen( true ) }
						>
							{ __( 'Import fulfillments', 'woocommerce' ) }
						</button>,
						buttonSlot
					)
				: null }
			{ isOpen ? (
				<FulfillmentsImporterModal
					onClose={ () => setIsOpen( false ) }
				/>
			) : null }
		</>
	);
};

// Printed by FulfillmentsCsvImporterController on the orders list only.
const container = document.getElementById(
	'wc_fulfillments_importer_panel_container'
);

if ( container ) {
	// The button goes after the link that adds an order, like the Import and
	// Export buttons on the products list. A user who cannot add orders has no
	// link and gets no button.
	const addOrderLink = document.querySelector( '.wrap .page-title-action' );
	let buttonSlot: HTMLElement | null = null;
	if ( addOrderLink ) {
		buttonSlot = document.createElement( 'span' );
		addOrderLink.after( buttonSlot );
	}

	createRoot( container ).render(
		<FulfillmentsImporter buttonSlot={ buttonSlot } />
	);
}
