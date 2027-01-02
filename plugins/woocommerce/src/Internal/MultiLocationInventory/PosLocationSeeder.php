<?php
/**
 * PosLocationSeeder class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Internal\Locations\LocationsController;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the default POS location from store settings.
 *
 * @internal
 */
class PosLocationSeeder {

	/**
	 * Locations controller.
	 *
	 * @var LocationsController
	 */
	private $locations_controller;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param LocationsController $locations_controller Locations controller.
	 */
	final public function init( LocationsController $locations_controller ): void {
		$this->locations_controller = $locations_controller;
	}

	/**
	 * Seed the default pos location from store settings, if none exists yet. Idempotent.
	 *
	 * If there is a pos location but no default, for example because an earlier attempt failed
	 * partway, make that location the default instead of creating a second one.
	 *
	 * The address is a one-time snapshot, not a live mirror of store settings.
	 *
	 * @throws \Exception When the location or its default mapping cannot be saved.
	 */
	public function maybe_seed(): void {
		if ( $this->locations_controller->get_default_location_id( LocationCapability::POS ) > 0 ) {
			return;
		}

		$pos_location_ids = ( new LocationDataStore() )->get_location_ids_with_capability( LocationCapability::POS );
		if ( $pos_location_ids ) {
			$this->locations_controller->set_default_location( LocationCapability::POS, $pos_location_ids[0] );
			return;
		}

		$name = (string) get_option( 'woocommerce_pos_store_name', '' );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}

		$base = wc_get_base_location();

		$location = new Location();
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->set_name( $name );
		$location->set_address_1( (string) get_option( 'woocommerce_store_address', '' ) );
		$location->set_address_2( (string) get_option( 'woocommerce_store_address_2', '' ) );
		$location->set_city( (string) get_option( 'woocommerce_store_city', '' ) );
		$location->set_postcode( (string) get_option( 'woocommerce_store_postcode', '' ) );
		try {
			$location->set_country( (string) ( $base['country'] ?? '' ) );
		} catch ( \WC_Data_Exception $e ) {
			// Leave the country empty. Otherwise setup would fail again on each admin page load.
			wc_get_logger()->warning( $e->getMessage(), array( 'source' => 'multi-location-inventory' ) );
		}
		$location->set_state( (string) ( $base['state'] ?? '' ) );
		$location->save();

		$this->locations_controller->set_default_location( LocationCapability::POS, $location->get_id() );
	}
}
