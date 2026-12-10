<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Enums;

/**
 * Sections available to marketing channels in the Marketing overview.
 *
 * @since 11.5.0
 */
final class MarketingChannelSection {

	/**
	 * The default section for marketing channels.
	 *
	 * @var string
	 */
	public const CHANNELS = 'channels';

	/**
	 * Tools that work across marketing channels.
	 *
	 * @var string
	 */
	public const CROSS_CHANNELS = 'cross-channels';
}
