/**
 * External dependencies
 */
import {
	Fragment,
	useState,
	forwardRef,
	useImperativeHandle,
	useRef,
	useEffect,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Card,
	CardHeader,
	CardBody,
	CardDivider,
	Button,
	Icon,
} from '@wordpress/components';
import { chevronUp, chevronDown } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { RecommendedChannel } from '~/marketing/data-multichannel/types';
import {
	CardHeaderTitle,
	CardHeaderDescription,
	SmartPluginCardBody,
} from '~/marketing/components';
import { RegisteredChannel } from '~/marketing/types';
import type { PluginInstallAction } from '~/marketing/components/PluginCardBody/SmartPluginCardBody';
import {
	MARKETING_CHANNEL_SECTIONS,
	MarketingChannelSection,
} from '~/marketing/sections';
import { RegisteredChannelCardBody } from './RegisteredChannelCardBody';
import './Channels.scss';

type ChannelsProps = {
	title: string;
	section?: MarketingChannelSection;
	onView?: ( section: MarketingChannelSection ) => void;
	registeredChannels: Array< RegisteredChannel >;
	recommendedChannels: Array< RecommendedChannel >;
	pendingActions?: Partial< Record< string, PluginInstallAction > >;
	onInstalledAndActivated?: ( pluginSlug: string ) => void | Promise< void >;
	onInstallingChange?: (
		pluginSlug: string,
		action: PluginInstallAction | null
	) => void;
};

export type ChannelsRef = {
	/**
	 * Scroll into the "Add channels" section in the card.
	 * The section will be expanded, and the "Add channels" button will be in focus.
	 */
	scrollIntoAddChannels: () => void;
};

export const Channels = forwardRef< ChannelsRef, ChannelsProps >(
	(
		{
			section = MARKETING_CHANNEL_SECTIONS.CHANNELS,
			title,
			onView,
			registeredChannels,
			recommendedChannels,
			pendingActions = {},
			onInstalledAndActivated,
			onInstallingChange,
		},
		ref
	) => {
		const hasRegisteredChannels = registeredChannels.length >= 1;
		const isChannelsSection =
			section === MARKETING_CHANNEL_SECTIONS.CHANNELS;
		useEffect( () => {
			onView?.( section );
		}, [ section, onView ] );

		/**
		 * State to collapse / expand the recommended channels.
		 * Initial state is expanded if there are no registered channels in first page load.
		 */
		const [ expanded, setExpanded ] = useState( ! hasRegisteredChannels );
		const addChannelsButtonRef = useRef< HTMLButtonElement >( null );

		useImperativeHandle(
			ref,
			() => ( {
				scrollIntoAddChannels: () => {
					setExpanded( true );
					addChannelsButtonRef.current?.focus();
					addChannelsButtonRef.current?.scrollIntoView( {
						block: 'center',
					} );
				},
			} ),
			[]
		);

		return (
			<Card
				className="woocommerce-marketing-channels-card"
				data-section={ section }
			>
				<CardHeader>
					<CardHeaderTitle>{ title }</CardHeaderTitle>
					{ isChannelsSection && ! hasRegisteredChannels && (
						<CardHeaderDescription>
							{ __(
								'Start by adding a channel to your store',
								'woocommerce'
							) }
						</CardHeaderDescription>
					) }
				</CardHeader>

				{ /* Registered channels section. */ }
				{ registeredChannels.map( ( el, idx ) => (
					<Fragment key={ el.slug }>
						<RegisteredChannelCardBody
							registeredChannel={ el }
							section={ section }
						/>
						{ idx !== registeredChannels.length - 1 && (
							<CardDivider />
						) }
					</Fragment>
				) ) }

				{ /* Recommended channels section. */ }
				{ recommendedChannels.length >= 1 && (
					<div>
						{ hasRegisteredChannels && (
							<>
								<CardDivider />
								<CardBody>
									<Button
										ref={ addChannelsButtonRef }
										variant="link"
										onClick={ () =>
											setExpanded( ! expanded )
										}
									>
										{ isChannelsSection
											? __(
													'Add channels',
													'woocommerce'
												)
											: __( 'Add tools', 'woocommerce' ) }
										<Icon
											icon={
												expanded
													? chevronUp
													: chevronDown
											}
											size={ 24 }
										/>
									</Button>
								</CardBody>
							</>
						) }
						{ expanded &&
							recommendedChannels.map( ( el, idx ) => (
								<Fragment key={ el.plugin }>
									<SmartPluginCardBody
										plugin={ el }
										section={ section }
										pendingAction={
											Object.hasOwn(
												pendingActions,
												el.product
											)
												? pendingActions[ el.product ]
												: undefined
										}
										onInstalledAndActivated={
											onInstalledAndActivated
										}
										onInstallingChange={
											onInstallingChange
										}
									/>
									{ idx !==
										recommendedChannels.length - 1 && (
										<CardDivider />
									) }
								</Fragment>
							) ) }
					</div>
				) }
			</Card>
		);
	}
);
