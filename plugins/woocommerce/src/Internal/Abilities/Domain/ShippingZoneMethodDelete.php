<?php
/**
 * Shipping zone method delete ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Internal\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingZoneAbilityTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Removes any method from its zone, extension methods included, since a delete needs none of their settings.
 * Validators of the shipping method resource can refuse the delete, and after-save callbacks get the deleted method.
 */
class ShippingZoneMethodDelete extends ActionableAbility {

	use ShippingZoneAbilityTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-method-delete';

	/**
	 * Zone the method is deleted from.
	 *
	 * @var \WC_Shipping_Zone
	 */
	private \WC_Shipping_Zone $zone;

	/**
	 * The method as formatted before the delete, since its settings and extension fields can be gone after it.
	 *
	 * @var array
	 */
	private array $removed = array();

	/**
	 * Methods the call deletes.
	 *
	 * @var \WC_Shipping_Method[]
	 */
	private array $deleting = array();

	/**
	 * Methods save() deleted.
	 *
	 * @var \WC_Shipping_Method[]
	 */
	private array $deleted = array();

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
	 * The resource the ability changes.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'shipping_method';
	}

	/**
	 * A delete writes no extension fields.
	 *
	 * @return bool
	 */
	protected function writes_extension_fields(): bool {
		return false;
	}

	/**
	 * Find the method and its zone.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Method|\WP_Error
	 */
	protected function load( array $input ) {
		$this->removed  = array();
		$this->deleting = array();
		$this->deleted  = array();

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

		$this->zone = $zone;
		return $method;
	}

	/**
	 * Format the method while its settings and extension fields can still be read. Nothing changes in memory.
	 *
	 * @param \WC_Shipping_Method $subject Method to delete.
	 * @param array               $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		unset( $input );

		$formatted = self::format_method( $subject );
		if ( is_wp_error( $formatted ) ) {
			return $formatted;
		}

		$this->removed  = $formatted;
		$this->deleting = array( $subject );
		return null;
	}

	/**
	 * Remove the method from its zone, and fail when it is still there afterwards.
	 *
	 * @param \WC_Shipping_Method $subject Method to delete.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$instance_id = $subject->get_instance_id();
		$this->zone->delete_shipping_method( $instance_id );

		if ( \WC_Shipping_Zones::get_shipping_method( $instance_id ) ) {
			return new \WP_Error( 'woocommerce_ability_shipping_method_delete_failed', __( 'The shipping method could not be deleted.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		$this->deleted = array( $subject );
		return null;
	}

	/**
	 * The method the call deletes, for the validators.
	 *
	 * @return \WC_Shipping_Method[]
	 */
	protected function get_objects_to_delete(): array {
		return $this->deleting;
	}

	/**
	 * The method save() deleted, for the save callbacks.
	 *
	 * @return \WC_Shipping_Method[]
	 */
	protected function get_deleted_objects(): array {
		return $this->deleted;
	}

	/**
	 * Report the removed method and what is left in its zone.
	 *
	 * @param \WC_Shipping_Method $subject Deleted method.
	 * @return array
	 */
	protected function prepare_response( $subject ): array {
		unset( $subject );

		return array(
			'method'                    => $this->removed,
			'zone_id'                   => $this->zone->get_id(),
			'remaining_enabled_methods' => count( ( new \WC_Shipping_Zone( $this->zone->get_id() ) )->get_shipping_methods( true ) ),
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
