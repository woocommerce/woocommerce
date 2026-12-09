<?php

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Admin\Marketing;

use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;
use Automattic\WooCommerce\Enums\MarketingChannelSection;

/**
 * Resolves and normalizes optional marketing channel metadata.
 *
 * @internal
 */
final class MarketingChannelMetadata {

	/**
	 * Normalize section metadata supplied by a plugin or recommendation.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $section Section identifier.
	 * @return string
	 */
	public static function normalize_section( $section ): string {
		return in_array( $section, array( MarketingChannelSection::CHANNELS, MarketingChannelSection::CROSS_CHANNELS ), true )
			? $section
			: MarketingChannelSection::CHANNELS;
	}

	/**
	 * Read a channel's optional public get_section() method.
	 *
	 * @since 11.5.0
	 *
	 * @param MarketingChannelInterface $channel Registered channel.
	 * @return string
	 */
	public static function get_section( MarketingChannelInterface $channel ): string {
		if ( ! method_exists( $channel, 'get_section' ) || ! is_callable( array( $channel, 'get_section' ) ) ) {
			return MarketingChannelSection::CHANNELS;
		}

		try {
			return self::normalize_section( $channel->get_section() );
		} catch ( \Throwable $exception ) {
			wc_get_logger()->debug(
				'Unable to read a marketing channel section.',
				array(
					'source'    => 'marketing-channels',
					'exception' => $exception,
				)
			);
			return MarketingChannelSection::CHANNELS;
		}
	}

	/**
	 * Sanitize a URL supplied by a plugin or recommendation.
	 *
	 * @since 11.5.0
	 *
	 * @param mixed $url Optional URL.
	 * @return string
	 */
	public static function normalize_learn_more_url( $url ): string {
		return is_string( $url ) ? sanitize_url( $url, array( 'http', 'https' ) ) : '';
	}

	/**
	 * Read a channel's optional public get_learn_more_url() method.
	 *
	 * @since 11.5.0
	 *
	 * @param MarketingChannelInterface $channel Registered channel.
	 * @return string
	 */
	public static function get_learn_more_url( MarketingChannelInterface $channel ): string {
		if ( ! method_exists( $channel, 'get_learn_more_url' ) || ! is_callable( array( $channel, 'get_learn_more_url' ) ) ) {
			return '';
		}

		try {
			return self::normalize_learn_more_url( $channel->get_learn_more_url() );
		} catch ( \Throwable $exception ) {
			wc_get_logger()->debug(
				'Unable to read a marketing channel learn more URL.',
				array(
					'source'    => 'marketing-channels',
					'exception' => $exception,
				)
			);
			return '';
		}
	}
}
