<?php

declare( strict_types = 1 );
namespace Automattic\WooCommerce\Tests\Internal\StockNotifications\Admin;

use Automattic\WooCommerce\Internal\StockNotifications\Admin\SettingsController;
use Automattic\WooCommerce\Internal\StockNotifications\Config;
use Automattic\WooCommerce\Internal\StockNotifications\DataRetentionController;
use Automattic\WooCommerce\Internal\StockNotifications\Frontend\MyAccountEndpoint;
use Automattic\WooCommerce\Internal\StockNotifications\StockNotifications;
use WC_Helper_Product;
use WC_Settings_Advanced;
use WC_Settings_Products;
use WP_REST_Request;

require_once dirname( __DIR__, 4 ) . '/includes/settings/class-wc-settings-unit-test-case.php';

/**
 * SettingsControllerTests data tests.
 */
class SettingsControllerTests extends \WC_Settings_Unit_Test_Case {

	/**
	 * The controller whose hooks the tests exercise.
	 *
	 * @var SettingsController
	 */
	private $controller;

	/**
	 * Set up before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		// Built directly rather than through the container, whose cached instance loses its hooks after the first test.
		$this->controller = new SettingsController();
	}

	/**
	 * @testdox The Inventory section lists the enable setting and its sub-options, without a separate section.
	 */
	public function test_inventory_section_lists_the_stock_notifications_settings() {
		$sut = new WC_Settings_Products();

		$this->assertArrayNotHasKey( 'customer_stock_notifications', $sut->get_sections() );

		$section  = $sut->get_settings_for_section( 'inventory' );
		$settings = $this->get_ids_and_types( $section );

		$expected = array(
			StockNotifications::ENABLE_OPTION_NAME => 'checkbox',
			'woocommerce_customer_stock_notifications_allow_signups' => 'checkbox',
			'woocommerce_customer_stock_notifications_require_double_opt_in' => 'checkbox',
			'woocommerce_customer_stock_notifications_require_account' => 'checkbox',
			'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold' => 'number',
		);

		$this->assertEquals( $expected, array_intersect_key( $settings, $expected ) );
		$this->assertSame( 'product_inventory_options', end( $section )['id'], 'The settings should sit inside the Inventory section.' );
	}

	/**
	 * @testdox The sub-options carry the class the Inventory section script toggles them by.
	 */
	public function test_sub_options_are_tagged_for_the_inventory_script() {
		foreach ( SettingsController::get_inventory_settings() as $setting ) {
			$this->assertStringContainsString( 'stock_notifications_field', $setting['class'] );
		}
	}

	/**
	 * @testdox Saving the Inventory section stores the enable setting even while the feature is disabled.
	 */
	public function test_saving_the_inventory_section_stores_the_enable_setting_while_disabled() {
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );
		$settings = ( new WC_Settings_Products() )->get_settings_for_section( 'inventory' );

		\WC_Admin_Settings::save_fields(
			$settings,
			array(
				'woocommerce_manage_stock'             => '1',
				StockNotifications::ENABLE_OPTION_NAME => '1',
				'woocommerce_customer_stock_notifications_allow_signups' => '1',
			)
		);

		$this->assertSame( 'yes', get_option( StockNotifications::ENABLE_OPTION_NAME ) );
		$this->assertSame( 'yes', get_option( 'woocommerce_customer_stock_notifications_allow_signups' ) );

		delete_option( StockNotifications::ENABLE_OPTION_NAME );
	}

	/**
	 * @testdox Outside admin, only the settings filters are attached.
	 */
	public function test_only_settings_filters_are_attached_outside_admin(): void {
		$this->assertFalse( is_admin() );

		$sut = new SettingsController();

		$this->assertSame( 100, has_filter( 'woocommerce_get_settings_advanced', array( $sut, 'add_my_account_endpoint_setting' ) ) );
		$this->assertFalse( has_action( 'admin_notices', array( $sut, 'output_admin_notices' ) ) );
		$this->assertFalse( has_action( 'woocommerce_product_options_stock_status', array( $sut, 'add_disable_stock_notifications_checkbox' ) ) );
		$this->assertFalse( has_action( 'woocommerce_admin_process_product_object', array( $sut, 'process_product_object' ) ) );
	}

	/**
	 * @testdox In admin, the product edit and notice hooks are attached as well.
	 */
	public function test_admin_hooks_are_attached_in_admin(): void {
		set_current_screen( 'edit-post' );
		$this->assertTrue( is_admin() );

		$sut = new SettingsController();

		$this->assertSame( 100, has_filter( 'woocommerce_get_settings_advanced', array( $sut, 'add_my_account_endpoint_setting' ) ) );
		$this->assertSame( 10, has_action( 'admin_notices', array( $sut, 'output_admin_notices' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_product_options_stock_status', array( $sut, 'add_disable_stock_notifications_checkbox' ) ) );
		$this->assertSame( 10, has_action( 'woocommerce_admin_process_product_object', array( $sut, 'process_product_object' ) ) );
	}

	/**
	 * @testdox The My Account endpoint setting is added to the Advanced tab, inside the account endpoints group, right after Downloads.
	 */
	public function test_my_account_endpoint_setting_is_added_to_the_advanced_tab() {
		$sut = new WC_Settings_Advanced();

		$settings = $sut->get_settings_for_section( '' );
		$ids      = wp_list_pluck( $settings, 'id' );

		$setting_index = array_search( MyAccountEndpoint::ENDPOINT_OPTION, $ids, true );

		$this->assertNotFalse( $setting_index, 'The endpoint setting should be registered.' );

		// It must land inside the account endpoints group, before its sectionend.
		$group_end = null;
		foreach ( $settings as $index => $setting ) {
			if ( isset( $setting['type'], $setting['id'] ) && 'sectionend' === $setting['type'] && 'account_endpoint_options' === $setting['id'] ) {
				$group_end = $index;
				break;
			}
		}

		$this->assertNotNull( $group_end, 'The account endpoints group should exist.' );
		$this->assertLessThan( $group_end, $setting_index );
		$this->assertSame( 'woocommerce_myaccount_downloads_endpoint', $ids[ $setting_index - 1 ], 'The endpoint setting should sit right after Downloads.' );
		$this->assertSame( 'text', $settings[ $setting_index ]['type'] );
		$this->assertSame( MyAccountEndpoint::ENDPOINT, $settings[ $setting_index ]['default'] );
	}

	/**
	 * @testdox The My Account endpoint setting is sanitized as an endpoint slug on save.
	 */
	public function test_my_account_endpoint_setting_is_sanitized_on_save() {
		$hook = 'woocommerce_admin_settings_sanitize_option_' . MyAccountEndpoint::ENDPOINT_OPTION;

		$this->assertSame( 10, has_filter( $hook, 'wc_sanitize_endpoint_slug' ) );
		$this->assertSame( 'restock-alerts', apply_filters( $hook, 'Restock Alerts' ) );
		$this->assertSame( 'stock-notifications', apply_filters( $hook, 'stock-notifications' ) );
	}

	/**
	 * @testdox The My Account endpoint setting is sanitized the same way when saved through the REST settings API.
	 */
	public function test_my_account_endpoint_setting_is_sanitized_via_rest() {
		// Routes must register on rest_api_init; firing it explicitly makes the test's outcome
		// independent of whatever REST server state an earlier test in the process left behind.
		do_action( 'rest_api_init' );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/settings/advanced/' . MyAccountEndpoint::ENDPOINT_OPTION );
		$request->set_body_params( array( 'value' => 'Restock Alerts' ) );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), 'Saving the endpoint setting via REST should succeed.' );
		$this->assertSame( 'restock-alerts', get_option( MyAccountEndpoint::ENDPOINT_OPTION ), 'The value saved via the REST settings API should be sanitized as an endpoint slug, matching the classic admin settings save path.' );
	}

	/**
	 * @return array<string, array{0: string, 1: bool, 2: string}>
	 */
	public function provider_product_signups_checkbox(): array {
		return array(
			'no meta, checkbox unticked'  => array( '', false, 'no' ),
			'no meta, checkbox ticked'    => array( '', true, '' ),
			'disabled, checkbox ticked'   => array( 'no', true, 'yes' ),
			'enabled, checkbox unticked'  => array( 'yes', false, 'no' ),
			'disabled, checkbox unticked' => array( 'no', false, 'no' ),
		);
	}

	/**
	 * @testdox Saving a product stores the "Stock notifications" checkbox when it differs from the effective value.
	 *
	 * @dataProvider provider_product_signups_checkbox
	 *
	 * @param string $stored_value   Meta value before saving.
	 * @param bool   $posted_enabled Whether the checkbox is posted.
	 * @param string $expected_value Meta value after saving.
	 */
	public function test_process_product_object_saves_signups_checkbox( string $stored_value, bool $posted_enabled, string $expected_value ): void {
		update_option( 'woocommerce_customer_stock_notifications_allow_signups', 'yes' );
		$meta_key = Config::get_product_signups_meta_key();
		$product  = WC_Helper_Product::create_simple_product();
		if ( '' !== $stored_value ) {
			$product->update_meta_data( $meta_key, $stored_value );
			$product->save();
		}

		$nonce = wp_create_nonce( 'woocommerce-customer-stock-notifications-edit-product' );
		$_POST['customer_stock_notifications_edit_product_security']    = $nonce;
		$_REQUEST['customer_stock_notifications_edit_product_security'] = $nonce;
		if ( $posted_enabled ) {
			$_POST[ $meta_key ] = 'on';
		}

		SettingsController::process_product_object( $product );

		$this->assertSame( $expected_value, $product->get_meta( $meta_key ) );
	}

	/**
	 * @testdox Saving a product from a form without the stock notifications nonce field leaves the setting unchanged.
	 */
	public function test_process_product_object_skips_save_when_nonce_field_is_absent(): void {
		update_option( 'woocommerce_customer_stock_notifications_allow_signups', 'yes' );
		$meta_key = Config::get_product_signups_meta_key();
		$product  = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( $meta_key, 'yes' );
		$product->save();

		SettingsController::process_product_object( $product );

		$this->assertSame( 'yes', $product->get_meta( $meta_key ) );
	}

	/**
	 * @testdox Saving a negative unverified sign-up deletion threshold stores 0 and unschedules the cleanup.
	 */
	public function test_negative_unverified_deletion_days_threshold_is_saved_as_zero() {
		$option_id            = 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold';
		$retention_controller = new DataRetentionController();
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'yes' );
		update_option( $option_id, 30 );
		$this->assertSame( 'daily', wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ), 'A positive threshold should schedule the cleanup.' );

		\WC_Admin_Settings::save_fields(
			array(
				array(
					'id'   => $option_id,
					'type' => 'number',
				),
			),
			array( $option_id => '-5' )
		);

		$this->assertSame( 0, (int) get_option( $option_id ), 'A negative threshold should be stored as 0.' );
		$this->assertFalse( wp_get_schedule( DataRetentionController::DAILY_TASK_HOOK ), 'A negative threshold should turn the cleanup off.' );

		$retention_controller->clear_daily_task();
		delete_option( StockNotifications::ENABLE_OPTION_NAME );
	}

	/**
	 * @testdox A negative unverified sign-up deletion threshold is stored as 0 even while the feature is off.
	 */
	public function test_negative_unverified_deletion_days_threshold_is_sanitized_while_disabled() {
		$option_id = 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold';
		update_option( StockNotifications::ENABLE_OPTION_NAME, 'no' );

		\WC_Admin_Settings::save_fields(
			array(
				array(
					'id'   => $option_id,
					'type' => 'number',
				),
			),
			array( $option_id => '-5' )
		);

		$this->assertSame( 0, (int) get_option( $option_id ) );

		delete_option( $option_id );
		delete_option( StockNotifications::ENABLE_OPTION_NAME );
	}

	/**
	 * @testdox The deprecated settings methods still work and return their input unchanged.
	 */
	public function test_deprecated_settings_methods_still_work() {
		$this->setExpectedDeprecated( SettingsController::class . '::add_customer_stock_notifications_section' );
		$this->setExpectedDeprecated( SettingsController::class . '::add_customer_stock_notifications_settings' );
		$this->setExpectedDeprecated( SettingsController::class . '::sanitize_unverified_deletion_days_threshold' );

		$controller = new SettingsController();

		$this->assertSame( array( 'inventory' => 'Inventory' ), $controller->add_customer_stock_notifications_section( array( 'inventory' => 'Inventory' ) ) );
		$this->assertSame( array( 'a' ), $controller->add_customer_stock_notifications_settings( array( 'a' ), 'inventory' ) );
		$this->assertSame( 0, $controller->sanitize_unverified_deletion_days_threshold( '-5' ) );
	}

	/**
	 * @testdox A stored negative unverified sign-up deletion threshold renders as 0 so the settings form stays submittable.
	 */
	public function test_stored_negative_unverified_deletion_days_threshold_renders_as_zero() {
		$option_id = 'woocommerce_customer_stock_notifications_unverified_deletions_days_threshold';
		update_option( $option_id, -5 );

		$settings = ( new WC_Settings_Products() )->get_settings_for_section( 'inventory' );
		$field    = current( array_filter( $settings, fn( $setting ) => ( $setting['id'] ?? '' ) === $option_id ) );

		$this->assertSame( 0, $field['value'] );
		$this->assertSame( 0, $field['custom_attributes']['min'] );
	}

	/**
	 * Reset the REST server and request globals so this test does not leak them into tests that run after it.
	 */
	public function tearDown(): void {
		unset( $_POST['customer_stock_notifications_edit_product_security'], $_REQUEST['customer_stock_notifications_edit_product_security'], $_POST[ Config::get_product_signups_meta_key() ] );
		$this->clear_rest_server();
		parent::tearDown();
	}
}
