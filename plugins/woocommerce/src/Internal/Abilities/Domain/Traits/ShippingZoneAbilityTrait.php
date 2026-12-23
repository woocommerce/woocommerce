<?php
/**
 * Shipping zone ability trait file.
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Internal\Abilities\Domain\Traits;

use Automattic\WooCommerce\Internal\Abilities\ExtensibleAbilitiesRuntime;

defined( 'ABSPATH' ) || exit;

/**
 * Formats zones and methods for the shipping abilities, and writes method changes.
 */
trait ShippingZoneAbilityTrait {

	/**
	 * Settings that the write abilities accept, keyed by method ID. Each list is a subset of the method's instance form fields.
	 *
	 * @var array<string, string[]>
	 */
	private static array $writable_method_settings = array(
		'flat_rate'     => array( 'title', 'tax_status', 'cost' ),
		'free_shipping' => array( 'title', 'requires', 'min_amount', 'ignore_discounts' ),
		'local_pickup'  => array( 'title', 'tax_status', 'cost' ),
	);

	/**
	 * Whether the method is one of Core's own. Extensions keep credentials in method settings under any name, so only these get settings.
	 *
	 * @param \WC_Shipping_Method $method Method.
	 * @return bool
	 */
	private static function is_core_method( \WC_Shipping_Method $method ): bool {
		return in_array( get_class( $method ), array( \WC_Shipping_Flat_Rate::class, \WC_Shipping_Free_Shipping::class, \WC_Shipping_Local_Pickup::class ), true );
	}

	/**
	 * Check shipping settings edit access.
	 *
	 * @return bool
	 *
	 * @since 11.4.0
	 */
	public static function can_edit_shipping(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'edit' );
	}

	/**
	 * Check shipping settings delete access, as the REST shipping zone endpoints do.
	 *
	 * @return bool
	 *
	 * @since 11.5.0
	 */
	public static function can_delete_shipping(): bool {
		return (bool) wc_rest_check_manager_permissions( 'settings', 'delete' );
	}

	/**
	 * Get the zone name with markup and surrounding space removed, or an error when nothing is left.
	 *
	 * @param string $name Zone name input.
	 * @return string|\WP_Error
	 */
	private static function prepare_zone_name( string $name ) {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			return new \WP_Error( 'woocommerce_ability_shipping_zone_name_empty', __( 'The zone name is empty.', 'woocommerce' ), array( 'status' => 400 ) );
		}

		return $name;
	}

	/**
	 * Get the locations in the form WooCommerce stores, or one error that names every code it does not know.
	 *
	 * @param array $locations Locations input, each with a code and a type.
	 * @return array|\WP_Error
	 */
	private static function prepare_locations( array $locations ) {
		$prepared = array();
		$invalid  = array();
		foreach ( $locations as $location ) {
			$code  = sanitize_text_field( $location['code'] );
			$known = self::get_known_location_code( $code, $location['type'] );
			if ( null === $known ) {
				$invalid[] = sprintf( '%s (%s)', $code, $location['type'] );
				continue;
			}
			$prepared[] = array(
				'code' => $known,
				'type' => $location['type'],
			);
		}

		if ( ! empty( $invalid ) ) {
			return new \WP_Error(
				'woocommerce_ability_shipping_zone_location_invalid',
				/* translators: %s: location codes with their types, such as "UK (country), US:ZZ (state)". */
				sprintf( __( 'WooCommerce does not know these location codes, they do not fit their type, or a postcode is empty or longer than 200 characters: %s. Use ISO country codes such as GB, COUNTRY:STATE codes WooCommerce lists for the country, and continent codes such as EU.', 'woocommerce' ), implode( ', ', $invalid ) ),
				array( 'status' => 400 )
			);
		}

		return $prepared;
	}

	/**
	 * Get the code as WooCommerce lists it, matched without case, so a saved zone matches addresses.
	 * A postcode pattern passes as given when it is not empty and, with each … stored as three dots, fits the
	 * 200 characters WooCommerce stores. A state must be one WooCommerce lists for its country.
	 *
	 * @param string $code Location code.
	 * @param string $type Location type.
	 * @return string|null Null when WooCommerce does not know the code for the type.
	 */
	private static function get_known_location_code( string $code, string $type ): ?string {
		$countries = WC()->countries;
		if ( 'country' === $type ) {
			return $countries->country_exists( strtoupper( $code ) ) ? strtoupper( $code ) : null;
		}

		if ( 'continent' === $type ) {
			$known = array_keys( $countries->get_continents() );
		} elseif ( 'state' === $type ) {
			$parts   = explode( ':', $code, 2 );
			$country = strtoupper( $parts[0] );
			$states  = isset( $parts[1] ) ? $countries->get_states( $country ) : array();
			$known   = array_map( static fn( $state ): string => $country . ':' . $state, array_keys( is_array( $states ) ? $states : array() ) );
		} else {
			$stored = str_replace( "\u{2026}", '...', $code );
			return '' === $code || mb_strlen( $stored ) > 200 ? null : $code;
		}

		foreach ( $known as $candidate ) {
			if ( 0 === strcasecmp( (string) $candidate, $code ) ) {
				return (string) $candidate;
			}
		}

		return null;
	}

	/**
	 * Get a zone that the update and delete abilities may change. The zone for locations no other zone covers is refused, as the REST API refuses it.
	 *
	 * @param int    $zone_id Zone ID.
	 * @param string $message Why the zone cannot be changed, for the caller to pass on to the merchant.
	 * @return \WC_Shipping_Zone|\WP_Error
	 */
	private static function get_changeable_zone_or_error( int $zone_id, string $message ) {
		$zone = self::get_zone_or_error( $zone_id );
		if ( ! is_wp_error( $zone ) && 0 === $zone->get_id() ) {
			return new \WP_Error( 'woocommerce_ability_shipping_zone_rest_of_world', $message, array( 'status' => 403 ) );
		}

		return $zone;
	}

	/**
	 * Get the input schema of zone locations.
	 *
	 * @param string $description What the locations mean for the ability.
	 * @return array
	 */
	private static function get_locations_input_schema( string $description ): array {
		return array(
			'type'        => 'array',
			'description' => $description,
			'minItems'    => 1,
			'maxItems'    => 1000,
			'items'       => array(
				'type'                 => 'object',
				'properties'           => array(
					'code' => array(
						'type'        => 'string',
						'description' => __( 'ISO country code such as DE, COUNTRY:STATE such as US:CA, continent code such as EU, or a postcode, a range such as 10000...19999, or a wildcard such as 10*. Up to 200 characters.', 'woocommerce' ),
						'minLength'   => 1,
						'maxLength'   => 200,
					),
					'type' => array(
						'type' => 'string',
						'enum' => array( 'country', 'state', 'postcode', 'continent' ),
					),
				),
				'required'             => array( 'code', 'type' ),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * Get the error for a write while shipping is turned off, as the REST shipping endpoints refuse then too.
	 *
	 * @param string|null $message Message for a write whose purpose the default, which suggests turning shipping on, does not fit.
	 * @return \WP_Error|null
	 */
	private static function get_shipping_disabled_error( ?string $message = null ): ?\WP_Error {
		if ( wc_shipping_enabled() ) {
			return null;
		}

		return new \WP_Error(
			'woocommerce_ability_shipping_disabled',
			$message ?? __( 'Shipping is turned off, so checkout would offer no shipping method. Turn it on under WooCommerce > Settings > General > Shipping location(s) first.', 'woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Format a zone for ability output.
	 *
	 * @param \WC_Shipping_Zone          $zone    Zone.
	 * @param \WC_Shipping_Method[]|null $methods Methods of the zone, so the objects that were primed are formatted. Null reads them from the zone.
	 * @return array|\WP_Error A WP_Error when an extension field value does not match its schema.
	 */
	private static function format_zone_for_response( \WC_Shipping_Zone $zone, ?array $methods = null ) {
		$formatted_methods = array();
		foreach ( $methods ?? array_values( $zone->get_shipping_methods() ) as $method ) {
			$formatted = self::format_method( $method );
			if ( is_wp_error( $formatted ) ) {
				return $formatted;
			}
			$formatted_methods[] = $formatted;
		}

		return array(
			'id'        => $zone->get_id(),
			'name'      => $zone->get_zone_name(),
			'order'     => $zone->get_zone_order(),
			'locations' => array_map(
				static function ( $location ): array {
					return array(
						'code' => (string) $location->code,
						'type' => (string) $location->type,
					);
				},
				array_values( $zone->get_zone_locations() )
			),
			'methods'   => $formatted_methods,
		);
	}

	/**
	 * Format a shipping method of a zone. Only Core methods get settings, limited to the
	 * fields Core declares, since extensions can add fields to them through filters.
	 *
	 * @param \WC_Shipping_Method $method Method.
	 * @return array|\WP_Error A WP_Error when an extension field value does not match its schema.
	 */
	private static function format_method( \WC_Shipping_Method $method ) {
		$data = array(
			'instance_id' => (int) $method->get_instance_id(),
			'method_id'   => (string) $method->id,
			'title'       => (string) $method->get_title(),
			'enabled'     => 'yes' === $method->enabled,
			'order'       => (int) $method->method_order,
		);

		if ( self::is_core_method( $method ) ) {
			$class = get_class( $method );
			// A fresh instance, since a woocommerce_shipping_zone_shipping_methods callback can change the zone's one.
			$core = new $class( $method->get_instance_id() );
			$core->init_instance_settings();
			$settings = array();
			foreach ( array_keys( $core->instance_form_fields ) as $key ) {
				$value = $core->instance_settings[ $key ] ?? null;
				if ( 'title' !== $key && is_scalar( $value ) ) {
					$settings[ $key ] = (string) $value;
				}
			}
			$data['settings'] = (object) $settings;
		}

		return ExtensibleAbilitiesRuntime::add_fields_to_object( $data, 'shipping_method', $method );
	}

	/**
	 * Read the method back after a write, so the response shows what was stored.
	 *
	 * @param int $instance_id Method instance ID.
	 * @return array|\WP_Error
	 */
	private static function get_saved_method_response( int $instance_id ) {
		$method = \WC_Shipping_Zones::get_shipping_method( $instance_id );
		if ( ! $method instanceof \WC_Shipping_Method ) {
			return new \WP_Error( 'woocommerce_ability_shipping_method_not_found', __( 'The shipping method was saved but could not be read back.', 'woocommerce' ), array( 'status' => 500 ) );
		}

		$data = self::format_method( $method );

		return is_wp_error( $data ) ? $data : array( 'method' => $data );
	}

	/**
	 * Set the public properties of a method that share a name with an instance setting, such as `title`, from get_option(), as the method's own init() does.
	 * The method's ID, instance ID, enabled state and order come from its zone row, so a setting with one of those names does not change them.
	 * A typed property that refuses the raw stored value keeps the value the method's own init() gave it.
	 *
	 * @param \WC_Shipping_Method $method Method.
	 */
	private static function copy_settings_to_properties( \WC_Shipping_Method $method ): void {
		$row_properties = array_flip( array( 'id', 'instance_id', 'enabled', 'method_order' ) );
		foreach ( array_diff_key( array_intersect_key( get_object_vars( $method ), $method->get_instance_form_fields() ), $row_properties ) as $key => $value ) {
			try {
				$method->$key = $method->get_option( $key );
			} catch ( \TypeError $e ) {
				continue;
			}
		}
	}

	/**
	 * Check the settings against the method, and convert them to the values its settings form posts.
	 *
	 * @param \WC_Shipping_Method $method   Method.
	 * @param array               $settings Settings input.
	 * @return array|\WP_Error
	 */
	private static function prepare_method_settings( \WC_Shipping_Method $method, array $settings ) {
		$writable = self::$writable_method_settings[ $method->id ] ?? array();
		$unknown  = array_diff( array_keys( $settings ), $writable );
		if ( ! empty( $unknown ) ) {
			return new \WP_Error(
				'woocommerce_ability_shipping_method_setting_unknown',
				/* translators: 1: setting names, 2: shipping method ID, 3: setting names the method accepts. */
				sprintf( __( 'The %2$s method has no setting %1$s. It accepts: %3$s.', 'woocommerce' ), implode( ', ', $unknown ), $method->id, implode( ', ', $writable ) ),
				array( 'status' => 400 )
			);
		}

		// The price validator turns text without digits into an empty minimum, which every cart meets.
		if ( isset( $settings['min_amount'] ) ) {
			$min_amount = wc_format_decimal( $settings['min_amount'] );
			if ( ! is_numeric( $min_amount ) || (float) $min_amount < 0 ) {
				return new \WP_Error( 'woocommerce_ability_shipping_method_setting_invalid', __( 'The minimum order amount must be a number of 0 or more.', 'woocommerce' ), array( 'status' => 400 ) );
			}
		}

		// Free shipping ignores the minimum unless it is required, and an agent that sets one means it to apply.
		if ( 'free_shipping' === $method->id && isset( $settings['min_amount'] ) && ! isset( $settings['requires'] ) && '' === (string) $method->get_option( 'requires' ) ) {
			$settings['requires'] = 'min_amount';
		}

		// The checkbox validator reads any posted value as checked, and a missing one as unchecked.
		if ( array_key_exists( 'ignore_discounts', $settings ) ) {
			$settings['ignore_discounts'] = $settings['ignore_discounts'] ? 'yes' : null;
		}

		return $settings;
	}

	/**
	 * Get the zone, or an error when there is none with that ID.
	 *
	 * @param int $zone_id Zone ID. Zero is the zone for locations no other zone covers.
	 * @return \WC_Shipping_Zone|\WP_Error
	 */
	private static function get_zone_or_error( int $zone_id ) {
		$zone = \WC_Shipping_Zones::get_zone( $zone_id );
		if ( ! $zone instanceof \WC_Shipping_Zone || ( 0 !== $zone->get_id() && '' === $zone->get_zone_name() ) ) {
			return new \WP_Error(
				'woocommerce_ability_shipping_zone_not_found',
				/* translators: %d: shipping zone ID. */
				sprintf( __( 'There is no shipping zone with ID %d.', 'woocommerce' ), $zone_id ),
				array( 'status' => 404 )
			);
		}

		return $zone;
	}

	/**
	 * Get the error for settings sent for a method that is not a Core method.
	 *
	 * @param string $method_id Shipping method ID.
	 * @return \WP_Error
	 */
	private static function get_unsupported_settings_error( string $method_id ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_shipping_method_settings_unsupported',
			/* translators: %s: shipping method ID. */
			sprintf( __( 'The %s method takes no settings here. Only the flat rate, free shipping and local pickup methods take settings. Other methods take the enabled state, the order and extension fields.', 'woocommerce' ), $method_id ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get the error for a method that cannot be added to a zone.
	 *
	 * @param string   $method_id Shipping method ID.
	 * @param string[] $available IDs of the methods that can be added.
	 * @return \WP_Error
	 */
	private static function get_unsupported_method_error( string $method_id, array $available ): \WP_Error {
		return new \WP_Error(
			'woocommerce_ability_shipping_method_unsupported',
			/* translators: 1: shipping method ID, 2: shipping method IDs. */
			sprintf( __( 'There is no shipping method %1$s that can be added to a zone. The store has: %2$s.', 'woocommerce' ), $method_id, implode( ', ', $available ) ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Get the methods that can be added to a zone, keyed by method ID. A woocommerce_shipping_methods callback can add, remove or replace any of them.
	 *
	 * @return array<string, \WC_Shipping_Method>
	 */
	private static function get_zone_method_prototypes(): array {
		return array_filter(
			WC()->shipping()->get_shipping_methods(),
			static fn( $method ): bool => $method instanceof \WC_Shipping_Method && $method->supports( 'shipping-zones' )
		);
	}

	/**
	 * Get the input schema of the method writes.
	 *
	 * @return array
	 */
	private static function get_method_write_input_properties(): array {
		return array(
			'enabled'  => array(
				'type'        => 'boolean',
				'description' => __( 'Whether customers can choose the method at checkout.', 'woocommerce' ),
			),
			'order'    => array(
				'type'        => 'integer',
				'description' => __( 'Position of the method in its zone. Lower comes first.', 'woocommerce' ),
				'minimum'     => 0,
			),
			'settings' => array(
				'type'                 => 'object',
				'description'          => __( 'Settings to change. Flat rate and local pickup take title, tax_status and cost. Free shipping takes title, requires, min_amount and ignore_discounts.', 'woocommerce' ),
				'properties'           => array(
					'title'            => array(
						'type'        => 'string',
						'description' => __( 'Name customers see at checkout.', 'woocommerce' ),
					),
					'tax_status'       => array(
						'type' => 'string',
						'enum' => array( 'taxable', 'none' ),
					),
					'cost'             => array(
						'type'        => 'string',
						'description' => __( 'Cost before tax, such as "5" or a formula like "10 + [qty] * 2". [qty] is the number of items, [cost] the order cost, and [fee percent="10" min_fee="2"] a percentage fee.', 'woocommerce' ),
					),
					'requires'         => array(
						'type'        => 'string',
						'description' => __( 'What earns free shipping: nothing, a free shipping coupon, the minimum amount, either one, or both. Sending min_amount alone on a method with no requirement sets this to min_amount.', 'woocommerce' ),
						'enum'        => array( '', 'coupon', 'min_amount', 'either', 'both' ),
					),
					'min_amount'       => array(
						'type'        => 'string',
						'description' => __( 'Order amount that earns free shipping, as a decimal string without a currency symbol.', 'woocommerce' ),
					),
					'ignore_discounts' => array(
						'type'        => 'boolean',
						'description' => __( 'Whether the minimum applies to the order amount before coupon discounts.', 'woocommerce' ),
					),
				),
				'additionalProperties' => false,
			),
		);
	}

	/**
	 * Get the schema of a zone in a response.
	 *
	 * @return array
	 */
	private static function get_zone_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'name'      => array( 'type' => 'string' ),
				'order'     => array( 'type' => 'integer' ),
				'locations' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'code' => array(
								'type'        => 'string',
								'description' => __( 'Country code, COUNTRY:STATE, postcode pattern or continent code, by type.', 'woocommerce' ),
							),
							'type' => array(
								'type' => 'string',
								'enum' => array( 'country', 'state', 'postcode', 'continent' ),
							),
						),
						'additionalProperties' => false,
					),
				),
				'methods'   => array(
					'type'  => 'array',
					'items' => self::get_method_output_schema(),
				),
			),
			'additionalProperties' => false,
		);
	}

	/**
	 * Get the schema of a shipping method in a response.
	 *
	 * @return array
	 */
	private static function get_method_output_schema(): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'instance_id' => array( 'type' => 'integer' ),
				'method_id'   => array( 'type' => 'string' ),
				'title'       => array( 'type' => 'string' ),
				'enabled'     => array( 'type' => 'boolean' ),
				'order'       => array( 'type' => 'integer' ),
				'settings'    => array(
					'type'                 => 'object',
					'description'          => __( 'Settings such as cost or min_amount, as stored. Only for the flat rate, free shipping and local pickup methods.', 'woocommerce' ),
					'additionalProperties' => array( 'type' => 'string' ),
				),
			),
			'additionalProperties' => false,
		);

		return ExtensibleAbilitiesRuntime::add_fields_schema( $schema, 'shipping_method' );
	}
}
