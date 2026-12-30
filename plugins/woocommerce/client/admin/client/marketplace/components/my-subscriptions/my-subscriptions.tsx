/**
 * External dependencies
 */
import { Button, VisuallyHidden } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import {
	createInterpolateElement,
	useContext,
	useEffect,
	useRef,
} from '@wordpress/element';
import { Icon, external } from '@wordpress/icons';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getAdminSetting } from '../../../utils/admin-settings';
import { SubscriptionsContext } from '../../contexts/subscriptions-context';
import './my-subscriptions.scss';
import {
	AvailableSubscriptionsTable,
	InstalledSubscriptionsTable,
} from './table/table';
import { subscriptionRow } from './table/table-rows';
import { Subscription } from './types';
import { RefreshButton } from './table/actions/refresh-button';
import Notices from './notices';
import InstallModal from './table/actions/install-modal';
import { addNotice, connectUrl } from '../../utils/functions';
import {
	NoticeStatus,
	REFRESH_SUBSCRIPTIONS_NOTICE_ID,
} from '../../contexts/types';
import Notice from '../notice/notice';
import MySubscriptionsAccount from './my-subscriptions-account';
import { MARKETPLACE_CONNECT_DOCS_PATH } from '../constants';

/**
 * Whether the failure captured at page load has already been reported.
 *
 * Module scope rather than component state because this component is unmounted
 * whenever the merchant switches marketplace tabs. Held in the component, the
 * flag would reset on the way back and re-add a notice that had already been
 * dismissed.
 */
let pageLoadErrorReported = false;

export default function MySubscriptions(): React.JSX.Element {
	const { subscriptions, isLoading } = useContext( SubscriptionsContext );
	const wccomSettings = getAdminSetting( 'wccomHelper', {} );
	const installedHeadingRef = useRef< HTMLHeadingElement >( null );

	// Report the failure captured at page load as the notice a failed refresh
	// would report, under the same id. The Refresh button reruns the very
	// request this describes, so sharing the id means the later result replaces
	// the earlier one and a single problem yields a single dismissible notice.
	useEffect( () => {
		if ( pageLoadErrorReported || ! wccomSettings?.api_error_notice ) {
			return;
		}

		pageLoadErrorReported = true;

		addNotice(
			REFRESH_SUBSCRIPTIONS_NOTICE_ID,
			wccomSettings.api_error_notice,
			NoticeStatus.Error
		);
	}, [ wccomSettings?.api_error_notice ] );

	// The interpolation type misses tags with a space before the closing slash.
	const installedTableDescriptionElements = {
		a: (
			<a
				href="https://woocommerce.com/my-account/my-subscriptions"
				target="_blank"
				rel="nofollow noopener noreferrer"
			>
				your account
			</a>
		),
		custom_icon: <Icon icon={ external } size={ 12 } />,
	};
	const installedTableDescription = createInterpolateElement(
		__(
			'WooCommerce.com extensions and themes installed on this store. To see all your subscriptions go to <a>your account<custom_icon /></a> on WooCommerce.com.',
			'woocommerce'
		),
		installedTableDescriptionElements
	);

	const subscriptionsInstalled: Array< Subscription > = subscriptions.filter(
		( subscription: Subscription ) => subscription.subscription_installed
	);

	const subscriptionsAvailable: Array< Subscription > = subscriptions.filter(
		( subscription: Subscription ) =>
			! subscription.subscription_installed &&
			wccomSettings?.wooUpdateManagerPluginSlug !==
				subscription.product_slug &&
			! subscription.maxed // no more connections allowed for the subscription so it's no longer "available to use"
	);

	const handleConnectNoticeClose = () => {
		const data = {
			notice_id: 'woo-connect-notice',
			dismiss_notice_nonce: wccomSettings?.dismissNoticeNonce || '',
		};
		void apiFetch( {
			path: `/wc-admin/notice/dismiss`,
			method: 'POST',
			data,
		} );
		localStorage.setItem(
			'wc-marketplaceNoticeClosed-woo-connect-notice',
			'false'
		);
	};

	if ( ! wccomSettings?.isConnected ) {
		const connectMessage = __(
			'Create and connect your WooCommerce.com account to get product updates, manage your subscriptions from your store admin, and get streamlined support.',
			'woocommerce'
		);

		const handleDisconnectNoticeClose = () => {
			const data = {
				notice_id: 'woo-disconnect-notice',
				dismiss_notice_nonce: wccomSettings?.dismissNoticeNonce || '',
			};
			void apiFetch( {
				path: `/wc-admin/notice/dismiss`,
				method: 'POST',
				data,
			} );
			localStorage.setItem(
				'wc-marketplaceNoticeClosed-woo-disconnect-notice',
				'false'
			);
		};

		return (
			<>
				{ wccomSettings?.disconnected_notice && (
					<Notice
						id={ 'woo-disconnect-notice' }
						description={ wccomSettings?.disconnected_notice }
						isDismissible={ true }
						variant="info"
						onClose={ handleDisconnectNoticeClose }
					/>
				) }
				<div className="woocommerce-marketplace__my-subscriptions--connect">
					<InstallModal />
					<div className="woocommerce-marketplace__my-subscriptions__icon" />
					<h2 className="woocommerce-marketplace__my-subscriptions__header">
						{ __(
							'Connect your WooCommerce.com account',
							'woocommerce'
						) }
					</h2>
					<p className="woocommerce-marketplace__my-subscriptions__description">
						{ connectMessage }
					</p>
					<div className="woocommerce-marketplace__my-subscriptions__connect-actions">
						<Button href={ connectUrl() } variant="primary">
							{ __( 'Connect', 'woocommerce' ) }
						</Button>
						<Button
							href={ MARKETPLACE_CONNECT_DOCS_PATH }
							target="_blank"
							rel="noopener noreferrer"
							variant="secondary"
							icon={ external }
							iconSize={ 16 }
							iconPosition="right"
						>
							{ __( 'Learn more', 'woocommerce' ) }
							<VisuallyHidden as="span">
								{ __( '(opens in a new tab)', 'woocommerce' ) }
							</VisuallyHidden>
						</Button>
					</div>
				</div>
			</>
		);
	}

	return (
		<>
			{ wccomSettings?.connected_notice && (
				<Notice
					id={ 'woo-connect-notice' }
					description={ wccomSettings?.connected_notice }
					isDismissible={ true }
					variant="success"
					onClose={ handleConnectNoticeClose }
				/>
			) }

			{ ! wccomSettings?.has_host_plan_orders &&
				wccomSettings?.connection_url_notice && (
					<Notice
						id={ 'woo-connection-url-notice' }
						description={ wccomSettings?.connection_url_notice }
						isDismissible={ false }
						variant="error"
					>
						<Button
							href={ connectUrl( 'wc-admin', true ) }
							variant="secondary"
						>
							{ __( 'Reconnect', 'woocommerce' ) }
						</Button>
					</Notice>
				) }

			{ wccomSettings?.maybe_deleted_connection && (
				<Notice
					id={ 'woo-deleted-connection-notice' }
					description={ wccomSettings?.maybe_deleted_connection }
					isDismissible={ false }
					variant="error"
				/>
			) }

			<div className="woocommerce-marketplace__my-subscriptions">
				<InstallModal />
				<section className="woocommerce-marketplace__my-subscriptions__notices">
					<Notices />
				</section>
				<MySubscriptionsAccount
					onDismiss={ () => installedHeadingRef.current?.focus() }
				/>
				<section className="woocommerce-marketplace__my-subscriptions-section woocommerce-marketplace__my-subscriptions__installed">
					<header className="woocommerce-marketplace__my-subscriptions__header">
						<div className="woocommerce-marketplace__my-subscriptions__header-content">
							<h2
								className="woocommerce-marketplace__my-subscriptions__heading"
								ref={ installedHeadingRef }
								tabIndex={ -1 }
							>
								{ __(
									'Installed on this store',
									'woocommerce'
								) }
							</h2>
							<p className="woocommerce-marketplace__my-subscriptions__table-description">
								{ installedTableDescription }
							</p>
						</div>
						<div className="woocommerce-marketplace__my-subscriptions__header-refresh">
							<RefreshButton />
						</div>
					</header>
					<div className="woocommerce-marketplace__my-subscriptions__table-wrapper">
						<InstalledSubscriptionsTable
							isLoading={ isLoading }
							rows={ subscriptionsInstalled.map( ( item ) => {
								return subscriptionRow( item, 'installed' );
							} ) }
						/>
					</div>
				</section>
				{ subscriptionsAvailable.length > 0 && (
					<section className="woocommerce-marketplace__my-subscriptions-section woocommerce-marketplace__my-subscriptions__available">
						<h2 className="woocommerce-marketplace__my-subscriptions__heading">
							{ __( 'Available to use', 'woocommerce' ) }
						</h2>
						<p className="woocommerce-marketplace__my-subscriptions__table-description">
							{ __(
								"WooCommerce.com subscriptions you haven't used yet.",
								'woocommerce'
							) }
						</p>
						<div className="woocommerce-marketplace__my-subscriptions__table-wrapper">
							<AvailableSubscriptionsTable
								isLoading={ isLoading }
								rows={ subscriptionsAvailable.map( ( item ) => {
									return subscriptionRow( item, 'available' );
								} ) }
							/>
						</div>
					</section>
				) }
			</div>
		</>
	);
}
