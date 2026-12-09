<?php
/**
 * Shipping zone method create ability definition file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\ActionableAbility;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\DomainAbilityHelpers;
use Automattic\WooCommerce\Internal\Abilities\Domain\Traits\ShippingMethodWriteTrait;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a flat rate, free shipping or local pickup method to a zone.
 *
 * A method is a table row plus an option, not a WC_Data object, so a failed settings write removes the method again instead of rolling back.
 * Listeners then see woocommerce_shipping_zone_method_added and, right after, woocommerce_shipping_zone_method_deleted.
 */
class ShippingZoneMethodCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingMethodWriteTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-method-create';

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array
	 *
	 * @since 11.4.0
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Add shipping method to zone', 'woocommerce' ),
			'description'         => __( 'Add a flat rate, free shipping or local pickup method to a shipping zone, with its settings. Zone 0 covers every location no other zone matches.', 'woocommerce' ),
			'category'            => 'woocommerce',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array_merge(
					array(
						'zone_id'   => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'method_id' => array(
							'type' => 'string',
							'enum' => array_keys( self::$writable_method_settings ),
						),
					),
					self::get_method_write_input_properties()
				),
				'required'             => array( 'zone_id', 'method_id' ),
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
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		);
	}

	/**
	 * Find the zone and build the new method in memory.
	 *
	 * @param array $input Ability input.
	 * @return \WC_Shipping_Method|\WP_Error
	 */
	protected function load( array $input ) {
		$this->method_changes = array();

		$disabled = self::get_shipping_disabled_error();
		if ( null !== $disabled ) {
			return $disabled;
		}

		$zone = self::get_zone_or_error( $input['zone_id'] );
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		// A woocommerce_shipping_methods callback can remove a Core method or replace its class.
		$available = WC()->shipping()->get_shipping_methods();
		$prototype = $available[ $input['method_id'] ] ?? null;
		if ( ! $prototype instanceof \WC_Shipping_Method || ! self::is_core_method( $prototype ) ) {
			return self::get_unsupported_method_error( $input['method_id'] );
		}

		$this->zone = $zone;
		$class      = get_class( $prototype );
		$method     = new $class( 0 );
		$method->init_instance_settings();
		self::copy_settings_to_properties( $method );
		add_filter(
			'woocommerce_shipping_' . $method->id . '_option',
			static function ( $value, $key, $option_method ) use ( $method ) {
				return $option_method === $method && array_key_exists( $key, $method->get_instance_form_fields() ) ? $method->get_instance_option( $key ) : $value;
			},
			PHP_INT_MAX,
			3
		);
		return $method;
	}

	/**
	 * Check the changes and set them on the new method in memory.
	 *
	 * @param \WC_Shipping_Method $subject Method with no instance yet.
	 * @param array               $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		return $this->stage_method_changes( $subject, $input );
	}

	/**
	 * Add the method to the zone and write its settings, then give the object its instance ID, enabled state and order, so after-save callbacks get them.
	 *
	 * @param \WC_Shipping_Method $subject Method with no instance yet.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$instance_id = $this->zone->add_shipping_method( $subject->id );
		$method      = $instance_id ? \WC_Shipping_Zones::get_shipping_method( $instance_id ) : false;
		if ( ! $method instanceof \WC_Shipping_Method ) {
			if ( $instance_id ) {
				$this->zone->delete_shipping_method( $instance_id );
			}
			return new \WP_Error( 'woocommerce_ability_shipping_method_create_failed', __( 'The shipping method could not be added to the zone.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		$error = self::write_method_changes( $method, $this->zone, $this->method_changes );
		if ( is_wp_error( $error ) ) {
			$this->zone->delete_shipping_method( $instance_id );
			return $error;
		}

		$subject->instance_id  = $instance_id;
		$subject->enabled      = $method->enabled;
		$subject->method_order = $method->method_order;
		$subject->init_instance_settings();
		self::copy_settings_to_properties( $subject );
		return null;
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
