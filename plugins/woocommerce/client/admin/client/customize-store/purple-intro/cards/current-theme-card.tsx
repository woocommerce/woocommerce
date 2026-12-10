/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Text } from '@wordpress/ui';
import { useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { store as coreStore } from '@wordpress/core-data';
import { decodeEntities } from '@wordpress/html-entities';
import { getSetting } from '@woocommerce/settings';
import { recordEvent } from '@woocommerce/tracks';
import clsx from 'clsx';
import type { MouseEvent } from 'react';

/**
 * Internal dependencies
 */
import { completeTaskThenNavigate } from '../task-completion';
import { getCurrentThemeEditorUrl } from '../urls';
import { CardImage } from './card-image';
import { LinkButton, ThemeCard } from './theme-card';

export const CurrentThemeCard = () => {
	const theme = useSelect(
		( select ) => select( coreStore ).getCurrentTheme(),
		[]
	);
	const [ hasScreenshotFailed, setHasScreenshotFailed ] = useState( false );
	const screenshot = hasScreenshotFailed ? '' : theme?.screenshot;
	// The button uses the server's block-theme setting, so it works before the theme loads.
	const isBlockTheme = getSetting< boolean >( 'currentThemeIsFSETheme' );
	const editorUrl = getCurrentThemeEditorUrl( isBlockTheme );

	const openEditor = ( event: MouseEvent< HTMLElement > ) => {
		recordEvent( 'customize_your_store_intro_customize_click', {
			theme_type: isBlockTheme ? 'block' : 'classic',
			screen: 'task_page',
		} );
		void completeTaskThenNavigate( event, editorUrl );
	};

	return (
		<ThemeCard
			className={ clsx( { 'is-blank': theme && ! screenshot } ) }
			media={
				screenshot && (
					<CardImage
						src={ screenshot }
						onError={ () => setHasScreenshotFailed( true ) }
					/>
				)
			}
		>
			<div className="woocommerce-purple-intro-card__header">
				<Badge>{ __( 'Current theme', 'woocommerce' ) }</Badge>
				<Text variant="heading-lg" render={ <h2 /> }>
					{ theme
						? sprintf(
								/* translators: %s: name of the active theme, for example "Twenty Twenty-Four". */
								__( 'Keep %s', 'woocommerce' ),
								decodeEntities( theme.name.rendered )
							)
						: __( 'Keep your current theme', 'woocommerce' ) }
				</Text>
				<Text
					className="woocommerce-purple-intro-card__description"
					render={ <p /> }
				>
					{ isBlockTheme
						? __(
								'Edit your current design in the Site Editor.',
								'woocommerce'
							)
						: __(
								'Edit your current design in the Customizer.',
								'woocommerce'
							) }
				</Text>
			</div>
			<div className="woocommerce-purple-intro-card__actions">
				<LinkButton
					variant="outline"
					tone="neutral"
					href={ editorUrl }
					onClick={ openEditor }
				>
					{ isBlockTheme
						? __( 'Open Site Editor', 'woocommerce' )
						: __( 'Open Customizer', 'woocommerce' ) }
				</LinkButton>
			</div>
		</ThemeCard>
	);
};
