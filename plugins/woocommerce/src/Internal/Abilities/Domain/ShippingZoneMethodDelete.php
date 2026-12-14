<?php
/**
 * Shipping zone method delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Removes any method from its zone, extension methods included, since a delete needs none of their settings.
 */
class ShippingZoneMethodDelete extends AbstractDomainAbility implements AbilityDefinition {

	use ShippingZoneAbilityTrait;

	/**
	 * Get the ability name.
	 *
	 * @return string
	 *
	 * @since 11.5.0
	 */
	public static function get_name(): string {
		return 'woocommerce/shipping-zone-method-delete';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Delete shipping method', 'woocommerce' ),
			'description'         => __( 'Permanently remove a shipping method from its zone. Get the instance_id from shipping-zones-query. To keep its settings, turn it off with shipping-zone-method-update instead. Without an enabled method, checkout offers no shipping to the zone.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'instance_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
				'required'             => array( 'instance_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'method'                    => self::get_method_output_schema(),
					'zone_id'                   => array( 'type' => 'integer' ),
					'remaining_enabled_methods' => array(
						'type'        => 'integer',
						'description' => __( 'Enabled methods left in the zone. At 0, checkout offers no shipping to the zone.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_delete_shipping' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Remove the method from its zone and report what was removed.
	 *
	 * @param array $input Ability input.
	 * @return array|\WP_Error
	 *
	 * @since 11.5.0
	 */
	public static function execute( array $input ) {
		$disabled = self::get_shipping_disabled_error( __( 'Shipping is turned off, so shipping methods cannot be removed.', 'woocommerce' ) );
		if ( null !== $disabled ) {
			return $disabled;
		}

		$instance_id = $input['instance_id'];
		$method      = \WC_Shipping_Zones::get_shipping_method( $instance_id );
		$zone        = $method ? \WC_Shipping_Zones::get_zone_by( 'instance_id', $instance_id ) : false;
		if ( ! $method instanceof \WC_Shipping_Method || ! $zone instanceof \WC_Shipping_Zone ) {
			return new \WP_Error(
				'woocommerce_ability_shipping_method_not_found',
				/* translators: %d: shipping method instance ID. */
				sprintf( __( 'There is no shipping method with instance ID %d.', 'woocommerce' ), $instance_id ),
				array( 'status' => 404 )
			);
		}

		$removed = self::format_method( $method );
		$zone->delete_shipping_method( $instance_id );

		if ( \WC_Shipping_Zones::get_shipping_method( $instance_id ) ) {
			return new \WP_Error( 'woocommerce_ability_shipping_method_delete_failed', __( 'The shipping method could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		return array(
			'method'                    => $removed,
			'zone_id'                   => $zone->get_id(),
			'remaining_enabled_methods' => count( ( new \WC_Shipping_Zone( $zone->get_id() ) )->get_shipping_methods( true ) ),
		);
	}

	/**
	 * Check shipping settings delete access, as the REST shipping zone methods endpoint does.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_delete_shipping(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'delete' );
	}
}
