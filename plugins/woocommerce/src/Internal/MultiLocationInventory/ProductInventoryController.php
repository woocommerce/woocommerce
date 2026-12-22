<?php
/**
 * ProductInventoryController class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\LocationDataStore;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the wc_product_inventory table; first consumer of the locations domain.
 *
 * @internal
 */
class ProductInventoryController extends \Automattic\WooCommerce\Internal\AbstractFeatureTablesInstaller {

	public const TABLES_CREATED_OPTION = 'woocommerce_multi_location_inventory_db_tables_created';
	public const FEATURE_ID            = 'multi_location_inventory';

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
	 * Register this feature as a location consumer.
	 *
	 * @param array $ids Consumer feature ids.
	 * @return array
	 */
	public function register_as_location_consumer( $ids ) {
		if ( is_array( $ids ) ) {
			$ids[] = self::FEATURE_ID;
		}
		return $ids;
	}

	/**
	 * Delete every stock row for a location that was deleted. Runs even when the feature is off,
	 * so a dormant ledger does not keep rows for a location that no longer exists.
	 *
	 * @param mixed $location_id Id of the deleted location.
	 * @throws \Exception When the delete query fails, so that the location is not deleted either.
	 */
	public function delete_stock_for_location( $location_id ): void {
		global $wpdb;

		$location_id = absint( $location_id );
		if ( 0 === $location_id || ! $this->tables_exist() ) {
			return;
		}

		if ( false === $wpdb->delete( $this->get_table_name(), array( 'location_id' => $location_id ), array( '%d' ) ) ) {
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
		return self::FEATURE_ID === $feature_id;
	}

	/**
	 * Register subclass-specific hooks.
	 */
	protected function register_hooks(): void {
		add_filter( 'woocommerce_location_feature_consumers', array( $this, 'register_as_location_consumer' ) );
		add_action( LocationDataStore::DELETED_ACTION, array( $this, 'delete_stock_for_location' ) );
		add_action( 'delete_post', array( $this, 'handle_delete_post' ), 10, 2 );
	}
}
