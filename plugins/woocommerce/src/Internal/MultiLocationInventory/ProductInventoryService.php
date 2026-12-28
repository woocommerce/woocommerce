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
 * Every write that changes a row also updates the product's modified date, after the row, so that the
 * POS apps sync the change.
 *
 * @internal
 */
class ProductInventoryService {

	/**
	 * Modified date updater.
	 *
	 * @var ProductModifiedDateUpdater
	 */
	private $modified_date_updater;

	/**
	 * Dependency injection.
	 *
	 * @internal
	 *
	 * @param ProductModifiedDateUpdater $modified_date_updater Modified date updater.
	 */
	final public function init( ProductModifiedDateUpdater $modified_date_updater ): void {
		$this->modified_date_updater = $modified_date_updater;
	}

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
				"SELECT quantity FROM {$table_name} WHERE product_id = %d AND location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
				$product_id,
				$location_id
			)
		);

		return null === $quantity ? 0.0 : (float) wc_stock_amount( $quantity );
	}

	/**
	 * Get stock for many products at a location, with one query.
	 *
	 * @param int[] $product_ids Ids of the products or variations that manage the stock.
	 * @param int   $location_id Location id.
	 * @return array<int, float> Quantity keyed by product id. A product with no row has 0.
	 */
	public function get_stock_for_products( array $product_ids, int $location_id ): array {
		global $wpdb;

		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		if ( empty( $product_ids ) ) {
			return array();
		}

		$table_name   = $this->get_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and generated placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, quantity FROM {$table_name} WHERE location_id = %d AND product_id IN ( {$placeholders} )",
				array_merge( array( $location_id ), $product_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$stock = array_fill_keys( $product_ids, 0.0 );
		foreach ( (array) $rows as $row ) {
			$stock[ (int) $row->product_id ] = (float) wc_stock_amount( $row->quantity );
		}
		return $stock;
	}

	/**
	 * Get the stock row of many products at a location, with one query.
	 *
	 * @param int[] $product_ids Ids of the products or variations that manage the stock.
	 * @param int   $location_id Location id.
	 * @return array<int, array{quantity: float, low_stock_amount: float|null}> Keyed by product id. A product
	 *         with no row has a quantity of 0 and no low stock amount.
	 * @throws \Exception When the query fails, so that a failure is not read as 0 stock.
	 */
	public function get_inventory_for_products( array $product_ids, int $location_id ): array {
		global $wpdb;

		$product_ids = array_values( array_unique( array_filter( array_map( 'absint', $product_ids ) ) ) );
		if ( empty( $product_ids ) ) {
			return array();
		}

		$table_name   = $this->get_table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $product_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Trusted table name and generated placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT product_id, quantity, low_stock_amount FROM {$table_name} WHERE location_id = %d AND product_id IN ( {$placeholders} )",
				array_merge( array( $location_id ), $product_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		if ( '' !== $wpdb->last_error ) {
			throw new \Exception( esc_html( 'Failed to read product inventory: ' . $wpdb->last_error ) );
		}

		$inventory = array_fill_keys(
			$product_ids,
			array(
				'quantity'         => 0.0,
				'low_stock_amount' => null,
			)
		);
		foreach ( (array) $rows as $row ) {
			$inventory[ (int) $row->product_id ] = array(
				'quantity'         => (float) wc_stock_amount( $row->quantity ),
				'low_stock_amount' => null === $row->low_stock_amount ? null : (float) wc_stock_amount( $row->low_stock_amount ),
			);
		}
		return $inventory;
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
		global $wpdb;

		$quantity   = (float) wc_stock_amount( $quantity );
		$table_name = $this->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, quantity )
				VALUES ( %d, %d, %f )
				ON DUPLICATE KEY UPDATE quantity = VALUES( quantity )",
				$product_id,
				$location_id,
				$quantity
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to set product inventory.', 'woocommerce' ) );
		}
		$this->after_write( $product_id, $result );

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
			$this->change_stock( $product_id, $location_id, $quantity );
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
			$this->change_stock( $product_id, $location_id, -$quantity );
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
				"SELECT low_stock_amount FROM {$table_name} WHERE product_id = %d AND location_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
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
		global $wpdb;

		$table_name = $this->get_table_name();
		$value      = null === $amount ? 'NULL' : $wpdb->prepare( '%f', (float) wc_stock_amount( $amount ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name. $value is NULL or a prepared float.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, low_stock_amount )
				VALUES ( %d, %d, {$value} )
				ON DUPLICATE KEY UPDATE low_stock_amount = VALUES( low_stock_amount )",
				$product_id,
				$location_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to set the low stock amount.', 'woocommerce' ) );
		}
		$this->after_write( $product_id, $result );
	}

	/**
	 * Add an amount to the stock for a product at a location, in one atomic query. Inserts the row if there is none.
	 *
	 * @param int   $product_id  Id of the product or variation that manages the stock.
	 * @param int   $location_id Location id.
	 * @param float $change      Amount to add. A negative amount reduces the stock.
	 * @throws \Exception When the query fails.
	 */
	private function change_stock( int $product_id, int $location_id, float $change ): void {
		global $wpdb;

		$table_name = $this->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, quantity )
				VALUES ( %d, %d, %f )
				ON DUPLICATE KEY UPDATE quantity = quantity + VALUES( quantity )",
				$product_id,
				$location_id,
				$change
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to change product inventory.', 'woocommerce' ) );
		}
		$this->after_write( $product_id, $result );
	}

	/**
	 * Update the product's modified date after a write. An upsert that leaves the row as it was affects no rows,
	 * so it does not update the date.
	 *
	 * @param int $product_id    Id of the product or variation that manages the stock.
	 * @param int $affected_rows Rows affected by the write.
	 */
	private function after_write( int $product_id, int $affected_rows ): void {
		if ( $affected_rows > 0 ) {
			$this->modified_date_updater->update( $product_id );
		}
	}
}
