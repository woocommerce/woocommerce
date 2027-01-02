<?php
/**
 * ProductInventoryController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Controls the multi_location_inventory feature: creates its tables when the feature is turned on,
 * keeps them up to date, and seeds the default POS location.
 *
 * The tables are not in WC_Install::get_schema(), because most stores do not need them. Uninstall
 * runs without this class loaded, so list every table in WC_Install::get_tables() as well.
 *
 * @internal
 */
class ProductInventoryController {

	public const TABLES_CREATED_OPTION = 'woocommerce_multi_location_inventory_db_tables_created';
	public const FEATURE_ID            = 'multi_location_inventory';

	/**
	 * Option row that exists while an install is running.
	 */
	private const LOCK_OPTION = 'woocommerce_multi_location_inventory_installing';

	/**
	 * Seconds after which another request can take over a lock that was never released.
	 */
	private const LOCK_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Locations controller.
	 *
	 * @var LocationsController
	 */
	private $locations_controller;

	/**
	 * POS location seeder.
	 *
	 * @var PosLocationSeeder
	 */
	private $pos_location_seeder;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param LocationsController $locations_controller Locations controller.
	 * @param PosLocationSeeder   $pos_location_seeder  POS location seeder.
	 */
	final public function init( LocationsController $locations_controller, PosLocationSeeder $pos_location_seeder ): void {
		$this->locations_controller = $locations_controller;
		$this->pos_location_seeder  = $pos_location_seeder;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'woocommerce_feature_enabled_changed', array( $this, 'on_feature_enabled_changed' ), 10, 2 );
		// Fires after every WooCommerce install and update.
		add_action( 'woocommerce_installed', array( $this, 'maybe_install' ) );
		add_action( 'admin_init', array( $this, 'maybe_finish_install' ) );
	}

	/**
	 * Whether the inventory feature is enabled.
	 */
	public function is_enabled(): bool {
		return FeaturesUtil::feature_is_enabled( self::FEATURE_ID );
	}

	/**
	 * Get every table the feature needs.
	 *
	 * @return string[]
	 */
	public function get_table_names(): array {
		return $this->locations_controller->get_table_names();
	}

	/**
	 * Whether every table the feature needs exists.
	 */
	public function tables_exist(): bool {
		global $wpdb;
		foreach ( $this->get_table_names() as $table_name ) {
			if ( $table_name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Create the feature's tables, or add columns and keys that are missing from them (dbDelta).
	 *
	 * @throws \Exception When a table does not exist afterwards. dbDelta() does not report a failed CREATE.
	 */
	public function create_tables(): void {
		$this->locations_controller->create_tables();

		if ( ! $this->tables_exist() ) {
			throw new \Exception( 'Could not create the multi-location inventory tables.' );
		}
	}

	/**
	 * Create or update the tables if the feature is enabled, then seed the default POS location the
	 * first time. On failure the option is not set, so a later call tries again. Does nothing while
	 * another request is installing, so that two requests cannot both create a location.
	 */
	public function maybe_install(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$lock = $this->acquire_lock();
		if ( null === $lock ) {
			return;
		}
		try {
			$is_installed = 'yes' === get_option( self::TABLES_CREATED_OPTION ) && $this->tables_exist();
			$this->create_tables();
			if ( $is_installed ) {
				return;
			}
			$this->pos_location_seeder->maybe_seed();
			update_option( self::TABLES_CREATED_OPTION, 'yes' );
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				'Multi-location install/seed failed: ' . $e->getMessage(),
				array( 'source' => 'multi-location-inventory' )
			);
		} finally {
			$this->release_lock( $lock );
		}
	}

	/**
	 * Lock the install with an option row, as WC_Install::create_lock() does. Only one request can
	 * insert the row, or take over an expired one.
	 *
	 * @return int|null The time stored in the lock, to pass to release_lock(), or null when another request holds it.
	 */
	private function acquire_lock(): ?int {
		global $wpdb;

		$now      = time();
		$acquired = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')",
				self::LOCK_OPTION,
				$now
			)
		);
		if ( ! $acquired ) {
			$acquired = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND option_value < %d",
					$now,
					self::LOCK_OPTION,
					$now - self::LOCK_TTL
				)
			);
		}
		return $acquired ? $now : null;
	}

	/**
	 * Release the lock, unless it expired and another request took it over.
	 *
	 * @param int $lock The value that acquire_lock() returned.
	 */
	private function release_lock( int $lock ): void {
		global $wpdb;
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK_OPTION,
				'option_value' => (string) $lock,
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * Install on the next admin page load if the feature is enabled but not installed, because an
	 * earlier attempt failed or the feature was turned on before this class could see the change.
	 * Skips Ajax requests, because shop visitors send them too.
	 */
	public function maybe_finish_install(): void {
		if ( wp_doing_ajax() || ! $this->is_enabled() || 'yes' === get_option( self::TABLES_CREATED_OPTION ) ) {
			return;
		}
		$this->maybe_install();
	}

	/**
	 * Install when the feature is turned on.
	 *
	 * @param string $feature_id Feature id.
	 * @param bool   $enabled    New enabled state.
	 */
	public function on_feature_enabled_changed( $feature_id, $enabled ): void {
		if ( $enabled && self::FEATURE_ID === $feature_id ) {
			$this->maybe_install();
		}
	}
}
