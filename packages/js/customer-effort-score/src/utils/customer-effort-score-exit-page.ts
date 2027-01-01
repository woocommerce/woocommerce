/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { optionsStore } from '@woocommerce/data';
import { dispatch, resolveSelect, select } from '@wordpress/data';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { ALLOW_TRACKING_OPTION_NAME } from '../constants';
import store from '../store';

interface AdminWindow extends Window {
	pagenow?: string;
	adminpage?: string;
}
declare let window: AdminWindow;

const CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY = 'customer-effort-score-exit-page';

/**
 * Gets the list of exited pages from Localstorage.
 */
export const getExitPageData = () => {
	if ( ! window.localStorage ) {
		return [];
	}

	const items = window.localStorage.getItem(
		CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY
	);
	const parsedJSONItems = items ? JSON.parse( items ) : [];
	const arrayItems = Array.isArray( parsedJSONItems ) ? parsedJSONItems : [];

	return arrayItems;
};

/**
 * Returns the value of whether tracking is allowed or not.
 *
 * @return boolean
 */
const isTrackingAllowed = async () => {
	const trackingOption = await resolveSelect( optionsStore ).getOption(
		ALLOW_TRACKING_OPTION_NAME
	);

	return trackingOption === 'yes';
};

/**
 * Reads the current tracking permission synchronously from optionsStore when available.
 *
 * @param {boolean | undefined} fallback Prefetched permission to use while unresolved.
 * @return {boolean | undefined} Current permission, or undefined if unresolved.
 */
const getResolvedTrackingAllowed = (
	fallback?: boolean
): boolean | undefined => {
	const storeSelectors = select( optionsStore ) as
		| { getOption?: ( optionName: string ) => unknown }
		| undefined;
	const liveOption = storeSelectors?.getOption?.(
		ALLOW_TRACKING_OPTION_NAME
	);

	if ( liveOption !== undefined ) {
		return liveOption === 'yes';
	}

	return fallback;
};

/**
 * Saves the passed in page id to the exit page list in Localstorage.
 *
 * @param {string} pageId of page exited early.
 * @return {boolean} True when this call added a new entry for pageId.
 */
const saveExitPage = ( pageId: string ): boolean => {
	try {
		if ( ! window.localStorage ) {
			return false;
		}

		let items = getExitPageData();

		if ( items.includes( pageId ) ) {
			return false;
		}

		items.push( pageId );
		items = items.slice( -10 ); // Upper limit.

		window.localStorage.setItem(
			CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY,
			JSON.stringify( items )
		);

		return true;
	} catch {
		return false;
	}
};

/**
 * Adds the page to the exit page list in Localstorage.
 *
 * @param {string} pageId of page exited early.
 */
export const addExitPage = async ( pageId: string ): Promise< void > => {
	const allowTracking = await isTrackingAllowed();

	if ( ! allowTracking ) {
		return;
	}

	saveExitPage( pageId );
};

/**
 * Removes the passed in page id from the list in Localstorage.
 *
 * @param {string} pageId of page to be removed.
 */
export const removeExitPage = ( pageId: string ) => {
	if ( ! window.localStorage ) {
		return;
	}

	let items = getExitPageData();

	items = items.filter( ( pageExitedId ) => pageExitedId !== pageId );
	items = items.slice( -10 ); // Upper limit.

	window.localStorage.setItem(
		CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY,
		JSON.stringify( items )
	);
};

type ExitPageListeners = {
	storage: ( event: StorageEvent ) => void;
	pageHide: () => void;
	pageShow: ( event: PageTransitionEvent ) => void;
};

const eventListeners: Record< string, ExitPageListeners > = {};

/**
 * Removes the pagehide and pageshow exit page listeners.
 *
 * @param {string} pageId the page id to remove the listeners from.
 */
export const removeCustomerEffortScoreExitPageListener = ( pageId: string ) => {
	if ( eventListeners[ pageId ] ) {
		window.removeEventListener(
			'pagehide',
			eventListeners[ pageId ].pageHide
		);
		window.removeEventListener(
			'pageshow',
			eventListeners[ pageId ].pageShow
		);
		window.removeEventListener( 'storage', eventListeners[ pageId ].storage );
		delete eventListeners[ pageId ];
	}
};

/**
 * Adds pagehide and pageshow event listeners to record unsaved exits without blocking bfcache.
 *
 * @param {string}   pageId            the page id of the page being exited early.
 * @param {Function} hasUnsavedChanges callback to check if the page had unsaved changes.
 */
export const addCustomerEffortScoreExitPageListener = (
	pageId: string,
	hasUnsavedChanges: () => boolean
) => {
	if ( eventListeners[ pageId ] ) {
		removeCustomerEffortScoreExitPageListener( pageId );
	}

	// Pre-fetch the tracking option so that it is available synchronously on pagehide.
	let cachedAllowTracking: boolean | undefined;
	let recordedByThisPage = false;
	let retryCleanup = false;
	let exitAttemptId = 0;
	void isTrackingAllowed().then(
		( allowTracking ) => {
			cachedAllowTracking = allowTracking;
		},
		() => {}
	);

	const listeners: ExitPageListeners = {
		storage: ( event: StorageEvent ) => {
			// A different document may now own the same page ID.
			if (
				event.key === null ||
				event.key === CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY
			) {
				retryCleanup = false;
			}
		},
		pageHide: () => {
			if ( retryCleanup ) {
				retryCleanup = false;
				try {
					removeExitPage( pageId );
				} catch {
					// Storage is still unavailable. Continue the normal exit path.
				}
			}
			recordedByThisPage = false;

			if ( ! hasUnsavedChanges() ) {
				return;
			}

			const allowTracking =
				getResolvedTrackingAllowed( cachedAllowTracking );

			if ( allowTracking === true ) {
				recordedByThisPage = saveExitPage( pageId );
			} else if ( allowTracking === undefined ) {
				const attemptId = ++exitAttemptId;
				void isTrackingAllowed().then(
					( allowed ) => {
						if ( allowed && attemptId === exitAttemptId ) {
							recordedByThisPage = saveExitPage( pageId );
						}
					},
					() => {}
				);
			}
		},
		pageShow: ( event: PageTransitionEvent ) => {
			if ( ! event.persisted ) {
				return;
			}
			try {
				if ( recordedByThisPage ) {
					removeExitPage( pageId );
				}
			} catch {
				retryCleanup = true;
			} finally {
				recordedByThisPage = false;
				++exitAttemptId;
			}
		},
	};

	eventListeners[ pageId ] = listeners;
	window.addEventListener( 'storage', listeners.storage );
	window.addEventListener( 'pagehide', listeners.pageHide );
	window.addEventListener( 'pageshow', listeners.pageShow );
};

/**
 * Returns the exit page copy of the passed in pageId.
 *
 * @param {string} pageId page id.
 */
function getExitPageCESCopy( pageId: string ) {
	switch ( pageId ) {
		case 'product_edit_view':
		case 'editing_new_product':
			return {
				action:
					pageId === 'editing_new_product' ? 'new_product' : pageId,
				noticeLabel: __(
					'How is your experience with editing products?',
					'woocommerce'
				),
				title: __(
					"How's your experience with editing products?",
					'woocommerce'
				),
				description: __(
					'We noticed you started editing a product, then left. How was it? Your feedback will help create a better experience for thousands of merchants like you.',
					'woocommerce'
				),
				firstQuestion: __(
					'The product editing screen is easy to use',
					'woocommerce'
				),
				secondQuestion: __(
					"The product editing screen's functionality meets my needs",
					'woocommerce'
				),
			};
		case 'product_add_view':
		case 'new_product':
			return {
				action: pageId,
				noticeLabel: __(
					'How is your experience with creating products?',
					'woocommerce'
				),
				title: __(
					'How is your experience with creating products?',
					'woocommerce'
				),
				description: __(
					'We noticed you started creating a product, then left. How was it? Your feedback will help create a better experience for thousands of merchants like you.',
					'woocommerce'
				),
				firstQuestion: __(
					'The product creation screen is easy to use',
					'woocommerce'
				),
				secondQuestion: __(
					"The product creation screen's functionality meets my needs",
					'woocommerce'
				),
			};
		case 'settings_change':
			return {
				action: pageId,
				icon: '⚙️',
				noticeLabel: __(
					'Did you find the right setting?',
					'woocommerce'
				),
				title: __(
					'How’s your experience with settings?',
					'woocommerce'
				),
				description: __(
					'We noticed you started changing store settings, then left. How was it? Your feedback will help create a better experience for thousands of merchants like you.',
					'woocommerce'
				),
				firstQuestion: __(
					'The settings screen is easy to use',
					'woocommerce'
				),
				secondQuestion: __(
					"The settings screen's functionality meets my needs",
					'woocommerce'
				),
			};
		case 'shop_order_update':
			return {
				action: pageId,
				icon: '📦',
				noticeLabel: __(
					'How easy or difficult was it to update this order?',
					'woocommerce'
				),
				title: __(
					"How's your experience with orders?",
					'woocommerce'
				),
				description: __(
					'We noticed you started editing an order, then left. How was it? Your feedback will help create a better experience for thousands of merchants like you.',
					'woocommerce'
				),
				firstQuestion: __(
					'The order editing screen is easy to use',
					'woocommerce'
				),
				secondQuestion: __(
					"The order details screen's functionality meets my needs",
					'woocommerce'
				),
			};
		case 'import_products':
			return {
				action: pageId,
				icon: '🔄',
				noticeLabel: __(
					'How is your experience with importing products?',
					'woocommerce'
				),
				title: __(
					`How's your experience with importing products?`,
					'woocommerce'
				),
				description: __(
					'We noticed you started importing products, then left. How was it? Your feedback will help create a better experience for thousands of merchants like you.',
					'woocommerce'
				),
				firstQuestion: __(
					'The product import screen is easy to use',
					'woocommerce'
				),
				secondQuestion: __(
					"The product import screen's functionality meets my needs",
					'woocommerce'
				),
			};
		default:
			return null;
	}
}

/**
 * Stores trigger conditions for exit page actions.
 *
 * @param {string} pageId page id.
 */
function getShouldExitPageFire( pageId: string ) {
	const conditionPageMap: Record< string, () => boolean > = {
		import_products: () =>
			( getQuery() as { page: string } ).page !== 'product_importer',
	};

	return conditionPageMap[ pageId ] ? conditionPageMap[ pageId ]() : true;
}

/**
 * Checks the exit page list and triggers a CES survey for the first item in the list.
 */
export function triggerExitPageCesSurvey() {
	const exitPageItems: string[] = getExitPageData();
	if ( exitPageItems?.length ) {
		if ( ! getShouldExitPageFire( exitPageItems[ 0 ] ) ) {
			return;
		}

		const copy = getExitPageCESCopy( exitPageItems[ 0 ] );

		if ( copy?.title?.length ) {
			void dispatch( store ).addCesSurvey( {
				...copy,
				pageNow: window.pagenow,
				adminPage: window.adminpage,
				props: {
					ces_location: 'outside',
				},
			} );
		}
		removeExitPage( exitPageItems[ 0 ] );
	}
}
