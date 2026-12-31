<?php
/**
 * Shipping zone create ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a shipping zone without methods. Validators of the shipping zone resource can refuse it.
 */
class ShippingZoneCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingZoneAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-create';

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Create shipping zone', 'woocommerce' ),
			'description'         => __( 'Create a shipping zone for a set of regions. It has no methods yet; add them with shipping-zone-method-create. A customer gets the first zone in order that matches their address.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'name'      => array(
						'type'        => 'string',
						'description' => __( 'Zone name, shown only to the store team. Up to 200 characters.', 'woocommerce' ),
						'maxLength'   => 200,
					),
					'locations' => self::get_locations_input_schema( __( 'Regions the zone covers, up to 1000.', 'woocommerce' ) ),
					'order'     => array(
						'type'        => 'integer',
						'description' => __( 'Position among the zones. Lower is matched first.', 'woocommerce' ),
						'minimum'     => 0,
					),
				),
				'required'             => array( 'name', 'locations' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'zone', self::get_zone_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_edit_shipping' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return ExtensibleAbilitiesResource::SHIPPING_ZONE;
	}

	/**
	 * Zones carry no extension fields.
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return false;
	}

	/**
	 * Start a new zone.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Zone|\WP_Error
	 */
	protected function load( array $input ) {
		unset( $input );

		$disabled = self::get_shipping_disabled_error();

		return $disabled ?? new \WC_Shipping_Zone( null );
	}

	/**
	 * Set the name, regions and order on the zone in memory.
	 *
	 * @param \WC_Shipping_Zone $subject New zone.
	 * @param array             $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$name = self::prepare_zone_name( $input['name'] );
		if ( is_wp_error( $name ) ) {
			return $name;
		}

		$locations = self::prepare_locations( $input['locations'] );
		if ( is_wp_error( $locations ) ) {
			return $locations;
		}

		$subject->set_zone_name( $name );
		$subject->set_zone_order( $input['order'] ?? 0 );
		$subject->set_locations( $locations );
		return null;
	}

	/**
	 * Report the zone as saved.
	 *
	 * @param \WC_Shipping_Zone $subject Saved zone.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$data = self::format_zone_for_response( new \WC_Shipping_Zone( $subject->get_id() ) );

		return is_wp_error( $data ) ? $data : array( 'zone' => $data );
	}
}
