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
 * Queue an exit synchronously and report whether this page added it.
 */
function queueExitPage( pageId: string ) {
	if ( ! window.localStorage ) {
		return false;
	}

	const items = getExitPageData();
	if ( items.includes( pageId ) ) {
		return false;
	}

	window.localStorage.setItem(
		CUSTOMER_EFFORT_SCORE_EXIT_PAGE_KEY,
		JSON.stringify( [ ...items, pageId ].slice( -10 ) )
	);
	return true;
}

/**
 * Adds the page to the exit page list in Localstorage.
 *
 * @param {string} pageId of page exited early.
 */
export const addExitPage = async ( pageId: string ) => {
	const trackingOption = await resolveSelect( optionsStore ).getOption(
		ALLOW_TRACKING_OPTION_NAME
	);
	if ( trackingOption === 'yes' ) {
		queueExitPage( pageId );
	}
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

const exitPageCleanups = new Map< string, () => void >();

/**
 * Removes the exit page listeners.
 *
 * @param pageId The page being tracked.
 */
export const removeCustomerEffortScoreExitPageListener = ( pageId: string ) => {
	exitPageCleanups.get( pageId )?.();
	exitPageCleanups.delete( pageId );
};

/**
 * Records an exit when the user leaves with unsaved changes.
 *
 * @param pageId            The page being tracked.
 * @param hasUnsavedChanges Whether the page has unsaved changes.
 */
export const addCustomerEffortScoreExitPageListener = (
	pageId: string,
	hasUnsavedChanges: () => boolean
) => {
	removeCustomerEffortScoreExitPageListener( pageId );

	// Start resolving now. The browser can freeze the page as soon as pagehide returns.
	const { getOption } = select( optionsStore );
	getOption( ALLOW_TRACKING_OPTION_NAME );

	let queued = false;
	const onPageHide = () => {
		queued =
			getOption( ALLOW_TRACKING_OPTION_NAME ) === 'yes' &&
			hasUnsavedChanges() &&
			queueExitPage( pageId );
	};
	const onPageShow = ( event: PageTransitionEvent ) => {
		if ( event.persisted && queued ) {
			removeExitPage( pageId );
			queued = false;
		}
	};

	window.addEventListener( 'pagehide', onPageHide );
	window.addEventListener( 'pageshow', onPageShow );
	exitPageCleanups.set( pageId, () => {
		window.removeEventListener( 'pagehide', onPageHide );
		window.removeEventListener( 'pageshow', onPageShow );
	} );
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
