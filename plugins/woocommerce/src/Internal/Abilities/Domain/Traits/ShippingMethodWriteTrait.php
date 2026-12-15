<?php
/**
 * Shipping method write helpers.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\RestApi\Routes\V4\ShippingZoneMethod\ShippingZoneMethodService;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the zone of the shipping method create and update abilities, which extend ActionableAbility, and writes what a call changed on the method.
 */
trait ShippingMethodWriteTrait {

	use ShippingZoneAbilityTrait;

	/**
	 * Zone of the method.
	 *
	 * @var \WC_Shipping_Zone
	 */
	private \WC_Shipping_Zone $zone;

	/**
	 * Which of `settings`, `enabled` and `order` the input sent, so save() writes them from the method.
	 *
	 * @var string[]
	 */
	private array $sent_changes = array();

	/**
	 * Settings keys the input set, including those prepare_method_settings() inferred. PHP turns numeric keys into integers.
	 *
	 * @var array<int|string>
	 */
	private array $sent_setting_keys = array();

	/**
	 * Resource being changed.
	 *
	 * @return string
	 */
	public function get_resource(): string {
		return 'shipping_method';
	}

	/**
	 * Check the changes, and set them on the method in memory, so validators see them and save() writes them.
	 * Settings are converted to the values the settings form posts. Only Core methods take settings, since an extension keeps its own in fields.
	 *
	 * @param \WC_Shipping_Method $method Method.
	 * @param array               $input  Ability input with optional `enabled`, `order` and `settings`.
	 * @return null|\WP_Error
	 */
	private function stage_method_changes( \WC_Shipping_Method $method, array $input ): ?\WP_Error {
		$this->sent_changes      = array_keys( array_intersect_key( $input, array_flip( array( 'settings', 'enabled', 'order' ) ) ) );
		$this->sent_setting_keys = array();

		if ( isset( $input['settings'] ) && ! self::is_core_method( $method ) ) {
			return self::get_unsupported_settings_error( $method->id );
		}

		if ( isset( $input['settings'] ) ) {
			$settings = self::prepare_method_settings( $method, $input['settings'] );
			if ( is_wp_error( $settings ) ) {
				return $settings;
			}
			$this->sent_setting_keys = array_keys( $settings );
			// The setting validators unslash, as they expect the slashed form data of the settings screen.
			$settings  = wp_slash( $settings );
			$fields    = $method->get_instance_form_fields();
			$post_data = array();
			foreach ( $settings as $key => $value ) {
				$post_data[ $method->get_field_key( $key ) ] = $value;
			}
			foreach ( array_intersect_key( $settings, $fields ) as $key => $value ) {
				try {
					$method->instance_settings[ $key ] = $method->get_field_value( $key, $fields[ $key ], $post_data );
				} catch ( \Exception $e ) {
					return new \WP_Error( 'woocommerce_ability_shipping_method_setting_invalid', $e->getMessage(), array( 'status' => 400 ) );
				}
			}
			self::copy_settings_to_properties( $method );
		}

		if ( isset( $input['enabled'] ) ) {
			$method->enabled = $input['enabled'] ? 'yes' : 'no';
		}
		if ( isset( $input['order'] ) ) {
			$method->method_order = absint( $input['order'] );
		}

		return null;
	}

	/**
	 * Write the whole instance settings of a method when the input sent settings or a field's `stage_callback` ran on it,
	 * through the same filter and option as the settings screen. Write the enabled state and order through the zone method
	 * service when the input sent them, or both when a field's `stage_callback` ran on the method. Like the settings screen and REST v3, the enabled state is
	 * written, and woocommerce_shipping_zone_method_status_toggled fires, only when it differs from the stored row. Without a settings write, the stored
	 * settings are reloaded, so after-save callbacks do not see a fallback that a get_option() call left in memory. update_option() also returns false
	 * when the stored value is the same, so only a stored value that differs counts as a failed write.
	 *
	 * @param \WC_Shipping_Method $method Method with its instance ID.
	 * @return null|\WP_Error
	 */
	private function write_method( \WC_Shipping_Method $method ): ?\WP_Error {
		$staged = $this->has_staged_fields( $method );
		if ( $staged || in_array( 'settings', $this->sent_changes, true ) ) {
			$option = $method->get_instance_option_key();
			/**
			 * This filter is documented in src/Internal/RestApi/Routes/V4/ShippingZoneMethod/ShippingZoneMethodService.php
			 *
			 * @since 9.4.0
			 */
			$settings = apply_filters( 'woocommerce_shipping_' . $method->id . '_instance_settings_values', $method->instance_settings, $method );
			if ( ! is_array( $settings ) ) {
				return new \WP_Error( 'woocommerce_ability_shipping_method_update_failed', __( 'A filter on the settings of the shipping method returned a value that is not an array, so they were not saved.', 'woocommerce' ), array( 'status' => 500 ) );
			}
			if ( ! update_option( $option, $settings ) && maybe_serialize( get_option( $option ) ) !== maybe_serialize( $settings ) ) {
				return new \WP_Error( 'woocommerce_ability_shipping_method_update_failed', __( 'The settings of the shipping method could not be saved.', 'woocommerce' ), array( 'status' => 500 ) );
			}
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
			$method->init_instance_settings();
			self::copy_settings_to_properties( $method );
		} else {
			$method->init_instance_settings();
		}

		$row    = array();
		$stored = \WC_Shipping_Zones::get_shipping_method( $method->get_instance_id() );
		if ( ( $staged || in_array( 'enabled', $this->sent_changes, true ) ) && ( ! $stored instanceof \WC_Shipping_Method || $stored->enabled !== $method->enabled ) ) {
			$row['enabled'] = 'yes' === $method->enabled;
		}
		if ( $staged || in_array( 'order', $this->sent_changes, true ) ) {
			$row['order'] = (int) $method->method_order;
		}
		if ( empty( $row ) ) {
			return null;
		}

		$result = wc_get_container()->get( ShippingZoneMethodService::class )->update_shipping_zone_method( $method, $method->get_instance_id(), $row, $this->zone->get_id() );
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'woocommerce_ability_shipping_method_update_failed', $result->get_error_message(), array( 'status' => 500 ) );
		}
		return null;
	}
}
