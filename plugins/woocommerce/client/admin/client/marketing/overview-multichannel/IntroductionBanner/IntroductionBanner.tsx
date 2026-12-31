/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { Card, Flex, FlexItem, FlexBlock, Button } from '@wordpress/components';
import { Icon, trendingUp, megaphone, closeSmall } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { CreateNewCampaignModal } from '~/marketing/components';
import { useRegisteredChannels, useCampaignTypes } from '~/marketing/hooks';
import './IntroductionBanner.scss';
import wooIconUrl from './woo.svg';
import illustrationUrl from './illustration.svg';

type IntroductionBannerProps = {
	onDismissClick: () => void;
	onAddChannelsClick: () => void;
	showAddChannelsButton: boolean;
};

export const IntroductionBanner = ( {
	onDismissClick,
	onAddChannelsClick,
	showAddChannelsButton,
}: IntroductionBannerProps ) => {
	const [ isModalOpen, setModalOpen ] = useState( false );
	const { data: dataRegistered } = useRegisteredChannels();
	const { data: dataCampaignTypes } = useCampaignTypes();

	const showButtons = !! (
		dataRegistered?.length && dataCampaignTypes?.length
	);

	return (
		<Card className="woocommerce-marketing-introduction-banner">
			<div className="woocommerce-marketing-introduction-banner-content">
				<div className="woocommerce-marketing-introduction-banner-title">
					{ __(
						'Reach new customers and increase sales without leaving WooCommerce',
						'woocommerce'
					) }
				</div>
				<Flex
					className="woocommerce-marketing-introduction-banner-features"
					direction="column"
					gap={ 1 }
					expanded={ false }
				>
					<FlexItem>
						<Flex>
							<Icon icon={ trendingUp } />
							<FlexBlock>
								{ __(
									'Reach customers on other sales channels',
									'woocommerce'
								) }
							</FlexBlock>
						</Flex>
					</FlexItem>
					<FlexItem>
						<Flex>
							<Icon icon={ megaphone } />
							<FlexBlock>
								{ __(
									'Advertise with marketing campaigns',
									'woocommerce'
								) }
							</FlexBlock>
						</Flex>
					</FlexItem>
					<FlexItem>
						<Flex>
							<img
								src={ wooIconUrl }
								alt={ __( 'WooCommerce logo', 'woocommerce' ) }
								width="24"
								height="24"
							/>
							<FlexBlock>
								{ __( 'Built by WooCommerce', 'woocommerce' ) }
							</FlexBlock>
						</Flex>
					</FlexItem>
				</Flex>
				{ showButtons && (
					<Flex
						className="woocommerce-marketing-introduction-banner-buttons"
						justify="flex-start"
					>
						<Button
							variant="primary"
							onClick={ () => {
								setModalOpen( true );
							} }
						>
							{ __( 'Create a campaign', 'woocommerce' ) }
						</Button>
						{ showAddChannelsButton && (
							<Button
								variant="secondary"
								onClick={ onAddChannelsClick }
							>
								{ __( 'Add channels', 'woocommerce' ) }
							</Button>
						) }
					</Flex>
				) }
				{ isModalOpen && (
					<CreateNewCampaignModal
						onRequestClose={ () => setModalOpen( false ) }
					/>
				) }
			</div>
			<div className="woocommerce-marketing-introduction-banner-illustration">
				<Button
					isSmall
					className="woocommerce-marketing-introduction-banner-close-button"
					onClick={ onDismissClick }
				>
					<Icon icon={ closeSmall } />
				</Button>
				<div
					className="woocommerce-marketing-introduction-banner-image-placeholder"
					style={ {
						backgroundImage: `url("${ illustrationUrl }")`,
					} }
				/>
			</div>
		</Card>
	);
};
