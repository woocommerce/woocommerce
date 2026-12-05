/**
 * External dependencies
 */
import clsx from 'clsx';
import { __, sprintf } from '@wordpress/i18n';
import type { JSX, ReactNode } from 'react';

/**
 * Internal dependencies
 */
import { CardBody } from '~/marketing/components';
import './PluginCardBody.scss';

type PluginCardBodyProps = {
	className?: string;
	icon: JSX.Element;
	name: string;

	/**
	 * WooCommerce's Pill component to be rendered beside the name.
	 */
	pills?: Array< JSX.Element >;

	description: ReactNode;
	button?: JSX.Element;
	learnMoreUrl?: string;
	onLearnMore?: () => void;
};

/**
 * Renders a CardBody layout component to display plugin info and button.
 */
export const PluginCardBody = ( {
	className,
	icon,
	name,
	pills,
	description,
	button,
	learnMoreUrl,
	onLearnMore,
}: PluginCardBodyProps ) => {
	return (
		<CardBody
			className={ clsx(
				'woocommerce_marketing_plugin_card_body',
				className,
				{
					'woocommerce_marketing_plugin_card_body--has-learn-more':
						!! learnMoreUrl,
				}
			) }
		>
			<div className="woocommerce_marketing_plugin_card_body__icon">
				{ icon }
			</div>
			<div className="woocommerce_marketing_plugin_card_body__details">
				<div className="woocommerce_marketing_plugin_card_body__details-name">
					{ name }
					{ pills }
				</div>
				<div className="woocommerce_marketing_plugin_card_body__details-description">
					{ description }
				</div>
				{ learnMoreUrl && (
					<p className="woocommerce_marketing_plugin_card_body__details-learn-more">
						<a
							href={ learnMoreUrl }
							target="_blank"
							rel="noopener noreferrer"
							aria-label={ sprintf(
								// translators: %s: The channel name.
								__(
									'Learn more about %s (opens in a new tab)',
									'woocommerce'
								),
								name
							) }
							onClick={ onLearnMore }
						>
							{ __( 'Learn more', 'woocommerce' ) }
						</a>
					</p>
				) }
			</div>
			{ button }
		</CardBody>
	);
};
