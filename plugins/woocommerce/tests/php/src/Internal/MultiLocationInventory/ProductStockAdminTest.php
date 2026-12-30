<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\MultiLocationInventory;

use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosBackorderSetting;
use Automattic\WooCommerce\Internal\MultiLocationInventory\PosLocationSeeder;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryService;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductStockAdmin;
use WC_Admin_Meta_Boxes;
use WC_Helper_Product;
use WC_Product;
use WC_Unit_Test_Case;

/**
 * Tests for ProductStockAdmin.
 */
class ProductStockAdminTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var ProductStockAdmin
	 */
	private $sut;

	/**
	 * Inventory service.
	 *
	 * @var ProductInventoryService
	 */
	private $inventory;

	/**
	 * The default POS location id.
	 *
	 * @var int
	 */
	private $location_id;

	/**
	 * Request superglobals to restore.
	 *
	 * @var array
	 */
	private $original_request;

	/**
	 * Create the tables outside the per-test transaction.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		wc_get_container()->get( LocationsController::class )->register();
		wc_get_container()->get( ProductInventoryController::class )->create_tables();
		include_once WC_ABSPATH . 'includes/admin/class-wc-admin-meta-boxes.php';
		include_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		// phpcs:ignore WordPress.Security.NonceVerification -- Test fixture.
		$this->original_request = array( $_POST, $_REQUEST );

		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		wc_get_container()->get( PosLocationSeeder::class )->maybe_seed();

		// The SUT remembers the POS location id, which is different in each test.
		$this->reset_container_resolutions();
		$this->sut         = wc_get_container()->get( ProductStockAdmin::class );
		$this->inventory   = wc_get_container()->get( ProductInventoryService::class );
		$this->location_id = wc_get_container()->get( LocationsController::class )->get_default_location_id( LocationCapability::POS );

		WC_Admin_Meta_Boxes::$meta_box_errors = array();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		try {
			list( $_POST, $_REQUEST )             = $this->original_request;
			WC_Admin_Meta_Boxes::$meta_box_errors = array();
			$this->reset_container_resolutions();
		} finally {
			parent::tearDown();
		}
	}

	/**
	 * @testdox The stock table is used only when the feature and stock management are on.
	 * @testWith ["yes", "yes", true]
	 *           ["no", "yes", false]
	 *           ["yes", "no", false]
	 *
	 * @param string $feature      Feature option.
	 * @param string $manage_stock Stock management option.
	 * @param bool   $expected     Expected result.
	 */
	public function test_is_active( string $feature, string $manage_stock, bool $expected ): void {
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', $feature );
		update_option( 'woocommerce_manage_stock', $manage_stock );

		$this->assertSame( $expected, $this->sut->is_active() );
	}

	/**
	 * @testdox The product screen shows the standard stock fields when the POS location cannot be looked up.
	 */
	public function test_failed_location_lookup_shows_standard_fields(): void {
		global $wpdb;
		$product = $this->create_product();
		$break   = function ( $query ) use ( $wpdb ) {
			return false === strpos( $query, "{$wpdb->prefix}wc_location_capabilities" ) ? $query : 'SELECT * FROM wc_table_that_does_not_exist';
		};

		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			$html = $this->render_inventory_tab( $product );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertStringNotContainsString( 'wc-stock-table', $html );
		$this->assertStringContainsString( 'name="_stock"', $html );
	}

	/**
	 * @testdox The Inventory tab shows the table when the feature is on, and the standard fields when it is off.
	 */
	public function test_inventory_tab_layout_follows_feature(): void {
		$product = $this->create_product();
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 7 );

		$on = $this->render_inventory_tab( $product );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );
		$off = $this->render_inventory_tab( $product );

		$this->assertStringContainsString( 'wc-stock-table', $on );
		$this->assertMatchesRegularExpression( '/name="_pos_stock" value="7"/', $on );
		$this->assertStringNotContainsString( 'wc-stock-table', $off );
		$this->assertStringNotContainsString( '_pos_', $off );
		foreach ( array( '_stock', '_original_stock', '_backorders', '_low_stock_amount' ) as $name ) {
			$this->assertSame( 1, preg_match_all( '/<(?:input|select)[^>]* name="' . $name . '"/', $on ), "$name should be in the table once" );
			$this->assertStringContainsString( 'name="' . $name . '"', $off );
		}
	}

	/**
	 * @testdox The Inventory tab saves POS stock and backorders without changing web stock.
	 */
	public function test_saves_product(): void {
		$product = $this->create_product();
		$_POST   = array(
			'_pos_stock'          => '12',
			'_original_pos_stock' => '0',
		);

		$this->sut->handle_woocommerce_admin_process_product_object( $product );
		$product->save();

		$this->assertSame( 12.0, $this->pos_stock( $product ) );
		$this->assertFalse( $this->pos_backorders_allowed( $product ) );
		$this->assertEquals( 20, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 'no', wc_get_product( $product->get_id() )->get_backorders() );
	}

	/**
	 * @testdox An edit is refused with an error when the POS stock changed after the screen was opened.
	 */
	public function test_refuses_stale_edit(): void {
		$product = $this->create_product();
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 4 );
		$_POST = array(
			'_pos_stock'          => '12',
			'_original_pos_stock' => '5',
		);

		$this->sut->handle_woocommerce_admin_process_product_object( $product );

		$this->assertSame( 4.0, $this->pos_stock( $product ) );
		$this->assertCount( 1, WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @testdox An unedited quantity keeps a sale that was made while the screen was open, with no error.
	 */
	public function test_unedited_quantity_is_not_written(): void {
		$product = $this->create_product();
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 4 );
		$_POST = array(
			'_pos_stock'          => '5',
			'_original_pos_stock' => '5',
		);

		$this->sut->handle_woocommerce_admin_process_product_object( $product );

		$this->assertSame( 4.0, $this->pos_stock( $product ) );
		$this->assertCount( 0, WC_Admin_Meta_Boxes::$meta_box_errors );
	}

	/**
	 * @testdox POS fields are ignored when the product does not manage stock.
	 */
	public function test_ignores_product_that_does_not_manage_stock(): void {
		$product = $this->create_product();
		$product->set_manage_stock( false );
		$_POST = array(
			'_pos_stock'          => '12',
			'_original_pos_stock' => '0',
		);

		$this->sut->handle_woocommerce_admin_process_product_object( $product );

		$this->assertSame( 0.0, $this->pos_stock( $product ) );
	}

	/**
	 * @testdox A variation saves POS stock to its own row, only when it manages its own stock.
	 */
	public function test_saves_variation(): void {
		$parent     = WC_Helper_Product::create_variation_product();
		$variations = array_map( 'wc_get_product', array_slice( $parent->get_children(), 0, 2 ) );
		$variations[0]->set_manage_stock( true );
		$variations[1]->set_manage_stock( false );
		$_POST = array(
			'variable_pos_stock'          => array( '3', '8' ),
			'variable_original_pos_stock' => array( '0', '0' ),
			'variable_pos_backorders'     => array( 1 => 'yes' ),
		);

		foreach ( $variations as $loop => $variation ) {
			$this->sut->handle_woocommerce_admin_process_variation_object( $variation, $loop );
			$variation->save();
		}

		$this->assertSame( 3.0, $this->pos_stock( $variations[0] ) );
		$this->assertFalse( $this->pos_backorders_allowed( $variations[0] ) );
		$this->assertSame( 0.0, $this->pos_stock( $variations[1] ) );
		$this->assertSame( 0.0, $this->pos_stock( $parent ) );
	}

	/**
	 * @testdox POS fields are ignored for a downloadable product, which POS does not sell.
	 */
	public function test_ignores_downloadable_product(): void {
		$product = $this->create_product();
		$product->set_downloadable( true );
		$_POST = array(
			'_pos_stock'          => '12',
			'_original_pos_stock' => '0',
		);

		$this->sut->handle_woocommerce_admin_process_product_object( $product );

		$this->assertSame( 0.0, $this->pos_stock( $product ) );
	}

	/**
	 * @testdox A variation shows and saves POS fields only when POS supports its type.
	 * @testWith ["variation", true]
	 *           ["custom_variation", false]
	 *
	 * @param string $type      Variation type.
	 * @param bool   $supported Whether POS fields should be shown and saved.
	 */
	public function test_variation_shows_and_saves_the_same_types( string $type, bool $supported ): void {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = new class( $parent->get_children()[0] ) extends \WC_Product_Variation {
			/**
			 * Type to report. Set after construction, because the data store is chosen by type.
			 *
			 * @var string
			 */
			public $test_type = 'variation';

			/**
			 * Get the type.
			 */
			public function get_type() {
				return $this->test_type;
			}
		};
		$variation->set_manage_stock( true );
		$variation->save();
		$variation->test_type = $type;
		$_POST                = array(
			'variable_pos_stock'          => array( '4' ),
			'variable_original_pos_stock' => array( '0' ),
		);

		ob_start();
		$this->sut->render_variation_table( $variation, $parent, 0 );
		$html = (string) ob_get_clean();
		$this->sut->handle_woocommerce_admin_process_variation_object( $variation, 0 );

		$this->assertStringContainsString( 'name="variable_stock[0]"', $html );
		$this->assertSame( $supported ? 1 : 0, substr_count( $html, 'name="variable_pos_stock[0]"' ) );
		$this->assertSame( $supported ? 4.0 : 0.0, $this->pos_stock( $variation ) );
	}

	/**
	 * @testdox Quick Edit saves an edited POS quantity and the POS backorder setting.
	 */
	public function test_quick_edit(): void {
		$product  = $this->create_product();
		$_REQUEST = array(
			'_pos_stock'          => '9',
			'_original_pos_stock' => '0',
		);

		$this->sut->handle_woocommerce_product_quick_edit_save( $product );

		$this->assertSame( 9.0, $this->pos_stock( $product ) );
		$this->assertFalse( $this->pos_backorders_allowed( $product ) );
	}

	/**
	 * @testdox Bulk Edit applies the selected operation to POS stock.
	 * @testWith ["", "3", 10]
	 *           ["1", "3", 3]
	 *           ["2", "3", 13]
	 *           ["3", "3", 7]
	 *           ["3", "12", -2]
	 *           ["1", "", 10]
	 *
	 * @param string $operation Selected operation.
	 * @param string $quantity  Submitted quantity.
	 * @param int    $expected  Expected POS stock.
	 */
	public function test_bulk_edit_stock( string $operation, string $quantity, int $expected ): void {
		$product = $this->create_product();
		$this->inventory->set_stock( $product->get_id(), $this->location_id, 10 );
		$_REQUEST = array(
			'change_pos_stock' => $operation,
			'_pos_stock'       => $quantity,
			'_pos_backorders'  => '',
		);

		$this->sut->handle_woocommerce_product_bulk_edit_save( $product );

		$this->assertSame( (float) $expected, $this->pos_stock( $product ) );
		$this->assertTrue( $this->pos_backorders_allowed( $product ), 'No change should keep the default' );
	}

	/**
	 * @testdox Bulk Edit saves the POS backorder setting.
	 */
	public function test_bulk_edit_backorders(): void {
		$product  = $this->create_product();
		$_REQUEST = array(
			'change_pos_stock' => '',
			'_pos_stock'       => '',
			'_pos_backorders'  => 'no',
		);

		$this->sut->handle_woocommerce_product_bulk_edit_save( $product );

		$this->assertFalse( $this->pos_backorders_allowed( $product ) );
	}

	/**
	 * Create a simple product that manages stock, with 20 in web stock.
	 */
	private function create_product(): WC_Product {
		return WC_Helper_Product::create_simple_product(
			true,
			array(
				'manage_stock'   => true,
				'stock_quantity' => 20,
			)
		);
	}

	/**
	 * Get the saved POS stock of a product.
	 *
	 * @param WC_Product $product Product.
	 */
	private function pos_stock( WC_Product $product ): float {
		return $this->inventory->get_stock( $product->get_id(), $this->location_id );
	}

	/**
	 * Get the saved POS backorder setting of a product.
	 *
	 * @param WC_Product $product Product.
	 */
	private function pos_backorders_allowed( WC_Product $product ): bool {
		return ( new PosBackorderSetting() )->is_allowed( wc_get_product( $product->get_id() ) );
	}

	/**
	 * Render the Inventory tab.
	 *
	 * @param WC_Product $product_object Product, under the name that the view expects.
	 */
	private function render_inventory_tab( WC_Product $product_object ): string {
		global $post, $thepostid;
		$thepostid = $product_object->get_id();
		$post      = get_post( $thepostid ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The view helpers read it.
		ob_start();
		include WC_ABSPATH . 'includes/admin/meta-boxes/views/html-product-data-inventory.php';
		return (string) ob_get_clean();
	}
}
