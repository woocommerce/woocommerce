/**
 * External dependencies
 */
import { ComponentProps } from 'react';
import { Button } from '@wordpress/components';
import { dispatch, useSelect } from '@wordpress/data';
import { useContext } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { removeQueryArgs } from '@wordpress/url';
import { recordEvent } from '@woocommerce/tracks';
import { useUser } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { SubscriptionsContext } from '../../../../contexts/subscriptions-context';
import {
	addNotice,
	getInstallUrl,
	getRequirementErrorNotice,
	getWpAjaxErrorData,
	installProduct,
	removeNotice,
} from '../../../../utils/functions';
import { Subscription } from '../../types';
import { installingStore } from '../../../../contexts/install-store';
import { NoticeStatus } from '../../../../contexts/types';
import { MARKETPLACE_RENEW_SUBSCRIPTION_PATH } from '../../../constants';

type ButtonProps = ComponentProps< typeof Button >;

interface InstallProps {
	subscription: Subscription;
	variant?: ButtonProps[ 'variant' ];
	onSuccess?: () => void;
	onError?: () => void;
}

export default function Install( props: InstallProps ) {
	const { loadSubscriptions } = useContext( SubscriptionsContext );
	const { currentUserCan } = useUser();

	const loading: boolean = useSelect(
		( select ) => {
			return select( installingStore ).isInstalling(
				props.subscription.product_key
			);
		},
		[ props.subscription.product_key ]
	);

	const startInstall = () => {
		void dispatch( installingStore ).startInstalling(
			props.subscription.product_key
		);
	};
	const stopInstall = () => {
		void dispatch( installingStore ).stopInstalling(
			props.subscription.product_key
		);
	};

	// eslint-disable-next-line @typescript-eslint/no-explicit-any
	const handleInstallError = ( error: any ) => {
		void loadSubscriptions( false ).then( () => {
			const requirementNotice = getRequirementErrorNotice(
				'install',
				props.subscription.product_name,
				error
			);
			if ( requirementNotice ) {
				addNotice(
					props.subscription.product_key,
					requirementNotice.message,
					NoticeStatus.Error,
					{ actions: requirementNotice.actions }
				);
				stopInstall();

				if ( props.onError ) {
					props.onError();
				}
				return;
			}

			let errorMessage: string = sprintf(
				// translators: %s is the product name.
				__( '%s couldn’t be installed.', 'woocommerce' ),
				props.subscription.product_name
			);
			if ( error?.success === false && error?.data.message ) {
				errorMessage += ' ' + error.data.message;
			}
			addNotice(
				props.subscription.product_key,
				errorMessage,
				NoticeStatus.Error,
				{
					actions: [
						{
							label: __(
								'Download and install manually',
								'woocommerce'
							),
							url: MARKETPLACE_RENEW_SUBSCRIPTION_PATH,
							onClick: () => {},
						},
					],
				}
			);
			stopInstall();

			if ( props.onError ) {
				props.onError();
			}
		} );

		recordEvent( 'marketplace_product_install_failed', {
			product_zip_slug: props.subscription.zip_slug,
			product_id: props.subscription.product_id,
			product_current_version: props.subscription.version,
			error_message: error?.data?.message,
			error_code: getWpAjaxErrorData( error ).code || '',
		} );
	};

	const install = () => {
		recordEvent( 'marketplace_product_install_button_clicked', {
			product_zip_slug: props.subscription.zip_slug,
			product_id: props.subscription.product_id,
			product_current_version: props.subscription.version,
		} );

		startInstall();
		removeNotice( props.subscription.product_key );

		if ( props.subscription.is_installable ) {
			installProduct( props.subscription )
				.then( () => {
					void loadSubscriptions( false ).then( () => {
						addNotice(
							props.subscription.product_key,
							sprintf(
								// translators: %s is the product name.
								__(
									'%s successfully installed.',
									'woocommerce'
								),
								props.subscription.product_name
							),
							NoticeStatus.Success
						);
						stopInstall();
					} );

					recordEvent( 'marketplace_product_installed', {
						product_zip_slug: props.subscription.zip_slug,
						product_id: props.subscription.product_id,
						product_current_version: props.subscription.version,
					} );

					if ( props.onSuccess ) {
						props.onSuccess();
					}
				} )
				.catch( handleInstallError );
		} else {
			getInstallUrl( props.subscription )
				.then( ( url: string ) => {
					recordEvent( 'marketplace_product_install_url', {
						product_zip_slug: props.subscription.zip_slug,
						product_id: props.subscription.product_id,
						product_current_version: props.subscription.version,
						product_install_url: url
							? removeQueryArgs(
									url,
									'token',
									'signature',
									'product-key'
								)
							: url,
					} );

					stopInstall();

					if ( url ) {
						window.open( url, '_self' );
					} else {
						throw new Error();
					}
				} )
				.catch( handleInstallError );
		}
	};

	if ( ! currentUserCan( 'install_plugins' ) ) {
		return null;
	}

	return (
		<Button
			variant={ props.variant ?? 'link' }
			isBusy={ loading }
			disabled={ loading }
			onClick={ install }
		>
			{ __( 'Install', 'woocommerce' ) }
		</Button>
	);
}
