<?php
/**
 * ProductModifiedDateUpdater class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Caches\ProductVersionStringInvalidator;

defined( 'ABSPATH' ) || exit;

/**
 * Updates the modified date of a product when its POS stock or POS backorders setting changes.
 *
 * The POS apps sync products and variations by modified date, so a change that leaves the date alone is never
 * synced. This updates only the date and clears the caches. It does not save the product, so the product update
 * hooks and the web stock hooks do not fire.
 *
 * @internal
 */
class ProductModifiedDateUpdater {

	/**
	 * Inventory controller.
	 *
	 * @var ProductInventoryController
	 */
	private $inventory_controller;

	/**
	 * REST API cache invalidator.
	 *
	 * @var ProductVersionStringInvalidator
	 */
	private $version_string_invalidator;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param ProductInventoryController      $inventory_controller       Inventory controller.
	 * @param ProductVersionStringInvalidator $version_string_invalidator REST API cache invalidator.
	 */
	final public function init( ProductInventoryController $inventory_controller, ProductVersionStringInvalidator $version_string_invalidator ): void {
		$this->inventory_controller       = $inventory_controller;
		$this->version_string_invalidator = $version_string_invalidator;
	}

	/**
	 * Register hooks. Called once from the bootstrap.
	 */
	public function register(): void {
		add_action( 'added_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'handle_post_meta_change' ), 10, 3 );
	}

	/**
	 * Update the modified date when the POS backorders setting changes. Quick Edit and Bulk Edit save it with
	 * save_meta_data() after the product is saved, so the product save does not update the date for it.
	 *
	 * @internal
	 *
	 * @param mixed $meta_ids  Meta id or ids.
	 * @param mixed $object_id Post id.
	 * @param mixed $meta_key  Meta key.
	 */
	public function handle_post_meta_change( $meta_ids, $object_id, $meta_key ): void {
		if ( PosBackorderSetting::META_KEY !== $meta_key || ! $this->inventory_controller->is_enabled() ) {
			return;
		}
		$this->update( absint( $object_id ) );
	}

	/**
	 * Set the modified date of a product to now, and of the variations that use its stock. Their POS stock is
	 * the product's, so they changed too. A failure is logged, because the stock change was already saved.
	 *
	 * @param int $product_id Id of the product or variation that manages the stock.
	 */
	public function update( int $product_id ): void {
		global $wpdb;

		if ( $product_id <= 0 ) {
			return;
		}

		$ids          = array_merge( array( $product_id ), $this->get_variations_using_stock_of( $product_id ) );
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders.
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_modified = %s, post_modified_gmt = %s WHERE ID IN ( {$placeholders} )",
				array_merge( array( current_time( 'mysql' ), current_time( 'mysql', true ) ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $result ) {
			wc_get_logger()->error(
				sprintf( 'Could not update the modified date of product %d after its POS stock changed: %s', $product_id, $wpdb->last_error ),
				array( 'source' => 'multi-location-inventory' )
			);
			return;
		}

		// clean_post_cache() reads each post, so load them all with one query first.
		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			clean_post_cache( $id );
			$this->version_string_invalidator->invalidate( $id );
		}
	}

	/**
	 * Get the variations of a product that do not manage their own stock, so they use the product's stock.
	 *
	 * @param int $product_id Product id.
	 * @return int[]
	 */
	private function get_variations_using_stock_of( int $product_id ): array {
		global $wpdb;

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT posts.ID FROM {$wpdb->posts} AS posts
				LEFT JOIN {$wpdb->postmeta} AS manage_stock ON manage_stock.post_id = posts.ID AND manage_stock.meta_key = '_manage_stock'
				WHERE posts.post_parent = %d AND posts.post_type = 'product_variation'
				AND ( manage_stock.meta_value IS NULL OR manage_stock.meta_value <> 'yes' )",
				$product_id
			)
		);
		return array_map( 'intval', $ids );
	}
}
