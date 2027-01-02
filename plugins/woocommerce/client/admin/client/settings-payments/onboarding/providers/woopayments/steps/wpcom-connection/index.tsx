/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { decodeEntities } from '@wordpress/html-entities';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { useOnboardingContext } from '../../data/onboarding-context';
import WooPaymentsStepHeader from '../../components/header';
import './style.scss';
import { recordPaymentsOnboardingEvent } from '~/settings-payments/utils';

// The errors WordPress.com returns for a store on a private network. Trying again can't fix them.
const PRIVATE_NETWORK_ERROR_CODES = [ 'siteurl_private_ip', 'home_private_ip' ];

export const JetpackStep: React.FC = () => {
	const { currentStep, closeModal, sessionEntryPoint } =
		useOnboardingContext();
	const [ isConnectButtonLoading, setIsConnectButtonLoading ] =
		useState( false );
	const [ authorizeError, setAuthorizeError ] = useState< string | null >(
		null
	);
	const [ isOnPrivateNetwork, setIsOnPrivateNetwork ] = useState( false );
	const titleRef = useRef< HTMLHeadingElement >( null );

	// The store has `auth` once it is registered with WordPress.com, and `authorize` until then.
	const authUrl = currentStep?.actions?.auth?.href;
	const authorizeUrl = currentStep?.actions?.authorize?.href;
	const hasConnectUrl = Boolean( authUrl || authorizeUrl );

	let errorMessage = authorizeError || currentStep?.errors?.[ 0 ]?.message;
	if ( isOnPrivateNetwork ) {
		errorMessage = __(
			'Your store is on a private network, so WordPress.com can’t reach it. WooPayments only works on stores that are publicly accessible.',
			'woocommerce'
		);
	} else if ( ! errorMessage && ! hasConnectUrl ) {
		errorMessage = __(
			'We can’t connect your store to WordPress.com right now. Please reload the page and try again.',
			'woocommerce'
		);
	} else if ( ! errorMessage && currentStep?.errors?.length ) {
		errorMessage = __(
			'Something went wrong. Please try again.',
			'woocommerce'
		);
	}

	const handleConnect = ( event: React.MouseEvent< HTMLElement > ) => {
		const connectButton = event.currentTarget;
		setIsConnectButtonLoading( true );

		// Mark the step as started.
		const startUrl = currentStep?.actions?.start?.href;
		if ( startUrl ) {
			// No need to wait for the response.
			void apiFetch( {
				url: startUrl,
				method: 'POST',
				data: {
					source: sessionEntryPoint,
				},
			} );
		}

		// Track the connection button click event.
		recordPaymentsOnboardingEvent( 'woopayments_onboarding_modal_click', {
			step: currentStep?.id || 'unknown',
			action: 'connect_to_wpcom',
			source: sessionEntryPoint,
		} );

		if ( authUrl ) {
			// Redirect to the WordPress.com connection authorization URL.
			window.location.href = authUrl;
			return;
		}

		// The store is not registered with WordPress.com yet: register it,
		// then redirect to the authorization URL the backend returns.
		setAuthorizeError( null );
		speak(
			__( 'Connecting to WordPress.com. Please wait.', 'woocommerce' ),
			'polite'
		);
		apiFetch< { url: string } >( {
			url: authorizeUrl,
			method: 'POST',
			data: {
				source: sessionEntryPoint,
			},
		} )
			.then( ( response ) => {
				window.location.href = response.url;
			} )
			.catch( ( error ) => {
				if (
					PRIVATE_NETWORK_ERROR_CODES.includes(
						error?.data?.registration_error_code
					)
				) {
					// The button is about to go away: if it has the focus, keep the focus in the step.
					if (
						connectButton.ownerDocument.activeElement ===
						connectButton
					) {
						titleRef.current?.focus();
					}
					setIsOnPrivateNetwork( true );
					return;
				}

				setAuthorizeError(
					decodeEntities(
						error?.message ||
							__(
								'Something went wrong. Please try again.',
								'woocommerce'
							)
					)
				);
				setIsConnectButtonLoading( false );
			} );
	};

	return (
		<>
			<WooPaymentsStepHeader onClose={ closeModal } />
			{ errorMessage && (
				<Notice
					status="error"
					isDismissible={ false }
					className="settings-payments-onboarding-modal__step-jetpack-error"
					// Adding role="alert" for explicit screen reader announcement.
					// While @wordpress/components Notice uses speak() internally,
					// role="alert" provides better backwards compatibility with older AT.
					{ ...{ role: 'alert' } }
				>
					<p>{ errorMessage }</p>
				</Notice>
			) }
			<div className="settings-payments-onboarding-modal__step--content">
				<div className="settings-payments-onboarding-modal__step--content-jetpack">
					<h1
						ref={ titleRef }
						tabIndex={ -1 }
						className="settings-payments-onboarding-modal__step--content-jetpack-title"
					>
						{ __( 'Connect to WordPress.com', 'woocommerce' ) }
					</h1>
					{ hasConnectUrl && ! isOnPrivateNetwork && (
						<>
							<p className="settings-payments-onboarding-modal__step--content-jetpack-description">
								{ __(
									'You’ll be briefly redirected to connect your store to your WordPress.com account and unlock the full features and functionality of WooPayments',
									'woocommerce'
								) }
							</p>
							<Button
								variant="primary"
								className="settings-payments-onboarding-modal__step--content-jetpack-button"
								isBusy={ isConnectButtonLoading }
								disabled={ isConnectButtonLoading }
								accessibleWhenDisabled
								onClick={ handleConnect }
							>
								{ authorizeError
									? __( 'Try again', 'woocommerce' )
									: __( 'Connect', 'woocommerce' ) }
							</Button>
						</>
					) }
				</div>
			</div>
		</>
	);
};

export default JetpackStep;
