/**
 * External dependencies
 */
import { useRef, useCallback, useState, useMemo } from '@wordpress/element';
import { useRegistry } from '@wordpress/data';
import { recordEvent } from '@woocommerce/tracks';
import { useUser } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import '~/marketing/data';
import '~/marketing/data-multichannel';
import { STORE_KEY } from '~/marketing/data-multichannel/constants';
import { CenteredSpinner } from '~/marketing/components';
import type { PluginInstallAction } from '~/marketing/components/PluginCardBody/SmartPluginCardBody';
import {
	useIntroductionBanner,
	useCampaigns,
	useRegisteredChannels,
	useRecommendedChannels,
	useCampaignTypes,
	useInstalledPluginsWithoutChannels,
} from '~/marketing/hooks';
import { getAdminSetting } from '~/utils/admin-settings';
import {
	SECTIONS,
	MARKETING_CHANNEL_SECTIONS,
	MarketingChannelSection,
	normalizeMarketingChannelSection,
} from '~/marketing/sections';
import { IntroductionBanner } from './IntroductionBanner';
import { Campaigns } from './Campaigns';
import { Channels, ChannelsRef } from './Channels';
import { InstalledExtensions } from './InstalledExtensions';
import { DiscoverTools } from './DiscoverTools';
import { LearnMarketing } from './LearnMarketing';
import Promotions from '~/marketplace/components/promotions/promotions';
import './MarketingOverviewMultichannel.scss';

export const MarketingOverviewMultichannel = () => {
	const registry = useRegistry();
	const [ pendingActions, setPendingActions ] = useState<
		Partial< Record< string, PluginInstallAction > >
	>( {} );
	const installingChannels = useMemo(
		() => Object.keys( pendingActions ),
		[ pendingActions ]
	);
	const {
		loading: loadingIntroductionBanner,
		isIntroductionBannerDismissed,
		dismissIntroductionBanner,
	} = useIntroductionBanner();
	const { loading: loadingCampaigns, meta: metaCampaigns } = useCampaigns();
	const {
		loading: loadingCampaignTypes,
		data: dataCampaignTypes,
		refetch: refetchCampaignTypes,
	} = useCampaignTypes();
	const {
		loading: loadingRegistered,
		data: dataRegistered,
		refetch: refetchRegisteredChannels,
	} = useRegisteredChannels();
	const { loading: loadingRecommended, data: dataRecommended } =
		useRecommendedChannels( installingChannels );
	const { loadInstalledPluginsAfterActivation } =
		useInstalledPluginsWithoutChannels();
	const { currentUserCan } = useUser();
	const channelsRef = useRef< ChannelsRef >( null );
	const viewedSections = useRef( new Set< MarketingChannelSection >() );
	const onSectionView = useCallback( ( section: MarketingChannelSection ) => {
		if ( ! viewedSections.current.has( section ) ) {
			viewedSections.current.add( section );
			recordEvent( 'marketing_channel_section_view', {
				section,
			} );
		}
	}, [] );

	if (
		loadingIntroductionBanner ||
		( loadingCampaigns && metaCampaigns?.total === undefined ) ||
		( loadingCampaignTypes && ! dataCampaignTypes ) ||
		( loadingRegistered && ! dataRegistered ) ||
		( loadingRecommended && ! dataRecommended )
	) {
		return <CenteredSpinner />;
	}

	const showCampaigns = !! (
		dataRegistered?.length &&
		( isIntroductionBannerDismissed || metaCampaigns?.total )
	);

	const showSuggestions = !! getAdminSetting(
		'allowMarketplaceSuggestions',
		false
	);

	const showExtensions =
		showSuggestions && currentUserCan( 'install_plugins' );

	const sections = SECTIONS.map( ( section ) => {
		const registeredChannels = ( dataRegistered || [] ).filter(
			( channel ) =>
				normalizeMarketingChannelSection( channel.section ) ===
				section.id
		);
		const recommendedChannels = ( dataRecommended || [] ).filter(
			( channel ) =>
				normalizeMarketingChannelSection( channel.section ) ===
					section.id &&
				( section.id === MARKETING_CHANNEL_SECTIONS.CHANNELS ||
					showSuggestions ) &&
				! dataRegistered?.some(
					( registered ) => registered.slug === channel.product
				)
		);

		return { ...section, registeredChannels, recommendedChannels };
	} );
	// The banner shortcut needs the regular Channels card's toggle.
	const showAddChannelsButton = sections.some(
		( section ) =>
			section.id === MARKETING_CHANNEL_SECTIONS.CHANNELS &&
			section.registeredChannels.length > 0 &&
			section.recommendedChannels.length > 0
	);

	const onInstalledAndActivated = async ( pluginSlug: string ) => {
		refetchCampaignTypes();
		refetchRegisteredChannels();
		loadInstalledPluginsAfterActivation( pluginSlug );
		await registry.resolveSelect( STORE_KEY ).getRegisteredChannels();
	};
	const onInstallingChange = (
		pluginSlug: string,
		action: PluginInstallAction | null
	) => {
		setPendingActions( ( actions ) => {
			const next = { ...actions };
			if ( action ) {
				next[ pluginSlug ] = action;
			} else {
				delete next[ pluginSlug ];
			}
			return next;
		} );
	};

	return (
		<div className="woocommerce-marketing-overview-multichannel">
			<Promotions format="promo-card" />
			{ ! isIntroductionBannerDismissed && (
				<IntroductionBanner
					showAddChannelsButton={ showAddChannelsButton }
					onDismissClick={ dismissIntroductionBanner }
					onAddChannelsClick={ () => {
						channelsRef.current?.scrollIntoAddChannels();
					} }
				/>
			) }
			{ showCampaigns && <Campaigns /> }
			{ sections.map( ( section ) => {
				const { registeredChannels, recommendedChannels } = section;

				if (
					! registeredChannels.length &&
					! recommendedChannels.length
				) {
					return null;
				}

				return (
					<Channels
						key={ section.id }
						ref={
							section.id === MARKETING_CHANNEL_SECTIONS.CHANNELS
								? channelsRef
								: undefined
						}
						section={ section.id }
						title={ section.title }
						onView={ onSectionView }
						registeredChannels={ registeredChannels }
						recommendedChannels={ recommendedChannels }
						pendingActions={ pendingActions }
						onInstalledAndActivated={ onInstalledAndActivated }
						onInstallingChange={ onInstallingChange }
					/>
				);
			} ) }
			<InstalledExtensions />
			{ showExtensions && <DiscoverTools /> }
			{ showSuggestions && <LearnMarketing /> }
		</div>
	);
};
