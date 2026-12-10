/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Keep these identifiers in sync with Enums/MarketingChannelSection.php.
 */
export const MARKETING_CHANNEL_SECTIONS = {
	CROSS_CHANNELS: 'cross-channels',
	CHANNELS: 'channels',
} as const;

export type MarketingChannelSection =
	( typeof MARKETING_CHANNEL_SECTIONS )[ keyof typeof MARKETING_CHANNEL_SECTIONS ];

/**
 * Marketing overview sections, in the order they appear on the page.
 */
export const SECTIONS: readonly {
	id: MarketingChannelSection;
	title: string;
}[] = [
	{
		id: MARKETING_CHANNEL_SECTIONS.CROSS_CHANNELS,
		title: __( 'Cross-channel tools', 'woocommerce' ),
	},
	{
		id: MARKETING_CHANNEL_SECTIONS.CHANNELS,
		title: __( 'Channels', 'woocommerce' ),
	},
];

export const normalizeMarketingChannelSection = (
	section: unknown
): MarketingChannelSection =>
	SECTIONS.find( ( { id } ) => id === section )?.id ??
	MARKETING_CHANNEL_SECTIONS.CHANNELS;
