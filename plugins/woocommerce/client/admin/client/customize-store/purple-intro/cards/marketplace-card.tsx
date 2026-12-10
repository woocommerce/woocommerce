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

const TILES = [ 0, 1, 2, 3 ];

export const MarketplaceCard = () => {
	const thumbnails = useMarketplaceThumbnails();
	const themesUrl = getMarketplaceThemesUrl();

	const browseThemes = ( event: MouseEvent< HTMLElement > ) => {
		recordEvent( 'customize_your_store_intro_browse_all_themes_click', {
			screen: 'task_page',
		} );
		void completeTaskThenNavigate( event, themesUrl );
	};

	return (
		<ThemeCard
			className="is-marketplace"
			media={
				<div className="woocommerce-purple-intro-card__thumbnails">
					{ /* Gray tiles show while the images load, and stay if they can't. */ }
					{ TILES.map( ( tile ) => (
						<div
							key={ tile }
							className="woocommerce-purple-intro-card__thumbnail"
						>
							{ thumbnails[ tile ] && (
								<CardImage
									key={ thumbnails[ tile ] }
									src={ thumbnails[ tile ] }
								/>
							) }
						</div>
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
