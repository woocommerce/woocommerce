<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\MultiLocationInventory\PosBackorderSetting;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductModifiedDateUpdater;
use WC_Helper_Product;
use WC_Unit_Test_Case;

/**
 * Tests for ProductModifiedDateUpdater, and for the POS stock writes that call it.
 */
class ProductModifiedDateUpdaterTest extends WC_Unit_Test_Case {

	private const OLD_DATE = '2020-01-01 00:00:00';

	private const LOCATION_ID = 1;

	/**
	 * The System Under Test.
	 *
	 * @var ProductModifiedDateUpdater
	 */
	private $sut;

	/**
	 * Inventory service.
	 *
	 * @var ProductInventoryService
	 */
	private $inventory;

	/**
	 * Create the tables outside the per-test transaction.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		$this->sut       = wc_get_container()->get( ProductModifiedDateUpdater::class );
		$this->inventory = wc_get_container()->get( ProductInventoryService::class );
	}

	/**
	 * @testdox Each POS stock write that changes a row updates the modified date.
	 * @testWith ["set_stock"]
	 *           ["increase_stock"]
	 *           ["decrease_stock"]
	 *           ["set_low_stock_amount"]
	 *
	 * @param string $method ProductInventoryService method.
	 */
	public function test_stock_writes_update_modified_date( string $method ): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->set_old_date( $product->get_id() );

		$this->inventory->$method( $product->get_id(), self::LOCATION_ID, 3.0 );

		$this->assertNotSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $product->get_id() ), 'The date should change' );
		$this->assertNotSame( self::OLD_DATE, get_post_field( 'post_modified', $product->get_id() ), 'The local date should change' );
	}

	/**
	 * @testdox A write that leaves the stock row as it was does not update the modified date.
	 */
	public function test_unchanged_stock_keeps_modified_date(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->inventory->set_stock( $product->get_id(), self::LOCATION_ID, 5.0 );
		$this->set_old_date( $product->get_id() );

		$this->inventory->set_stock( $product->get_id(), self::LOCATION_ID, 5.0 );
		$this->inventory->increase_stock( $product->get_id(), self::LOCATION_ID, 0.0 );

		$this->assertSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $product->get_id() ) );
	}

	/**
	 * @testdox The stock row is written before the modified date.
	 */
	public function test_stock_is_written_before_date(): void {
		global $wpdb;
		$product = WC_Helper_Product::create_simple_product();
		$writes  = array();
		$capture = function ( $query ) use ( &$writes, $wpdb ) {
			if ( false !== strpos( $query, 'wc_product_inventory' ) && 0 === stripos( ltrim( $query ), 'INSERT' ) ) {
				$writes[] = 'stock';
			} elseif ( 0 === stripos( ltrim( $query ), "UPDATE {$wpdb->posts}" ) ) {
				$writes[] = 'date';
			}
			return $query;
		};
		add_filter( 'query', $capture );

		$this->inventory->set_stock( $product->get_id(), self::LOCATION_ID, 4.0 );

		remove_filter( 'query', $capture );
		$this->assertSame( array( 'stock', 'date' ), $writes );
	}

	/**
	 * @testdox A POS stock change does not change web stock or fire the product update and web stock hooks.
	 */
	public function test_web_stock_and_hooks_are_untouched(): void {
		$product = WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 20,
			)
		);
		$hooks   = array( 'woocommerce_update_product', 'woocommerce_product_set_stock', 'woocommerce_updated_product_stock', 'woocommerce_product_before_set_stock' );
		$before  = array_map( 'did_action', $hooks );

		$this->inventory->set_stock( $product->get_id(), self::LOCATION_ID, 7.0 );

		$this->assertSame( $before, array_map( 'did_action', $hooks ), 'No product or web stock hook should fire' );
		$this->assertSame( 20, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Web stock should not change' );
	}

	/**
	 * @testdox The post cache is cleared, so the next read shows the new date.
	 */
	public function test_post_cache_is_cleared(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->set_old_date( $product->get_id() );
		get_post( $product->get_id() );
		$cleaned = array();
		$capture = function ( $post_id ) use ( &$cleaned ) {
			$cleaned[] = (int) $post_id;
		};
		add_action( 'clean_post_cache', $capture );

		$this->inventory->set_stock( $product->get_id(), self::LOCATION_ID, 2.0 );

		remove_action( 'clean_post_cache', $capture );
		$this->assertContains( $product->get_id(), $cleaned );
		$this->assertNotSame( self::OLD_DATE, get_post( $product->get_id() )->post_modified_gmt );
		$this->assertNotSame( self::OLD_DATE, wc_get_product( $product->get_id() )->get_date_modified()->date( 'Y-m-d H:i:s' ) );
	}

	/**
	 * @testdox A change to a parent's stock updates the variations that use it, but not those with their own stock.
	 */
	public function test_variations_using_parent_stock_are_updated(): void {
		list( $parent, $uses_parent, $own_stock ) = $this->create_variable_product();
		$ids                                      = array( $parent->get_id(), $uses_parent->get_id(), $own_stock->get_id() );
		array_map( array( $this, 'set_old_date' ), $ids );

		$this->inventory->set_stock( $parent->get_id(), self::LOCATION_ID, 9.0 );

		$this->assertNotSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $parent->get_id() ), 'The parent should change' );
		$this->assertNotSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $uses_parent->get_id() ), 'The variation that uses the parent stock should change' );
		$this->assertSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $own_stock->get_id() ), 'The variation with its own stock should not change' );
	}

	/**
	 * @testdox The number of queries does not grow with the number of variations.
	 */
	public function test_query_count_does_not_grow_with_variations(): void {
		$this->assertSame( $this->count_update_queries( 1 ), $this->count_update_queries( 10 ) );
	}

	/**
	 * @testdox Saving the POS backorders setting with save_meta_data() updates the modified date.
	 */
	public function test_backorders_setting_updates_modified_date(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->set_old_date( $product->get_id() );

		$product = wc_get_product( $product->get_id() );
		wc_get_container()->get( PosBackorderSetting::class )->set_allowed( $product, false );
		$product->save_meta_data();

		$this->assertNotSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $product->get_id() ) );
	}

	/**
	 * @testdox Other meta, and the POS backorders setting with the feature off, do not update the modified date.
	 */
	public function test_other_meta_and_feature_off_keep_modified_date(): void {
		$product = WC_Helper_Product::create_simple_product();
		$this->set_old_date( $product->get_id() );

		update_post_meta( $product->get_id(), '_some_other_meta', 'value' );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );
		update_post_meta( $product->get_id(), PosBackorderSetting::META_KEY, 'no' );

		$this->assertSame( self::OLD_DATE, get_post_field( 'post_modified_gmt', $product->get_id() ) );
	}

	/**
	 * Create a variable product that manages stock, with one variation that uses its stock and one with its own.
	 *
	 * @param int $variations_using_parent Number of variations that use the parent's stock.
	 * @return \WC_Product[] The parent, the first variation that uses its stock, then the variation with its own stock.
	 */
	private function create_variable_product( int $variations_using_parent = 1 ): array {
		$parent = new \WC_Product_Variable();
		$parent->set_manage_stock( true );
		$parent->set_stock_quantity( 10 );
		$parent->save();

		$variations = array();
		for ( $i = 0; $i < $variations_using_parent; $i++ ) {
			$variations[] = WC_Helper_Product::create_product_variation_object( $parent->get_id(), "uses-parent-$i", 5, array() );
		}
		$own_stock = WC_Helper_Product::create_product_variation_object( $parent->get_id(), 'own-stock', 5, array() );
		$own_stock->set_manage_stock( true );
		$own_stock->set_stock_quantity( 3 );
		$own_stock->save();

		return array( $parent, $variations[0], $own_stock );
	}

	/**
	 * Count the queries that update the date of a parent with some variations that use its stock.
	 *
	 * @param int $variations Number of variations that use the parent's stock.
	 */
	private function count_update_queries( int $variations ): int {
		global $wpdb;
		list( $parent ) = $this->create_variable_product( $variations );
		wp_cache_flush();

		$before = $wpdb->num_queries;
		$this->sut->update( $parent->get_id() );
		return $wpdb->num_queries - $before;
	}

	/**
	 * Set a fixed modified date in the past.
	 *
	 * @param int $post_id Post id.
	 */
	private function set_old_date( int $post_id ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => self::OLD_DATE,
				'post_modified_gmt' => self::OLD_DATE,
			),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
	}
}
