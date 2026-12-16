/**
 * External dependencies
 */
import clsx from 'clsx';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, Notice, Text } from '@wordpress/ui';
import { Icon, check } from '@wordpress/icons';
import type { ComponentProps, MouseEvent } from 'react';

/**
 * Internal dependencies
 */
import { ThemeCard, LinkButton } from './theme-card';
import { completeCustomizeStoreTask } from '../task-completion';
import type { PurpleState } from '../settings';
import type { PurpleAction } from '../purple-actions';
import {
	getLivePreviewUrl,
	getPreviewDemoUrl,
	rememberPreviewReturn,
	getSiteEditorUrl,
} from '../urls';
import purplePreview from '../assets/purple-preview.jpg';

type PurpleCardProps = {
	state: PurpleState;
	slug: string;
	homeUrl: string;
	onInstall: () => void;
	onActivate: () => void;
	failedAction: PurpleAction;
};

type BadgeIntent = ComponentProps< typeof Badge >[ 'intent' ];

/**
 * Badge and helper text for each state. The title, description and benefits stay the same
 * until Purple is active, so the card keeps its height while it installs and activates.
 */
const getStatusCopy = ( state: PurpleState, failedAction: PurpleAction ) => {
	const freeTheme = {
		badge: __( 'Free', 'woocommerce' ),
		badgeIntent: 'informational' as BadgeIntent,
	};
	const installed = {
		badge: __( 'Installed, not active', 'woocommerce' ),
		badgeIntent: 'stable' as BadgeIntent,
	};

	switch ( state ) {
		case 'installing':
			return {
				...freeTheme,
				helper: __(
					'Installing Purple. This might take a moment.',
					'woocommerce'
				),
			};
		case 'installed':
			return {
				...installed,
				helper: __(
					"Activating Purple will change your store's design. Template edits you made in your current theme won't carry over. Your products, orders, and page content will stay the same.",
					'woocommerce'
				),
			};
		case 'activating':
			return {
				...installed,
				helper: __(
					'Activating Purple. This might take a moment.',
					'woocommerce'
				),
			};
		case 'active':
			return {
				badge: __( 'Active', 'woocommerce' ),
				badgeIntent: 'stable' as BadgeIntent,
				helper: '',
			};
		case 'error':
			return failedAction === 'activate'
				? {
						...installed,
						helper: __(
							"We couldn't activate Purple, so your store hasn't changed. Try again or activate it from Appearance > Themes.",
							'woocommerce'
						),
					}
				: {
						...freeTheme,
						helper: __(
							"We couldn't install Purple, so your store hasn't changed. Try again or install it from Appearance > Themes.",
							'woocommerce'
						),
					};
		default:
			return {
				...freeTheme,
				helper: __(
					'Nothing changes on your store until you activate Purple.',
					'woocommerce'
				),
			};
	}
};

const Benefits = () => (
	<ul className="purple-cys-benefits">
		{ [
			__(
				'Ready-made designs for your homepage, products, cart, and checkout',
				'woocommerce'
			),
			__(
				'Colors, fonts, and layouts you can change without code',
				'woocommerce'
			),
			__(
				'Tested with popular extensions like WooPayments and WooCommerce Subscriptions',
				'woocommerce'
			),
		].map( ( benefit ) => (
			<li key={ benefit }>
				<Icon icon={ check } size={ 20 } />
				<Text>{ benefit }</Text>
			</li>
		) ) }
	</ul>
);

/**
 * Opens WordPress's Live Preview of Purple. A theme has to be installed to preview it, and the
 * prototype's forced states only fake the install, so make sure Purple is installed first. It
 * isn't activated, so the store doesn't change.
 */
const LivePreviewButton = ( {
	slug,
	disabled,
}: {
	slug: string;
	disabled: boolean;
} ) => {
	const [ isPreparing, setIsPreparing ] = useState( false );
	const href = getLivePreviewUrl( slug );

	if ( isPreparing ) {
		return (
			<Button variant="outline" loading disabled>
				{ __( 'Preview on your store', 'woocommerce' ) }
			</Button>
		);
	}

	return (
		<LinkButton
			variant="outline"
			href={ href }
			disabled={ disabled }
			completesTask={ false }
			onClick={ async ( event: MouseEvent< HTMLElement > ) => {
				event.preventDefault();
				setIsPreparing( true );
				await Promise.all( [
					completeCustomizeStoreTask(),
					apiFetch( {
						path: '/wc-admin/onboarding/themes/install',
						method: 'POST',
						data: { theme: slug },
					} ).catch( () => undefined ),
				] );
				window.location.href = href;
			} }
		>
			{ __( 'Preview on your store', 'woocommerce' ) }
		</LinkButton>
	);
};

const Actions = ( {
	state,
	slug,
	homeUrl,
	onInstall,
	onActivate,
	failedAction,
}: PurpleCardProps ) => {
	const previewDemo = ( disabled = false ) => (
		<LinkButton
			variant="outline"
			href={ getPreviewDemoUrl( slug ) }
			completesTask={ false }
			onClick={ rememberPreviewReturn }
			disabled={ disabled }
		>
			{ __( 'View demo', 'woocommerce' ) }
		</LinkButton>
	);
	const livePreview = ( disabled = false ) => (
		<LivePreviewButton slug={ slug } disabled={ disabled } />
	);

	switch ( state ) {
		case 'installing':
			return (
				<>
					<Button loading disabled>
						{ __( 'Installing…', 'woocommerce' ) }
					</Button>
					{ previewDemo( true ) }
				</>
			);
		case 'installed':
			return (
				<>
					<Button onClick={ onActivate }>
						{ __( 'Activate Purple', 'woocommerce' ) }
					</Button>
					{ livePreview() }
				</>
			);
		case 'activating':
			return (
				<>
					<Button loading disabled>
						{ __( 'Activating…', 'woocommerce' ) }
					</Button>
					{ livePreview( true ) }
				</>
			);
		case 'active':
			return (
				<>
					<LinkButton href={ getSiteEditorUrl() }>
						{ __( 'Customize in Site Editor', 'woocommerce' ) }
					</LinkButton>
					<LinkButton variant="outline" href={ homeUrl } isExternal>
						{ __( 'View store', 'woocommerce' ) }
					</LinkButton>
				</>
			);
		case 'error':
			// The same button as before the failure, so clicking it again retries that step.
			return failedAction === 'activate' ? (
				<>
					<Button onClick={ onActivate }>
						{ __( 'Activate Purple', 'woocommerce' ) }
					</Button>
					{ livePreview() }
				</>
			) : (
				<>
					<Button onClick={ onInstall }>
						{ __( 'Install Purple', 'woocommerce' ) }
					</Button>
					{ previewDemo() }
				</>
			);
		default:
			return (
				<>
					<Button onClick={ onInstall }>
						{ __( 'Install Purple', 'woocommerce' ) }
					</Button>
					{ previewDemo() }
				</>
			);
	}
};

export const PurpleCard = ( props: PurpleCardProps ) => {
	const { state } = props;
	const copy = getStatusCopy( state, props.failedAction );
	// Once Purple is active, the card helps merchants customize it instead of selling it.
	const isActive = state === 'active';

	return (
		<ThemeCard
			className={ clsx(
				'purple-cys-theme-card--purple',
				isActive && 'is-active'
			) }
			media={
				<img
					src={ purplePreview }
					alt={ __(
						'Preview of a store using the Purple theme',
						'woocommerce'
					) }
				/>
			}
		>
			<div className="purple-cys-theme-card__intro">
				<div className="purple-cys-theme-card__header">
					<Badge intent={ copy.badgeIntent }>{ copy.badge }</Badge>
					<Text
						variant={ isActive ? 'heading-lg' : 'heading-xl' }
						render={ <h2 /> }
					>
						{ isActive
							? __( 'Customize Purple', 'woocommerce' )
							: __( 'Start with Purple', 'woocommerce' ) }
					</Text>
					<Text
						className="purple-cys-theme-card__description"
						render={ <p /> }
					>
						{ isActive
							? __(
									'Match Purple to your brand by changing the colors, fonts, and page layouts in the Site Editor.',
									'woocommerce'
								)
							: __(
									'A modern theme made for selling online, built and updated by the WooCommerce team.',
									'woocommerce'
								) }
					</Text>
				</div>
				{ ! isActive && <Benefits /> }
			</div>
			<div className="purple-cys-theme-card__footer">
				<div className="purple-cys-theme-card__actions">
					<Actions { ...props } />
				</div>
				{ state === 'error' && (
					<Notice.Root
						intent="error"
						className="purple-cys-theme-card__notice"
					>
						<Notice.Description>{ copy.helper }</Notice.Description>
					</Notice.Root>
				) }
				{ state !== 'error' && copy.helper && (
					<Text
						variant="body-sm"
						className="purple-cys-theme-card__helper"
						render={ <p /> }
					>
						{ copy.helper }
					</Text>
				) }
			</div>
		</ThemeCard>
	);
};
