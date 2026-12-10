/**
 * External dependencies
 */
import React, { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { createPortal, createRoot } from '@wordpress/element';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import FulfillmentsImporterModal from './components/fulfillments-importer-modal';
import './style.scss';

interface Props {
	buttonSlot: HTMLElement | null;
}

// The fulfillments drawer sits above the wizard, so close it first. Escape
// closes it even while its order is still loading.
function closeFulfillmentDrawer(): void {
	if (
		document.querySelector(
			'.woocommerce-fulfillment-drawer__panel.is-open'
		)
	) {
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Escape' } )
		);
	}
}

const FulfillmentsImporter: React.FC< Props > = ( { buttonSlot } ) => {
	// "Run Importer" under Tools > Import lands on the orders list with the
	// wizard open. wp_localize_script sends that flag as '1'.
	const [ isOpen, setIsOpen ] = useState(
		window.wcFulfillmentsImporterSettings?.autoOpen === '1'
	);

	// A closed wizard always gives focus to the button. The window's own focus
	// return is not enough: a wizard that opened with the page has nowhere to
	// return to, and a drawer closed on open leaves it on the order row.
	const buttonRef = useRef< HTMLButtonElement >( null );
	const wasOpenRef = useRef( isOpen );

	// The first value of isOpen never changes, so this counts the open on load
	// once. The button counts its own opens.
	const openedOnLoad = useRef( isOpen ).current;
	useEffect( () => {
		if ( openedOnLoad ) {
			recordEvent( 'fulfillment_import_opened', {
				source: 'tools_import',
			} );
		}
	}, [ openedOnLoad ] );

	useEffect( () => {
		const justClosed = wasOpenRef.current && ! isOpen;
		wasOpenRef.current = isOpen;
		if ( justClosed ) {
			buttonRef.current?.focus();
		}
	}, [ isOpen ] );

	return (
		<>
			{ buttonSlot
				? createPortal(
						<button
							ref={ buttonRef }
							type="button"
							className="page-title-action wc-fulfillment-import-trigger"
							onClick={ () => {
								closeFulfillmentDrawer();
								setIsOpen( true );
								recordEvent( 'fulfillment_import_opened', {
									source: 'orders_list',
								} );
							} }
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
