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
 * Capabilities describe what a location can do, not what kind of place it is, because one place
 * often does several things: a shop can sell in person and also be a collection point for online
 * orders, and a stockroom can hold stock and also have a till. Add a constant here, and to ALL,
 * when a feature needs a new capability, such as order pickup or shipping from a warehouse.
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
	 * Every allowed capability. The maximum length of a value is 191 characters (the column width): the longest utf8mb4 string that older MySQL versions can index.
	 */
	public const ALL = array( self::POS );

	/**
	 * Whether a value is an allowed capability.
	 *
	 * @param string $capability Capability to check.
	 */
	public static function is_valid( string $capability ): bool {
		return in_array( $capability, self::ALL, true );
	}
}
