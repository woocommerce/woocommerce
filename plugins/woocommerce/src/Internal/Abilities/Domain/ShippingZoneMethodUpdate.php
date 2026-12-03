<?php
/**
 * Shipping zone method update ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Changes a method of a zone. Only flat rate, free shipping and local pickup take settings. Other methods take the enabled state, the order and extension fields.
 */
class ShippingZoneMethodUpdate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingZoneAbilityTrait;

	/**
	 * Zone of the method.
	 *
	 * @var \WC_Shipping_Zone
	 */
	private \WC_Shipping_Zone $zone;

	/**
	 * The checked changes that save() writes.
	 *
	 * @var array
	 */
	private array $changes = array();

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-method-update';

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'shipping_method';
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Update shipping method', 'woocommerce' ),
			'description'         => __( 'Turn a flat rate, free shipping or local pickup method of a zone on or off, move it, or change its settings, such as the cost or the free shipping minimum. Get the instance_id from shipping-zones-query.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array_merge(
					array(
						'instance_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					self::get_method_write_input_properties()
				),
				'required'             => array( 'instance_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => self::get_entity_output_schema( 'method', self::get_method_output_schema() ),
			'permission_callback' => array( __CLASS__, 'can_edit_shipping' ),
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
	 * Find the method and its zone.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Method|\WP_Error
	 */
	protected function load( array $input ) {
		$this->changes = array();

		$disabled = self::get_shipping_disabled_error();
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

		$this->zone = $zone;
		return $method;
	}

	/**
	 * Check the changes. Settings are only for Core methods, since an extension keeps its own in fields.
	 *
	 * @param \WC_Shipping_Method $subject Method.
	 * @param array               $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		if ( isset( $input['settings'] ) && ! self::is_core_method( $subject ) ) {
			return self::get_unsupported_settings_error( $subject->id );
		}

		$changes = self::prepare_method_changes( $subject, $input );
		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		$this->changes = $changes;
		return null;
	}

	/**
	 * Write the changes to the method.
	 *
	 * @param \WC_Shipping_Method $subject Method.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		return self::write_method_changes( $subject, $this->zone, $this->changes );
	}

	/**
	 * Return the method as stored.
	 *
	 * @param \WC_Shipping_Method $subject Saved method.
	 * @return array|\WP_Error
	 */
	protected function prepare_response( $subject ) {
		return self::get_saved_method_response( $subject->get_instance_id() );
	}
}
