/**
 * External dependencies
 */
import { useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { Button } from '@wordpress/components';
import { Pill } from '@woocommerce/components';
import { __ } from '@wordpress/i18n';
import { recordEvent } from '@woocommerce/tracks';
import { pluginsStore } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { PluginCardBody } from '~/marketing/components';
import { RecommendedPlugin } from '~/marketing/types';
import { getRecommendationSource } from '~/marketing/utils';
import { getInAppPurchaseUrl } from '~/lib/in-app-purchase';
import { createNoticesFromResponse } from '~/lib/notices';
import { MarketingChannelSection } from '~/marketing/sections';
import './PluginCardBody.scss';

export type PluginInstallAction = 'install' | 'activate';

type SmartPluginCardBodyProps = {
	plugin: RecommendedPlugin;
	section?: MarketingChannelSection;
	pendingAction?: PluginInstallAction;
	onInstalledAndActivated?: ( pluginSlug: string ) => void | Promise< void >;
	onInstallingChange?: (
		pluginSlug: string,
		action: PluginInstallAction | null
	) => void;
};

/**
 * A smart wrapper around PluginCardBody that accepts a `plugin` prop.
 *
 * It knows how to render the action button for the plugin,
 * and has the logic for installing and activating plugin.
 * This allows users to install and activate multiple plugins at the same time.
 */
export const SmartPluginCardBody = ( {
	plugin,
	section,
	pendingAction,
	onInstalledAndActivated = () => {},
	onInstallingChange,
}: SmartPluginCardBodyProps ) => {
	const [ currentAction, setCurrentAction ] =
		useState< PluginInstallAction | null >( null );
	const { installAndActivatePlugins } = useDispatch( pluginsStore );
	const { installState } = useSelect(
		( select ) => {
			const { getPluginInstallState } = select( pluginsStore );

			return {
				installState: getPluginInstallState( plugin.product ),
			};
		},
		[ plugin.product ]
	);
	const trackAction = ( action: string ) => {
		recordEvent( 'marketing_recommended_extension', {
			name: plugin.title,
			source: getRecommendationSource(),
			channel: plugin.product,
			action,
			...( section && { section } ),
		} );
	};

	/**
	 * Install and activate a plugin.
	 *
	 * When the process is successful, `onInstalledAndActivated` will be called.
	 * A success notice will be displayed.
	 *
	 * When the process is not successful, an error notice will be displayed.
	 */
	const installAndActivate = async () => {
		const action = installState === 'installed' ? 'activate' : 'install';
		setCurrentAction( action );

		try {
			onInstallingChange?.( plugin.product, action );
			trackAction( action );

			const response = await installAndActivatePlugins( [
				plugin.product,
			] );

			await onInstalledAndActivated( plugin.product );
			createNoticesFromResponse( response );
		} catch ( error ) {
			createNoticesFromResponse( error );
		} finally {
			onInstallingChange?.( plugin.product, null );
			setCurrentAction( null );
		}
	};

	const renderButton = () => {
		const action = pendingAction ?? currentAction;
		const buttonDisabled = !! action;

		// Preserve the clicked action through installation and channel refresh.
		if (
			action === 'activate' ||
			( ! action && installState === 'installed' )
		) {
			return (
				<Button
					variant="secondary"
					isBusy={ buttonDisabled }
					disabled={ buttonDisabled }
					onClick={ installAndActivate }
				>
					{ __( 'Activate', 'woocommerce' ) }
				</Button>
			);
		}

		if ( plugin.direct_install ) {
			return (
				<Button
					variant="secondary"
					isBusy={ buttonDisabled }
					disabled={ buttonDisabled }
					onClick={ installAndActivate }
				>
					{ __( 'Install extension', 'woocommerce' ) }
				</Button>
			);
		}

		return (
			<Button
				variant="secondary"
				href={ getInAppPurchaseUrl( plugin.url ) }
				disabled={ buttonDisabled }
				onClick={ () => trackAction( 'view_details' ) }
			>
				{ __( 'Get extension', 'woocommerce' ) }
			</Button>
		);
	};

	return (
		<PluginCardBody
			icon={ <img src={ plugin.icon } alt={ plugin.title } /> }
			name={ plugin.title }
			pills={ plugin.tags.map( ( tag ) => (
				<Pill key={ tag.slug }>{ tag.name }</Pill>
			) ) }
			description={ plugin.description }
			learnMoreUrl={ plugin.learn_more_url }
			onLearnMore={ () => trackAction( 'learn_more' ) }
			button={ renderButton() }
		/>
	);
};
