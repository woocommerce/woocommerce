<?php
/**
 * AbstractFeatureTablesInstaller class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal;

use Automattic\WooCommerce\Internal\Utilities\DatabaseUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Base for controllers that own a feature-gated custom table created on-enable
 * (never via WC_Install::get_schema()). Uninstall runs without this class loaded, so list the
 * tables in WC_Install::get_tables() as well, or it is not dropped.
 *
 * @internal
 */
abstract class AbstractFeatureTablesInstaller {

	/**
	 * Database utility.
	 *
	 * @var DatabaseUtil
	 */
	protected $database_util;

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
	 * The main table name this installer owns.
	 */
	abstract public function get_table_name(): string;

	/**
	 * Every table this installer owns. Override when get_database_schema() creates more than one.
	 *
	 * @return string[]
	 */
	public function get_table_names(): array {
		return array( $this->get_table_name() );
	}

	/**
	 * The CREATE TABLE schema for the owned table.
	 */
	abstract public function get_database_schema(): string;

	/**
	 * Whether this installer's feature is enabled.
	 */
	abstract public function is_enabled(): bool;

	/**
	 * The option name latching that the table has been created.
	 */
	abstract protected function get_tables_created_option(): string;

	/**
	 * Whether a feature-enabled-changed event for $feature_id should trigger install.
	 *
	 * @param string $feature_id Feature id.
	 */
	abstract protected function handles_feature( string $feature_id ): bool;

	/**
	 * Whether every owned table exists.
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
	 * Create the owned table, or add columns and keys that are missing from it (dbDelta).
	 */
	public function create_tables(): void {
		$this->database_util->dbdelta( $this->get_database_schema() );
	}

	/**
	 * Create the table (and run any post-create step) if the feature is enabled. Idempotent.
	 * On failure the latch is left unset so a later call retries.
	 */
	public function maybe_install(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$tables_exist = $this->tables_exist();
		if ( 'yes' === get_option( $this->get_tables_created_option() ) && $tables_exist ) {
			return;
		}
		try {
			if ( ! $tables_exist ) {
				$this->create_tables();
				$this->check_tables_created();
			}
			$this->after_tables_created();
		} catch ( \Throwable $e ) {
			wc_get_logger()->error(
				'Multi-location install/seed failed: ' . $e->getMessage(),
				array( 'source' => 'multi-location-inventory' )
			);
			return;
		}
		update_option( $this->get_tables_created_option(), 'yes' );
	}

	/**
	 * Apply schema changes to existing tables, then install if needed. Runs on every WooCommerce
	 * update, as core does for its own tables, and when the feature is turned on, because updates
	 * skip the tables while it is off.
	 */
	public function update_tables(): void {
		if ( $this->is_enabled() && $this->tables_exist() ) {
			$this->create_tables();
		}
		$this->maybe_install();
	}

	/**
	 * Check that create_tables() made the table. dbDelta() does not report a failed CREATE.
	 *
	 * @throws \Exception When the table does not exist.
	 */
	private function check_tables_created(): void {
		if ( ! $this->tables_exist() ) {
			throw new \Exception( 'Could not create table ' . esc_html( $this->get_table_name() ) );
		}
	}

	/**
	 * React to a feature flag transition.
	 *
	 * @param string $feature_id Feature id.
	 * @param bool   $enabled    New enabled state.
	 */
	public function on_feature_enabled_changed( $feature_id, $enabled ): void {
		if ( $enabled && $this->handles_feature( (string) $feature_id ) ) {
			$this->update_tables();
		}
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'woocommerce_feature_enabled_changed', array( $this, 'on_feature_enabled_changed' ), 10, 2 );
		add_action( 'woocommerce_installed', array( $this, 'maybe_install' ) );
		add_action( 'woocommerce_updated', array( $this, 'update_tables' ) );
		$this->register_hooks();
	}

	/**
	 * Post-create step (e.g. seeding). Default no-op; subclasses may override.
	 */
	protected function after_tables_created(): void {}

	/**
	 * Register subclass-specific hooks (data-store filter, consumer filter, ...). Default no-op.
	 */
	protected function register_hooks(): void {}
}
