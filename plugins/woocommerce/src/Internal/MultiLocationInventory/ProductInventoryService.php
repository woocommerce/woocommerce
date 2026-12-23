<?php
/**
 * ProductInventoryService class file.
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\MultiLocationInventory;

defined( 'ABSPATH' ) || exit;

/**
 * Atomic stock ledger over wc_product_inventory. The only writer of that table.
 *
 * Every $product_id here is the id of the product or variation that manages the stock, which is
 * what WC_Product::get_stock_managed_by_id() returns. Core's wc_reserved_stock table uses the same id.
 *
 * @internal
 */
class ProductInventoryService {

	/**
	 * Get the wc_product_inventory table name.
	 */
	public function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'wc_product_inventory';
	}

	/**
	 * Get stock for a product at a location.
	 *
	 * @param int $product_id  Id of the product or variation that manages the stock.
	 * @param int $location_id Location id.
	 * @return float The stock quantity.
	 */
	public function get_stock( int $product_id, int $location_id ): float {
		global $wpdb;

		$table_name = $this->get_table_name();
		$quantity   = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT quantity FROM {$table_name} WHERE product_id = %d AND location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$product_id,
				$location_id
			)
		);

		return null === $quantity ? 0.0 : (float) wc_stock_amount( $quantity );
	}

	/**
	 * Set (overwrite) stock for a product at a location. Upserts.
	 *
	 * @param int   $product_id  Id of the product or variation that manages the stock.
	 * @param int   $location_id Location id.
	 * @param float $quantity    New quantity.
	 * @return float The set quantity.
	 * @throws \Exception When the upsert fails.
	 */
	public function set_stock( int $product_id, int $location_id, float $quantity ): float {
		$quantity = (float) wc_stock_amount( $quantity );
		$this->write( $product_id, $location_id, 'quantity', $quantity );
		return $quantity;
	}

	/**
	 * Increase stock for a product at a location. Upserts.
	 *
	 * @param int   $product_id  Id of the product or variation that manages the stock.
	 * @param int   $location_id Location id.
	 * @param float $quantity    Amount to add.
	 * @return float The new quantity.
	 * @throws \Exception When the upsert fails.
	 */
	public function increase_stock( int $product_id, int $location_id, float $quantity ): float {
		$quantity = (float) wc_stock_amount( $quantity );
		if ( $quantity > 0.0 ) {
			$this->write( $product_id, $location_id, 'quantity', $quantity, true );
		}
		return $this->get_stock( $product_id, $location_id );
	}

	/**
	 * Decrease stock for a product at a location. Upserts, and can go below zero.
	 *
	 * Like core's web stock, this always applies: a paid order must reduce stock even when
	 * the count is wrong. Callers check availability before the order is created, not here.
	 *
	 * @param int   $product_id  Id of the product or variation that manages the stock.
	 * @param int   $location_id Location id.
	 * @param float $quantity    Amount to remove.
	 * @return float The new quantity.
	 * @throws \Exception When the upsert fails.
	 */
	public function decrease_stock( int $product_id, int $location_id, float $quantity ): float {
		$quantity = (float) wc_stock_amount( $quantity );
		if ( $quantity > 0.0 ) {
			$this->write( $product_id, $location_id, 'quantity', -$quantity, true );
		}
		return $this->get_stock( $product_id, $location_id );
	}

	/**
	 * Get the low stock threshold for a product at a location.
	 *
	 * @param int $product_id  Id of the product or variation that manages the stock.
	 * @param int $location_id Location id.
	 * @return float|null The threshold, or null when none is set and the store default applies.
	 */
	public function get_low_stock_amount( int $product_id, int $location_id ): ?float {
		global $wpdb;

		$table_name = $this->get_table_name();
		$amount     = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT low_stock_amount FROM {$table_name} WHERE product_id = %d AND location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
				$product_id,
				$location_id
			)
		);

		return null === $amount ? null : (float) wc_stock_amount( $amount );
	}

	/**
	 * Set the low stock threshold for a product at a location. Upserts; a new row starts with no stock.
	 *
	 * @param int        $product_id  Id of the product or variation that manages the stock.
	 * @param int        $location_id Location id.
	 * @param float|null $amount      The threshold, or null to use the store default.
	 * @throws \Exception When the upsert fails.
	 */
	public function set_low_stock_amount( int $product_id, int $location_id, ?float $amount ): void {
		$this->write( $product_id, $location_id, 'low_stock_amount', null === $amount ? null : (float) wc_stock_amount( $amount ) );
	}

	/**
	 * Write one column for a product at a location, in a single atomic query. Inserts the row if there is none.
	 *
	 * @param int        $product_id  Id of the product or variation that manages the stock.
	 * @param int        $location_id Location id.
	 * @param string     $column      Column to write: quantity or low_stock_amount.
	 * @param float|null $value       Value to write.
	 * @param bool       $add         Whether to add the value to the stored one instead of replacing it.
	 * @throws \Exception When the query fails.
	 */
	private function write( int $product_id, int $location_id, string $column, ?float $value, bool $add = false ): void {
		global $wpdb;

		$table_name = $this->get_table_name();
		$value      = null === $value ? 'NULL' : $wpdb->prepare( '%f', $value );
		$new_value  = $add ? "{$column} + VALUES( {$column} )" : "VALUES( {$column} )";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table and column names; interpolated because %i is not supported by every $wpdb drop-in. $value is NULL or a prepared float.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, {$column} )
				VALUES ( %d, %d, {$value} )
				ON DUPLICATE KEY UPDATE {$column} = {$new_value}",
				$product_id,
				$location_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to save product inventory.', 'woocommerce' ) );
		}
	}
}
