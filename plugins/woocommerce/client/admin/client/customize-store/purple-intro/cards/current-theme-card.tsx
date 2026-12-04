/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge, Text } from '@wordpress/ui';
import { useSelect } from '@wordpress/data';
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
	// Empty until it loads, so the button doesn't depend on it.
	const theme = useSelect(
		( select ) => select( coreStore ).getCurrentTheme(),
		[]
	);
	const isBlockTheme = getSetting< boolean >( 'currentThemeIsFSETheme' );
	const editorUrl = getCurrentThemeEditorUrl( isBlockTheme );

	const openEditor = ( event: MouseEvent< HTMLElement > ) => {
		recordEvent( 'customize_your_store_intro_customize_click', {
			theme_type: isBlockTheme ? 'block' : 'classic',
			screen: 'purple',
		} );
		void completeTaskThenNavigate( event, editorUrl );
	};

	return (
		<ThemeCard
			className={ clsx( { 'is-blank': theme && ! theme.screenshot } ) }
			media={
				theme?.screenshot && <CardImage src={ theme.screenshot } />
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
					{ __(
						'Stay with your current design and edit it in the Site Editor.',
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
					{ __( 'Open Site Editor', 'woocommerce' ) }
				</LinkButton>
			</div>
		</ThemeCard>
	);
};
