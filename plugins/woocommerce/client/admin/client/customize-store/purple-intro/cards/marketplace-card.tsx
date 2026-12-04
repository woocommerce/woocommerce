/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Text } from '@wordpress/ui';
import { recordEvent } from '@woocommerce/tracks';
import type { MouseEvent } from 'react';

/**
 * Internal dependencies
 */
import { completeTaskThenNavigate } from '../task-completion';
import { getMarketplaceThemesUrl } from '../urls';
import { useMarketplaceThumbnails } from '../use-marketplace-thumbnails';
import { CardImage } from './card-image';
import { LinkButton, ThemeCard } from './theme-card';

export const MarketplaceCard = () => {
	const thumbnails = useMarketplaceThumbnails();
	const themesUrl = getMarketplaceThemesUrl();

	const browseThemes = ( event: MouseEvent< HTMLElement > ) => {
		recordEvent( 'customize_your_store_intro_browse_all_themes_click', {
			screen: 'purple',
		} );
		void completeTaskThenNavigate( event, themesUrl );
	};

	return (
		<ThemeCard
			media={
				<div className="woocommerce-purple-intro-card__thumbnails">
					{ thumbnails.map( ( src ) => (
						<CardImage key={ src } src={ src } />
					) ) }
				</div>
			}
		>
			<div className="woocommerce-purple-intro-card__header">
				<Text variant="heading-lg" render={ <h2 /> }>
					{ __( 'Browse the Marketplace', 'woocommerce' ) }
				</Text>
				<Text
					className="woocommerce-purple-intro-card__description"
					render={ <p /> }
				>
					{ __(
						'Hundreds of free and paid themes for every kind of store. Paid themes have a 30-day money-back guarantee.',
						'woocommerce'
					) }
				</Text>
			</div>
			<div className="woocommerce-purple-intro-card__actions">
				<LinkButton
					variant="outline"
					href={ themesUrl }
					onClick={ browseThemes }
				>
					{ __( 'Browse themes', 'woocommerce' ) }
				</LinkButton>
			</div>
		</ThemeCard>
	);
};
