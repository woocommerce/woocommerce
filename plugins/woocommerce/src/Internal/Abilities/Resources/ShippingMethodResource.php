<?php
/**
 * ShippingMethodResource class file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Resources;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;

defined( 'ABSPATH' ) || exit;

/**
 * The `shipping_method` resource: shipping method instances of a shipping zone. The ID is the instance ID and the
 * type is the method ID, such as `flat_rate`.
 *
 * @internal
 *
 * @since 11.5.0
 */
final class ShippingMethodResource extends AbstractResource {

	/**
	 * Slug of the resource.
	 *
	 * @return ExtensibleAbilitiesResource::*
	 */
	protected static function get_name(): string {
		return ExtensibleAbilitiesResource::SHIPPING_METHOD;
	}

	/**
	 * The instance ID of the method.
	 *
	 * @param \WC_Shipping_Method $subject The shipping method.
	 * @return int
	 */
	public static function get_object_id( $subject ): int {
		return (int) $subject->get_instance_id();
	}

	/**
	 * The method ID, such as `flat_rate`.
	 *
	 * @param \WC_Shipping_Method $subject The shipping method.
	 * @return string
	 */
	public static function get_object_type( $subject ): string {
		return (string) $subject->id;
	}

	/**
	 * Drop the cached instance options and the shipping transients.
	 *
	 * @param \WC_Shipping_Method $subject The shipping method.
	 * @param int                 $id      The instance ID of the method.
	 * @return void
	 */
	public static function clean_cache( $subject, int $id ): void {
		$option     = $subject->get_instance_option_key();
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		// A rolled back delete leaves the settings marked as missing, though the rollback restored them.
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		} elseif ( array_key_exists( $option, wp_load_alloptions() ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
		wp_cache_delete( $option, 'options' );
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
	}
}
