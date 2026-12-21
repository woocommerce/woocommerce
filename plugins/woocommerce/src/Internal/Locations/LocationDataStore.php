<?php
/**
 * LocationDataStore class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Locations;

use Automattic\WooCommerce\Internal\Utilities\DatabaseTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for Location against the wc_locations table.
 *
 * @internal
 */
class LocationDataStore extends \WC_Data_Store_WP implements \WC_Object_Data_Store_Interface {

	/**
	 * Action fired after a location row is deleted. Matches core's woocommerce_delete_{object} actions.
	 */
	public const DELETED_ACTION = 'woocommerce_delete_location';

	/**
	 * Props stored as string columns of the same name.
	 */
	private const STRING_COLUMNS = array( 'name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * Get the table name.
	 */
	private function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_locations';
	}

	/**
	 * Get the capabilities table name.
	 */
	private function get_capabilities_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_location_capabilities';
	}

	/**
	 * Create a location row.
	 *
	 * @param Location $location Location object.
	 * @throws \Exception When the insert fails.
	 */
	public function create( &$location ): void {
		global $wpdb;

		if ( ! $location->get_date_created( 'edit' ) ) {
			$location->set_date_created( time() );
		}
		$location->set_date_modified( time() );

		$inserted = $wpdb->insert(
			$this->get_table_name(),
			array(
				'name'              => $location->get_name( 'edit' ),
				'address_1'         => $location->get_address_1( 'edit' ),
				'address_2'         => $location->get_address_2( 'edit' ),
				'city'              => $location->get_city( 'edit' ),
				'state'             => $location->get_state( 'edit' ),
				'postcode'          => $location->get_postcode( 'edit' ),
				'country'           => $location->get_country( 'edit' ),
				'date_created_gmt'  => $this->to_gmt_string( $location->get_date_created( 'edit' ) ),
				'date_modified_gmt' => $this->to_gmt_string( $location->get_date_modified( 'edit' ) ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			throw new \Exception( esc_html__( 'Failed to create location.', 'woocommerce' ) );
		}

		$location->set_id( (int) $wpdb->insert_id );
		$this->write_capabilities( $location->get_id(), $location->get_capabilities( 'edit' ) );
		$location->apply_changes();
		$location->set_object_read( true );
	}

	/**
	 * Read a location row by id.
	 *
	 * @param Location $location Location object.
	 * @throws \Exception When the row is missing.
	 */
	public function read( &$location ): void {
		global $wpdb;

		$table = $this->get_table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$location->get_id()
			),
			ARRAY_A
		);

		if ( ! $row ) {
			$location->set_id( 0 );
			throw new \Exception( esc_html__( 'Invalid location.', 'woocommerce' ) );
		}

		$location->set_props(
			array(
				'name'          => $row['name'],
				'capabilities'  => $this->read_capabilities( (int) $location->get_id() ),
				'address_1'     => $row['address_1'],
				'address_2'     => $row['address_2'],
				'city'          => $row['city'],
				'state'         => $row['state'],
				'postcode'      => $row['postcode'],
				'country'       => $row['country'],
				'date_created'  => $this->to_utc_timestamp( $row['date_created_gmt'] ),
				'date_modified' => $this->to_utc_timestamp( $row['date_modified_gmt'] ),
			)
		);
		$location->set_object_read( true );
	}

	/**
	 * Update a location row. Writes only the columns this object changed, so a save does not
	 * overwrite values that another request saved after this object was read.
	 *
	 * @param Location $location Location object.
	 * @throws \Exception When the creation date was cleared, or when the update fails.
	 */
	public function update( &$location ): void {
		global $wpdb;

		$changes = $location->get_changes();
		if ( array_key_exists( 'date_created', $changes ) && ! $location->get_date_created( 'edit' ) ) {
			throw new \Exception( esc_html__( 'A location must have a creation date.', 'woocommerce' ) );
		}

		$location->set_date_modified( time() );
		$changes = $location->get_changes();

		$data = array();
		foreach ( self::STRING_COLUMNS as $prop ) {
			if ( array_key_exists( $prop, $changes ) ) {
				$data[ $prop ] = $location->{"get_{$prop}"}( 'edit' );
			}
		}
		if ( array_key_exists( 'date_created', $changes ) ) {
			$data['date_created_gmt'] = $this->to_gmt_string( $location->get_date_created( 'edit' ) );
		}
		$data['date_modified_gmt'] = $this->to_gmt_string( $location->get_date_modified( 'edit' ) );

		$updated = $wpdb->update(
			$this->get_table_name(),
			$data,
			array( 'id' => $location->get_id() ),
			array_fill( 0, count( $data ), '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			throw new \Exception( esc_html__( 'Failed to update location.', 'woocommerce' ) );
		}

		if ( array_key_exists( 'capabilities', $changes ) ) {
			$this->write_capabilities( $location->get_id(), $location->get_capabilities( 'edit' ) );
		}

		$location->apply_changes();
	}

	/**
	 * Delete a location row. Locations have no trash, so this always deletes permanently and
	 * force_delete has no effect. Consumers that store data per location (such as the stock
	 * ledger) remove it on the woocommerce_delete_location action, in the same transaction.
	 *
	 * @param Location $location Location object.
	 * @param array    $args     Unused; present for interface compatibility.
	 * @return bool True when a row was deleted, false when no row has this id.
	 * @throws \Exception When a delete fails, and nothing is deleted. WC_Data::delete() ignores the return value, so
	 *                    only an exception stops it from clearing the id of a location that still exists.
	 */
	public function delete( &$location, $args = array() ): bool {
		global $wpdb;

		$id = (int) $location->get_id();
		if ( $id <= 0 ) {
			return false;
		}

		$result = DatabaseTransaction::run(
			function () use ( $wpdb, $id ): bool {
				$deleted = $wpdb->delete( $this->get_table_name(), array( 'id' => $id ), array( '%d' ) );
				if ( false === $deleted ) {
					throw new \Exception( esc_html__( 'Failed to delete location.', 'woocommerce' ) );
				}
				if ( 0 === $deleted ) {
					return false;
				}
				if ( false === $wpdb->delete( $this->get_capabilities_table_name(), array( 'location_id' => $id ), array( '%d' ) ) ) {
					throw new \Exception( esc_html__( 'Failed to delete location.', 'woocommerce' ) );
				}

				/**
				 * Fires after a location is deleted, before the database transaction is committed. An
				 * exception thrown here cancels the delete.
				 *
				 * @param int $id Id of the deleted location.
				 *
				 * @since 11.5.0
				 */
				do_action( self::DELETED_ACTION, $id );

				return true;
			}
		);
		if ( is_wp_error( $result ) ) {
			throw new \Exception( esc_html( $result->get_error_message() ) );
		}

		return $result;
	}

	/**
	 * Whether a location with this id exists.
	 *
	 * @param int $id Location id.
	 */
	public function location_exists( int $id ): bool {
		global $wpdb;
		$table = $this->get_table_name();
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE id = %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$id
			)
		);
	}

	/**
	 * Get the ids of all locations.
	 *
	 * @return int[]
	 */
	public function get_location_ids(): array {
		global $wpdb;
		$table = $this->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$ids = $wpdb->get_col( "SELECT id FROM {$table} ORDER BY id ASC" );
		return array_map( 'intval', $ids );
	}

	/**
	 * Get the ids of all locations that have a capability.
	 *
	 * @param string $capability A LocationCapability value.
	 * @return int[]
	 */
	public function get_location_ids_with_capability( string $capability ): array {
		global $wpdb;
		$locations    = $this->get_table_name();
		$capabilities = $this->get_capabilities_table_name();
		$ids          = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT l.id FROM {$locations} l INNER JOIN {$capabilities} c ON c.location_id = l.id WHERE c.capability = %s ORDER BY l.id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table names; interpolated because %i is not supported by every $wpdb drop-in.
				$capability
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Whether a location exists and has a capability.
	 *
	 * @param int    $id         Location id.
	 * @param string $capability A LocationCapability value.
	 */
	public function location_has_capability( int $id, string $capability ): bool {
		global $wpdb;
		$locations    = $this->get_table_name();
		$capabilities = $this->get_capabilities_table_name();
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$locations} l INNER JOIN {$capabilities} c ON c.location_id = l.id WHERE l.id = %d AND c.capability = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table names; interpolated because %i is not supported by every $wpdb drop-in.
				$id,
				$capability
			)
		);
	}

	/**
	 * Read a location's capabilities. Values that are no longer allowed are skipped, so a
	 * capability removed from code does not make the location unreadable.
	 *
	 * @param int $id Location id.
	 * @return string[]
	 */
	private function read_capabilities( int $id ): array {
		global $wpdb;
		$table  = $this->get_capabilities_table_name();
		$values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT capability FROM {$table} WHERE location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$id
			)
		);
		return array_values( array_filter( $values, array( LocationCapability::class, 'is_valid' ) ) );
	}

	/**
	 * Make the stored capabilities of a location equal $capabilities. Only the rows that differ
	 * change, so a reader never sees the location with no capabilities part-way through.
	 *
	 * @param int      $id           Location id.
	 * @param string[] $capabilities LocationCapability values.
	 * @throws \Exception When a write fails.
	 */
	private function write_capabilities( int $id, array $capabilities ): void {
		global $wpdb;
		$table  = $this->get_capabilities_table_name();
		$stored = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT capability FROM {$table} WHERE location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$id
			)
		);

		foreach ( array_diff( $capabilities, $stored ) as $capability ) {
			$result = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$table} ( location_id, capability ) VALUES ( %d, %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
					$id,
					$capability
				)
			);
			if ( false === $result ) {
				throw new \Exception( esc_html__( 'Failed to save location capabilities.', 'woocommerce' ) );
			}
		}

		foreach ( array_diff( $stored, $capabilities ) as $capability ) {
			$wpdb->delete(
				$table,
				array(
					'location_id' => $id,
					'capability'  => $capability,
				),
				array( '%d', '%s' )
			);
		}
	}

	/**
	 * Convert a stored GMT datetime string to a UTC timestamp.
	 *
	 * @param string|null $value GMT 'Y-m-d H:i:s' string.
	 */
	private function to_utc_timestamp( $value ): ?int {
		if ( empty( $value ) ) {
			return null;
		}
		$timestamp = wc_string_to_timestamp( (string) $value );
		return $timestamp ? $timestamp : null;
	}

	/**
	 * Format a date prop as a GMT datetime string for storage.
	 *
	 * @param \WC_DateTime|null $date Date prop value.
	 */
	private function to_gmt_string( $date ): ?string {
		return $date instanceof \WC_DateTime ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : null;
	}

	/*
	 * Locations have no meta table. These no-ops override WC_Data_Store_WP so Location meta can
	 * never route to the shared postmeta table. Add a wc_location_meta table here if meta is needed.
	 */

	/**
	 * Returns an array of meta for an object.
	 *
	 * @param Location $location Location object.
	 * @return array
	 */
	public function read_meta( &$location ): array {
		return array();
	}

	/**
	 * Add new piece of meta.
	 *
	 * @param Location  $location Location object.
	 * @param \stdClass $meta (containing ->key and ->value).
	 * @return int|false Locations do not support meta; always false.
	 */
	public function add_meta( &$location, $meta ) {
		return false;
	}

	/**
	 * Update meta.
	 *
	 * @param Location  $location Location object.
	 * @param \stdClass $meta (containing ->id, ->key and ->value).
	 */
	public function update_meta( &$location, $meta ): void {
	}

	/**
	 * Deletes meta based on meta ID.
	 *
	 * @param Location  $location Location object.
	 * @param \stdClass $meta (containing at least ->id).
	 * @return array Locations do not support meta; always empty.
	 */
	public function delete_meta( &$location, $meta ): array {
		return array();
	}
}
