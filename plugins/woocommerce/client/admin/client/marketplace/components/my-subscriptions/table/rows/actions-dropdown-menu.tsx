/**
 * External dependencies
 */
import { DropdownMenu } from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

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

export default function ActionsDropdownMenu( props: {
	subscription: Subscription;
} ) {
	const controls = [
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
			onClick: () => {
				const { subscription } = props;
				// Open the tab within the click so popup blockers allow it, and point it at the link once it arrives.
				const tab = window.open( '', '_blank' );

				removeNotice( subscription.product_key );

				getReviewUrl( subscription )
					.then( ( url ) => {
						if ( ! tab ) {
							window.location.href = url;
							return;
						}
						tab.opener = null;
						tab.location.href = url;
					} )
					.catch( ( error: { message?: string } ) => {
						tab?.close();
						addNotice(
							subscription.product_key,
							error?.message ||
								__(
									"We couldn't open the review form on WooCommerce.com. Try again in a few minutes.",
									'woocommerce'
								),
							NoticeStatus.Error
						);
					} );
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
		/>
	);
}
