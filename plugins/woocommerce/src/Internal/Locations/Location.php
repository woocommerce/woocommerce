<?php
/**
 * Location class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Locations;

defined( 'ABSPATH' ) || exit;

/**
 * A single inventory location.
 *
 * @internal
 */
class Location extends \WC_Data {

	/**
	 * Object type.
	 *
	 * @var string
	 */
	protected $object_type = 'location';

	/**
	 * Cache group.
	 *
	 * @var string
	 */
	protected $cache_group = 'locations';

	/**
	 * Core data for this object.
	 *
	 * @var array
	 */
	protected $data = array(
		'name'          => '',
		'capabilities'  => array(),
		'address_1'     => '',
		'address_2'     => '',
		'city'          => '',
		'state'         => '',
		'postcode'      => '',
		'country'       => '',
		'date_created'  => null,
		'date_modified' => null,
	);

	/**
	 * Constructor.
	 *
	 * @param int|Location $data Location id or object.
	 */
	public function __construct( $data = 0 ) {
		parent::__construct( $data );

		if ( $data instanceof self ) {
			$this->set_id( $data->get_id() );
		} elseif ( is_numeric( $data ) && $data > 0 ) {
			$this->set_id( (int) $data );
		} else {
			$this->set_object_read( true );
		}

		$this->data_store = \WC_Data_Store::load( 'location' );
		if ( $this->get_id() > 0 ) {
			$this->data_store->read( $this );
		}
	}

	/**
	 * Merge changes into data and clear them. The capabilities list is replaced as a whole:
	 * WC_Data's array_replace_recursive() merges lists by index, so removing a capability
	 * would otherwise leave it in the in-memory data (the same fix as Note::apply_changes()).
	 */
	public function apply_changes(): void {
		$changes = $this->changes;
		parent::apply_changes();
		if ( array_key_exists( 'capabilities', $changes ) ) {
			$this->data['capabilities'] = $changes['capabilities'];
		}
	}

	/**
	 * Get name.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_name( string $context = 'view' ): string {
		return (string) $this->get_prop( 'name', $context );
	}

	/**
	 * Get capabilities: what this location can do, as LocationCapability values. Sorted, no duplicates.
	 *
	 * @param string $context View or edit context.
	 * @return string[]
	 */
	public function get_capabilities( string $context = 'view' ): array {
		return (array) $this->get_prop( 'capabilities', $context );
	}

	/**
	 * Whether this location has a capability.
	 *
	 * @param string $capability A LocationCapability value.
	 */
	public function has_capability( string $capability ): bool {
		return in_array( $capability, $this->get_capabilities( 'edit' ), true );
	}

	/**
	 * Get address line 1.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_address_1( string $context = 'view' ): string {
		return (string) $this->get_prop( 'address_1', $context );
	}

	/**
	 * Get address line 2.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_address_2( string $context = 'view' ): string {
		return (string) $this->get_prop( 'address_2', $context );
	}

	/**
	 * Get city.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_city( string $context = 'view' ): string {
		return (string) $this->get_prop( 'city', $context );
	}

	/**
	 * Get state.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_state( string $context = 'view' ): string {
		return (string) $this->get_prop( 'state', $context );
	}

	/**
	 * Get postcode.
	 *
	 * @param string $context View or edit context.
	 */
	public function get_postcode( string $context = 'view' ): string {
		return (string) $this->get_prop( 'postcode', $context );
	}

	/**
	 * Get country (ISO-2).
	 *
	 * @param string $context View or edit context.
	 */
	public function get_country( string $context = 'view' ): string {
		return (string) $this->get_prop( 'country', $context );
	}

	/**
	 * Get created date.
	 *
	 * @param string $context View or edit context.
	 * @return \WC_DateTime|null
	 */
	public function get_date_created( string $context = 'view' ) {
		return $this->get_prop( 'date_created', $context );
	}

	/**
	 * Get last-modified date.
	 *
	 * @param string $context View or edit context.
	 * @return \WC_DateTime|null
	 */
	public function get_date_modified( string $context = 'view' ) {
		return $this->get_prop( 'date_modified', $context );
	}

	/**
	 * Set name.
	 *
	 * @param string $name Name.
	 */
	public function set_name( string $name ): void {
		$this->set_prop( 'name', $name );
	}

	/**
	 * Set capabilities, replacing the current set. Each value must be a LocationCapability value.
	 * Duplicates are removed and the list is sorted, so equal sets compare equal.
	 *
	 * @param string[] $capabilities LocationCapability values.
	 * @throws \WC_Data_Exception When a value is not an allowed capability.
	 */
	public function set_capabilities( array $capabilities ): void {
		$normalized = array();
		foreach ( $capabilities as $capability ) {
			$capability = (string) $capability;
			if ( ! LocationCapability::is_valid( $capability ) ) {
				throw new \WC_Data_Exception(
					'woocommerce_location_invalid_capability',
					sprintf(
						/* translators: %s: the invalid location capability. */
						esc_html__( 'Invalid location capability: %s.', 'woocommerce' ),
						esc_html( $capability )
					)
				);
			}
			$normalized[ $capability ] = $capability;
		}
		sort( $normalized );
		$this->set_prop( 'capabilities', $normalized );
	}

	/**
	 * Add one capability. Does nothing if the location already has it.
	 *
	 * @param string $capability A LocationCapability value.
	 * @throws \WC_Data_Exception When the value is not an allowed capability.
	 */
	public function add_capability( string $capability ): void {
		$capabilities   = $this->get_capabilities( 'edit' );
		$capabilities[] = $capability;
		$this->set_capabilities( $capabilities );
	}

	/**
	 * Remove one capability. Does nothing if the location does not have it.
	 *
	 * @param string $capability A LocationCapability value.
	 */
	public function remove_capability( string $capability ): void {
		$this->set_capabilities( array_values( array_diff( $this->get_capabilities( 'edit' ), array( $capability ) ) ) );
	}

	/**
	 * Set address line 1.
	 *
	 * @param string $value Value.
	 */
	public function set_address_1( string $value ): void {
		$this->set_prop( 'address_1', $value );
	}

	/**
	 * Set address line 2.
	 *
	 * @param string $value Value.
	 */
	public function set_address_2( string $value ): void {
		$this->set_prop( 'address_2', $value );
	}

	/**
	 * Set city.
	 *
	 * @param string $value Value.
	 */
	public function set_city( string $value ): void {
		$this->set_prop( 'city', $value );
	}

	/**
	 * Set state.
	 *
	 * @param string $value Value.
	 */
	public function set_state( string $value ): void {
		$this->set_prop( 'state', $value );
	}

	/**
	 * Set postcode.
	 *
	 * @param string $value Value.
	 */
	public function set_postcode( string $value ): void {
		$this->set_prop( 'postcode', $value );
	}

	/**
	 * Set country. A new value must be empty or a two-letter code that WooCommerce knows, in any case.
	 * A stored value is not checked, so a location keeps its country if a plugin that added it is turned off.
	 *
	 * @param string $value Country code.
	 * @throws \WC_Data_Exception When the country is not valid.
	 */
	public function set_country( string $value ): void {
		$country = strtoupper( trim( $value ) );
		if ( '' !== $country && $this->get_object_read() ) {
			// WC()->countries is only set once WooCommerce has initialized.
			$countries = WC()->countries instanceof \WC_Countries ? WC()->countries : new \WC_Countries();
			if ( 2 !== strlen( $country ) || ! $countries->country_exists( $country ) ) {
				throw new \WC_Data_Exception(
					'woocommerce_location_invalid_country',
					sprintf(
						/* translators: %s: the invalid country code. */
						esc_html__( 'Invalid location country: %s.', 'woocommerce' ),
						esc_html( $country )
					)
				);
			}
		}
		$this->set_prop( 'country', $country );
	}

	/**
	 * Set created date.
	 *
	 * @param string|integer|null $date UTC timestamp or date string; site timezone assumed if none given.
	 */
	public function set_date_created( $date ): void {
		$this->set_date( 'date_created', $date );
	}

	/**
	 * Set last-modified date.
	 *
	 * @param string|integer|null $date UTC timestamp or date string; site timezone assumed if none given.
	 */
	public function set_date_modified( $date ): void {
		$this->set_date( 'date_modified', $date );
	}

	/**
	 * Set a date prop, storing null for an empty value.
	 *
	 * @param string              $prop Prop name.
	 * @param string|integer|null $date UTC timestamp or date string.
	 */
	private function set_date( string $prop, $date ): void {
		if ( null === $date || '' === $date ) {
			$this->set_prop( $prop, null );
			return;
		}
		$this->set_date_prop( $prop, $date );
	}
}
