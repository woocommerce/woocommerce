/**
 * External dependencies
 */
import { TourKit, TourKitTypes } from '@woocommerce/components';
import { activityPanelStore } from '@woocommerce/data';
import { navigateTo } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import './card.scss';
import './style.scss';
import {
	START_TOUR_QUERY_ARG,
	useOrderFulfillmentsTour,
} from './use-order-fulfillments-tour';

const WOOCOMMERCE_MENU_SELECTOR = '#toplevel_page_woocommerce';

const WOOCOMMERCE_LINK_SELECTOR = `${ WOOCOMMERCE_MENU_SELECTOR } > a`;

// The orders table and the legacy posts table have different menu links.
const ORDERS_LINK_SELECTOR = [
	'admin.php?page=wc-orders',
	'edit.php?post_type=shop_order',
]
	.map( ( href ) => `${ WOOCOMMERCE_MENU_SELECTOR } a[href="${ href }"]` )
	.join( ',' );

// Setting effects replaces the TourKit defaults. Without the spotlight, Home stays usable.
const TOUR_EFFECTS: TourKitTypes.WooOptions[ 'effects' ] = {
	arrowIndicator: true,
	liveResize: {
		mutation: true,
		resize: true,
		rootElementSelector: '#wpwrap',
	},
};

// Places the card against the menu, with the arrow over it.
const POPPER_MODIFIERS: TourKitTypes.WooOptions[ 'popperModifiers' ] = [
	{ name: 'offset', options: { offset: [ 0, 0 ] } },
];

/**
 * Find what to point at. A folded menu keeps its links far above the page, and small screens hide it all.
 */
const findVisibleMenuItem = () =>
	[ ORDERS_LINK_SELECTOR, WOOCOMMERCE_LINK_SELECTOR ].find( ( selector ) => {
		const rect = document
			.querySelector( selector )
			?.getBoundingClientRect();
		return rect && rect.width > 0 && rect.right > 0 && rect.bottom > 0;
	} );

/**
 * Invites merchants with orders to fulfill to take the order fulfillments tour.
 */
export const OrderFulfillmentsHomeTooltip = () => {
	const [ target, setTarget ] = useState< string >();
	const { isPending, isSnoozed, markAsShown, snooze } =
		useOrderFulfillmentsTour();
	const isDue = isPending && ! isSnoozed;

	const hasOrdersToFulfill = useSelect(
		( select ) =>
			isDue &&
			( select( activityPanelStore ).getActivityPanelCounts()
				?.orders_to_fulfill_count ?? 0 ) > 0,
		[ isDue ]
	);

	useEffect( () => {
		if ( ! hasOrdersToFulfill ) {
			return;
		}
		const menuItem = findVisibleMenuItem();
		if ( menuItem && document.querySelector( ORDERS_LINK_SELECTOR ) ) {
			setTarget( menuItem );
			recordEvent( 'fulfillment_tour_invite_viewed' );
		}
	}, [ hasOrdersToFulfill ] );

	if ( ! target ) {
		return null;
	}

	const close = ( source: string ) => {
		setTarget( undefined );
		recordEvent( 'fulfillment_tour_invite_closed', { source } );
		// The focused button is about to go away.
		document.querySelector< HTMLElement >( target )?.focus();

		if ( source === 'done-btn' ) {
			const link =
				document.querySelector< HTMLAnchorElement >(
					ORDERS_LINK_SELECTOR
				);
			navigateTo( {
				url: addQueryArgs( link?.href, {
					[ START_TOUR_QUERY_ARG ]: 1,
				} ),
			} );
		} else if ( source === 'skip-btn' ) {
			snooze();
		} else {
			markAsShown();
		}
	};

	const config: TourKitTypes.WooConfig = {
		placement: 'right',
		steps: [
			{
				referenceElements: { desktop: target },
				meta: {
					name: 'orders-menu',
					heading: __( 'Fulfillment made simple', 'woocommerce' ),
					descriptions: {
						desktop: __(
							'You can now partially fulfill orders, track individual shipment statuses, and follow deliveries, all within the product.',
							'woocommerce'
						),
					},
					primaryButton: { text: __( 'Get started', 'woocommerce' ) },
					skipButton: {
						text: __( 'Maybe later', 'woocommerce' ),
						isVisible: true,
					},
				},
			},
		],
		closeHandler: ( _steps, _stepIndex, source ) => close( source ),
		options: {
			classNames: 'woocommerce-fulfillments-home-tooltip',
			effects: TOUR_EFFECTS,
			popperModifiers: POPPER_MODIFIERS,
			callbacks: {
				// Escape minimizes the tour, which renders nothing in WooCommerce, so close it instead.
				onMinimize: () => close( 'esc-key' ),
			},
		},
	};

	return <TourKit config={ config } />;
};
