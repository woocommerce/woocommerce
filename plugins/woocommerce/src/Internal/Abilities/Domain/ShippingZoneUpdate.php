<?php
/**
 * Shipping zone update ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Renames, reorders or relocates a shipping zone. Its methods are left as they are. Validators of the shipping
 * zone resource can refuse the change.
 */
class ShippingZoneUpdate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingZoneAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-update';

	/**
	 * Stored values of the fields the call changes.
	 *
	 * @var array
	 */
	private array $previous = array();

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.5.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update shipping zone', 'woocommerce' ),
			'description'         => __( 'Rename a shipping zone, move it in the matching order, or change its regions. Send its id from shipping-zones-query and only the fields to change. Locations replace the whole list, so to add a region send the current ones with it. Confirm with the merchant before removing a region, since customers there lose the zone\'s shipping methods. Returns previous with the stored values of the fields sent; send them back to undo the change.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array_merge(
					array(
						'id' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					),
					self::get_change_properties()
				),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'zone'     => self::get_zone_output_schema(),
					'previous' => array(
						'type'                 => 'object',
						'description'          => __( 'Stored values of the fields sent, before the change. A value that is not valid input is left out.', 'woocommerce' ),
						'properties'           => self::get_change_properties(),
						'additionalProperties' => false,
					),
				),
				'additionalProperties' => false,
			),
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
					'destructive' => true,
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
	 * Find the zone. The "Locations not covered by your other zones" zone cannot be changed.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Zone|\WP_Error
	 */
	protected function load( array $input ) {
		$this->previous = array();

		$disabled = self::get_shipping_disabled_error();
		if ( null !== $disabled ) {
			return $disabled;
		}

		$zone = self::get_changeable_zone_or_error(
			$input['id'],
			__( 'The "Locations not covered by your other zones" zone cannot be changed. It applies to every address no other zone matches.', 'woocommerce' )
		);
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		if ( empty( array_intersect_key( $input, self::get_change_properties() ) ) ) {
			return new \WP_Error(
				'woocommerce_ability_shipping_zone_no_fields',
				__( 'No change was sent. Send at least one of name, order or locations, in addition to the id.', 'woocommerce' ),
				array( 'status' => 400 )
			);
		}

		return $zone;
	}

	/**
	 * Set the fields sent on the zone in memory, after keeping their stored values for previous.
	 *
	 * @param \WC_Shipping_Zone $subject Zone to change.
	 * @param array             $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$changes = array_intersect_key( $input, self::get_change_properties() );

		if ( isset( $changes['name'] ) ) {
			$changes['name'] = self::prepare_zone_name( $changes['name'] );
			if ( is_wp_error( $changes['name'] ) ) {
				return $changes['name'];
			}
		}

		if ( isset( $changes['locations'] ) ) {
			$changes['locations'] = self::prepare_locations( $changes['locations'] );
			if ( is_wp_error( $changes['locations'] ) ) {
				return $changes['locations'];
			}
		}

		$this->previous = self::get_previous_values( $subject, array_keys( $changes ) );

		if ( isset( $changes['name'] ) ) {
			$subject->set_zone_name( $changes['name'] );
		}
		if ( isset( $changes['order'] ) ) {
			$subject->set_zone_order( $changes['order'] );
		}
		if ( isset( $changes['locations'] ) ) {
			$subject->set_locations( $changes['locations'] );
		}

		return null;
	}

	/**
	 * Report the zone as saved, with the stored values from before the change.
	 *
	 * @param \WC_Shipping_Zone $subject Saved zone.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		$saved = self::get_zone_or_error( $subject->get_id() );
		$data  = is_wp_error( $saved ) ? $saved : self::format_zone_for_response( $saved );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		return array(
			'zone'     => $data,
			'previous' => (object) $this->previous,
		);
	}

	/**
	 * Get the stored values of the fields, in the form the input takes, so sending them back restores the zone.
	 *
	 * @param \WC_Shipping_Zone $zone   Zone before the change.
	 * @param string[]          $fields Fields the call changes.
	 * @return array
	 */
	private static function get_previous_values( \WC_Shipping_Zone $zone, array $fields ): array {
		$stored = array(
			'name'      => $zone->get_zone_name( 'edit' ),
			'order'     => $zone->get_zone_order( 'edit' ),
			'locations' => array_map(
				static fn( $location ): array => array(
					'code' => (string) $location->code,
					'type' => (string) $location->type,
				),
				array_values( $zone->get_zone_locations( 'edit' ) )
			),
		);

		$schemas  = self::get_change_properties();
		$checks   = array(
			'name'      => static fn( $value ) => self::prepare_zone_name( $value ),
			'locations' => static fn( $value ) => self::prepare_locations( $value ),
		);
		$previous = array();
		foreach ( $fields as $field ) {
			// A zone saved elsewhere can hold what the input refuses, such as no locations or the code UK; sending that back would fail.
			if ( true !== rest_validate_value_from_schema( $stored[ $field ], $schemas[ $field ], $field ) ) {
				continue;
			}
			if ( isset( $checks[ $field ] ) && is_wp_error( $checks[ $field ]( $stored[ $field ] ) ) ) {
				continue;
			}
			$previous[ $field ] = $stored[ $field ];
		}

		return $previous;
	}

	/**
	 * Get the input schema of the fields the ability changes.
	 *
	 * @return array
	 */
	private static function get_change_properties(): array {
		return array(
			'name'      => array(
				'type'        => 'string',
				'description' => __( 'Zone name, shown only to the store team. Up to 200 characters.', 'woocommerce' ),
				'maxLength'   => 200,
			),
			'order'     => array(
				'type'        => 'integer',
				'description' => __( 'Position among the zones. Lower is matched first.', 'woocommerce' ),
				'minimum'     => 0,
			),
			'locations' => self::get_locations_input_schema( __( 'Every region the zone covers after the change, up to 1000. Replaces the current list.', 'woocommerce' ) ),
		);
	}
}
