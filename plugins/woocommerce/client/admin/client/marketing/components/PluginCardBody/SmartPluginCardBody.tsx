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

type SmartPluginCardBodyProps = {
	plugin: RecommendedPlugin;
	section?: MarketingChannelSection;
	isInstalling?: boolean;
	onInstalledAndActivated?: ( pluginSlug: string ) => void | Promise< void >;
	onInstallingChange?: ( pluginSlug: string, installing: boolean ) => void;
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
	isInstalling = false,
	onInstalledAndActivated = () => {},
	onInstallingChange,
}: SmartPluginCardBodyProps ) => {
	const [ currentPlugin, setCurrentPlugin ] = useState< string | null >(
		null
	);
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
		setCurrentPlugin( plugin.product );

		try {
			onInstallingChange?.( plugin.product, true );
			trackAction(
				installState === 'installed' ? 'activate' : 'install'
			);

			const response = await installAndActivatePlugins( [
				plugin.product,
			] );

			await onInstalledAndActivated( plugin.product );
			createNoticesFromResponse( response );
		} catch ( error ) {
			createNoticesFromResponse( error );
		} finally {
			onInstallingChange?.( plugin.product, false );
			setCurrentPlugin( null );
		}
	};

	const renderButton = () => {
		const buttonDisabled = isInstalling || !! currentPlugin;

		const isPluginInstalledNotActivated = installState === 'installed';

		// Keep the activation label until the registered-channel refresh completes.
		if (
			isPluginInstalledNotActivated ||
			( buttonDisabled && installState === 'activated' )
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
