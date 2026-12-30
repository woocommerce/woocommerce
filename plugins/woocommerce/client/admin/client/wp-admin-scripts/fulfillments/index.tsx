/**
 * External dependencies
 */
import React, { useCallback, useLayoutEffect, useRef, useState } from 'react';
import { createRoot } from '@wordpress/element';
import { getQuery } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import './style.scss';
import FulfillmentDrawer from './components/user-interface/fulfillment-drawer/fulfillment-drawer';
import OnboardingTour from './components/onboarding-tour';

function FulfillmentsController() {
	const [ isOpen, setIsOpen ] = useState( false );
	const [ orderId, setOrderId ] = useState< number | null >( null );
	const [ isTourOpen, setIsTourOpen ] = useState( false );
	const clearOrderTimeout = useRef< ReturnType< typeof setTimeout > >();
	const query = getQuery();
	const isOrderDetailsPage =
		Object.prototype.hasOwnProperty.call( query, 'id' ) ||
		Object.prototype.hasOwnProperty.call( query, 'post' );

	const deselectOrderRow = useCallback( () => {
		document.querySelectorAll( '.type-shop_order' ).forEach( ( row ) => {
			row.classList.remove( 'is-selected' );
		} );
	}, [] );

	const selectOrderRow = useCallback(
		( button: HTMLElement ) => {
			const targetRow = button.closest( 'tr' );
			deselectOrderRow();
			targetRow?.classList.add( 'is-selected' );
		},
		[ deselectOrderRow ]
	);

	const showOrder = useCallback( ( id: number ) => {
		// Reopening right after closing must not lose the order to the pending cleanup.
		clearTimeout( clearOrderTimeout.current );
		setOrderId( id );
		setIsOpen( true );
	}, [] );

	const closeFulfillmentDrawer = useCallback( () => {
		deselectOrderRow();
		setIsOpen( false );
		clearTimeout( clearOrderTimeout.current );
		clearOrderTimeout.current = setTimeout( () => {
			setOrderId( null );
		}, 300 );
	}, [ deselectOrderRow ] );

	const showOrderInTour = useCallback(
		( id: number ) => {
			const trigger = document.querySelector< HTMLElement >(
				`.fulfillments-trigger[data-order-id="${ id }"]`
			);
			if ( trigger ) {
				selectOrderRow( trigger );
			}
			showOrder( id );
		},
		[ selectOrderRow, showOrder ]
	);

	const toggleTour = useCallback( ( isStarting: boolean ) => {
		if ( ! isStarting ) {
			// The drawer returns the focus to where it was, and the tour's own buttons are about to go away.
			document
				.querySelector< HTMLElement >(
					'.type-shop_order.is-selected a.fulfillments-trigger'
				)
				?.focus( { preventScroll: true } );
		}
		setIsTourOpen( isStarting );
	}, [] );

	const openFulfillmentDrawer = useCallback(
		( id: number ) => {
			showOrder( id );
			recordEvent( 'fulfillment_modal_opened', {
				source: isOrderDetailsPage
					? 'order_detail_page'
					: 'orders_list',
				order_id: id,
			} );
		},
		[ showOrder, isOrderDetailsPage ]
	);

	useLayoutEffect( () => {
		const handleClick = ( e: Event ) => {
			const target = e.target as HTMLElement;
			if ( target.closest( '.fulfillments-trigger' ) ) {
				const button = target.closest(
					'.fulfillments-trigger'
				) as HTMLButtonElement;
				const id = parseInt( button.dataset.orderId || '', 10 );
				if ( id ) {
					e.preventDefault();
					e.stopPropagation();
					selectOrderRow( button );
					openFulfillmentDrawer( id );
				}
			}
		};

		document.body.addEventListener( 'click', handleClick );

		return () => {
			document.body.removeEventListener( 'click', handleClick );
		};
	}, [ selectOrderRow, openFulfillmentDrawer ] );

	return (
		<>
			<FulfillmentDrawer
				hasBackdrop={ isOrderDetailsPage }
				isOpen={ isOpen }
				isInert={ isTourOpen }
				orderId={ orderId }
				onClose={ closeFulfillmentDrawer }
			/>
			{ ! isOrderDetailsPage && (
				<OnboardingTour
					canStart={ ! isOpen }
					onToggle={ toggleTour }
					onShowOrder={ showOrderInTour }
					onHideOrder={ closeFulfillmentDrawer }
				/>
			) }
		</>
	);
}

export default FulfillmentsController;

const container = document.querySelector(
	'#wc_order_fulfillments_panel_container'
) as HTMLElement;

createRoot( container ).render( <FulfillmentsController /> );
