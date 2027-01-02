<?php
/**
 * LocationsController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Locations;

use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Defines the location tables, registers the location data store, and keeps the default location for
 * each capability. The feature that uses locations decides when to create the tables.
 *
 * @internal
 */
class LocationsController {

	public const DEFAULT_LOCATIONS_OPTION = 'woocommerce_default_locations';

	/**
	 * Database utility.
	 *
	 * @var DatabaseUtil
	 */
	private $database_util;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param DatabaseUtil $database_util Database utility.
	 */
	final public function init( DatabaseUtil $database_util ): void {
		$this->database_util = $database_util;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_filter( 'woocommerce_data_stores', array( $this, 'register_data_store' ) );
	}

	/**
	 * Get the wc_locations table name.
	 */
	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_locations';
	}

	/**
	 * Get the wc_location_capabilities table name.
	 */
	public function get_capabilities_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_location_capabilities';
	}

	/**
	 * Get every table this controller owns.
	 *
	 * @return string[]
	 */
	public function get_table_names(): array {
		return array( $this->get_table_name(), $this->get_capabilities_table_name() );
	}

	/**
	 * Get the CREATE TABLE statements for wc_locations and wc_location_capabilities.
	 *
	 * The capabilities table holds one row per (location, capability) pair. The primary key
	 * prevents duplicates; the capability key serves "all locations that can do X".
	 */
	public function get_database_schema(): string {
		global $wpdb;

		$collate            = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';
		$table_name         = $this->get_table_name();
		$capabilities_table = $this->get_capabilities_table_name();

		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	name varchar(255) NOT NULL,
	address_1 varchar(255) NOT NULL DEFAULT '',
	address_2 varchar(255) NOT NULL DEFAULT '',
	city varchar(100) NOT NULL DEFAULT '',
	state varchar(100) NOT NULL DEFAULT '',
	postcode varchar(20) NOT NULL DEFAULT '',
	country char(2) NOT NULL DEFAULT '',
	date_created_gmt datetime NOT NULL,
	date_modified_gmt datetime NOT NULL,
	PRIMARY KEY  (id)
) $collate;
CREATE TABLE {$capabilities_table} (
	location_id bigint(20) unsigned NOT NULL,
	capability varchar(191) NOT NULL,
	PRIMARY KEY  (location_id,capability),
	KEY capability (capability,location_id)
) $collate;";
	}

	/**
	 * Create the location tables, or add columns and keys that are missing from them (dbDelta).
	 */
	public function create_tables(): void {
		$this->database_util->dbdelta( $this->get_database_schema() );
	}

	/**
	 * Register the location data store.
	 *
	 * @param array $data_stores Registered data stores.
	 * @return array
	 */
	public function register_data_store( $data_stores ) {
		if ( is_array( $data_stores ) ) {
			$data_stores['location'] = LocationDataStore::class;
		}
		return $data_stores;
	}

	/**
	 * Get the id of the default location for a capability, or 0. Reads the
	 * woocommerce_default_locations option map. Returns 0 when the mapped location was
	 * deleted or no longer has the capability, so a stale entry is never used.
	 *
	 * @param string $capability A LocationCapability value.
	 * @throws \Exception When the location cannot be looked up.
	 */
	public function get_default_location_id( string $capability ): int {
		$map = (array) get_option( self::DEFAULT_LOCATIONS_OPTION, array() );
		$id  = isset( $map[ $capability ] ) ? (int) $map[ $capability ] : 0;
		if ( $id > 0 && ( new LocationDataStore() )->location_has_capability( $id, $capability ) ) {
			return $id;
		}
		return 0;
	}

	/**
	 * Set the default location for a capability (one per capability, inherently). One location
	 * can be the default for several capabilities.
	 *
	 * @param string $capability  A LocationCapability value.
	 * @param int    $location_id Location id. The location must exist and have the capability.
	 * @throws \InvalidArgumentException When the location does not exist or lacks the capability.
	 * @throws \Exception                When the option is not saved. The installer then tries again later.
	 */
	public function set_default_location( string $capability, int $location_id ): void {
		if ( ! ( new LocationDataStore() )->location_has_capability( $location_id, $capability ) ) {
			throw new \InvalidArgumentException(
				sprintf( 'Location %d cannot be the default for "%s": it does not exist or lacks that capability.', (int) $location_id, esc_html( $capability ) )
			);
		}
		$map                = (array) get_option( self::DEFAULT_LOCATIONS_OPTION, array() );
		$map[ $capability ] = $location_id;
		update_option( self::DEFAULT_LOCATIONS_OPTION, $map );

		// update_option() returns false both on failure and when nothing changed, so read the value back.
		$saved = (array) get_option( self::DEFAULT_LOCATIONS_OPTION, array() );
		if ( (int) ( $saved[ $capability ] ?? 0 ) !== $location_id ) {
			throw new \Exception( 'Could not save the default location for capability ' . esc_html( $capability ) );
		}
	}
}
