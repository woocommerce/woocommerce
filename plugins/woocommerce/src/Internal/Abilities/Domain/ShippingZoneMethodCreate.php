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
 * Adds a method to a zone. Only flat rate, free shipping and local pickup take settings. Other methods take the enabled state, the order and extension fields.
 *
 * The write runs in a transaction. Without one, a failed settings write removes the method again, so listeners see
 * woocommerce_shipping_zone_method_added and, right after, woocommerce_shipping_zone_method_deleted.
 */
class ShippingZoneMethodCreate extends ActionableAbility {

	use DomainAbilityHelpers;
	use ShippingMethodWriteTrait;

	/** Ability name. */
	public const ABILITY_NAME = 'woocommerce/shipping-zone-method-create';

	/**
	 * Hook name and callback of the filter that answers get_option() from the staged settings of the new method.
	 * Without an instance ID, get_option() reads the global settings, so load() blanks the instance settings there,
	 * and the filter gets either '' or the caller's empty value, which it returns without staging it.
	 *
	 * @var array{0: string, 1: \Closure}|null
	 */
	private ?array $staged_option_filter = null;

	/**
	 * Settings keys the input sent. PHP turns numeric keys into integers.
	 *
	 * @var array<int|string>
	 */
	private array $sent_setting_keys = array();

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
			'description'         => __( 'Add a shipping method to a zone. Flat rate, free shipping and local pickup also take their settings. Methods from extensions take the enabled state, the order and extension fields. Zone 0 covers every location no other zone matches.', 'woocommerce' ),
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
							'type'        => 'string',
							'description' => __( 'Method ID, such as flat_rate, free_shipping or local_pickup, or the ID of a method that an extension adds.', 'woocommerce' ),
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
		$disabled = self::get_shipping_disabled_error();
		if ( null !== $disabled ) {
			return $disabled;
		}

		$zone = self::get_zone_or_error( $input['zone_id'] );
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$available = self::get_zone_method_prototypes();
		$prototype = $available[ $input['method_id'] ] ?? null;
		if ( null === $prototype ) {
			return self::get_unsupported_method_error( $input['method_id'], array_keys( $available ) );
		}

		$this->zone = $zone;
		$class      = get_class( $prototype );
		$method     = new $class( 0 );
		$method->init_instance_settings();
		$method->enabled      = 'yes';
		$method->method_order = \WC_Data_Store::load( 'shipping-zone' )->get_method_count( $zone->get_id() ) + 1;
		$method->init_settings();
		foreach ( array_keys( $method->get_instance_form_fields() ) as $key ) {
			$method->settings[ $key ] = '';
		}
		$this->staged_option_filter = array(
			'woocommerce_shipping_' . $method->id . '_option',
			static function ( $value, $key, $option_method ) use ( $method ) {
				if ( $option_method !== $method || ! array_key_exists( $key, $method->get_instance_form_fields() ) ) {
					return $value;
				}
				$method->settings[ $key ] = '';
				$staged                   = $method->get_instance_option( $key );
				return '' === $staged && '' !== $value ? $value : $staged;
			},
		);
		add_filter( $this->staged_option_filter[0], $this->staged_option_filter[1], PHP_INT_MAX, 3 );
		self::copy_settings_to_properties( $method );
		return $method;
	}

	/**
	 * Run the change, and remove the filter that load() adds, whatever the outcome.
	 *
	 * @internal
	 *
	 * @param mixed $input Ability input.
	 * @return mixed|\WP_Error The output of prepare_response(), or the WP_Error of the step that refused the change.
	 * @throws \Throwable When save() throws, after the rollback.
	 */
	public function execute_change( $input = null ) {
		try {
			return parent::execute_change( $input );
		} finally {
			$this->remove_staged_option_filter();
		}
	}

	/**
	 * Remove the filter that answers get_option() for the new method.
	 */
	private function remove_staged_option_filter(): void {
		if ( null !== $this->staged_option_filter ) {
			remove_filter( $this->staged_option_filter[0], $this->staged_option_filter[1], PHP_INT_MAX );
			$this->staged_option_filter = null;
		}
	}

	/**
	 * Check the changes and set them on the new method in memory.
	 *
	 * @param \WC_Shipping_Method $subject Method with no instance yet.
	 * @param array               $input   Ability input.
	 * @return null|\WP_Error
	 */
	protected function change( $subject, array $input ) {
		$this->sent_setting_keys = array_keys( $input['settings'] ?? array() );
		return $this->stage_method_changes( $subject, $input );
	}

	/**
	 * Add the method to the zone and write it, then give the object its stored enabled state and order when neither the input
	 * nor a field's `stage_callback` set them, so after-save callbacks get them. Without a `stage_callback`, only the settings the
	 * input sent replace what a woocommerce_shipping_zone_method_added listener saved.
	 *
	 * @param \WC_Shipping_Method $subject Method with no instance yet.
	 * @return null|\WP_Error
	 */
	protected function save( $subject ) {
		$instance_id = $this->zone->add_shipping_method( $subject->id );
		$stored      = $instance_id ? \WC_Shipping_Zones::get_shipping_method( $instance_id ) : false;
		if ( ! $stored instanceof \WC_Shipping_Method ) {
			if ( $instance_id ) {
				$this->zone->delete_shipping_method( $instance_id );
			}
			return new \WP_Error( 'woocommerce_ability_shipping_method_create_failed', __( 'The shipping method could not be added to the zone.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		$subject->instance_id = $instance_id;
		$staged               = $this->has_staged_fields( $subject );
		if ( ! $staged && ! in_array( 'enabled', $this->sent_changes, true ) ) {
			$subject->enabled = $stored->enabled;
		}
		if ( ! $staged && ! in_array( 'order', $this->sent_changes, true ) ) {
			$subject->method_order = $stored->method_order;
		}
		$hooked = get_option( $subject->get_instance_option_key() );
		if ( ! $staged && is_array( $hooked ) ) {
			$subject->instance_settings = array_merge( $subject->instance_settings, $hooked, array_intersect_key( $subject->instance_settings, array_flip( $this->sent_setting_keys ) ) );
		}
		$error = $this->write_method( $subject );
		if ( is_wp_error( $error ) ) {
			$this->zone->delete_shipping_method( $instance_id );
			return $error;
		}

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
