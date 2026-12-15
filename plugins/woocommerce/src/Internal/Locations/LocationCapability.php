<?php
/**
 * LocationCapability class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Locations;

defined( 'ABSPATH' ) || exit;

/**
 * The things a location can do. A location has zero or more capabilities.
 *
 * Capabilities are stored as one row per (location, capability) pair in the
 * wc_location_capabilities table, so "find every location that can do X" is an
 * indexed lookup and adding a new capability needs no schema change.
 *
 * @internal
 */
final class LocationCapability {

	/**
	 * Staff sell to customers in person here, with WooCommerce Point of Sale.
	 */
	public const POS = 'pos';

	/**
	 * Customers collect online orders here.
	 */
	public const PICKUP = 'pickup';

	/**
	 * Stock is stored here and online orders are shipped from here.
	 */
	public const WAREHOUSE = 'warehouse';

	/**
	 * Every allowed capability. The maximum length of a value is 32 characters (the column width).
	 */
	public const ALL = array( self::POS, self::PICKUP, self::WAREHOUSE );

	/**
	 * Whether a value is an allowed capability.
	 *
	 * @param string $capability Capability to check.
	 */
	public static function is_valid( string $capability ): bool {
		return in_array( $capability, self::ALL, true );
	}
}
