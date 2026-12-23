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
		global $wpdb;

		$quantity   = (float) wc_stock_amount( $quantity );
		$table_name = $this->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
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
		global $wpdb;

		$quantity = (float) wc_stock_amount( $quantity );
		if ( $quantity <= 0.0 ) {
			return $this->get_stock( $product_id, $location_id );
		}

		$table_name = $this->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, quantity )
				VALUES ( %d, %d, %f )
				ON DUPLICATE KEY UPDATE quantity = quantity + VALUES( quantity )",
				$product_id,
				$location_id,
				$quantity
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to increase product inventory.', 'woocommerce' ) );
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
		global $wpdb;

		$quantity = (float) wc_stock_amount( $quantity );
		if ( $quantity <= 0.0 ) {
			return $this->get_stock( $product_id, $location_id );
		}

		$table_name = $this->get_table_name();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$result = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table_name} ( product_id, location_id, quantity )
				VALUES ( %d, %d, %f )
				ON DUPLICATE KEY UPDATE quantity = quantity - %f",
				$product_id,
				$location_id,
				-$quantity,
				$quantity
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( false === $result ) {
			throw new \Exception( esc_html__( 'Failed to decrease product inventory.', 'woocommerce' ) );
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
		global $wpdb;

		$table_name = $this->get_table_name();
		$value      = null === $amount ? 'NULL' : $wpdb->prepare( '%f', (float) wc_stock_amount( $amount ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in. $value is NULL or a prepared float.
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
	}
}
