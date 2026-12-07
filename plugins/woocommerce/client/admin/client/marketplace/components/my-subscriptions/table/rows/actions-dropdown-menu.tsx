/**
 * External dependencies
 */
import { DropdownMenu } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { moreVertical } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Subscription } from '../../types';
import { ADMIN_URL } from '../../../../../utils/admin-settings';
import { NoticeStatus } from '../../../../contexts/types';
import {
	addNotice,
	getReviewUrl,
	removeNotice,
} from '../../../../utils/functions';

// The tab is a same-origin about:blank until the link arrives, so it can say what it's waiting for.
// If its document can't be written (an extension or isolation policy), the tab just stays blank.
function showOpeningMessage( tab: Window ) {
	const message = __( 'Opening WooCommerce.com…', 'woocommerce' );

	try {
		const { documentElement, body } = tab.document;

		documentElement.lang = document.documentElement.lang;
		documentElement.dir = document.documentElement.dir;
		tab.document.title = message;
		body.style.font = '16px/1.5 sans-serif';
		body.textContent = message;
	} catch {}
}

// With the tab blocked, offer the link in a notice instead. It's single-use, so the notice goes once it's followed.
function offerReviewLink( subscription: Subscription, url: string ) {
	const { product_key: productKey, product_name: productName } = subscription;

	addNotice(
		productKey,
		sprintf(
			// translators: %s is the extension name.
			__( 'Your link to review %s is ready.', 'woocommerce' ),
			productName
		),
		NoticeStatus.Info,
		{
			actions: [
				{
					label: __( 'Leave a review', 'woocommerce' ),
					url,
					openInNewTab: true,
					onClick: () => removeNotice( productKey ),
				},
			],
		}
	);
}

export default function ActionsDropdownMenu( props: {
	subscription: Subscription;
} ) {
	const [ isOpeningReview, setIsOpeningReview ] = useState( false );

	const controls: Array< {
		title: string;
		onClick: () => void;
		isDisabled?: boolean;
	} > = [
		{
			title: __< string >( 'Manage in Plugins', 'woocommerce' ),
			onClick: () => {
				window.location.href = ADMIN_URL + 'plugins.php';
			},
		},
	];

	if ( props.subscription.can_review && props.subscription.product_key ) {
		controls.unshift( {
			title: __( 'Leave a review', 'woocommerce' ),
			// One link per click: a second click while waiting would open a second tab and request a second link.
			isDisabled: isOpeningReview,
			onClick: () => {
				const { subscription } = props;
				// Open the tab within the click so popup blockers allow it, and point it at the link once it arrives.
				const tab = window.open( '', '_blank' );
				if ( tab ) {
					showOpeningMessage( tab );
				}

				removeNotice( subscription.product_key );
				setIsOpeningReview( true );

				getReviewUrl( subscription )
					.then(
						( url ) => {
							if ( ! tab ) {
								offerReviewLink( subscription, url );
							} else if ( ! tab.closed ) {
								tab.opener = null;
								tab.location.href = url;
							}
						},
						( error: { message: string } ) => {
							tab?.close();
							addNotice(
								subscription.product_key,
								error.message,
								NoticeStatus.Error
							);
						}
					)
					.finally( () => setIsOpeningReview( false ) );
			},
		} );
	}

	if ( ! props.subscription.is_shared ) {
		controls.unshift( {
			title: __( 'Manage on WooCommerce.com', 'woocommerce' ),
			onClick: () => {
				window.open(
					'https://woocommerce.com/my-account/my-subscriptions',
					'_blank'
				);
			},
		} );
	}

	if ( props.subscription.documentation_url ) {
		controls.unshift( {
			title: __( 'View documentation', 'woocommerce' ),
			onClick: () => {
				window.open( props.subscription.documentation_url, '_blank' );
			},
		} );
	}

	return (
		<DropdownMenu
			icon={ moreVertical }
			label={ __( 'Actions', 'woocommerce' ) }
			controls={ controls }
			toggleProps={ {
				isBusy: isOpeningReview,
				'aria-busy': isOpeningReview || undefined,
			} }
		/>
	);
}
