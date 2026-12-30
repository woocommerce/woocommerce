<?php
/**
 * MarketingChannelResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Admin\Marketing\MarketingChannelInterface;
use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `marketing_channel` resource. Channels are only read, and have a slug instead of an ID, so the slug is the type.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class MarketingChannelResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::MARKETING_CHANNEL;
	}

	/**
	 * Always zero, because a channel has no ID.
	 *
	 * @param MarketingChannelInterface $subject The channel.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		unset( $subject );
		return 0;
	}

	/**
	 * The channel slug, so a field can apply to one channel.
	 *
	 * @param MarketingChannelInterface $subject The channel.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return $subject->get_slug();
	}

	/**
	 * Does nothing, because no ability writes channels.
	 *
	 * @param MarketingChannelInterface $subject The channel.
	 * @param int                       $id      Always zero.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		unset( $subject, $id );
	}
}
