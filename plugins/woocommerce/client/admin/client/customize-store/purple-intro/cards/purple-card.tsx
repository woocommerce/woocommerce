/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
// eslint-disable-next-line @wordpress/use-recommended-components -- The design asks for the @wordpress/ui button.
import { Badge, Button, Text } from '@wordpress/ui';
import { Icon, check } from '@wordpress/icons';
import { getAdminLink } from '@woocommerce/settings';
import { recordEvent } from '@woocommerce/tracks';

/**
 * Internal dependencies
 */
import { PURPLE_SCREENSHOT_URL, PURPLE_SLUG } from '../constants';
import { CardImage } from './card-image';
import { LinkButton, ThemeCard } from './theme-card';

export const PurpleCard = () => {
	const benefits = [
		__( 'Every page designed, from shop to checkout', 'woocommerce' ),
		__( 'Ready-made colors and fonts', 'woocommerce' ),
		__( 'Updated by the WooCommerce team', 'woocommerce' ),
	];

	return (
		<ThemeCard
			className="is-purple"
			media={
				<CardImage
					src={ PURPLE_SCREENSHOT_URL }
					alt={ __(
						'Preview of a store using the Purple theme',
						'woocommerce'
					) }
				/>
			}
		>
			<div className="woocommerce-purple-intro-card__intro">
				<div className="woocommerce-purple-intro-card__header">
					<Badge intent="informational">
						{ __( 'Free theme', 'woocommerce' ) }
					</Badge>
					<Text variant="heading-xl" render={ <h2 /> }>
						{ __(
							'Built by WooCommerce, for your store',
							'woocommerce'
						) }
					</Text>
					<Text
						className="woocommerce-purple-intro-card__description"
						render={ <p /> }
					>
						{ __(
							'A free theme made for stores, so your shop looks polished from day one.',
							'woocommerce'
						) }
					</Text>
				</div>
				<ul className="woocommerce-purple-intro-card__benefits">
					{ benefits.map( ( benefit ) => (
						<li key={ benefit }>
							<Icon icon={ check } size={ 20 } />
							<Text>{ benefit }</Text>
						</li>
					) ) }
				</ul>
			</div>
			<div className="woocommerce-purple-intro-card__footer">
				<div className="woocommerce-purple-intro-card__actions">
					<Button
						onClick={ () =>
							recordEvent(
								'customize_your_store_intro_install_purple_click'
							)
						}
					>
						{ __( 'Install Purple', 'woocommerce' ) }
					</Button>
					<LinkButton
						variant="outline"
						href={ getAdminLink(
							`theme-install.php?theme=${ PURPLE_SLUG }`
						) }
						onClick={ () =>
							recordEvent(
								'customize_your_store_intro_preview_purple_click'
							)
						}
					>
						{ __( 'Preview demo', 'woocommerce' ) }
					</LinkButton>
				</div>
				<Text
					variant="body-sm"
					className="woocommerce-purple-intro-card__helper"
					render={ <p /> }
				>
					{ __(
						'Nothing changes on your store until you activate Purple.',
						'woocommerce'
					) }
				</Text>
			</div>
		</ThemeCard>
	);
};
