/**
 * External dependencies
 */
import React, {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from 'react';
// eslint-disable-next-line @wordpress/use-recommended-components -- TourKit does not provide the @wordpress/ui theme tokens.
import { ExternalLink } from '@wordpress/components';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { TourKit, TourKitTypes } from '@woocommerce/components';
import { getQuery } from '@woocommerce/navigation';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import './style.scss';
import '../../../../guided-tours/order-fulfillments-tour/card.scss';
import {
	START_TOUR_QUERY_ARG,
	useOrderFulfillmentsTour,
} from '~/guided-tours/order-fulfillments-tour/use-order-fulfillments-tour';

const COLUMN_HEADER_SELECTOR =
	'.wp-list-table thead .column-fulfillment_status';

const TRIGGER_SELECTOR = '.wp-list-table a.fulfillments-trigger';

const DRAWER_STEP_INDEX = 2;

const FORWARD_BUTTON_SELECTOR =
	'.woocommerce-fulfillments-tour .woocommerce-tour-kit-step-navigation button:last-child';

// Setting effects replaces the TourKit defaults, so they are repeated here,
// except that the page is locked without being dimmed, and only scrolls when
// the target is out of view.
// Kept outside the component because TourKit scrolls again whenever the
// autoScroll object changes.
const TOUR_EFFECTS: TourKitTypes.WooOptions[ 'effects' ] = {
	spotlight: {
		styles: { outline: 'none' },
		interactivity: {
			enabled: true,
			rootElementSelector: '#wpwrap',
		},
	},
	arrowIndicator: true,
	autoScroll: {
		behavior: 'auto',
		block: 'nearest',
	},
	liveResize: {
		mutation: true,
		resize: true,
		rootElementSelector: '#wpwrap',
	},
};

/**
 * Find the order to show, which is the first one listed.
 *
 * @param isRequested Whether the merchant asked for the tour. Otherwise it needs an order that is paid for and not completely fulfilled.
 */
const findOrderToShow = ( isRequested: boolean ): number | null => {
	const header = document.querySelector< HTMLElement >(
		COLUMN_HEADER_SELECTOR
	);
	// The column is hidden on small screens and through the screen options.
	if ( ! header?.offsetParent ) {
		return null;
	}

	// The orders table and the legacy posts table prefix the row class differently.
	const orderToFulfill = document.querySelector(
		[ 'tr.status-processing', 'tr.status-wc-processing' ]
			.map(
				( row ) =>
					`${ row } .fulfillment-status:not([data-fulfillment-status="fulfilled"])`
			)
			.join( ',' )
	);

	if ( ! isRequested && ! orderToFulfill ) {
		return null;
	}

	const trigger = document.querySelector< HTMLElement >( TRIGGER_SELECTOR );
	return parseInt( trigger?.dataset.orderId ?? '', 10 ) || null;
};

const getSteps = ( orderId: number ): TourKitTypes.WooStep[] => [
	{
		referenceElements: { desktop: COLUMN_HEADER_SELECTOR },
		meta: {
			name: 'fulfillment-status',
			heading: __( 'Stay on top of fulfillment status', 'woocommerce' ),
			descriptions: {
				desktop: __(
					'Now you can view all orders organized by their fulfillment status.',
					'woocommerce'
				),
			},
		},
	},
	{
		referenceElements: {
			desktop: `a.fulfillments-trigger[data-order-id="${ orderId }"]`,
		},
		meta: {
			name: 'fulfillment-details',
			heading: __(
				'View more details on the fulfillment',
				'woocommerce'
			),
			descriptions: {
				desktop: __(
					'Select the pencil icon to see what has shipped and what is left to fulfill.',
					'woocommerce'
				),
			},
			secondaryButton: { text: __( 'Previous', 'woocommerce' ) },
		},
	},
	{
		referenceElements: {
			desktop: '.woocommerce-fulfillment-drawer__tour-anchor',
		},
		meta: {
			name: 'fulfillment-drawer',
			heading: __( 'Fulfill the order from here', 'woocommerce' ),
			descriptions: {
				desktop: createInterpolateElement(
					__(
						'Choose the items you’re sending, add tracking details, and let your customer know. <link>Learn more about order fulfillment</link>',
						'woocommerce'
					),
					{
						link: (
							<ExternalLink href="https://woocommerce.com/document/order-fulfillment/">
								{ null }
							</ExternalLink>
						),
					}
				),
			},
			secondaryButton: { text: __( 'Previous', 'woocommerce' ) },
			primaryButton: { text: __( 'Finish', 'woocommerce' ) },
		},
	},
];

interface Props {
	/** Whether the tour may start now. It has no effect once the tour is running. */
	canStart: boolean;
	/** Called with true when the tour starts, and false when it ends. */
	onToggle: ( isOpen: boolean ) => void;
	/** Must be a stable reference, since the tour calls it again when it changes. */
	onShowOrder: ( orderId: number ) => void;
	/** Must be a stable reference, since the tour calls it again when it changes. */
	onHideOrder: () => void;
}

/**
 * Introduces the fulfillment tools on the orders list, once per user.
 */
export default function OnboardingTour( {
	canStart,
	onToggle,
	onShowOrder,
	onHideOrder,
}: Props ) {
	const [ orderId, setOrderId ] = useState< number | null >( null );
	const [ isDrawerStep, setIsDrawerStep ] = useState( false );
	const hasStarted = useRef( false );
	const { isPending, isSnoozed, markAsShown, snooze } =
		useOrderFulfillmentsTour();
	const isRequested = START_TOUR_QUERY_ARG in getQuery();
	const shouldStart = canStart && isPending && ( isRequested || ! isSnoozed );

	useEffect( () => {
		if ( ! shouldStart || hasStarted.current ) {
			return;
		}
		const orderToShow = findOrderToShow( isRequested );
		if ( ! orderToShow ) {
			// Home would otherwise keep offering a tour that cannot run here.
			if ( isRequested && ! isSnoozed ) {
				snooze();
			}
			return;
		}
		hasStarted.current = true;
		setOrderId( orderToShow );
		onToggle( true );
		recordEvent( 'fulfillment_tour_started' );
	}, [ shouldStart, isRequested, isSnoozed, snooze, onToggle ] );

	const steps = useMemo(
		() => ( orderId ? getSteps( orderId ) : [] ),
		[ orderId ]
	);

	const onStepView = useCallback(
		( stepIndex: number ) => {
			if ( orderId && stepIndex === DRAWER_STEP_INDEX ) {
				onShowOrder( orderId );
			} else {
				onHideOrder();
			}
			// React reuses the buttons between steps, which would leave the focus on "Previous".
			document
				.querySelector< HTMLElement >( FORWARD_BUTTON_SELECTOR )
				?.focus();
		},
		[ orderId, onShowOrder, onHideOrder ]
	);

	if ( ! orderId ) {
		return null;
	}

	// Runs with the step change, so that the card is never drawn in the wrong place.
	const updatePlacement = ( stepIndex: number ) =>
		setIsDrawerStep( stepIndex === DRAWER_STEP_INDEX );

	const closeTour = ( stepIndex: number, source: string ) => {
		setOrderId( null );
		onToggle( false );
		markAsShown();
		recordEvent(
			source === 'done-btn'
				? 'fulfillment_tour_completed'
				: 'fulfillment_tour_dismissed',
			{ step: steps[ stepIndex ].meta.name, source }
		);
	};

	const config: TourKitTypes.WooConfig = {
		steps,
		placement: isDrawerStep ? 'left' : 'bottom',
		closeHandler: ( _steps, stepIndex, source ) =>
			closeTour( stepIndex, source ),
		options: {
			classNames: 'woocommerce-fulfillments-tour',
			effects: TOUR_EFFECTS,
			callbacks: {
				onStepView,
				onNextStep: updatePlacement,
				onPreviousStep: updatePlacement,
				// Escape minimizes the tour, which renders nothing in WooCommerce, so close it instead.
				onMinimize: ( stepIndex ) => closeTour( stepIndex, 'esc-key' ),
			},
		},
	};

	return <TourKit config={ config } />;
}
