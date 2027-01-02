/**
 * External dependencies
 */
import { useUserPreferences } from '@woocommerce/data';

const WEEK_IN_MS = 7 * 24 * 60 * 60 * 1000;

/**
 * Added to the orders list URL to start the tour there, even when no listed order is left to fulfill.
 */
export const START_TOUR_QUERY_ARG = 'fulfillments_tour';

/**
 * Tells whether the current user still has to see the order fulfillments tour.
 */
export const useOrderFulfillmentsTour = () => {
	const {
		updateUserPreferences,
		isRequesting,
		order_fulfillments_tour_shown: hasShownTour,
		order_fulfillments_tour_snoozed_until: snoozedUntil,
	} = useUserPreferences();

	return {
		// The value is undefined when fulfillments or the tour are off, or when the user could not be loaded.
		isPending:
			! isRequesting &&
			hasShownTour !== undefined &&
			hasShownTour !== 'yes',
		isSnoozed: Number( snoozedUntil ) > Date.now(),
		markAsShown: () => {
			void updateUserPreferences( {
				order_fulfillments_tour_shown: 'yes',
			} );
		},
		snooze: () => {
			void updateUserPreferences( {
				order_fulfillments_tour_snoozed_until: Date.now() + WEEK_IN_MS,
			} );
		},
	};
};
