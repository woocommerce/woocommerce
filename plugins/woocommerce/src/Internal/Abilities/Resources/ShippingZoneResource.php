<?php
/**
 * ShippingZoneResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `shipping_zone` resource, so validators can refuse a zone change and save callbacks see it. Zones have no
 * subtypes, so every zone has the type `shipping_zone`. No ability reads or writes extension fields on zones.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ShippingZoneResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::SHIPPING_ZONE;
	}

	/**
	 * The zone ID.
	 *
	 * @param \WC_Shipping_Zone $subject The shipping zone.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return (int) $subject->get_id();
	}

	/**
	 * Always `shipping_zone`.
	 *
	 * @param \WC_Shipping_Zone $subject The shipping zone.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		unset( $subject );
		return ExtensibleAbilitiesResource::SHIPPING_ZONE;
	}

	/**
	 * Drop the cached zones and the shipping transients.
	 *
	 * @param \WC_Shipping_Zone $subject The shipping zone.
	 * @param int               $id      The zone ID.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		unset( $subject, $id );
		\WC_Cache_Helper::invalidate_cache_group( 'shipping_zones' );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}
}
