<?php
declare( strict_types = 1 );

namespace Automattic\WooCommerce\Tests\Internal\Locations;

use Automattic\WooCommerce\Internal\Locations\Location;
use Automattic\WooCommerce\Internal\Locations\LocationCapability;
use Automattic\WooCommerce\Internal\Locations\LocationsController;
use Automattic\WooCommerce\Internal\MultiLocationInventory\ProductInventoryController;
use WC_Unit_Test_Case;

/**
 * Tests for LocationsController.
 */
class LocationsControllerTest extends WC_Unit_Test_Case {

	/**
	 * The System Under Test.
	 *
	 * @var LocationsController
	 */
	private $sut;

	/**
	 * Set up fixtures shared by the whole test class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$controller = wc_get_container()->get( LocationsController::class );
		// Registers the 'location' data store filter.
		$controller->register();
		// DDL outside the per-test transaction.
		$controller->create_tables();
	}

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->sut = wc_get_container()->get( LocationsController::class );
	}

	/**
	 * @testdox create_tables() creates wc_locations (without is_default or type) and wc_location_capabilities.
	 */
	public function test_create_tables_creates_locations_and_capabilities_tables(): void {
		global $wpdb;

		$this->assertTrue( $this->sut->tables_exist(), 'wc_locations should exist after creation.' );

		$table      = $this->sut->get_table_name();
		$create_sql = $wpdb->get_var( "SHOW CREATE TABLE {$table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertStringNotContainsString( '`is_default`', $create_sql, 'is_default column must not exist.' );
		$this->assertStringNotContainsString( '`type`', $create_sql, 'The scalar type column must not exist.' );
		$this->assertStringNotContainsString( '`date_deleted_gmt`', $create_sql, 'Locations are deleted permanently, so there is no soft-delete column.' );
		$this->assertStringContainsString( '`date_modified_gmt`', $create_sql, 'Modified column must exist.' );

		$capabilities_table = $this->sut->get_capabilities_table_name();
		$capabilities_sql   = $wpdb->get_var( "SHOW CREATE TABLE {$capabilities_table}", 1 ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted table name; interpolated because %i is not supported by every $wpdb drop-in.
		$this->assertStringContainsString( 'PRIMARY KEY (`location_id`,`capability`)', $capabilities_sql );
		$this->assertStringContainsString( 'KEY `capability` (`capability`,`location_id`)', $capabilities_sql );
	}

	/**
	 * @testdox One location can be the default for several capabilities.
	 */
	public function test_one_location_can_be_default_for_several_capabilities(): void {
		$location = new Location();
		$location->set_name( 'Shop and collection point' );
		$location->set_capabilities( array( LocationCapability::POS, LocationCapability::PICKUP ) );
		$location->save();

		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );
		$this->sut->set_default_location( LocationCapability::PICKUP, $location->get_id() );

		$this->assertSame( $location->get_id(), $this->sut->get_default_location_id( LocationCapability::POS ) );
		$this->assertSame( $location->get_id(), $this->sut->get_default_location_id( LocationCapability::PICKUP ) );
	}

	/**
	 * @testdox set_default_location() rejects a location that lacks the capability.
	 */
	public function test_set_default_location_rejects_location_without_capability(): void {
		$location = new Location();
		$location->set_name( 'Warehouse only' );
		$location->set_capabilities( array( LocationCapability::WAREHOUSE ) );
		$location->save();

		$this->expectException( \InvalidArgumentException::class );
		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );
	}

	/**
	 * @testdox get_default_location_id() returns 0 when the mapped location loses the capability.
	 */
	public function test_get_default_location_id_ignores_location_that_lost_capability(): void {
		$location = new Location();
		$location->set_name( 'Former shop' );
		$location->set_capabilities( array( LocationCapability::POS, LocationCapability::WAREHOUSE ) );
		$location->save();
		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );

		$location->remove_capability( LocationCapability::POS );
		$location->save();

		$this->assertSame( 0, $this->sut->get_default_location_id( LocationCapability::POS ) );
	}

	/**
	 * @testdox set_default_location() then get_default_location_id() returns the location that was set.
	 */
	public function test_set_default_location_then_get_returns_it(): void {
		$location = new Location();
		$location->set_name( 'Manually Set Default' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();

		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );

		$this->assertSame( $location->get_id(), $this->sut->get_default_location_id( LocationCapability::POS ) );
	}

	/**
	 * @testdox get_default_location_id() returns 0 when the mapped location was deleted.
	 */
	public function test_get_default_location_id_self_heals_dangling_entry(): void {
		$location = new Location();
		$location->set_name( 'Dangling Default' );
		$location->set_capabilities( array( LocationCapability::POS ) );
		$location->save();

		$this->sut->set_default_location( LocationCapability::POS, $location->get_id() );
		$location->delete();

		$this->assertSame( 0, $this->sut->get_default_location_id( LocationCapability::POS ), 'A deleted default must not be returned.' );
	}

	/**
	 * @testdox is_enabled() is true only when a registered consumer feature is on.
	 */
	public function test_is_enabled_tracks_consumer_features(): void {
		add_filter(
			'woocommerce_location_feature_consumers',
			static function ( $ids ) {
				$ids[] = 'multi_location_inventory';
				return $ids;
			}
		);

		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );
		$this->assertFalse( $this->sut->is_enabled() );

		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		$this->assertTrue( $this->sut->is_enabled() );
	}

	/**
	 * @testdox Enabling a consumer feature installs the table and announces locations are ready.
	 */
	public function test_on_feature_enabled_changed_installs_and_announces(): void {
		add_filter(
			'woocommerce_location_feature_consumers',
			static function ( $ids ) {
				$ids[] = 'multi_location_inventory';
				return $ids;
			}
		);
		delete_option( LocationsController::TABLES_CREATED_OPTION );

		$fired = false;
		add_action(
			LocationsController::LOCATIONS_READY_ACTION,
			static function () use ( &$fired ) {
				$fired = true;
			}
		);

		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'yes' );
		$this->sut->on_feature_enabled_changed( 'multi_location_inventory', true );

		$this->assertEquals( 'yes', get_option( LocationsController::TABLES_CREATED_OPTION ) );
		$this->assertTrue( $fired, 'Enabling a consumer must announce that locations are ready.' );
	}

	/**
	 * @testdox on_feature_enabled_changed is a no-op when disabled or for a non-consumer feature.
	 */
	public function test_on_feature_enabled_changed_is_noop_when_disabled_or_other_feature(): void {
		add_filter(
			'woocommerce_location_feature_consumers',
			static function ( $ids ) {
				$ids[] = 'multi_location_inventory';
				return $ids;
			}
		);
		delete_option( LocationsController::TABLES_CREATED_OPTION );
		update_option( 'woocommerce_feature_multi_location_inventory_enabled', 'no' );

		// Disabled transition is a no-op.
		$this->sut->on_feature_enabled_changed( 'multi_location_inventory', false );
		// Non-consumer feature is a no-op.
		$this->sut->on_feature_enabled_changed( 'some_other_feature', true );

		$this->assertFalse( (bool) get_option( LocationsController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox set_default_location() throws when the option is not saved, and accepts an unchanged value.
	 */
	public function test_set_default_location_throws_when_option_not_saved(): void {
		$this->sut->set_default_location( 'pos', 7 );
		$this->sut->set_default_location( 'pos', 7 );

		$block_write = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10, 2 );
		try {
			$this->expectException( \Exception::class );
			$this->sut->set_default_location( 'pos', 8 );
		} finally {
			remove_filter( 'pre_update_option_' . LocationsController::DEFAULT_LOCATIONS_OPTION, $block_write, 10 );
		}
	}

	/**
	 * @testdox WC_Install::get_tables() lists the feature tables, so uninstall drops them without the controllers loaded.
	 */
	public function test_uninstall_table_list_includes_feature_tables(): void {
		$tables = \WC_Install::get_tables();
		foreach ( $this->sut->get_table_names() as $table ) {
			$this->assertContains( $table, $tables );
		}
		$this->assertContains( wc_get_container()->get( ProductInventoryController::class )->get_table_name(), $tables );
	}

	/**
	 * @testdox maybe_install() logs a PHP Error from the post-create step and leaves the latch unset to retry.
	 */
	public function test_maybe_install_survives_php_error(): void {
		delete_option( LocationsController::TABLES_CREATED_OPTION );
		$broken = new class() extends LocationsController {
			// phpcs:disable Squiz.Commenting.FunctionComment.Missing
			public function is_enabled(): bool {
				return true;
			}
			public function tables_exist(): bool {
				return true;
			}
			protected function after_tables_created(): void {
				throw new \TypeError( 'Broken callback.' );
			}
			// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		};

		$broken->maybe_install();

		$this->assertFalse( get_option( LocationsController::TABLES_CREATED_OPTION ) );
	}

	/**
	 * @testdox update_tables() runs dbDelta again on installed tables, so schema additions reach them.
	 */
	public function test_update_tables_reapplies_schema_when_installed(): void {
		update_option( LocationsController::TABLES_CREATED_OPTION, 'yes' );
		$installed = new class() extends LocationsController {
			/**
			 * Number of create_tables() calls.
			 *
			 * @var int
			 */
			public $create_calls = 0;
			// phpcs:disable Squiz.Commenting.FunctionComment.Missing
			public function is_enabled(): bool {
				return true;
			}
			public function tables_exist(): bool {
				return true;
			}
			public function create_tables(): void {
				++$this->create_calls;
			}
			// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		};
		$announced = did_action( LocationsController::LOCATIONS_READY_ACTION );

		$installed->update_tables();

		$this->assertSame( 1, $installed->create_calls, 'A WooCommerce update must apply the schema.' );

		$installed->on_feature_enabled_changed( 'multi_location_inventory', true );

		$this->assertSame( 2, $installed->create_calls, 'Turning the feature on must apply the schema, because updates skip it while the feature is off.' );
		$this->assertSame( $announced, did_action( LocationsController::LOCATIONS_READY_ACTION ), 'An installed feature must not be announced again.' );
	}

	/**
	 * @testdox maybe_install() does not announce readiness or set the latch when the table was not created.
	 */
	public function test_maybe_install_does_not_latch_when_table_creation_fails(): void {
		delete_option( LocationsController::TABLES_CREATED_OPTION );
		$failing   = new class() extends LocationsController {
			// phpcs:disable Squiz.Commenting.FunctionComment.Missing
			public function is_enabled(): bool {
				return true;
			}
			public function tables_exist(): bool {
				return false;
			}
			public function create_tables(): void {}
			// phpcs:enable Squiz.Commenting.FunctionComment.Missing
		};
		$announced = did_action( LocationsController::LOCATIONS_READY_ACTION );

		$failing->maybe_install();

		$this->assertSame( $announced, did_action( LocationsController::LOCATIONS_READY_ACTION ), 'Readiness must not be announced.' );
		$this->assertFalse( get_option( LocationsController::TABLES_CREATED_OPTION ), 'The latch must stay unset so a later call retries.' );
	}

	/**
	 * @testdox The bootstrap registers the location data store and the inventory consumer.
	 */
	public function test_bootstrap_wires_controllers(): void {
		/**
		 * Filters the feature ids that consume the locations domain. Defined in
		 * LocationsController::get_consumer_feature_ids().
		 *
		 * @since 11.0.0
		 */
		$consumers = apply_filters( 'woocommerce_location_feature_consumers', array() );
		$this->assertContains( 'multi_location_inventory', $consumers, 'Inventory must self-register as a consumer.' );

		/**
		 * Filters the registered WC_Data_Store classes. Defined in WC_Data_Store::__construct().
		 *
		 * @since 11.0.0
		 */
		$stores = apply_filters( 'woocommerce_data_stores', array() );
		$this->assertArrayHasKey( 'location', $stores, 'Location data store must be registered.' );
	}
}
