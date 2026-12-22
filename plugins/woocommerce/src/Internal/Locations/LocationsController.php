<?php
/**
 * LocationsController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Locations;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the wc_locations table and the shared location domain wiring.
 *
 * @internal
 */
class LocationsController extends \Automattic\WooCommerce\Internal\AbstractFeatureTablesInstaller {

	public const TABLES_CREATED_OPTION    = 'woocommerce_locations_db_tables_created';
	public const CONSUMER_FILTER          = 'woocommerce_location_feature_consumers';
	public const DEFAULT_LOCATIONS_OPTION = 'woocommerce_default_locations';
	public const LOCATIONS_READY_ACTION   = 'woocommerce_locations_ready';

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
	 * Feature ids that consume the locations domain (OR of these = "locations enabled").
	 *
	 * @return string[]
	 */
	public function get_consumer_feature_ids(): array {
		/**
		 * Filters the feature ids that consume the locations domain. The locations
		 * feature is considered enabled when any one of these feature ids is enabled.
		 *
		 * @param string[] $feature_ids Feature ids.
		 *
		 * @since 11.5.0
		 */
		return (array) apply_filters( self::CONSUMER_FILTER, array() );
	}

	/**
	 * Whether any location-consumer feature is enabled.
	 */
	public function is_enabled(): bool {
		foreach ( $this->get_consumer_feature_ids() as $feature_id ) {
			if ( FeaturesUtil::feature_is_enabled( (string) $feature_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the id of the default location for a capability, or 0. Reads the
	 * woocommerce_default_locations option map. Returns 0 when the mapped location was
	 * deleted or no longer has the capability, so a stale entry is never used.
	 *
	 * @param string $capability A LocationCapability value.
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
	 * @throws \Exception                When the option is not saved. The installer then does not set its latch, so seeding runs again.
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

	/**
	 * The option name latching that the table has been created.
	 */
	protected function get_tables_created_option(): string {
		return self::TABLES_CREATED_OPTION;
	}

	/**
	 * Whether a feature-enabled-changed event for $feature_id should trigger install.
	 *
	 * @param string $feature_id Feature id.
	 */
	protected function handles_feature( string $feature_id ): bool {
		return in_array( $feature_id, $this->get_consumer_feature_ids(), true );
	}

	/**
	 * Announce that the locations table is ready so consumers can seed their defaults.
	 */
	protected function after_tables_created(): void {
		/**
		 * Fires once the wc_locations table exists, so location consumers can seed
		 * their default location(s).
		 *
		 * @since 11.5.0
		 */
		do_action( self::LOCATIONS_READY_ACTION );
	}

	/**
	 * Register subclass-specific hooks.
	 */
	protected function register_hooks(): void {
		add_filter( 'woocommerce_data_stores', array( $this, 'register_data_store' ) );
	}
}
