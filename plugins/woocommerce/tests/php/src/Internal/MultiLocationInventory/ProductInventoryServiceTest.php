<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use WC_Unit_Test_Case;

/**
 * Tests for the ProductInventoryService atomic ledger.
 */
class ProductInventoryServiceTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ProductInventoryService
	 */
	private $sut;

	/**
	 * Set up the test environment.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * Set up the test case.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = wc_get_container()->get( ProductInventoryService::class );
	}

	/**
	 * @testdox set_stock() then get_stock() returns the set quantity.
	 */
	public function test_set_and_get_stock(): void {
		$this->sut->set_stock( 10, 1, 25.0 );
		$this->assertEquals( 25.0, $this->sut->get_stock( 10, 1 ) );
	}

	/**
	 * @testdox get_stock() returns 0 for a product with no row.
	 */
	public function test_get_stock_unknown_is_zero(): void {
		$this->assertEquals( 0.0, $this->sut->get_stock( 999, 1 ) );
	}

	/**
	 * @testdox get_stock_for_products() returns stock at one location, and 0 for a product with no row.
	 */
	public function test_get_stock_for_products(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->sut->set_stock( 11, 1, -2.0 );
		$this->sut->set_stock( 12, 2, 9.0 );

		$this->assertSame(
			array(
				10 => 5.0,
				11 => -2.0,
				12 => 0.0,
			),
			$this->sut->get_stock_for_products( array( 10, 11, 12, 10 ), 1 )
		);
		$this->assertSame( array(), $this->sut->get_stock_for_products( array(), 1 ) );
	}

	/**
	 * @testdox get_inventory_for_products() returns quantity and low stock amount at one location, with defaults for a product with no row.
	 */
	public function test_get_inventory_for_products(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->sut->set_low_stock_amount( 10, 1, 2.0 );
		$this->sut->set_stock( 11, 1, -2.0 );
		$this->sut->set_stock( 12, 2, 9.0 );

		$this->assertSame(
			array(
				10 => array(
					'quantity'         => 5.0,
					'low_stock_amount' => 2.0,
				),
				11 => array(
					'quantity'         => -2.0,
					'low_stock_amount' => null,
				),
				12 => array(
					'quantity'         => 0.0,
					'low_stock_amount' => null,
				),
			),
			$this->sut->get_inventory_for_products( array( 10, 11, 12, 10 ), 1 )
		);
		$this->assertSame( array(), $this->sut->get_inventory_for_products( array(), 1 ) );
	}

	/**
	 * @testdox get_inventory_for_products() throws when the query fails, instead of returning 0 stock.
	 */
	public function test_get_inventory_for_products_throws_on_failure(): void {
		$break = fn( $query ) => false !== strpos( $query, $this->sut->get_table_name() ) ? 'SELECT * FROM table_that_does_not_exist' : $query;
		add_filter( 'query', $break );
		$this->expectException( \Exception::class );

		try {
			$this->sut->get_inventory_for_products( array( 10 ), 1 );
		} finally {
			remove_filter( 'query', $break );
		}
	}

	/**
	 * @testdox increase_stock() adds to the existing quantity.
	 */
	public function test_increase_stock_adds(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->assertEquals( 8.0, $this->sut->increase_stock( 10, 1, 3.0 ) );
	}

	/**
	 * @testdox increase_stock() inserts a row when the product has none at the location.
	 */
	public function test_increase_stock_inserts_new_row(): void {
		$this->assertEquals( 3.0, $this->sut->increase_stock( 10, 1, 3.0 ) );
		$this->assertEquals( 3.0, $this->sut->get_stock( 10, 1 ) );
	}

	/**
	 * @testdox set_stock() upserts — one row per product and location.
	 */
	public function test_set_stock_upsert_no_duplicate_rows(): void {
		global $wpdb;
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->sut->set_stock( 10, 1, 7.0 );

		$table = $this->sut->get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name.
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE product_id = 10 AND location_id = 1" );
		$this->assertEquals( 1, $count );
		$this->assertEquals( 7.0, $this->sut->get_stock( 10, 1 ) );
	}

	/**
	 * @testdox Stock is kept separately for each product id and each location.
	 */
	public function test_stock_is_separate_per_product_and_location(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->sut->set_stock( 55, 1, 8.0 );
		$this->sut->set_stock( 10, 2, 3.0 );
		$this->assertEquals( 5.0, $this->sut->get_stock( 10, 1 ) );
		$this->assertEquals( 8.0, $this->sut->get_stock( 55, 1 ) );
		$this->assertEquals( 3.0, $this->sut->get_stock( 10, 2 ) );
	}

	/**
	 * @testdox The low stock amount is null until set, round-trips, and can be cleared.
	 */
	public function test_low_stock_amount_round_trip(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->assertNull( $this->sut->get_low_stock_amount( 10, 1 ) );

		$this->sut->set_low_stock_amount( 10, 1, 2.0 );
		$this->assertEquals( 2.0, $this->sut->get_low_stock_amount( 10, 1 ) );
		$this->assertEquals( 5.0, $this->sut->get_stock( 10, 1 ), 'Setting the threshold must not change the stock.' );

		$this->sut->set_low_stock_amount( 10, 1, null );
		$this->assertNull( $this->sut->get_low_stock_amount( 10, 1 ) );
	}

	/**
	 * @testdox set_low_stock_amount() creates a row with no stock, and set_stock() keeps the threshold.
	 */
	public function test_low_stock_amount_without_stock_row(): void {
		$this->sut->set_low_stock_amount( 77, 1, 4.0 );
		$this->assertEquals( 0.0, $this->sut->get_stock( 77, 1 ) );

		$this->sut->set_stock( 77, 1, 9.0 );
		$this->assertEquals( 4.0, $this->sut->get_low_stock_amount( 77, 1 ) );
	}

	/**
	 * @testdox decrease_stock() reduces the quantity and returns the new value.
	 */
	public function test_decrease_stock_success(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->assertEquals( 2.0, $this->sut->decrease_stock( 10, 1, 3.0 ) );
	}

	/**
	 * @testdox decrease_stock() goes below zero when there is not enough stock.
	 */
	public function test_decrease_stock_goes_negative_when_insufficient(): void {
		$this->sut->set_stock( 10, 1, 2.0 );
		$this->assertEquals( -3.0, $this->sut->decrease_stock( 10, 1, 5.0 ) );
		$this->assertEquals( -3.0, $this->sut->get_stock( 10, 1 ) );
	}

	/**
	 * @testdox decrease_stock() inserts a negative row when the product has none at the location.
	 */
	public function test_decrease_stock_inserts_new_row(): void {
		$this->assertEquals( -2.0, $this->sut->decrease_stock( 10, 1, 2.0 ) );
		$this->assertEquals( -2.0, $this->sut->get_stock( 10, 1 ) );
	}

	/**
	 * @testdox decrease_stock() keeps the low stock amount of an existing row.
	 */
	public function test_decrease_stock_keeps_low_stock_amount(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->sut->set_low_stock_amount( 10, 1, 2.0 );
		$this->sut->decrease_stock( 10, 1, 1.0 );
		$this->assertEquals( 2.0, $this->sut->get_low_stock_amount( 10, 1 ) );
	}

	/**
	 * @testdox decrease_stock() ignores a zero or negative amount.
	 */
	public function test_decrease_stock_ignores_non_positive_amount(): void {
		$this->sut->set_stock( 10, 1, 5.0 );
		$this->assertEquals( 5.0, $this->sut->decrease_stock( 10, 1, 0.0 ) );
		$this->assertEquals( 5.0, $this->sut->decrease_stock( 10, 1, -2.0 ) );
	}
}
