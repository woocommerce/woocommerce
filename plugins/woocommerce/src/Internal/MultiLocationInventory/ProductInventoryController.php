<?php
/**
 * ProductInventoryController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Controls the multi_location_inventory feature: creates its tables when the feature is turned on,
 * keeps them up to date, seeds the default POS location, and deletes stock rows that are no longer needed.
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
	 * @param LocationsController $locations_controller Locations controller.
	 * @param PosLocationSeeder   $pos_location_seeder  POS location seeder.
	 * @param DatabaseUtil        $database_util        Database utility.
	 */
	final public function init( LocationsController $locations_controller, PosLocationSeeder $pos_location_seeder, DatabaseUtil $database_util ): void {
		$this->locations_controller = $locations_controller;
		$this->pos_location_seeder  = $pos_location_seeder;
		$this->database_util        = $database_util;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'woocommerce_feature_enabled_changed', array( $this, 'on_feature_enabled_changed' ), 10, 2 );
		// Fires after every WooCommerce install and update.
		add_action( 'woocommerce_installed', array( $this, 'maybe_install' ) );
		add_action( 'admin_init', array( $this, 'maybe_finish_install' ) );
		add_action( 'woocommerce_delete_location', array( $this, 'delete_stock_for_location' ) );
		add_action( 'delete_post', array( $this, 'handle_delete_post' ), 10, 2 );
	}

	/**
	 * Get the wc_product_inventory table name.
	 */
	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_product_inventory';
	}

	/**
	 * Get the CREATE TABLE statement.
	 *
	 * The product_id column is the product or variation that manages the stock, as in wc_reserved_stock
	 * (see WC_Product::get_stock_managed_by_id()). A NULL low_stock_amount means the store default.
	 */
	public function get_database_schema(): string {
		global $wpdb;

		$collate    = $wpdb->has_cap( 'collation' ) ? $wpdb->get_charset_collate() : '';
		$table_name = $this->get_table_name();

		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	product_id bigint(20) unsigned NOT NULL,
	location_id bigint(20) unsigned NOT NULL,
	quantity decimal(19,6) NOT NULL DEFAULT 0,
	low_stock_amount decimal(19,6) NULL DEFAULT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY product_location (product_id, location_id),
	KEY location (location_id, product_id)
) $collate;";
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
		return array_merge( $this->locations_controller->get_table_names(), array( $this->get_table_name() ) );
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
		$this->database_util->dbdelta( $this->get_database_schema() );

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

	/**
	 * Delete the stock rows of a location that is being deleted. If the location still has stock, throw,
	 * which cancels the delete of the location too. Runs even when the feature is off, so that stock is
	 * not lost, and a dormant ledger does not keep rows for a location that no longer exists.
	 *
	 * @param mixed $location_id Id of the location.
	 * @throws \Exception When the location has stock that is not zero, or when a query fails.
	 */
	public function delete_stock_for_location( $location_id ): void {
		global $wpdb;

		$location_id = absint( $location_id );
		if ( 0 === $location_id || ! $this->tables_exist() ) {
			return;
		}

		$table = $this->get_table_name();
		// Lock the rows, so that another request cannot add stock between this check and the delete.
		$has_stock = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$table} WHERE location_id = %d AND quantity <> 0 LIMIT 1 FOR UPDATE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
				$location_id
			)
		);
		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( esc_html__( 'Failed to check the stock for this location.', 'woocommerce' ) );
		}
		if ( $has_stock ) {
			throw new \Exception( esc_html__( 'This location still has stock. Set its stock to zero before you delete it.', 'woocommerce' ) );
		}

		if ( false === $wpdb->delete( $table, array( 'location_id' => $location_id ), array( '%d' ) ) ) {
			throw new \Exception( esc_html__( 'Failed to delete the stock for this location.', 'woocommerce' ) );
		}
	}

	/**
	 * Handle the delete_post hook: delete the stock rows of a product or variation that is
	 * permanently deleted. Trashing does not fire this hook, so a restored product keeps its stock.
	 * Runs even when the feature is off, like delete_stock_for_location().
	 *
	 * @internal
	 *
	 * @param mixed $post_id Id of the post being deleted.
	 * @param mixed $post    The post being deleted.
	 */
	public function handle_delete_post( $post_id, $post = null ): void {
		global $wpdb;

		$post_type = $post instanceof \WP_Post ? $post->post_type : get_post_type( $post_id );
		$post_id   = absint( $post_id );
		if ( 0 === $post_id || ! in_array( $post_type, array( 'product', 'product_variation' ), true ) || ! $this->tables_exist() ) {
			return;
		}

		// The post is deleted whatever happens here, so log a failure instead of throwing.
		if ( false === $wpdb->delete( $this->get_table_name(), array( 'product_id' => $post_id ), array( '%d' ) ) ) {
			wc_get_logger()->error(
				sprintf( 'Could not delete the stock rows of deleted product %d.', $post_id ),
				array( 'source' => 'multi-location-inventory' )
			);
		}
	}
}
